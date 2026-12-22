<?php
require_once __DIR__ . '/ai_pipeline.php';
// ============================================================
// CÁC HÀM DÙNG CHUNG CHO TOÀN HỆ THỐNG
// Mỗi hàm có một nhiệm vụ riêng, có ghi chú (comment) giải thích.
// ============================================================

// ---------------------------------------------------
// PHẦN 1: ĐĂNG NHẬP / PHÂN QUYỀN
// ---------------------------------------------------

// Kiểm tra đã đăng nhập chưa, nếu chưa thì đá về trang login
function require_login()
{
    global $mysqli;

    if (empty($_SESSION['staff_id'])) {
        header('Location: login.php');
        exit;
    }

    // Kiểm tra lại tài khoản trong DB mỗi lần vào trang: nếu đã bị Vô hiệu hóa hoặc bị Xóa thì đăng xuất ngay,
    // không phải đợi người đó tự đăng xuất. Đồng thời cập nhật tên / vai trò / phòng ban nếu quản trị vừa sửa.
    if (isset($mysqli) && $mysqli instanceof mysqli) {
        $stmt = $mysqli->prepare("SELECT name, role, department_id, is_active FROM staff WHERE id = ?");
        $staff_id = (int) $_SESSION['staff_id'];
        $stmt->bind_param('i', $staff_id);
        $stmt->execute();
        $me = $stmt->get_result()->fetch_assoc();
        if (!$me || !(int) $me['is_active']) {
            $_SESSION = [];
            session_destroy();
            header('Location: login.php');
            exit;
        }
        $_SESSION['staff_name'] = $me['name'];
        $_SESSION['staff_role'] = $me['role'];
        $_SESSION['department_id'] = $me['department_id'];
    }
}

// Kiểm tra phải QUẢN TRỊ TỔNG mới cho vào (xem/sửa được mọi phòng ban)
function require_admin()
{
    require_login();
    if ($_SESSION['staff_role'] !== 'admin') {
        die('Bạn không có quyền truy cập trang này.');
    }
}

// Kiểm tra phải quản trị (tổng HOẶC phòng ban) mới cho vào - dùng cho các trang quản lý
// mà quản trị phòng ban cũng được phép dùng, nhưng chỉ trong phạm vi phòng ban của họ
function require_dept_manager()
{
    require_login();
    if (!can_manage_department()) {
        die('Bạn không có quyền truy cập trang này.');
    }
}

function current_staff_id()
{
    return $_SESSION['staff_id'] ?? null;
}

// Quản trị tổng: xem/sửa được mọi phòng ban
function is_admin()
{
    return isset($_SESSION['staff_role']) && $_SESSION['staff_role'] === 'admin';
}

// Quản trị phòng ban: chỉ xem/sửa được đúng phòng ban của mình
function is_dept_admin()
{
    return isset($_SESSION['staff_role']) && $_SESSION['staff_role'] === 'dept_admin';
}

// Dùng để gộp điều kiện "được vào các trang quản lý" (staff/documents/reports/departments),
// còn phạm vi xem/sửa được gì bên trong từng trang thì mỗi trang tự giới hạn theo department_id
function can_manage_department()
{
    return is_admin() || is_dept_admin();
}

function role_label($role)
{
    $labels = [
        'admin' => 'Quản trị tổng',
        'dept_admin' => 'Quản trị phòng ban',
        'staff' => 'Nhân sự',
    ];
    return $labels[$role] ?? $role;
}

// ---------------------------------------------------
// PHẦN 2: CẤU HÌNH (bảng settings, dạng key - value)
// ---------------------------------------------------

function get_setting($mysqli, $name, $default = null)
{
    $stmt = $mysqli->prepare("SELECT value FROM settings WHERE name = ?");
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? $row['value'] : $default;
}

function set_setting($mysqli, $name, $value)
{
    $stmt = $mysqli->prepare(
        "INSERT INTO settings (name, value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE value = ?"
    );
    $stmt->bind_param('sss', $name, $value, $value);
    $stmt->execute();
}

// ---------------------------------------------------
// PHẦN 3: GHI LOG (lịch sử hành động trên ticket)
// ---------------------------------------------------

function log_action($mysqli, $ticket_id, $staff_id, $action, $note = '')
{
    $stmt = $mysqli->prepare(
        "INSERT INTO ticket_logs (ticket_id, staff_id, action, note) VALUES (?, ?, ?, ?)"
    );
    $stmt->bind_param('iiss', $ticket_id, $staff_id, $action, $note);
    $stmt->execute();
}

// ---------------------------------------------------
// PHẦN 4: GÁN VIỆC - XOAY VÒNG (ROUND ROBIN) + TỰ NHẬN (SELF CLAIM)
// Mỗi phòng ban xoay vòng riêng, không ảnh hưởng phòng ban khác.
// ---------------------------------------------------

// Tìm nhân sự tiếp theo trong PHÒNG BAN để gán việc (xoay vòng).
// Nguyên tắc: lấy id nhân sự được gán lần cuối (lưu trên chính phòng ban đó),
// tìm người có id lớn hơn kế tiếp trong danh sách đang rảnh của phòng ban;
// nếu không có ai lớn hơn thì quay lại người đầu danh sách.
function get_next_staff_round_robin($mysqli, $department_id)
{
    $stmt = $mysqli->prepare("SELECT last_assigned_staff_id FROM departments WHERE id = ?");
    $stmt->bind_param('i', $department_id);
    $stmt->execute();
    $dept = $stmt->get_result()->fetch_assoc();
    $last_id = $dept ? (int) $dept['last_assigned_staff_id'] : 0;

    $stmt = $mysqli->prepare(
        "SELECT id FROM staff
         WHERE department_id = ? AND is_active = 1 AND is_available = 1
         ORDER BY id ASC"
    );
    $stmt->bind_param('i', $department_id);
    $stmt->execute();
    $result = $stmt->get_result();

    $staff_ids = [];
    while ($row = $result->fetch_assoc()) {
        $staff_ids[] = (int) $row['id'];
    }

    if (empty($staff_ids)) {
        return null; // không có ai đang rảnh trong phòng ban này
    }

    foreach ($staff_ids as $id) {
        if ($id > $last_id) {
            return $id;
        }
    }

    // không tìm được ai lớn hơn -> quay lại người đầu danh sách
    return $staff_ids[0];
}

// Gán ticket cho một nhân sự cụ thể (dùng cho cả 3 kiểu: round_robin, self_claim, manual)
function assign_ticket($mysqli, $ticket_id, $staff_id, $assignment_type, $department_id = null)
{
    $stmt = $mysqli->prepare(
        "UPDATE tickets
         SET assigned_to = ?, assignment_type = ?, status = 'assigned', assigned_at = NOW()
         WHERE id = ?"
    );
    $stmt->bind_param('isi', $staff_id, $assignment_type, $ticket_id);
    $stmt->execute();

    // Nếu gán theo kiểu xoay vòng thì nhớ lại người vừa được gán (theo từng phòng ban) để lần sau gán tiếp người kế
    if ($assignment_type === 'round_robin' && $department_id) {
        $stmt = $mysqli->prepare("UPDATE departments SET last_assigned_staff_id = ? WHERE id = ?");
        $stmt->bind_param('ii', $staff_id, $department_id);
        $stmt->execute();
    }

    log_action($mysqli, $ticket_id, $staff_id, 'assigned', "Gán theo kiểu: $assignment_type");
}

// Trả ticket về hàng chờ (bỏ gán) để người khác có thể tự nhận
function release_ticket($mysqli, $ticket_id, $staff_id)
{
    $stmt = $mysqli->prepare(
        "UPDATE tickets SET assigned_to = NULL, assignment_type = NULL, status = 'pending' WHERE id = ?"
    );
    $stmt->bind_param('i', $ticket_id);
    $stmt->execute();

    log_action($mysqli, $ticket_id, $staff_id, 'released', 'Trả ticket về hàng chờ');
}

// ---------------------------------------------------
// PHẦN 5: XỬ LÝ TICKET
// ---------------------------------------------------

// Tìm ticket đang mở (chưa xong) của một khách hàng TRONG CÙNG PHÒNG BAN,
// để không tạo trùng ticket khi khách gửi nhiều tin nhắn liên tiếp cho cùng một yêu cầu.
// Lọc thêm theo department_id vì cùng 1 người có thể nhắn tới nhiều phòng ban khác nhau,
// và theo $source ('line' hoặc 'zalo') vì ID người dùng của 2 kênh nằm chung 1 cột line_user_id.
function find_open_ticket($mysqli, $department_id, $line_user_id, $source = 'line')
{
    $stmt = $mysqli->prepare(
        "SELECT id FROM tickets
         WHERE department_id = ? AND line_user_id = ? AND source = ? AND status IN ('pending','assigned','in_progress')
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->bind_param('iss', $department_id, $line_user_id, $source);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int) $row['id'] : null;
}

