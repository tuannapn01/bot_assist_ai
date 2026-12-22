<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_dept_manager();

$error = '';
$my_department_id = (int) ($_SESSION['department_id'] ?? 0);

// Kiểm tra quyền thao tác trên 1 tài liệu: quản trị tổng thao tác được mọi tài liệu,
// quản trị phòng ban chỉ thao tác được tài liệu CỦA ĐÚNG PHÒNG BAN MÌNH
function can_manage_document($mysqli, $id, $my_department_id)
{
    if (is_admin()) {
        return true;
    }
    $stmt = $mysqli->prepare("SELECT department_id FROM documents WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $target = $stmt->get_result()->fetch_assoc();
    return $target && (int) $target['department_id'] === $my_department_id;
}

// Thêm câu trả lời mẫu mới cho bot (category luôn để NULL - Tài liệu Công ty quản lý
// ở trang riêng quality_manual_admin.php)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
    $title = trim($_POST['title']);
    $keywords = trim($_POST['keywords']);
    $answer_content = trim($_POST['answer_content']);

    // Quản trị phòng ban chỉ được tạo tài liệu cho ĐÚNG phòng ban của mình, không được chọn "Mọi phòng ban"
    $department_id = is_admin()
        ? ($_POST['department_id'] !== '' ? (int) $_POST['department_id'] : null)
        : $my_department_id;

    if ($title === '' || $keywords === '' || $answer_content === '') {
        $error = 'Vui lòng điền đầy đủ Tiêu đề, Từ khóa và Nội dung trả lời.';
    } else {
        $stmt = $mysqli->prepare(
            "INSERT INTO documents (department_id, title, keywords, answer_content) VALUES (?, ?, ?, ?)"
        );
        $stmt->bind_param('isss', $department_id, $title, $keywords, $answer_content);
        $stmt->execute();
    }
}

// Sửa 1 câu trả lời bot đã có
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
    $id = (int) $_POST['id'];

    if (!can_manage_document($mysqli, $id, $my_department_id)) {
        die('Bạn không có quyền thao tác trên tài liệu này.');
    }

    $title = trim($_POST['title']);
    $keywords = trim($_POST['keywords']);
    $answer_content = trim($_POST['answer_content']);

    if ($title === '' || $keywords === '' || $answer_content === '') {
        $error = 'Vui lòng điền đầy đủ Tiêu đề, Từ khóa và Nội dung trả lời.';
    } else {
        if (is_admin()) {
            $department_id = $_POST['department_id'] !== '' ? (int) $_POST['department_id'] : null;
            $stmt = $mysqli->prepare(
                "UPDATE documents SET department_id = ?, title = ?, keywords = ?, answer_content = ? WHERE id = ?"
            );
            $stmt->bind_param('isssi', $department_id, $title, $keywords, $answer_content, $id);
        } else {
            // Quản trị phòng ban không được đổi phòng ban áp dụng của tài liệu
            $stmt = $mysqli->prepare(
                "UPDATE documents SET title = ?, keywords = ?, answer_content = ? WHERE id = ?"
            );
            $stmt->bind_param('sssi', $title, $keywords, $answer_content, $id);
        }
        $stmt->execute();
        $_SESSION['flash_message'] = 'Đã lưu thay đổi.';
        header('Location: documents.php');
        exit;
    }
}

// Xóa 1 tài liệu
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    $id = (int) $_POST['id'];

    if (!can_manage_document($mysqli, $id, $my_department_id)) {
        die('Bạn không có quyền thao tác trên tài liệu này.');
    }

    $stmt = $mysqli->prepare("DELETE FROM documents WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $_SESSION['flash_message'] = 'Đã xóa tài liệu.';
    header('Location: documents.php');
    exit;
}

// Import hàng loạt từ file Excel (.xlsx) theo đúng file mẫu "template_tai_lieu_bot.xlsx"
$import_result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_excel') {
    if (empty($_FILES['excel_file']['tmp_name']) || $_FILES['excel_file']['error'] !== UPLOAD_ERR_OK) {
        $error = 'Vui lòng chọn 1 file Excel (.xlsx) để import.';
    } else {
        $parsed = read_documents_from_xlsx($_FILES['excel_file']['tmp_name']);

        if (isset($parsed['error'])) {
            $error = $parsed['error'];
        } else {
            $added = 0;
            $unknown_departments = [];

            foreach ($parsed['items'] as $item) {
                if (is_admin()) {
                    $department_id = null;
                    if ($item['department'] !== '') {
                        $department_id = get_department_id_by_name($mysqli, $item['department']);
                        if ($department_id === null) {
                            $unknown_departments[] = $item['department'] . ' (dòng: ' . $item['title'] . ')';
                        }
                    }
                } else {
                    // Quản trị phòng ban: mọi dòng import đều thuộc phòng ban của mình,
                    // bỏ qua giá trị ghi trong cột "Phòng ban áp dụng" của file Excel
                    $department_id = $my_department_id;
                }

                $stmt = $mysqli->prepare(
                    "INSERT INTO documents (department_id, title, keywords, answer_content) VALUES (?, ?, ?, ?)"
                );
                $stmt->bind_param('isss', $department_id, $item['title'], $item['keywords'], $item['answer']);
                $stmt->execute();
                $added++;
            }

            $import_result = "Đã import thành công $added tài liệu.";
            if (!is_admin()) {
                $import_result .= ' Tất cả đã được gán vào phòng ban của bạn.';
            } elseif (!empty($unknown_departments)) {
                $import_result .= ' Lưu ý: không tìm thấy phòng ban sau (đã để "Mọi phòng ban"): ' . implode('; ', $unknown_departments);
            }
        }
    }
}

