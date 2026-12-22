<?php
// ============================================================
// CÀI ĐẶT DATABASE DEMO (chạy 1 lần):  php database/install.php [--reset]
// - Tạo database DB_NAME (mặc định bot_assist_demo), tạo bảng từ schema.sql
// - Nạp 2 phòng ban, tài khoản demo và kho tài liệu mô phỏng data/knowledge_base.json
// --reset: xóa và tạo lại database demo. Chỉ cho phép khi tên database bắt đầu bằng
//          "bot_assist_demo", để không bao giờ xóa nhầm database thật.
// ============================================================
if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require __DIR__ . '/../app/config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$db = DB_NAME;
if (!preg_match('/^bot_assist_demo\w*$/', $db)) {
    exit("Từ chối: script này chỉ cài vào database có tên bắt đầu bằng bot_assist_demo (đang là '$db').\n");
}
$m = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int) DB_PORT);
$m->set_charset('utf8mb4');
if (in_array('--reset', $argv, true)) {
    $m->query("DROP DATABASE IF EXISTS `$db`");
    echo "Đã xóa database demo $db\n";
}
$m->query("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$m->select_db($db);
$m->multi_query(file_get_contents(__DIR__ . '/schema.sql'));
while ($m->more_results() && $m->next_result()) {
}
echo "Đã tạo bảng\n";

if ((int) $m->query("SELECT COUNT(*) c FROM departments")->fetch_assoc()['c'] === 0) {
    $m->query("INSERT INTO departments (id, name, slug, line_channel_secret, line_channel_access_token, assignment_mode)
               VALUES (1, 'IT', 'it', '', '', 'round_robin'), (2, 'Nhân sự', 'hr', '', '', 'self_claim')");
    // Tài khoản DEMO (chỉ dùng cho bản demo local, đổi ngay nếu triển khai thật)
    $staff = [
        [null, 'Quản trị demo', 'admin', 'admin123', 'admin'],
        [1, 'Trưởng IT demo', 'it_lead', 'demo123', 'dept_admin'],
        [1, 'IT 1', 'it1', 'demo123', 'staff'],
        [1, 'IT 2', 'it2', 'demo123', 'staff'],
        [2, 'HR 1', 'hr1', 'demo123', 'staff'],
    ];
    $st = $m->prepare("INSERT INTO staff (department_id, name, username, password, role) VALUES (?, ?, ?, ?, ?)");
    foreach ($staff as $s) {
        $hash = password_hash($s[3], PASSWORD_DEFAULT);
        $st->bind_param('issss', $s[0], $s[1], $s[2], $hash, $s[4]);
        $st->execute();
    }
    echo "Đã tạo phòng ban và " . count($staff) . " tài khoản demo\n";
}
if ((int) $m->query("SELECT COUNT(*) c FROM documents")->fetch_assoc()['c'] === 0) {
    $kb = json_decode(file_get_contents(__DIR__ . '/../data/knowledge_base.json'), true)['documents'];
    $st = $m->prepare("INSERT INTO documents (id, department_id, title, keywords, answer_content) VALUES (?, ?, ?, ?, ?)");
    foreach ($kb as $d) {
        $st->bind_param('iisss', $d['id'], $d['department_id'], $d['title'], $d['keywords'], $d['answer_content']);
        $st->execute();
    }
    echo "Đã nạp " . count($kb) . " tài liệu\n";
}
echo "Xong. Mở trang demo.php (XAMPP: http://localhost/bot_assist_ai/app/demo.php, Docker: http://localhost:8088/demo.php)\n";