// Tìm tài liệu bot vừa dùng để trả lời khách này gần đây (trong $minutes phút), CÙNG phòng ban.
// Dùng khi khách nhắn tiếp ngay sau khi bot đã trả lời (ví dụ bot hỏi lại "mô tả lỗi giúp em",
// khách trả lời mô tả cụ thể hơn) - để loại tài liệu ĐÃ hỏi đó ra khi so khớp lại, tránh bot cứ
// lặp lại đúng 1 câu hỏi/câu trả lời cũ khi khách đã cung cấp thêm thông tin.
function find_recent_bot_matched_document($mysqli, $department_id, $line_user_id, $source = 'line', $minutes = 30)
{
    $stmt = $mysqli->prepare(
        "SELECT bot_matched_document_id FROM tickets
         WHERE department_id = ? AND line_user_id = ? AND source = ? AND assignment_type = 'bot'
           AND bot_matched_document_id IS NOT NULL
           AND completed_at >= (NOW() - INTERVAL ? MINUTE)
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->bind_param('issi', $department_id, $line_user_id, $source, $minutes);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row && $row['bot_matched_document_id'] !== null ? (int) $row['bot_matched_document_id'] : null;
}

function create_ticket($mysqli, $department_id, $line_user_id, $customer_name, $first_message, $source = 'line')
{
    $stmt = $mysqli->prepare(
        "INSERT INTO tickets (department_id, source, line_user_id, customer_name) VALUES (?, ?, ?, ?)"
    );
    $stmt->bind_param('isss', $department_id, $source, $line_user_id, $customer_name);
    $stmt->execute();
    $ticket_id = $mysqli->insert_id;

    save_message($mysqli, $ticket_id, 'customer', $first_message);
    log_action($mysqli, $ticket_id, null, 'created', 'Ticket được tạo từ ' . strtoupper($source));

    return $ticket_id;
}

// Lấy thông tin 1 phòng ban theo slug (dùng trong URL webhook, ví dụ: ?dept=it)
function get_department_by_slug($mysqli, $slug)
{
    $stmt = $mysqli->prepare("SELECT * FROM departments WHERE slug = ?");
    $stmt->bind_param('s', $slug);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

// Tìm phòng ban theo tên (không phân biệt hoa/thường), dùng khi import từ Excel
// vì file Excel ghi tên phòng ban (ví dụ "IT"), không ghi id.
function get_department_id_by_name($mysqli, $name)
{
    $stmt = $mysqli->prepare("SELECT id FROM departments WHERE LOWER(name) = LOWER(?)");
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int) $row['id'] : null;
}

function get_department_by_id($mysqli, $department_id)
{
    $stmt = $mysqli->prepare("SELECT * FROM departments WHERE id = ?");
    $stmt->bind_param('i', $department_id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function get_staff_name($mysqli, $staff_id)
{
    $stmt = $mysqli->prepare("SELECT name FROM staff WHERE id = ?");
    $stmt->bind_param('i', $staff_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? $row['name'] : 'Không rõ';
}

function save_message($mysqli, $ticket_id, $sender, $message)
{
    $stmt = $mysqli->prepare(
        "INSERT INTO ticket_messages (ticket_id, sender, message) VALUES (?, ?, ?)"
    );
    $stmt->bind_param('iss', $ticket_id, $sender, $message);
    $stmt->execute();
}

function update_ticket_status($mysqli, $ticket_id, $staff_id, $status)
{
    if ($status === 'done') {
        $stmt = $mysqli->prepare("UPDATE tickets SET status = ?, completed_at = NOW() WHERE id = ?");
    } else {
        $stmt = $mysqli->prepare("UPDATE tickets SET status = ? WHERE id = ?");
    }
    $stmt->bind_param('si', $status, $ticket_id);
    $stmt->execute();

    log_action($mysqli, $ticket_id, $staff_id, 'status_changed', "Trạng thái mới: $status");
}

// ---------------------------------------------------
// PHẦN 5B: BOT TỰ ĐỘNG TRẢ LỜI THEO TỪ KHÓA (chưa dùng AI thật, chỉ so khớp từ khóa đơn giản)
// ---------------------------------------------------

// Lấy các tài liệu áp dụng cho phòng ban này hoặc áp dụng cho mọi phòng ban (department_id NULL).
// LƯU Ý: trang documents.php hiện dùng "Xóa" thay cho "Tắt" nên không còn cách nào đặt lại
// is_active = 1 sau khi đã tắt trước đây - vì vậy KHÔNG lọc theo is_active nữa, tránh tài liệu
// bị "Tắt" từ trước (nay không còn nút Mở lại) bị kẹt mãi mãi không bao giờ được bot dùng nữa.
function get_documents_for_department($mysqli, $department_id)
{
    $stmt = $mysqli->prepare(
        "SELECT * FROM documents WHERE (department_id = ? OR department_id IS NULL) AND is_active = 1"
    );
    $stmt->bind_param('i', $department_id);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// So khớp tin nhắn của khách với từ khóa của từng tài liệu, chọn tài liệu khớp nhiều từ khóa nhất.
// Trả về null nếu không có tài liệu nào khớp từ khóa nào cả.
function match_document_by_keywords($documents, $text)
{
    $text_lower = mb_strtolower($text);
    $best_doc = null;
    $best_score = 0;

    foreach ($documents as $doc) {
        $score = 0;
        $keywords = explode(',', $doc['keywords']);
        foreach ($keywords as $keyword) {
            $keyword = trim(mb_strtolower($keyword));
            if ($keyword !== '' && mb_stripos($text_lower, $keyword) !== false) {
                $score++;
            }
        }
        if ($score > $best_score) {
            $best_score = $score;
            $best_doc = $doc;
        }
    }

    return $best_doc;
}

// Nhận diện khách đang chủ động muốn gặp NGƯỜI THẬT, không muốn bot trả lời nữa
// (ví dụ sau khi bot trả lời chưa đúng ý, hoặc khách gõ thẳng yêu cầu tạo ticket).
// Nếu khớp, bot sẽ BỎ QUA việc so khớp tài liệu, chuyển thẳng ticket cho nhân sự xử lý.
function is_customer_requesting_human($text)
{
    $text_lower = mb_strtolower($text);
    $trigger_phrases = [
        'hỗ trợ trực tiếp', 'ho tro truc tiep',
        'gặp nhân viên', 'gap nhan vien',
        'gặp nhân sự', 'gap nhan su',
        'người hỗ trợ', 'nguoi ho tro',
        'nói chuyện với người', 'noi chuyen voi nguoi',
        'ticket', // khách gõ nguyên chữ "ticket" (dù chen thêm chữ khác quanh nó, ví dụ "tạo giúp tôi ticket nhé")
        'tạo yêu cầu', 'tao yeu cau',
        'cần người thật', 'can nguoi that',
        'gặp người thật', 'gap nguoi that',
        // Bổ sung sau phân tích lỗi (docs/REPORT.md mục 5): câu "tôi muốn nói chuyện với nhân viên IT" lọt luật
        // và bị prompt v2 trả lời bằng Lời chào. Kiểm tra trên cả 163 câu: chỉ bắt thêm đúng câu đó, không bắt nhầm.
        'nói chuyện với nhân viên', 'noi chuyen voi nhan vien',
        'nói chuyện với nhân sự', 'noi chuyen voi nhan su',
        'người trả lời trực tiếp', 'nguoi tra loi truc tiep',
        'gặp trực tiếp', 'gap truc tiep',
    ];
    foreach ($trigger_phrases as $phrase) {
        if (mb_stripos($text_lower, $phrase) !== false) {
            return true;
        }
    }
    return false;
}

// Hàm chính bot gọi để nhờ AI so khớp - tự động chọn đúng nhà cung cấp AI theo cấu hình
// AI_PROVIDER trong config.php ('groq' hoặc 'gemini'). Để AI_PROVIDER trống hoặc không đặt
// -> bỏ qua AI hoàn toàn, hệ thống chỉ dùng so khớp từ khóa (match_document_by_keywords).
// Muốn đổi qua lại giữa Groq/Gemini chỉ cần sửa 1 dòng AI_PROVIDER trong config.php,
// không cần sửa code ở đây.
function match_document_with_ai($documents, $text)
{
    if (empty($documents) || !defined('AI_PROVIDER')) {
        return null;
    }
    if (AI_PROVIDER === 'groq') {
        return match_document_with_groq($documents, $text);
    }
    if (AI_PROVIDER === 'gemini') {
        return match_document_with_gemini($documents, $text);
    }
    return null;
}

// Dựng đoạn "chỉ dẫn" (prompt) gửi cho AI, DÙNG CHUNG cho cả Groq và Gemini để 2 nhà cung cấp
// hành xử giống nhau. Đây là phần QUAN TRỌNG NHẤT quyết định bot trả lời đúng hay sai:
// - Chỉ khớp khi khách nêu RÕ một vấn đề cụ thể trùng chủ đề với tài liệu.
// - Nếu khách mới nói chung chung ("cần hỗ trợ máy tính", "máy bị lỗi") mà chưa rõ vấn đề gì,
//   PHẢI trả matched_id = 0 để chuyển nhân sự hỏi thêm - KHÔNG đoán bừa 1 tài liệu gần giống
//   (đây chính là nguyên nhân cũ khiến bot trả lời sai/lặp/"ngẫu nhiên").
function build_match_prompt($documents, $text)
{
    $list_text = '';
    foreach ($documents as $doc) {
        $list_text .= "ID {$doc['id']}: {$doc['title']}\nNội dung trả lời: {$doc['answer_content']}\n\n";
    }

    return "Bạn là trợ lý hỗ trợ khách hàng. Dưới đây là danh sách câu trả lời có sẵn (đã được công ty duyệt):\n\n"
        . $list_text
        . "Tin nhắn của khách: \"$text\"\n\n"
        . "Nhiệm vụ: Chọn câu trả lời có CHỦ ĐỀ đúng với vấn đề CỤ THỂ mà khách đang gặp.\n"
        . "- Khách có thể diễn đạt khác, sai chính tả, không dấu - vẫn khớp nếu nêu rõ một vấn đề trùng chủ đề với tài liệu.\n"
        . "- Nếu khớp: trả matched_id = ID đó và viết lại nội dung tài liệu đó cho tự nhiên hơn trong \"reply\" "
        . "(CHỈ dựa trên nội dung gốc, KHÔNG thêm thông tin nào mới).\n"
        . "- Trả matched_id = 0 (reply để trống) trong CÁC trường hợp: (a) tin nhắn không liên quan tài liệu nào; "
        . "(b) khách mới chỉ nói CHUNG CHUNG là cần hỗ trợ/gặp trục trặc về một thứ gì đó "
        . "(ví dụ 'cần hỗ trợ máy tính', 'máy tính bị lỗi', 'cần giúp về tài khoản') mà CHƯA nói rõ triệu chứng/vấn đề cụ thể.\n"
        . "- Quy tắc cốt lõi: chỉ khớp khi ĐÃ BIẾT RÕ vấn đề cụ thể. Nếu mới biết 'lĩnh vực' mà chưa biết 'vấn đề gì' "
        . "thì trả 0 để nhân viên hỏi thêm - thà chuyển nhân sự còn hơn trả lời sai chủ đề.\n\n"
        . "Chỉ trả về đúng 1 JSON: {\"matched_id\": <số>, \"reply\": \"<chuỗi>\"} - không viết gì khác ngoài JSON này.";
}

// So khớp bằng AI Groq (chạy các model mã nguồn mở như Llama, MIỄN PHÍ và không cần thẻ
// thanh toán - xem hướng dẫn lấy API key tại https://console.groq.com/keys). Cùng nguyên tắc
// an toàn như match_document_with_gemini() bên dưới: AI chỉ được CHỌN 1 câu trả lời có sẵn
// rồi diễn đạt lại, không được tự bịa nội dung mới.
// $model: thường không cần truyền (tự lấy GROQ_MODEL trong config.php); chỉ dùng khi muốn
// thử nghiệm so sánh nhiều model khác nhau.
function match_document_with_groq($documents, $text, $model = null)
{
    if (empty($documents) || !defined('GROQ_API_KEY') || GROQ_API_KEY === '') {
        return null;
    }
    if ($model === null) {
        $model = (defined('GROQ_MODEL') && GROQ_MODEL !== '') ? GROQ_MODEL : 'llama-3.1-8b-instant';
    }

    $payload = [
        'model' => $model,
        'messages' => [
            ['role' => 'user', 'content' => build_match_prompt($documents, $text)],
        ],
        // temperature = 0 -> AI trả lời NHẤT QUÁN cho cùng 1 câu hỏi (bớt "đoán ngẫu nhiên"),
        // phù hợp việc so khớp/phân loại, không cần AI "sáng tạo" nhiều cách trả lời khác nhau.
        'temperature' => 0,
        // Ghim seed cố định để 2 lần hỏi cùng 1 câu cho ra cùng kết quả (Groq mặc định đổi seed
        // ngẫu nhiên mỗi lần, khiến temperature=0 vẫn còn dao động nhẹ).
        'seed' => 42,
        // Groq (tương thích API kiểu OpenAI) chỉ hỗ trợ ép JSON dạng "json_object" (không ép được
        // đúng khuôn field như responseSchema của Gemini) - nên vẫn cần tự kiểm tra lại matched_id
        // có thật trong danh sách hay không ở bên dưới, đề phòng AI trả sai định dạng.
        'response_format' => ['type' => 'json_object'],
    ];

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . GROQ_API_KEY,
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $http_code !== 200) {
        return null; // Groq lỗi/timeout/hết quota -> để so khớp từ khóa xử lý thay
    }

    $data = json_decode($response, true);
    $answer_json = $data['choices'][0]['message']['content'] ?? null;
    if ($answer_json === null) {
        return null;
    }

    $result = json_decode($answer_json, true);
    $matched_id = (int) ($result['matched_id'] ?? 0);
    if ($matched_id <= 0) {
        return null;
    }

    // Chỉ chấp nhận nếu ID này thực sự có trong danh sách đã gửi cho AI - đề phòng AI trả về ID không có thật
    foreach ($documents as $doc) {
        if ((int) $doc['id'] === $matched_id) {
            $doc['ai_reply'] = trim($result['reply'] ?? '') !== '' ? trim($result['reply']) : $doc['answer_content'];
            return $doc;
        }
    }

    return null;
}

// So khớp bằng AI Google Gemini: AI đọc tin nhắn khách và TOÀN BỘ câu trả lời có sẵn,
// rồi CHỌN đúng 1 câu trả lời khớp nhất và viết lại cho tự nhiên hơn - không được tự bịa
// thông tin ngoài nội dung đã cho. Đây là điểm "an toàn hơn" so với để AI tự do trả lời.
// Nếu chưa cấu hình GEMINI_API_KEY, hoặc gọi AI lỗi/timeout, hàm trả về null để nơi gọi
// tự động chuyển sang cách so khớp từ khóa cũ (match_document_by_keywords) - hệ thống
// luôn hoạt động được dù AI có trục trặc.
function match_document_with_gemini($documents, $text)
{
    if (empty($documents) || !defined('GEMINI_API_KEY') || GEMINI_API_KEY === '') {
        return null;
    }

    $prompt = build_match_prompt($documents, $text);

    // Dùng số 0 để biểu thị "không khớp" thay vì null, cho đơn giản và chắc chắn tương thích
    // với JSON Schema của Gemini (id thật trong hệ thống luôn bắt đầu từ 1 trở lên).
    $schema = [
        'type' => 'OBJECT',
        'properties' => [
            'matched_id' => ['type' => 'INTEGER'],
            'reply' => ['type' => 'STRING'],
        ],
        'required' => ['matched_id', 'reply'],
    ];

    $payload = [
        'contents' => [
            ['role' => 'user', 'parts' => [['text' => $prompt]]],
        ],
        'generationConfig' => [
            'responseMimeType' => 'application/json',
            'responseSchema' => $schema,
            // temperature = 0 -> AI trả lời NHẤT QUÁN cho cùng 1 câu hỏi (bớt "đoán ngẫu nhiên"),
            // phù hợp việc so khớp/phân loại, không cần AI "sáng tạo" nhiều cách trả lời khác nhau.
            'temperature' => 0,
        ],
    ];

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . GEMINI_API_KEY;

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10); // không để 1 lần gọi AI chậm làm nghẽn cả webhook
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $http_code !== 200) {
        return null; // AI lỗi/timeout -> để so khớp từ khóa xử lý thay
    }

    $data = json_decode($response, true);
    $answer_json = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
    if ($answer_json === null) {
        return null;
    }

    $result = json_decode($answer_json, true);
    $matched_id = (int) ($result['matched_id'] ?? 0);
    if ($matched_id <= 0) {
        return null; // AI xác định không có câu nào khớp
    }

    // Chỉ chấp nhận nếu ID này thực sự có trong danh sách đã gửi cho AI - đề phòng AI trả về ID không có thật
    foreach ($documents as $doc) {
        if ((int) $doc['id'] === $matched_id) {
            $doc['ai_reply'] = trim($result['reply'] ?? '') !== '' ? trim($result['reply']) : $doc['answer_content'];
            return $doc;
        }
    }

    return null;
}

// Đánh dấu ticket đã được BOT tự trả lời xong, không cần nhân sự xử lý
function mark_ticket_resolved_by_bot($mysqli, $ticket_id, $document_id)
{
    $stmt = $mysqli->prepare(
        "UPDATE tickets SET status = 'done', assignment_type = 'bot', bot_matched_document_id = ?,
         assigned_at = NOW(), completed_at = NOW() WHERE id = ?"
    );
    $stmt->bind_param('ii', $document_id, $ticket_id);
    $stmt->execute();

    log_action($mysqli, $ticket_id, null, 'bot_resolved', "Bot tự động trả lời bằng tài liệu #$document_id");
}

// ---------------------------------------------------
// PHẦN 5C: ĐỌC FILE EXCEL (.xlsx) ĐỂ IMPORT TÀI LIỆU HÀNG LOẠT
// File .xlsx thực chất là 1 file nén (zip) chứa nhiều file XML bên trong.
// PHP có sẵn 2 extension "zip" và "SimpleXML" để đọc trực tiếp, không cần cài
// thêm thư viện ngoài (không cần Composer) - vì vậy code dưới đây hơi dài
// nhưng không phụ thuộc gì bên ngoài, cài ở máy nào cũng chạy được.
// Ưu điểm so với xuất ra CSV rồi đọc: Excel lưu chữ tiếng Việt trong .xlsx
// luôn là UTF-8, không sợ bị lỗi font khi người dùng "Save As" CSV sai định dạng.
// ---------------------------------------------------

// Đổi tên cột kiểu chữ Excel (A, B, ..., Z, AA, AB, ...) thành số thứ tự cột (1, 2, ...)
function xlsx_column_letters_to_index($letters)
{
    $index = 0;
    foreach (str_split($letters) as $char) {
        $index = $index * 26 + (ord($char) - ord('A') + 1);
    }
    return $index;
}

// Đọc "kho chuỗi chung" của file Excel - Excel không lưu chữ trực tiếp trong từng ô,
// mà lưu 1 danh sách chuỗi dùng chung (sharedStrings.xml), các ô chỉ lưu SỐ THỨ TỰ trỏ tới danh sách này.
function read_xlsx_shared_strings($zip)
{
    $xml_content = $zip->getFromName('xl/sharedStrings.xml');
    if ($xml_content === false) {
        return []; // file không dùng shared strings (hiếm gặp), coi như không có chuỗi nào
    }

    $xml = simplexml_load_string($xml_content);
    $strings = [];
    foreach ($xml->si as $si) {
        // 1 ô chữ có thể là <t>...</t> đơn giản, hoặc gồm nhiều đoạn <r><t>...</t></r> ghép lại.
        // Dùng truy cập thuộc tính (->t, ->r) thay vì xpath('.//t') vì file Excel luôn khai báo
        // namespace mặc định (xmlns=...) cho toàn bộ thẻ - xpath không có tiền tố namespace sẽ
        // không khớp được thẻ nào trong namespace mặc định đó, khiến MỌI chuỗi đọc ra đều rỗng.
        if (isset($si->t)) {
            $strings[] = (string) $si->t;
        } else {
            $text = '';
            foreach ($si->r as $run) {
                $text .= (string) $run->t;
            }
            $strings[] = $text;
        }
    }
    return $strings;
}

// Đọc 1 sheet Excel ra mảng 2 chiều: $rows[số_dòng][số_cột] = giá trị (dạng chữ)
function read_xlsx_sheet_rows($zip, $sheet_path, $shared_strings)
{
    $xml_content = $zip->getFromName($sheet_path);
    $xml = simplexml_load_string($xml_content);

    $rows = [];
    foreach ($xml->sheetData->row as $row_xml) {
        $row_number = (int) $row_xml['r'];
        $row_values = [];

        foreach ($row_xml->c as $cell_xml) {
            $cell_ref = (string) $cell_xml['r'];              // ví dụ "C5"
            $column_letters = preg_replace('/[0-9]/', '', $cell_ref);
            $column_index = xlsx_column_letters_to_index($column_letters);
            $type = (string) $cell_xml['t'];

            if ($type === 's') {
                $value = $shared_strings[(int) $cell_xml->v] ?? '';
            } elseif ($type === 'inlineStr') {
                $value = (string) $cell_xml->is->t;
            } else {
                $value = (string) $cell_xml->v;
            }

            $row_values[$column_index] = $value;
        }

        $rows[$row_number] = $row_values;
    }

    return $rows;
}

// Đọc toàn bộ file .xlsx, tự tìm đúng sheet có dòng tiêu đề chứa "Tiêu đề" và "Từ khóa"
// (không quan tâm sheet đó nằm ở vị trí thứ mấy trong file), trả về danh sách các dòng dữ liệu
// dạng: [ ['department' => ..., 'title' => ..., 'keywords' => ..., 'answer' => ...], ... ]
function read_documents_from_xlsx($file_path)
{
    $zip = new ZipArchive();
    if ($zip->open($file_path) !== true) {
        return ['error' => 'Không mở được file. Hãy chắc chắn đây là file .xlsx hợp lệ.'];
    }

    $shared_strings = read_xlsx_shared_strings($zip);

    // Excel đặt tên các sheet là sheet1.xml, sheet2.xml... theo thứ tự tạo, không theo tên hiển thị.
    // Ta thử từng sheet, sheet nào có dòng đầu chứa đúng các cột cần thiết thì dùng sheet đó.
    $target_rows = null;
    for ($i = 1; $i <= 20; $i++) {
        $sheet_path = "xl/worksheets/sheet$i.xml";
        if ($zip->locateName($sheet_path) === false) {
            break;
        }
        $rows = read_xlsx_sheet_rows($zip, $sheet_path, $shared_strings);
        $header = $rows[1] ?? [];
        $header_text = implode(' ', $header);
        if (mb_stripos($header_text, 'Tiêu đề') !== false && mb_stripos($header_text, 'Từ khóa') !== false) {
            $target_rows = $rows;
            break;
        }
    }

    $zip->close();

    if ($target_rows === null) {
        return ['error' => 'Không tìm thấy sheet nào có đúng cột "Tiêu đề" và "Từ khóa". Hãy dùng đúng file mẫu.'];
    }

    // Cột trong file mẫu: 1=STT, 2=Phòng ban áp dụng, 3=Tiêu đề, 4=Từ khóa nhận diện, 5=Nội dung trả lời
    $items = [];
    $max_row = max(array_keys($target_rows));
    for ($r = 2; $r <= $max_row; $r++) {
        $row = $target_rows[$r] ?? [];
        $department = trim($row[2] ?? '');
        $title = trim($row[3] ?? '');
        $keywords = trim($row[4] ?? '');
        $answer = trim($row[5] ?? '');

        if ($title === '' || $keywords === '' || $answer === '') {
            continue; // bỏ qua dòng trống hoặc thiếu thông tin
        }

        $items[] = [
            'department' => $department,
            'title' => $title,
            'keywords' => $keywords,
            'answer' => $answer,
        ];
    }

    return ['items' => $items];
}

// ---------------------------------------------------
// PHẦN 5D: TÌM KIẾM TÀI LIỆU CÔNG TY (trang manual.php - tìm theo từ khóa + nhờ AI trả lời)
// Dùng CHUNG bảng "documents" với bot LINE ở trên, nhưng CHỈ lấy các dòng đã được gán "category"
// (en/vn/template) ở trang "Tài liệu Công ty (Quản trị)" - các câu FAQ bot thường (category NULL)
// sẽ không hiện ra ở trang tra cứu này. Tài liệu của MỌI phòng ban đều gộp chung vào đây, có thể
// lọc riêng theo phòng ban (department_id) để tìm nhanh hơn.
// ---------------------------------------------------

// Đếm số tài liệu theo từng loại - dùng để hiển thị 3 ô số liệu ở trang chủ (168/168/200...)
function count_manual_documents_by_category($mysqli, $category)
{
    $stmt = $mysqli->prepare("SELECT COUNT(*) AS total FROM documents WHERE category = ?");
    $stmt->bind_param('s', $category);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return (int) $row['total'];
}

// Lấy toàn bộ tài liệu công ty (hoặc chỉ 1 loại nếu $category khác rỗng, chỉ 1 phòng ban nếu
// $department_id khác rỗng), dùng để tìm kiếm hoặc xem danh sách. Vì số lượng tài liệu chỉ vài
// trăm dòng, lấy hết về PHP để lọc/tính điểm cho đơn giản, không cần viết câu SQL tìm kiếm phức
// tạp - nếu sau này tài liệu tăng lên rất nhiều (chục nghìn dòng), có thể nâng cấp qua MySQL
// FULLTEXT INDEX để nhanh hơn.
function get_manual_documents($mysqli, $category = '', $department_id = '')
{
    $where = ['d.category IS NOT NULL', 'd.is_active = 1'];
    $params = [];
    $types = '';

    if ($category !== '') {
        $where[] = 'd.category = ?';
        $params[] = $category;
        $types .= 's';
    }
    if ($department_id !== '') {
        $where[] = 'd.department_id = ?';
        $params[] = (int) $department_id;
        $types .= 'i';
    }

    $stmt = $mysqli->prepare(
        "SELECT d.*, d.answer_content AS content, dep.name AS department_name FROM documents d
         LEFT JOIN departments dep ON dep.id = d.department_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY d.code ASC"
    );
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Lấy vài tài liệu ngẫu nhiên để làm "ví dụ câu hỏi" gợi ý bên dưới ô tìm kiếm ở trang chủ
function get_manual_example_titles($mysqli, $limit = 3)
{
    $limit = (int) $limit;
    $result = $mysqli->query(
        "SELECT title FROM documents WHERE category IS NOT NULL AND is_active = 1 ORDER BY RAND() LIMIT $limit"
    );
    $titles = [];
    while ($row = $result->fetch_assoc()) {
        $titles[] = $row['title'];
    }
    return $titles;
}

// Tách câu hỏi/từ khóa người dùng nhập thành từng từ riêng, bỏ khoảng trắng dư
function split_into_words($query)
{
    $words = preg_split('/\s+/u', trim($query));
    return array_values(array_filter($words, function ($w) {
        return $w !== '';
    }));
}

// Duyệt qua từng tài liệu trong $documents, tính "điểm khớp" = số lần các từ khóa xuất hiện
// trong mã số + tiêu đề + nội dung tài liệu đó. Trả về danh sách tài liệu có điểm > 0,
// đã sắp xếp điểm cao nhất lên trước (khớp nhiều từ khóa nhất = liên quan nhất).
function search_manual_documents($documents, $words)
{
    if (empty($words)) {
        return [];
    }

    $results = [];
    foreach ($documents as $doc) {
        $haystack = mb_strtolower($doc['code'] . ' ' . $doc['title'] . ' ' . $doc['content']);
        $score = 0;
        foreach ($words as $word) {
            $score += substr_count($haystack, mb_strtolower($word));
        }
        if ($score > 0) {
            $doc['score'] = $score;
            $results[] = $doc;
        }
    }

    usort($results, function ($a, $b) {
        return $b['score'] - $a['score'];
    });

    return $results;
}

// Cắt ra 1 đoạn ngắn xung quanh từ khóa đầu tiên tìm thấy trong nội dung tài liệu, để hiển thị
// cho người dùng thấy "câu trả lời nằm ở đoạn nào" mà không cần đọc hết cả tài liệu.
function build_manual_snippet($content, $words, $context_chars = 90)
{
    $first_pos = null;
    foreach ($words as $word) {
        $pos = mb_stripos($content, $word);
        if ($pos !== false && ($first_pos === null || $pos < $first_pos)) {
            $first_pos = $pos;
        }
    }

    if ($first_pos === null) {
        $snippet = mb_substr($content, 0, $context_chars * 2);
        return $snippet . (mb_strlen($content) > $context_chars * 2 ? '...' : '');
    }

    $start = max(0, $first_pos - $context_chars);
    $snippet = mb_substr($content, $start, $context_chars * 2);

    $prefix = $start > 0 ? '...' : '';
    $suffix = ($start + $context_chars * 2) < mb_strlen($content) ? '...' : '';
    return $prefix . $snippet . $suffix;
}

// Bọc các từ khóa trong đoạn snippet bằng thẻ <mark> để tô vàng, giống hình minh họa.
// Luôn escape (h()) nội dung TRƯỚC khi bọc thẻ <mark> - để lỡ nội dung tài liệu hoặc từ khóa
// người dùng nhập có ký tự đặc biệt (<, >, ...) cũng không làm hỏng giao diện hay tạo lỗ hổng XSS.
function highlight_manual_snippet($snippet, $words)
{
    $escaped = h($snippet);
    foreach ($words as $word) {
        if (trim($word) === '') {
            continue;
        }
        $escaped_word = preg_quote(h($word), '/');
        $escaped = preg_replace('/' . $escaped_word . '/ui', '<mark>$0</mark>', $escaped);
    }
    return $escaped;
}

// Thư mục lưu file Word/PDF/Excel của Sổ tay Chất lượng, tính từ thư mục gốc của web
// (__DIR__ ở đây là includes/, nên phải lùi lên 1 cấp ra thư mục gốc rồi vào uploads/quality_manual)
define('QUALITY_MANUAL_UPLOAD_DIR', __DIR__ . '/../uploads/quality_manual');
define('QUALITY_MANUAL_UPLOAD_URL', 'uploads/quality_manual'); // đường dẫn dùng trong <a href="...">

// Xử lý 1 file Word/PDF/Excel được tải lên cho tài liệu Sổ tay Chất lượng.
// Trả về ['path' => 'uploads/quality_manual/xxx.pdf'] nếu thành công, hoặc ['error' => '...'] nếu lỗi.
// Nếu người dùng không chọn file nào (upload không bắt buộc khi sửa tài liệu), trả về null.
function handle_quality_manual_upload($file)
{
    if (empty($file) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null; // không chọn file - không có gì để xử lý, giữ nguyên file cũ (nếu có)
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['error' => 'Tải file lên thất bại (mã lỗi: ' . $file['error'] . '). Vui lòng thử lại.'];
    }

    $allowed_extensions = ['pdf', 'doc', 'docx', 'xls', 'xlsx'];
    $original_name = $file['name'];
    $extension = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

    if (!in_array($extension, $allowed_extensions, true)) {
        return ['error' => 'Chỉ nhận file Word (.doc, .docx), PDF (.pdf) hoặc Excel (.xls, .xlsx).'];
    }

    if (!is_dir(QUALITY_MANUAL_UPLOAD_DIR)) {
        mkdir(QUALITY_MANUAL_UPLOAD_DIR, 0755, true);
    }

    // Đặt tên file mới = mã ngẫu nhiên + tên gốc đã lọc ký tự đặc biệt, tránh trùng tên hoặc
    // ký tự lạ gây lỗi đường dẫn, nhưng vẫn giữ được tên gốc để dễ nhận ra file khi cần.
    $safe_name = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($original_name, PATHINFO_FILENAME));
    $new_filename = uniqid() . '_' . $safe_name . '.' . $extension;
    $destination = QUALITY_MANUAL_UPLOAD_DIR . '/' . $new_filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        return ['error' => 'Không lưu được file lên server. Vui lòng thử lại.'];
    }

    return ['path' => QUALITY_MANUAL_UPLOAD_URL . '/' . $new_filename];
}

// Xóa file vật lý cũ khi tài liệu bị xóa hoặc thay bằng file mới - CHỈ xóa nếu đường dẫn thật sự
// nằm trong thư mục uploads/quality_manual của hệ thống (đề phòng dữ liệu cũ lưu đường link ngoài
// như link mạng nội bộ F:\... hoặc URL ngoài, không phải file do hệ thống tự quản lý).
function delete_quality_manual_file_if_local($file_link)
{
    if (empty($file_link) || strpos($file_link, QUALITY_MANUAL_UPLOAD_URL . '/') !== 0) {
        return;
    }
    $full_path = __DIR__ . '/../' . $file_link;
    if (is_file($full_path)) {
        unlink($full_path);
    }
}

// Nhờ AI trả lời câu hỏi CHỈ dựa trên nội dung các tài liệu tìm được ($top_documents). Dùng CHUNG
// nhà cung cấp AI (AI_PROVIDER) với bot LINE ở trên - đổi provider ở config.php là áp dụng luôn cho
// cả 2 nơi, không cần sửa gì thêm. Nguyên tắc an toàn: AI không được tự bịa thêm thông tin ngoài
// nội dung tài liệu, để tránh rủi ro trả lời sai quy trình.
function ask_ai_about_manual($top_documents, $question)
{
    if (empty($top_documents) || !defined('AI_PROVIDER')) {
        return null;
    }
    if (AI_PROVIDER === 'groq') {
        return ask_ai_about_manual_with_groq($top_documents, $question);
    }
    if (AI_PROVIDER === 'gemini') {
        return ask_ai_about_manual_with_gemini($top_documents, $question);
    }
    return null;
}

// Ghép nội dung các tài liệu + câu hỏi thành 1 đoạn prompt dùng chung cho cả Groq và Gemini,
// tránh viết lặp lại 2 lần ở 2 hàm bên dưới.
function build_manual_ai_prompt($top_documents, $question)
{
    $context = '';
    foreach ($top_documents as $i => $doc) {
        $number = $i + 1;
        $context .= "[Tài liệu $number] Mã số: {$doc['code']} - {$doc['title']}\n"
            . mb_substr($doc['content'], 0, 2000) . "\n\n";
    }

    return "Bạn là trợ lý tra cứu tài liệu, quy trình, form của công ty (thuộc nhiều phòng ban khác nhau).\n"
        . "Dưới đây là nội dung của các tài liệu liên quan nhất tìm được cho câu hỏi của người dùng:\n\n"
        . $context
        . "Câu hỏi: \"$question\"\n\n"
        . "Hãy trả lời CHỈ dựa trên đúng nội dung các tài liệu ở trên, không tự thêm thông tin nào khác. "
        . "Trong câu trả lời, hãy ghi rõ dựa trên tài liệu số mấy (ví dụ: \"Theo tài liệu [1] - mã QA-BM-11...\"). "
        . "Nếu không có tài liệu nào chứa thông tin phù hợp để trả lời, hãy trả lời đúng câu: "
        . "\"Không tìm thấy thông tin này trong tài liệu công ty.\"";
}

function ask_ai_about_manual_with_groq($top_documents, $question)
{
    if (!defined('GROQ_API_KEY') || GROQ_API_KEY === '') {
        return null;
    }

    $payload = [
        'model' => (defined('GROQ_MODEL') && GROQ_MODEL !== '') ? GROQ_MODEL : 'llama-3.1-8b-instant',
        'messages' => [
            ['role' => 'user', 'content' => build_manual_ai_prompt($top_documents, $question)],
        ],
    ];

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . GROQ_API_KEY,
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $http_code !== 200) {
        return null; // Groq lỗi/timeout/hết quota -> trang tra cứu vẫn hoạt động, chỉ ẩn phần trả lời AI
    }

    $data = json_decode($response, true);
    $answer = $data['choices'][0]['message']['content'] ?? null;
    return $answer !== null ? trim($answer) : null;
}

