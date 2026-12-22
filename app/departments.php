<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_dept_manager();

$error = '';
$my_department_id = (int) ($_SESSION['department_id'] ?? 0);

// Thêm phòng ban mới (chỉ Quản trị tổng mới được tạo phòng ban mới)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
    require_admin();
    $name = trim($_POST['name']);
    $slug = trim(strtolower($_POST['slug']));
    $secret = trim($_POST['line_channel_secret']);
    $token = trim($_POST['line_channel_access_token']);
    $group_id = trim($_POST['line_notify_group_id']);

    if ($name === '' || $slug === '' || $secret === '' || $token === '') {
        $error = 'Vui lòng điền đầy đủ Tên, Mã phòng ban (slug), Channel Secret và Access Token.';
    } elseif (!preg_match('/^[a-z0-9_-]+$/', $slug)) {
        $error = 'Mã phòng ban (slug) chỉ được dùng chữ thường, số, dấu gạch ngang/gạch dưới (không dấu, không khoảng trắng).';
    } else {
        $stmt = $mysqli->prepare(
            "INSERT INTO departments (name, slug, line_channel_secret, line_channel_access_token, line_notify_group_id)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('sssss', $name, $slug, $secret, $token, $group_id);
        if (!$stmt->execute()) {
            $error = 'Mã phòng ban (slug) này đã tồn tại, vui lòng chọn mã khác.';
        }
    }
}

// Đổi chế độ gán việc của 1 phòng ban
// Quản trị tổng: đổi được của bất kỳ phòng ban nào. Quản trị phòng ban: chỉ đổi được của phòng mình.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_mode') {
    $id = is_admin() ? (int) $_POST['id'] : $my_department_id;
    $mode = $_POST['assignment_mode'] === 'self_claim' ? 'self_claim' : 'round_robin';
    $stmt = $mysqli->prepare("UPDATE departments SET assignment_mode = ? WHERE id = ?");
    $stmt->bind_param('si', $mode, $id);
    $stmt->execute();
    $_SESSION['flash_message'] = 'Đã lưu cấu hình gán việc.';
    header('Location: departments.php');
    exit;
}

// Sửa thông tin LINE (Channel Secret / Access Token / Group thông báo) của phòng ban.
// Quản trị tổng sửa được phòng ban bất kỳ, quản trị phòng ban chỉ sửa được phòng của mình.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_line_info') {
    $id = is_admin() ? (int) $_POST['id'] : $my_department_id;
    $secret = trim($_POST['line_channel_secret']);
    $token = trim($_POST['line_channel_access_token']);
    $group_id = trim($_POST['line_notify_group_id']);

    if ($secret === '' || $token === '') {
        $error = 'Vui lòng điền đầy đủ Channel Secret và Access Token.';
    } else {
        $stmt = $mysqli->prepare(
            "UPDATE departments SET line_channel_secret = ?, line_channel_access_token = ?, line_notify_group_id = ? WHERE id = ?"
        );
        $stmt->bind_param('sssi', $secret, $token, $group_id, $id);
        $stmt->execute();
        $_SESSION['flash_message'] = 'Đã cập nhật thông tin LINE.';
        header('Location: departments.php');
        exit;
    }
}

// Sửa thông tin Zalo OA của phòng ban (không bắt buộc - phòng ban nào không dùng Zalo thì để trống).
// Access Token + Refresh Token lấy 1 lần từ developers.zalo.me (Công cụ API Explorer), sau đó
// hệ thống TỰ ĐỘNG làm mới token định kỳ, không cần dán lại tay.
//=====Zalo OA chỉ mở cho phòng ban nào đã được khai báo trong ZALO_DEPARTMENTS (config.php) =====
//  if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_zalo_info') {
//     $id = is_admin() ? (int) $_POST['id'] : $my_department_id;

//     // Chỉ nhận cấu hình Zalo cho phòng ban đã được mở kênh Zalo (dòng ZALO_DEPARTMENTS trong config.php)
//     $target = get_department_by_id($mysqli, $id);
//     if (!$target || !is_zalo_enabled_for_department($target['slug'])) {
//         die('Phòng ban này chưa được mở kênh Zalo. Sửa dòng ZALO_DEPARTMENTS trong config.php để mở.');
//     }

//     $zalo_app_id = trim($_POST['zalo_app_id']);
//     $zalo_app_secret = trim($_POST['zalo_app_secret']);
//     $zalo_access_token = trim($_POST['zalo_access_token']);
//     $zalo_refresh_token = trim($_POST['zalo_refresh_token']);

//     // Xóa hạn token cũ để lần gửi tin đầu tiên tự làm mới token bằng refresh token vừa dán
//     // (Zalo sẽ trả về cặp token mới kèm thời hạn chính xác, hệ thống lưu lại tự động).
//     $stmt = $mysqli->prepare(
//         "UPDATE departments SET zalo_app_id = ?, zalo_app_secret = ?, zalo_access_token = ?,
//          zalo_refresh_token = ?, zalo_token_expires_at = NULL WHERE id = ?"
//     );
//     $stmt->bind_param('ssssi', $zalo_app_id, $zalo_app_secret, $zalo_access_token, $zalo_refresh_token, $id);
//     $stmt->execute();
//     $_SESSION['flash_message'] = 'Đã cập nhật thông tin Zalo.';
//     header('Location: departments.php');
//     exit;
// }