// Danh sách câu trả lời bot: CHỈ lấy tài liệu category IS NULL (Tài liệu Công ty đã
// tách qua trang quality_manual_admin.php, không hiện ở đây nữa).
// Quản trị tổng thấy tất cả, quản trị phòng ban thấy tài liệu của phòng mình + tài liệu chung.
$search = trim($_GET['q'] ?? '');

$where = ['d.category IS NULL'];
$params = [];
$types = '';

if (!is_admin()) {
    $where[] = '(d.department_id = ? OR d.department_id IS NULL)';
    $params[] = $my_department_id;
    $types .= 'i';
}
if ($search !== '') {
    $where[] = '(d.title LIKE ? OR d.keywords LIKE ? OR d.answer_content LIKE ?)';
    $like = "%$search%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'sss';
}

$where_sql = 'WHERE ' . implode(' AND ', $where);
$stmt = $mysqli->prepare(
    "SELECT d.*, dep.name AS department_name FROM documents d
     LEFT JOIN departments dep ON dep.id = d.department_id
     $where_sql
     ORDER BY d.id DESC"
);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$documents = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$departments = $mysqli->query("SELECT id, name FROM departments ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC);

// Nếu đang sửa 1 tài liệu (?edit=ID trên URL), lấy dữ liệu tài liệu đó để điền sẵn vào form
$editing = null;
$editing_id = (int) ($_GET['edit'] ?? 0);
if ($editing_id) {
    if (!can_manage_document($mysqli, $editing_id, $my_department_id)) {
        die('Bạn không có quyền sửa tài liệu này.');
    }
    $stmt = $mysqli->prepare("SELECT * FROM documents WHERE id = ?");
    $stmt->bind_param('i', $editing_id);
    $stmt->execute();
    $editing = $stmt->get_result()->fetch_assoc();
}

require __DIR__ . '/includes/header.php';
?>

<h2>Tài liệu / Câu trả lời tự động (Bot)</h2>
<p class="note">
    Khi khách nhắn tin lần đầu, hệ thống sẽ so khớp nội dung tin nhắn với "Từ khóa" bên dưới.
    Nếu khớp, bot sẽ tự trả lời ngay bằng "Nội dung trả lời", không cần chờ nhân sự.
    Nếu không khớp từ khóa nào, ticket vẫn được gán cho nhân sự như bình thường.
    Muốn quản lý tài liệu <strong>Tài liệu Công ty</strong> (có mã số, phiên bản, file đính kèm)?
    Vào trang <a href="quality_manual_admin.php">Tài liệu Công ty (Quản trị)</a>.
</p>

<?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>
<?php if ($import_result): ?><div class="flash"><?= h($import_result) ?></div><?php endif; ?>

<form method="get" class="filter-form">
    <input type="text" name="q" value="<?= h($search) ?>" placeholder="Tìm theo tiêu đề, từ khóa, nội dung trả lời...">
    <button type="submit" class="btn btn-small btn-gray">Tìm</button>
    <?php if ($search !== ''): ?><a href="documents.php" class="note">Xóa tìm kiếm</a><?php endif; ?>
</form>

<div class="table-scroll">
<table class="ticket-table">
<tr>
    <th>Tiêu đề</th>
    <th>Áp dụng cho</th>
    <th>Từ khóa</th>
    <th>Nội dung trả lời</th>
    <th></th>
</tr>
<?php foreach ($documents as $d): ?>
<tr>
    <td><?= h($d['title']) ?></td>
    <td><?= h($d['department_name'] ?? 'Mọi phòng ban') ?></td>
    <td class="col-wrap"><?= h($d['keywords']) ?></td>
    <td class="col-wrap"><?= h(mb_strlen($d['answer_content']) > 100 ? mb_substr($d['answer_content'], 0, 100) . '...' : $d['answer_content']) ?></td>
    <td>
        <?php if (is_admin() || (int) $d['department_id'] === $my_department_id): ?>
            <a href="documents.php?edit=<?= $d['id'] ?>" class="btn btn-small btn-gray">Sửa</a>
            <form method="post" style="display:inline" onsubmit="return confirm('Xóa tài liệu này? Không thể hoàn tác.');">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $d['id'] ?>">
                <button type="submit" class="btn btn-small btn-gray">Xóa</button>
            </form>
        <?php else: ?>
            <span class="note">(của phòng ban khác)</span>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
<?php if (empty($documents)): ?>
<tr><td colspan="5" class="empty">Không tìm thấy tài liệu nào.</td></tr>
<?php endif; ?>
</table>
</div>

<?php if ($editing): ?>
    <h3>Sửa tài liệu #<?= $editing['id'] ?></h3>
    <form method="post" class="staff-form">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="id" value="<?= $editing['id'] ?>">
        <label>Tiêu đề (chỉ để bạn dễ quản lý, khách không thấy)</label>
        <input type="text" name="title" value="<?= h($editing['title']) ?>" required>
        <?php if (is_admin()): ?>
            <label>Áp dụng cho phòng ban</label>
            <select name="department_id">
                <option value="">-- Mọi phòng ban --</option>
                <?php foreach ($departments as $dep): ?>
                    <option value="<?= $dep['id'] ?>" <?= (int) $editing['department_id'] === (int) $dep['id'] ? 'selected' : '' ?>><?= h($dep['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <label>Từ khóa để nhận diện (cách nhau bằng dấu phẩy, nên viết cả có dấu và không dấu)</label>
        <input type="text" name="keywords" value="<?= h($editing['keywords']) ?>" required>
        <label>Nội dung bot sẽ trả lời cho khách</label>
        <textarea name="answer_content" rows="6" required><?= h($editing['answer_content']) ?></textarea>
        <button type="submit" class="btn btn-primary">Lưu thay đổi</button>
        <a href="documents.php" class="btn btn-gray">Hủy</a>
    </form>
<?php else: ?>
    <h3>Thêm tài liệu / câu trả lời mới</h3>
    <form method="post" class="staff-form">
        <input type="hidden" name="action" value="add">
        <label>Tiêu đề (chỉ để bạn dễ quản lý, khách không thấy)</label>
        <input type="text" name="title" placeholder="Ví dụ: Quy trình xin cấp mật khẩu mới" required>
        <?php if (is_admin()): ?>
            <label>Áp dụng cho phòng ban</label>
            <select name="department_id">
                <option value="">-- Mọi phòng ban --</option>
                <?php foreach ($departments as $dep): ?>
                    <option value="<?= $dep['id'] ?>"><?= h($dep['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php else: ?>
            <p class="note">Tài liệu này sẽ áp dụng cho phòng ban của bạn.</p>
        <?php endif; ?>
        <label>Từ khóa để nhận diện (cách nhau bằng dấu phẩy, nên viết cả có dấu và không dấu)</label>
        <input type="text" name="keywords" placeholder="Ví dụ: mật khẩu, mat khau, quên mật khẩu, reset password" required>
        <label>Nội dung bot sẽ trả lời cho khách</label>
        <textarea name="answer_content" rows="6" placeholder="Ví dụ: Để cấp lại mật khẩu, bạn vào trang abc.company.com/reset, nhập mã nhân viên..." required></textarea>
        <button type="submit" class="btn btn-primary">Thêm tài liệu</button>
    </form>
<?php endif; ?>

<h3>Import hàng loạt từ file Excel</h3>
<p class="note">
    Dùng đúng file mẫu <code>template_tai_lieu_bot.xlsx</code> (sheet "Danh sách câu hỏi"),
    để nhân sự soạn trước rồi tải lên đây 1 lần thay vì gõ tay từng dòng.
    <?php if (is_admin()): ?>
        Cột "Phòng ban áp dụng" phải ghi đúng tên phòng ban như trong hệ thống, hoặc để trống
        nếu áp dụng cho mọi phòng ban.
    <?php else: ?>
        Toàn bộ nội dung import sẽ tự động thuộc về phòng ban của bạn, không cần điền cột
        "Phòng ban áp dụng" trong file.
    <?php endif; ?>
    Mỗi lần import sẽ THÊM MỚI các dòng có đủ thông tin trong file — nếu import lại file đã
    import trước đó, các dòng cũ sẽ bị thêm trùng (bạn có thể sửa/xóa bản trùng trong danh sách phía trên).
</p>
<form method="post" enctype="multipart/form-data" class="staff-form">
    <input type="hidden" name="action" value="import_excel">
    <label>Chọn file Excel (.xlsx)</label>
    <input type="file" name="excel_file" accept=".xlsx" required>
    <button type="submit" class="btn btn-primary">Import</button>
</form>

<?php require __DIR__ . '/includes/footer.php'; ?>