function ask_ai_about_manual_with_gemini($top_documents, $question)
{
    if (!defined('GEMINI_API_KEY') || GEMINI_API_KEY === '') {
        return null;
    }

    $payload = [
        'contents' => [
            ['role' => 'user', 'parts' => [['text' => build_manual_ai_prompt($top_documents, $question)]]],
        ],
    ];

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . GEMINI_API_KEY;

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $http_code !== 200) {
        return null; // Gemini lỗi/timeout/hết quota -> trang tra cứu vẫn hoạt động, chỉ ẩn phần trả lời AI
    }

    $data = json_decode($response, true);
    $answer = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
    return $answer !== null ? trim($answer) : null;
}

// ---------------------------------------------------
// PHẦN 6: XỬ LÝ TIN NHẮN ĐẾN TỪ KHÁCH HÀNG (LINE và Zalo, được gọi từ webhook.php / webhook_zalo.php)
// $department là dòng dữ liệu lấy từ bảng departments (gồm access token, group id, assignment_mode riêng)
// $source = 'line' hoặc 'zalo' - cho biết khách nhắn từ kênh nào, để trả lời đúng kênh đó.
// ---------------------------------------------------

// Gửi 1 tin nhắn chữ cho khách theo đúng kênh họ đang dùng.
// LINE: dùng reply token (miễn phí, chỉ dùng được 1 lần ngay sau khi nhận tin nhắn).
// Zalo: không có khái niệm reply token, gửi thẳng tin "tư vấn" (miễn phí trong 48h kể từ tin nhắn cuối của khách).
function send_text_to_customer($mysqli, $department, $source, $customer_user_id, $reply_token, $text)
{
    if ($source === 'zalo') {
        zalo_send_text($mysqli, $department, $customer_user_id, $text);
    } else {
        line_reply($department['line_channel_access_token'], $reply_token, $text);
    }
}