// Danh sách phòng ban: quản trị tổng thấy tất cả, quản trị phòng ban chỉ thấy phòng mình
if (is_admin()) {
    $departments = $mysqli->query("SELECT * FROM departments ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);
} else {
    $stmt = $mysqli->prepare("SELECT * FROM departments WHERE id = ?");
    $stmt->bind_param('i', $my_department_id);
    $stmt->execute();
    $departments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

require __DIR__ . '/includes/header.php';
?>

<h2>Quản lý phòng ban</h2>
<p class="note">
    Mỗi phòng ban tương ứng với 1 LINE Official Account riêng (ví dụ: Mr.IT, Mr.Nhansu...).
    Webhook URL của từng phòng ban là: <code>.../webhook.php?dept=&lt;mã phòng ban&gt;</code>
</p>

<?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>

<?php foreach ($departments as $d): ?>
<div class="ticket-info">
    <p><strong>Tên phòng ban:</strong> <?= h($d['name']) ?></p>
    <p><strong>Webhook URL:</strong> <code>.../webhook.php?dept=<?= h($d['slug']) ?></code></p>

    <form method="post" class="inline-form-row">
        <input type="hidden" name="action" value="set_mode">
        <input type="hidden" name="id" value="<?= $d['id'] ?>">
        <label class="inline-label">Chế độ gán việc:</label>
        <select name="assignment_mode">
            <option value="round_robin" <?= $d['assignment_mode'] === 'round_robin' ? 'selected' : '' ?>>Xoay vòng tự động</option>
            <option value="self_claim" <?= $d['assignment_mode'] === 'self_claim' ? 'selected' : '' ?>>Nhân sự tự nhận</option>
        </select>
        <button type="submit" class="btn btn-small btn-gray">Lưu</button>
    </form>

    <form method="post" class="staff-form">
        <input type="hidden" name="action" value="update_line_info">
        <input type="hidden" name="id" value="<?= $d['id'] ?>">
        <label>Channel Secret</label>
        <input type="text" name="line_channel_secret" value="<?= h($d['line_channel_secret']) ?>" required>
        <label>Channel Access Token</label>
        <input type="text" name="line_channel_access_token" value="<?= h($d['line_channel_access_token']) ?>" required>
        <label>Group ID thông báo nội bộ (không bắt buộc)</label>
        <input type="text" name="line_notify_group_id" value="<?= h($d['line_notify_group_id']) ?>">
        <button type="submit" class="btn btn-small btn-gray">Cập nhật thông tin LINE</button>
    </form>

    <?php if (is_zalo_enabled_for_department($d['slug'])): ?>
    <!--<form method="post" class="staff-form">
        <input type="hidden" name="action" value="update_zalo_info">
        <input type="hidden" name="id" value="<?= $d['id'] ?>">
        <p class="note">
            <strong>Zalo OA (không bắt buộc):</strong> phòng ban nào muốn nhận tin nhắn từ Zalo thì điền bên dưới.
            Webhook URL cho Zalo: <code>.../webhook_zalo.php?dept=<?= h($d['slug']) ?></code><br>
            App ID + Secret Key lấy ở developers.zalo.me (ứng dụng liên kết với OA). Access Token + Refresh Token
            lấy 1 lần bằng công cụ API Explorer của Zalo - sau đó hệ thống tự làm mới, không cần dán lại.
        </p>
        <label>Zalo App ID</label>
        <input type="text" name="zalo_app_id" value="<?= h($d['zalo_app_id']) ?>">
        <label>Zalo App Secret Key</label>
        <input type="text" name="zalo_app_secret" value="<?= h($d['zalo_app_secret']) ?>">
        <label>Zalo Access Token</label>
        <input type="text" name="zalo_access_token" value="<?= h($d['zalo_access_token']) ?>">
        <label>Zalo Refresh Token</label>
        <input type="text" name="zalo_refresh_token" value="<?= h($d['zalo_refresh_token']) ?>">
        <button type="submit" class="btn btn-small btn-gray">Cập nhật thông tin Zalo</button>
    </form> -->
    <?php endif; ?>
</div>
<?php endforeach; ?>
<?php if (empty($departments)): ?>
<p class="empty">Chưa có phòng ban nào.</p>
<?php endif; ?>

<?php if (is_admin()): ?>
<h3>Thêm phòng ban mới</h3>
<form method="post" class="staff-form">
    <input type="hidden" name="action" value="add">
    <label>Tên phòng ban (hiển thị trong hệ thống)</label>
    <input type="text" name="name" placeholder="Ví dụ: Nhân sự" required>
    <label>Mã phòng ban - slug (dùng trong URL webhook, không dấu, không khoảng trắng)</label>
    <input type="text" name="slug" placeholder="Ví dụ: hr" required>
    <label>Channel Secret (lấy ở tab Basic settings của LINE OA phòng ban này)</label>
    <input type="text" name="line_channel_secret" required>
    <label>Channel Access Token (lấy ở tab Messaging API của LINE OA phòng ban này)</label>
    <input type="text" name="line_channel_access_token" required>
    <label>Group ID thông báo nội bộ (không bắt buộc, để trống nếu chưa dùng)</label>
    <input type="text" name="line_notify_group_id">
    <button type="submit" class="btn btn-primary">Thêm phòng ban</button>
</form>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