function handle_incoming_customer_message($mysqli, $department, $source, $customer_user_id, $text, $reply_token = null)
{
    $department_id = (int) $department['id'];
    $access_token = $department['line_channel_access_token'];

    $existing_ticket_id = find_open_ticket($mysqli, $department_id, $customer_user_id, $source);

    // Nếu khách đã có ticket đang mở -> chỉ thêm tin nhắn vào ticket đó, không tạo mới.
    // Bot chỉ thử trả lời ở tin nhắn ĐẦU TIÊN của 1 yêu cầu, không xen vào khi đã có người xử lý.
    if ($existing_ticket_id) {
        save_message($mysqli, $existing_ticket_id, 'customer', $text);
        send_text_to_customer($mysqli, $department, $source, $customer_user_id, $reply_token, "Yêu cầu #$existing_ticket_id của bạn đã được cập nhật. Chúng tôi sẽ phản hồi sớm nhất.");
        return;
    }

    // Tìm tài liệu bot vừa trả lời khách này gần đây (nếu có) - để nếu khách nhắn tiếp ngay sau đó
    // (ví dụ mô tả rõ hơn theo câu bot hỏi lại), không so khớp lại NHẦM đúng tài liệu cũ đó nữa,
    // tránh vòng lặp hỏi-trả lời-hỏi lại vô tận.
    $previously_asked_document_id = find_recent_bot_matched_document($mysqli, $department_id, $customer_user_id, $source);

    // Chưa có ticket -> tạo ticket mới
    $customer_name = $source === 'zalo'
        ? get_zalo_display_name($mysqli, $department, $customer_user_id)
        : get_line_display_name($access_token, $customer_user_id);
    $ticket_id = create_ticket($mysqli, $department_id, $customer_user_id, $customer_name, $text, $source);
    $preview = mb_substr($text, 0, 100);

    // Thử tìm câu trả lời tự động (bot) trước khi gán cho nhân sự - TRỪ 2 trường hợp bỏ qua bot luôn:
    // 1. Khách gửi ảnh/sticker/file (không có chữ để hiểu) - đem chữ "[Khách đã gửi image]" đi so khớp
    //    sẽ ra câu trả lời bừa không liên quan, nên chuyển thẳng cho nhân sự xem.
    // 2. Khách đang chủ động yêu cầu gặp người thật (ví dụ bot đã trả lời chưa đúng ý trước đó),
    //    chuyển thẳng cho nhân sự xử lý để khách không bị kẹt trong vòng lặp bot trả lời sai.
    // Khi có AI: ưu tiên dùng AI để hiểu câu hỏi linh hoạt hơn; nếu chưa cấu hình AI hoặc AI lỗi,
    // tự động quay về so khớp từ khóa đơn giản - hệ thống luôn hoạt động được.
    // Pipeline AI (includes/ai_pipeline.php): luật chặn trước -> lọc ngữ cảnh BM25 -> LLM chọn tài liệu
    // -> kiểm tra ID -> dự phòng từ khóa khi LLM lỗi. Mỗi quyết định được ghi vào ai_logs để giám sát.
    $documents = get_documents_for_department($mysqli, $department_id);
    if ($previously_asked_document_id !== null) {
        $documents = array_values(array_filter($documents, function ($doc) use ($previously_asked_document_id) {
            return (int) $doc['id'] !== $previously_asked_document_id;
        }));
    }
    $decision = ai_decide($documents, $text);
    ai_log($mysqli, $decision, ['source' => $source, 'department_id' => $department_id, 'ticket_id' => $ticket_id, 'text' => $text]);
    $matched_doc = null;
    foreach ($documents as $doc) {
        if ((int) $doc['id'] === $decision['matched_id']) {
            $matched_doc = $doc;
            $matched_doc['ai_reply'] = $decision['reply'] !== '' ? $decision['reply'] : $doc['answer_content'];
        }
    }

    if ($matched_doc) {
        $bot_reply = $matched_doc['ai_reply'] ?? $matched_doc['answer_content'];
        mark_ticket_resolved_by_bot($mysqli, $ticket_id, $matched_doc['id']);
        save_message($mysqli, $ticket_id, 'bot', $bot_reply);
        send_text_to_customer($mysqli, $department, $source, $customer_user_id, $reply_token, $bot_reply);
        return;
    }

    if ($department['assignment_mode'] === 'round_robin') {
        $staff_id = get_next_staff_round_robin($mysqli, $department_id);
        if ($staff_id) {
            assign_ticket($mysqli, $ticket_id, $staff_id, 'round_robin', $department_id);
            send_text_to_customer($mysqli, $department, $source, $customer_user_id, $reply_token, "Cảm ơn bạn đã liên hệ. Yêu cầu #$ticket_id đã được ghi nhận và đang được xử lý.");
            $staff_name = get_staff_name($mysqli, $staff_id);
            // Thông báo nội bộ cho team luôn gửi qua group LINE của phòng ban (kể cả khi khách nhắn từ Zalo)
            line_notify_group($access_token, $department['line_notify_group_id'], "[Ticket mới #$ticket_id - {$department['name']}] $customer_name: \"$preview\"\nĐã gán cho: $staff_name");
            return;
        }
        // Không có nhân sự nào rảnh -> để ticket ở trạng thái "pending", nhân sự có thể tự nhận sau
    }

    // Chế độ self_claim, hoặc round_robin nhưng không có ai rảnh -> chờ nhân sự tự nhận
    send_text_to_customer($mysqli, $department, $source, $customer_user_id, $reply_token, "Cảm ơn bạn đã liên hệ. Yêu cầu #$ticket_id đã được ghi nhận, chúng tôi sẽ phản hồi sớm nhất.");
    line_notify_group($access_token, $department['line_notify_group_id'], "[Ticket mới #$ticket_id - {$department['name']}] $customer_name: \"$preview\"\nChưa gán, đang chờ nhân sự tự nhận.");
}

// ---------------------------------------------------
// PHẦN 7: GIAO TIẾP VỚI LINE (verify chữ ký, gửi/nhận tin nhắn)
// ---------------------------------------------------

// Kiểm tra tin nhắn webhook có đúng là từ LINE gửi tới không (chống giả mạo)
function verify_line_signature($body, $signature_header, $channel_secret)
{
    if (empty($signature_header)) {
        return false;
    }
    $hash = base64_encode(hash_hmac('sha256', $body, $channel_secret, true));
    return hash_equals($hash, $signature_header);
}

// Trả lời ngay sau khi nhận webhook (chỉ dùng được 1 lần, trong thời gian ngắn)
function line_reply($access_token, $reply_token, $text)
{
    $payload = [
        'replyToken' => $reply_token,
        'messages' => [
            ['type' => 'text', 'text' => $text],
        ],
    ];
    line_api_post($access_token, 'https://api.line.me/v2/bot/message/reply', $payload);
}

// Gửi tin nhắn chủ động tới khách hàng (dùng khi nhân sự trả lời trong dashboard)
function line_push($access_token, $to_id, $text)
{
    $payload = [
        'to' => $to_id,
        'messages' => [
            ['type' => 'text', 'text' => $text],
        ],
    ];
    line_api_post($access_token, 'https://api.line.me/v2/bot/message/push', $payload);
}

// Gửi thông báo nội bộ vào group LINE của team (không phải chat với khách hàng)
function line_notify_group($access_token, $group_id, $text)
{
    if (empty($group_id)) {
        return; // phòng ban này chưa cấu hình group thông báo -> bỏ qua, không báo lỗi
    }
    line_push($access_token, $group_id, $text);
}

function line_api_post($access_token, $url, $payload)
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $access_token,
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_exec($ch);
    curl_close($ch);
}

// Lấy tên hiển thị của khách hàng trên LINE, để hiển thị cho dễ nhận biết
function get_line_display_name($access_token, $line_user_id)
{
    $ch = curl_init('https://api.line.me/v2/bot/profile/' . $line_user_id);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $access_token,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    $data = json_decode($response, true);
    return $data['displayName'] ?? 'Khách hàng LINE';
}

// ---------------------------------------------------
// PHẦN 7B: GIAO TIẾP VỚI ZALO OA (verify chữ ký, làm mới token, gửi tin nhắn)
// Khác biệt lớn nhất so với LINE: access token của Zalo chỉ sống ~25 giờ, phải tự động
// làm mới bằng refresh token (get_zalo_access_token lo việc này, các hàm khác chỉ cần gọi nó).
// Lưu ý: refresh token của Zalo CHỈ DÙNG ĐƯỢC 1 LẦN - mỗi lần làm mới, Zalo cấp cặp token
// mới và hệ thống lưu đè lại vào bảng departments ngay.
// ---------------------------------------------------

// Phòng ban này có được phép dùng Zalo không? Quy định bằng dòng ZALO_DEPARTMENTS trong config.php
// (danh sách slug cách nhau dấu phẩy, 'all' = tất cả, '' = tắt hết). Dùng để ẩn khung cấu hình Zalo
// ở trang Phòng ban và chặn webhook Zalo của các phòng ban chưa được mở.
function is_zalo_enabled_for_department($slug)
{
    if (!defined('ZALO_DEPARTMENTS') || trim(ZALO_DEPARTMENTS) === '') {
        return false;
    }
    if (trim(ZALO_DEPARTMENTS) === 'all') {
        return true;
    }
    $allowed = array_map('trim', explode(',', mb_strtolower(ZALO_DEPARTMENTS)));
    return in_array(mb_strtolower($slug), $allowed, true);
}

// Kiểm tra tin nhắn webhook có đúng là từ Zalo gửi tới không (chống giả mạo).
// Công thức chữ ký theo tài liệu Zalo: mac = sha256(app_id + body + timestamp + secret_key)
function verify_zalo_signature($body, $signature_header, $app_id, $timestamp, $app_secret)
{
    if (empty($signature_header) || $timestamp === '' || $timestamp === null) {
        return false;
    }
    $expected = 'mac=' . hash('sha256', $app_id . $body . $timestamp . $app_secret);
    return hash_equals($expected, $signature_header);
}

// Trả về access token Zalo còn hạn của phòng ban này; tự động làm mới nếu đã hết hạn/sắp hết hạn.
// Trả về null nếu phòng ban chưa cấu hình Zalo. Nếu làm mới thất bại (mạng lỗi...), trả về
// token cũ đang có (còn nước còn tát) - gửi tin có thể vẫn thành công nếu token thật ra còn hạn.
function get_zalo_access_token($mysqli, $department)
{
    if (empty($department['zalo_app_id']) || empty($department['zalo_app_secret'])) {
        return null; // phòng ban này chưa dùng Zalo
    }

    // Token còn hạn (trừ hao 5 phút cho chắc) -> dùng luôn, không cần làm mới
    if (!empty($department['zalo_access_token']) && !empty($department['zalo_token_expires_at'])
        && strtotime($department['zalo_token_expires_at']) > time() + 300) {
        return $department['zalo_access_token'];
    }

    if (empty($department['zalo_refresh_token'])) {
        return !empty($department['zalo_access_token']) ? $department['zalo_access_token'] : null;
    }

    // Làm mới token bằng refresh token
    $ch = curl_init('https://oauth.zaloapp.com/v4/oa/access_token');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/x-www-form-urlencoded',
        'secret_key: ' . $department['zalo_app_secret'],
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'app_id' => $department['zalo_app_id'],
        'refresh_token' => $department['zalo_refresh_token'],
        'grant_type' => 'refresh_token',
    ]));
    $response = curl_exec($ch);
    curl_close($ch);

    $data = json_decode($response, true);
    if (empty($data['access_token'])) {
        // Làm mới thất bại -> thử dùng token cũ (nếu có), tin nhắn có thể vẫn gửi được
        return !empty($department['zalo_access_token']) ? $department['zalo_access_token'] : null;
    }

    // Lưu ngay cặp token mới vào DB (refresh token cũ đã bị vô hiệu sau lần dùng này)
    $expires_in = (int) ($data['expires_in'] ?? 90000); // Zalo thường trả ~25 giờ
    $expires_at = date('Y-m-d H:i:s', time() + $expires_in);
    $new_refresh = $data['refresh_token'] ?? $department['zalo_refresh_token'];

    $stmt = $mysqli->prepare(
        "UPDATE departments SET zalo_access_token = ?, zalo_refresh_token = ?, zalo_token_expires_at = ? WHERE id = ?"
    );
    $stmt->bind_param('sssi', $data['access_token'], $new_refresh, $expires_at, $department['id']);
    $stmt->execute();

    return $data['access_token'];
}

// Gửi 1 tin nhắn chữ cho khách hàng qua Zalo OA (tin "tư vấn" - miễn phí trong vòng 48 giờ
// kể từ tin nhắn gần nhất của khách; quá 48 giờ Zalo sẽ từ chối, tin sẽ không tới khách).
function zalo_send_text($mysqli, $department, $zalo_user_id, $text)
{
    $access_token = get_zalo_access_token($mysqli, $department);
    if ($access_token === null) {
        return;
    }

    $payload = [
        'recipient' => ['user_id' => $zalo_user_id],
        'message' => ['text' => $text],
    ];

    $ch = curl_init('https://openapi.zalo.me/v3.0/oa/message/cs');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'access_token: ' . $access_token,
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
    curl_exec($ch);
    curl_close($ch);
}

// Lấy tên hiển thị của khách hàng trên Zalo, để hiển thị cho dễ nhận biết
function get_zalo_display_name($mysqli, $department, $zalo_user_id)
{
    $access_token = get_zalo_access_token($mysqli, $department);
    if ($access_token === null) {
        return 'Khách hàng Zalo';
    }

    $url = 'https://openapi.zalo.me/v3.0/oa/user/detail?data=' . urlencode(json_encode(['user_id' => $zalo_user_id]));
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['access_token: ' . $access_token]);
    $response = curl_exec($ch);
    curl_close($ch);

    $data = json_decode($response, true);
    return $data['data']['display_name'] ?? 'Khách hàng Zalo';
}

// Gửi tin nhắn chủ động cho khách của 1 ticket, tự chọn đúng kênh (LINE hay Zalo) theo
// nguồn của ticket đó - dùng khi nhân sự trả lời/đóng ticket trong dashboard (ticket_action.php).
function push_message_to_customer($mysqli, $department, $ticket, $text)
{
    if (($ticket['source'] ?? 'line') === 'zalo') {
        zalo_send_text($mysqli, $department, $ticket['line_user_id'], $text);
    } else {
        line_push($department['line_channel_access_token'], $ticket['line_user_id'], $text);
    }
}

// ---------------------------------------------------
// PHẦN 8: HÀM TIỆN ÍCH HIỂN THỊ
// ---------------------------------------------------

function h($text)
{
    return htmlspecialchars($text ?? '', ENT_QUOTES, 'UTF-8');
}

// Đổi mã loại tài liệu Sổ tay Chất lượng ('en'/'vn'/'template') thành chữ hiển thị.
// Tài liệu FAQ bot thường không có category (NULL) nên không dùng hàm này.
function category_label($category)
{
    $labels = [
        'en' => 'Tài liệu Tiếng Anh',
        'vn' => 'Tài liệu Tiếng Việt',
        'template' => 'Template / Biểu mẫu',
    ];
    return $labels[$category] ?? $category;
}

function status_label($status)
{
    $labels = [
        'pending' => 'Chờ nhận',
        'assigned' => 'Đã gán',
        'in_progress' => 'Đang xử lý',
        'done' => 'Hoàn tất',
        'cancelled' => 'Đã hủy',
    ];
    return $labels[$status] ?? $status;
}

// ---------------------------------------------------
// PHẦN 9: BÁO CÁO "LÀM THAY" (ai đang gánh việc của ai)
// Dựa hoàn toàn vào bảng ticket_logs có sẵn, không cần nhân sự nhập thêm gì.
// Cách tính: với mỗi ticket, "phát lại" nhật ký theo đúng thứ tự thời gian để biết
// tại mỗi thời điểm ai đang giữ ticket, rồi xem cuối cùng ai là người bấm Hoàn tất.
//  - Người từng được giao ticket nhưng người KHÁC bấm Hoàn tất => "bị làm thay".
//  - Người bấm Hoàn tất ticket mà trước đó người khác đang giữ => "làm thay".
//  - Nhân sự trả lời khách trên ticket người khác đang giữ => "trả lời hộ".
// Giới hạn: việc làm hộ NGOÀI hệ thống (làm giúp rồi để người kia tự bấm Hoàn tất)
// thì hệ thống không biết được.
// ---------------------------------------------------

function build_handoff_report($mysqli, $department_id, $from, $to)
{
    $sql = "SELECT l.ticket_id, l.staff_id, l.action, l.note
            FROM ticket_logs l
            JOIN tickets t ON t.id = l.ticket_id
            WHERE DATE(t.created_at) BETWEEN ? AND ?" . ($department_id ? " AND t.department_id = ?" : "") . "
            ORDER BY l.ticket_id ASC, l.id ASC";
    $stmt = $mysqli->prepare($sql);
    if ($department_id) {
        $stmt->bind_param('ssi', $from, $to, $department_id);
    } else {
        $stmt->bind_param('ss', $from, $to);
    }
    $stmt->execute();
    $result = $stmt->get_result();

    // Gom nhật ký theo từng ticket
    $logs_by_ticket = [];
    while ($row = $result->fetch_assoc()) {
        $logs_by_ticket[(int) $row['ticket_id']][] = $row;
    }

    $empty_stats = [
        'assigned' => 0,       // số ticket từng được giao (dù sau đó có chuyển đi)
        'self_done' => 0,      // tự mình xử lý xong, không ai khác hoàn tất thay
        'released' => 0,       // số lần trả ticket về hàng chờ
        'was_covered' => 0,    // ticket mình từng giữ nhưng người khác hoàn tất
        'got_reply_help' => 0, // ticket mình đang giữ mà người khác vào trả lời khách
        'covered_for' => 0,    // ticket mình hoàn tất thay người khác
        'reply_help' => 0,     // ticket mình vào trả lời khách thay người đang giữ
    ];
    $stats = [];
    $pairs = []; // $pairs[người làm thay][người được làm thay] = ['done' => [ticket ids], 'reply' => [ticket ids]]

    $touch = function ($staff_id) use (&$stats, $empty_stats) {
        if (!isset($stats[$staff_id])) {
            $stats[$staff_id] = $empty_stats;
        }
    };

    foreach ($logs_by_ticket as $ticket_id => $logs) {
        $holder = null;      // ai đang giữ ticket tại thời điểm đang xét
        $assignees = [];     // những người từng được giao, theo thứ tự, không trùng
        $finisher = null;    // ai bấm Hoàn tất (lần cuối cùng còn hiệu lực)
        $reply_helps = [];   // [helper_id => [holder_id => true]] trong ticket này

        foreach ($logs as $log) {
            $staff_id = $log['staff_id'] !== null ? (int) $log['staff_id'] : null;

            if ($log['action'] === 'assigned' && $staff_id) {
                $holder = $staff_id;
                if (!in_array($staff_id, $assignees, true)) {
                    $assignees[] = $staff_id;
                }
            } elseif ($log['action'] === 'released') {
                if ($staff_id) {
                    $touch($staff_id);
                    $stats[$staff_id]['released']++;
                }
                $holder = null;
            } elseif ($log['action'] === 'replied' && $staff_id) {
                if ($holder !== null && $staff_id !== $holder) {
                    $reply_helps[$staff_id][$holder] = true;
                }
            } elseif ($log['action'] === 'status_changed') {
                $new_status = preg_match('/:\s*([a-z_]+)\s*$/', (string) $log['note'], $m) ? $m[1] : '';
                // Bấm Hoàn tất -> ghi nhận người hoàn tất; đổi sang trạng thái khác sau đó (mở lại / hủy) -> bỏ ghi nhận
                $finisher = ($new_status === 'done') ? $staff_id : null;
            }
        }

        foreach ($assignees as $p) {
            $touch($p);
            $stats[$p]['assigned']++;
        }

        if ($finisher !== null) {
            $touch($finisher);
            $others = array_values(array_filter($assignees, function ($p) use ($finisher) {
                return $p !== $finisher;
            }));
            if (!empty($others)) {
                $stats[$finisher]['covered_for']++;
                foreach ($others as $p) {
                    $stats[$p]['was_covered']++;
                    $pairs[$finisher][$p]['done'][] = $ticket_id;
                }
            } elseif (in_array($finisher, $assignees, true)) {
                $stats[$finisher]['self_done']++;
            }
        }

        foreach ($reply_helps as $helper => $holders) {
            $touch($helper);
            $stats[$helper]['reply_help']++;
            foreach (array_keys($holders) as $h) {
                $touch($h);
                $stats[$h]['got_reply_help']++;
                $pairs[$helper][$h]['reply'][] = $ticket_id;
            }
        }
    }

    // Đổi $pairs thành danh sách phẳng, sắp xếp cặp nhiều nhất lên đầu
    $pair_rows = [];
    foreach ($pairs as $helper => $list) {
        foreach ($list as $helped => $data) {
            $done_ids = $data['done'] ?? [];
            $reply_ids = $data['reply'] ?? [];
            $pair_rows[] = [
                'helper_id' => $helper,
                'helped_id' => $helped,
                'done_ids' => $done_ids,
                'reply_ids' => $reply_ids,
                'total' => count(array_unique(array_merge($done_ids, $reply_ids))),
            ];
        }
    }
    usort($pair_rows, function ($a, $b) {
        return [$b['total'], count($b['done_ids'])] <=> [$a['total'], count($a['done_ids'])];
    });

    return ['stats' => $stats, 'pairs' => $pair_rows];
}
