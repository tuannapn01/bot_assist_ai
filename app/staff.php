<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_dept_manager();

$error = '';
$my_department_id = (int) ($_SESSION['department_id'] ?? 0);
$my_staff_id = (int) current_staff_id();

// ---------------------------------------------------
// HÀM HỖ TRỢ RIÊNG CHO TRANG NHÂN SỰ
// ---------------------------------------------------

function get_staff_by_id($mysqli, $id)
{
    $stmt = $mysqli->prepare("SELECT * FROM staff WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

// Người đang đăng nhập có được Sửa / Xóa / Vô hiệu hóa tài khoản $target không:
// - Quản trị tổng: được thao tác mọi tài khoản.
// - Quản trị phòng ban: chỉ tài khoản "Nhân sự" thuộc ĐÚNG phòng ban mình (không đụng tới quản trị khác).
//   Riêng chính mình thì được Sửa (đổi tên/mật khẩu), nhưng không tự Xóa / tự Vô hiệu hóa (chặn ở dưới).
function can_manage_staff($target, $my_department_id, $my_staff_id)
{
    if (!$target) {
        return false;
    }
    if (is_admin()) {
        return true;
    }
    if ((int) $target['id'] === $my_staff_id) {
        return true;
    }
    return $target['role'] === 'staff' && (int) $target['department_id'] === $my_department_id;
}

// Tên đăng nhập đã có người khác dùng chưa (bỏ qua chính tài khoản đang sửa)
function username_taken($mysqli, $username, $except_id = 0)
{
    $stmt = $mysqli->prepare("SELECT id FROM staff WHERE username = ? AND id <> ?");
    $stmt->bind_param('si', $username, $except_id);
    $stmt->execute();
    return (bool) $stmt->get_result()->fetch_assoc();
}

// Số quản trị tổng còn đang hoạt động, KHÔNG tính tài khoản $except_id.
// Dùng để chặn việc xóa / vô hiệu hóa / hạ quyền quản trị tổng cuối cùng (sẽ không ai vào quản lý được nữa).
function count_other_active_admins($mysqli, $except_id)
{
    $stmt = $mysqli->prepare("SELECT COUNT(*) AS c FROM staff WHERE role = 'admin' AND is_active = 1 AND id <> ?");
    $stmt->bind_param('i', $except_id);
    $stmt->execute();
    return (int) $stmt->get_result()->fetch_assoc()['c'];
}

// Nhân sự đã từng xử lý ticket chưa (được giao ticket hoặc có dòng trong nhật ký).
// Đã có lịch sử thì KHÔNG cho xóa hẳn, vì báo cáo hiệu suất / báo cáo làm thay cần dữ liệu đó - dùng Vô hiệu hóa thay thế.
function staff_has_history($mysqli, $id)
{
    $stmt = $mysqli->prepare(
        "SELECT (SELECT COUNT(*) FROM tickets WHERE assigned_to = ?) + (SELECT COUNT(*) FROM ticket_logs WHERE staff_id = ?) AS c"
    );
    $stmt->bind_param('ii', $id, $id);
    $stmt->execute();
    return (int) $stmt->get_result()->fetch_assoc()['c'] > 0;
}

function count_open_tickets_of_staff($mysqli, $id)
{
    $stmt = $mysqli->prepare("SELECT COUNT(*) AS c FROM tickets WHERE assigned_to = ? AND status IN ('assigned','in_progress')");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return (int) $stmt->get_result()->fetch_assoc()['c'];
}

$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['action'] ?? '') : '';

// ---------------------------------------------------
// THÊM NHÂN SỰ MỚI
// ---------------------------------------------------
if ($action === 'add') {
    $name = trim($_POST['name']);
    $username = trim($_POST['username']);
    $password = $_POST['password'];

    if (is_admin()) {
        // Quản trị tổng: được chọn vai trò và phòng ban bất kỳ
        $allowed_roles = ['admin', 'dept_admin', 'staff'];
        $role = in_array($_POST['role'] ?? '', $allowed_roles, true) ? $_POST['role'] : 'staff';
        $department_id = $_POST['department_id'] !== '' ? (int) $_POST['department_id'] : null;
    } else {
        // Quản trị phòng ban: CHỈ được thêm "Nhân sự" và LUÔN thuộc đúng phòng ban của mình,
        // bất kể form gửi lên giá trị gì (tránh bị chỉnh sửa request để vượt quyền)
        $role = 'staff';
        $department_id = $my_department_id;
    }
    if ($role === 'admin') {
        $department_id = null; // quản trị tổng không thuộc phòng ban nào
    }

    if ($name === '' || $username === '' || $password === '') {
        $error = 'Vui lòng điền đầy đủ thông tin.';
    } elseif ($role !== 'admin' && !$department_id) {
        $error = 'Nhân sự / Quản trị phòng ban bắt buộc phải chọn phòng ban.';
    } elseif (username_taken($mysqli, $username)) {
        $error = 'Tên đăng nhập đã tồn tại, vui lòng chọn tên khác.';
    } else {
        $hashed = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $mysqli->prepare(
            "INSERT INTO staff (department_id, name, username, password, role) VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('issss', $department_id, $name, $username, $hashed, $role);
        if ($stmt->execute()) {
            $_SESSION['flash_message'] = "Đã thêm nhân sự \"$name\".";
            header('Location: staff.php');
            exit;
        }
        $error = 'Không lưu được, vui lòng thử lại.';
    }
}

// ---------------------------------------------------
// SỬA THÔNG TIN NHÂN SỰ
// ---------------------------------------------------
if ($action === 'edit') {
    $id = (int) $_POST['id'];
    $target = get_staff_by_id($mysqli, $id);
    if (!can_manage_staff($target, $my_department_id, $my_staff_id)) {
        die('Bạn không có quyền thao tác trên nhân sự này.');
    }

    $name = trim($_POST['name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? ''; // để trống = giữ nguyên mật khẩu cũ

    // Chỉ quản trị tổng được đổi vai trò / phòng ban, và không tự đổi vai trò của chính mình (tránh tự khóa quyền)
    $role = $target['role'];
    $department_id = $target['department_id'] !== null ? (int) $target['department_id'] : null;
    if (is_admin()) {
        $allowed_roles = ['admin', 'dept_admin', 'staff'];
        if ($id !== $my_staff_id && in_array($_POST['role'] ?? '', $allowed_roles, true)) {
            $role = $_POST['role'];
        }
        $department_id = ($_POST['department_id'] ?? '') !== '' ? (int) $_POST['department_id'] : null;
    }
    if ($role === 'admin') {
        $department_id = null;
    }

    if ($name === '' || $username === '') {
        $error = 'Họ tên và tên đăng nhập không được để trống.';
    } elseif ($role !== 'admin' && !$department_id) {
        $error = 'Nhân sự / Quản trị phòng ban bắt buộc phải chọn phòng ban.';
    } elseif (username_taken($mysqli, $username, $id)) {
        $error = 'Tên đăng nhập đã có người khác dùng, vui lòng chọn tên khác.';
    } elseif ($target['role'] === 'admin' && $role !== 'admin' && count_other_active_admins($mysqli, $id) === 0) {
        $error = 'Đây là quản trị tổng cuối cùng còn hoạt động, không thể đổi sang vai trò khác.';
    } else {
        if ($password !== '') {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $mysqli->prepare("UPDATE staff SET name = ?, username = ?, role = ?, department_id = ?, password = ? WHERE id = ?");
            $stmt->bind_param('sssisi', $name, $username, $role, $department_id, $hashed, $id);
        } else {
            $stmt = $mysqli->prepare("UPDATE staff SET name = ?, username = ?, role = ?, department_id = ? WHERE id = ?");
            $stmt->bind_param('sssii', $name, $username, $role, $department_id, $id);
        }
        if ($stmt->execute()) {
            $_SESSION['flash_message'] = "Đã cập nhật nhân sự \"$name\"." . ($password !== '' ? ' Mật khẩu đã được đổi.' : '');
            header('Location: staff.php');
            exit;
        }
        $error = 'Không lưu được, vui lòng thử lại.';
    }
    $_GET['edit'] = $id; // có lỗi -> giữ form sửa đang mở, điền lại những gì vừa nhập
    $editing_posted = ['name' => $name, 'username' => $username, 'role' => $role, 'department_id' => $department_id];
}

// ---------------------------------------------------
// VÔ HIỆU HÓA / KÍCH HOẠT LẠI (không xóa dữ liệu, không đăng nhập được, không được giao việc xoay vòng)
// ---------------------------------------------------
if ($action === 'toggle_active') {
    $id = (int) $_POST['id'];
    $target = get_staff_by_id($mysqli, $id);
    if (!can_manage_staff($target, $my_department_id, $my_staff_id)) {
        die('Bạn không có quyền thao tác trên nhân sự này.');
    }

    if ($id === $my_staff_id) {
        $error = 'Bạn không thể tự vô hiệu hóa tài khoản của chính mình.';
    } elseif ($target['is_active'] && $target['role'] === 'admin' && count_other_active_admins($mysqli, $id) === 0) {
        $error = 'Đây là quản trị tổng cuối cùng còn hoạt động, không thể vô hiệu hóa.';
    } else {
        $stmt = $mysqli->prepare("UPDATE staff SET is_active = 1 - is_active WHERE id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();

        if ($target['is_active']) {
            $message = "Đã vô hiệu hóa \"{$target['name']}\". Tài khoản này không đăng nhập được và không được giao việc nữa.";
            $open = count_open_tickets_of_staff($mysqli, $id);
            if ($open > 0) {
                $message .= " Lưu ý: còn $open yêu cầu đang mở gán cho người này, hãy giao lại cho người khác.";
            }
        } else {
            $message = "Đã kích hoạt lại \"{$target['name']}\".";
        }
        $_SESSION['flash_message'] = $message;
        header('Location: staff.php');
        exit;
    }
}

// ---------------------------------------------------
// XÓA HẲN (chỉ cho tài khoản CHƯA có lịch sử xử lý, ví dụ tạo nhầm / tạo trùng)
// ---------------------------------------------------
if ($action === 'delete') {
    $id = (int) $_POST['id'];
    $target = get_staff_by_id($mysqli, $id);
    if (!can_manage_staff($target, $my_department_id, $my_staff_id)) {
        die('Bạn không có quyền thao tác trên nhân sự này.');
    }

    if ($id === $my_staff_id) {
        $error = 'Bạn không thể tự xóa tài khoản của chính mình.';
    } elseif ($target['role'] === 'admin' && $target['is_active'] && count_other_active_admins($mysqli, $id) === 0) {
        $error = 'Đây là quản trị tổng cuối cùng còn hoạt động, không thể xóa.';
    } elseif (staff_has_history($mysqli, $id)) {
        $error = "\"{$target['name']}\" đã có lịch sử xử lý yêu cầu nên không xóa hẳn được (báo cáo cần dữ liệu này). Hãy dùng \"Vô hiệu hóa\" thay thế.";
    } else {
        $stmt = $mysqli->prepare("DELETE FROM staff WHERE id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $_SESSION['flash_message'] = "Đã xóa nhân sự \"{$target['name']}\".";
        header('Location: staff.php');
        exit;
    }
}

// ---------------------------------------------------
// DỮ LIỆU HIỂN THỊ
// ---------------------------------------------------

// Danh sách nhân sự: quản trị tổng thấy tất cả, quản trị phòng ban chỉ thấy phòng mình
if (is_admin()) {
    $staff_list = $mysqli->query(
        "SELECT s.*, d.name AS department_name FROM staff s
         LEFT JOIN departments d ON d.id = s.department_id
         ORDER BY s.id ASC"
    )->fetch_all(MYSQLI_ASSOC);
} else {
    $stmt = $mysqli->prepare(
        "SELECT s.*, d.name AS department_name FROM staff s
         LEFT JOIN departments d ON d.id = s.department_id
         WHERE s.department_id = ?
         ORDER BY s.id ASC"
    );
    $stmt->bind_param('i', $my_department_id);
    $stmt->execute();
    $staff_list = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

$departments = $mysqli->query("SELECT id, name FROM departments ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC);

// Đang sửa 1 nhân sự (?edit=ID trên URL) -> lấy dữ liệu để điền sẵn vào form sửa
$editing = null;
$editing_id = (int) ($_GET['edit'] ?? 0);
if ($editing_id) {
    $editing = get_staff_by_id($mysqli, $editing_id);
    if (!can_manage_staff($editing, $my_department_id, $my_staff_id)) {
        die('Bạn không có quyền thao tác trên nhân sự này.');
    }
    if (!empty($editing_posted)) {
        $editing = array_merge($editing, $editing_posted);
    }
}

require __DIR__ . '/includes/header.php';
?>

<h2>Quản lý nhân sự</h2>

<?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>

<?php if ($editing): ?>
<h3>Sửa nhân sự: <?= h($editing['name']) ?></h3>
<form method="post" class="staff-form">
    <input type="hidden" name="action" value="edit">
    <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
    <label>Họ tên</label>
    <input type="text" name="name" value="<?= h($editing['name']) ?>" required>
    <label>Tên đăng nhập</label>
    <input type="text" name="username" value="<?= h($editing['username']) ?>" required>
    <label>Mật khẩu mới (để trống nếu không đổi)</label>
    <input type="text" name="password" value="" autocomplete="new-password">

    <?php if (is_admin()): ?>
        <?php $is_self = (int) $editing['id'] === $my_staff_id; ?>
        <label>Vai trò<?= $is_self ? ' (không tự đổi vai trò của chính mình)' : '' ?></label>
        <select name="role" <?= $is_self ? 'disabled' : '' ?> onchange="document.getElementById('edit-dept-field').style.display = this.value === 'admin' ? 'none' : 'block'">
            <option value="staff" <?= $editing['role'] === 'staff' ? 'selected' : '' ?>>Nhân sự</option>
            <option value="dept_admin" <?= $editing['role'] === 'dept_admin' ? 'selected' : '' ?>>Quản trị phòng ban</option>
            <option value="admin" <?= $editing['role'] === 'admin' ? 'selected' : '' ?>>Quản trị tổng</option>
        </select>
        <div id="edit-dept-field" style="display: <?= $editing['role'] === 'admin' ? 'none' : 'block' ?>">
            <label>Phòng ban</label>
            <select name="department_id">
                <option value="">-- Chọn phòng ban --</option>
                <?php foreach ($departments as $d): ?>
                    <option value="<?= $d['id'] ?>" <?= (int) $editing['department_id'] === (int) $d['id'] ? 'selected' : '' ?>><?= h($d['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>

    <button type="submit" class="btn btn-primary">Lưu thay đổi</button>
    <a href="staff.php" class="btn btn-gray">Hủy</a>
</form>
<?php endif; ?>

<div class="table-scroll">
<table class="ticket-table">
<tr>
    <th>Tên</th>
    <th>Tên đăng nhập</th>
    <th>Phòng ban</th>
    <th>Vai trò</th>
    <th>Hoạt động</th>
    <th>Rảnh / Bận</th>
    <th></th>
</tr>
<?php foreach ($staff_list as $s): ?>
<?php $is_self = (int) $s['id'] === $my_staff_id; ?>
<tr<?= $s['is_active'] ? '' : ' style="opacity: 0.6"' ?>>
    <td><?= h($s['name']) ?><?= $is_self ? ' <span class="note">(bạn)</span>' : '' ?></td>
    <td><?= h($s['username']) ?></td>
    <td><?= h($s['department_name'] ?? '(Mọi phòng ban)') ?></td>
    <td><?= h(role_label($s['role'])) ?></td>
    <td><?= $s['is_active'] ? 'Đang hoạt động' : 'Đã vô hiệu hóa' ?></td>
    <td><?= $s['is_available'] ? 'Rảnh' : 'Bận' ?></td>
    <td style="white-space: nowrap">
        <?php if (can_manage_staff($s, $my_department_id, $my_staff_id)): ?>
            <a href="staff.php?edit=<?= $s['id'] ?>" class="btn btn-small btn-gray">Sửa</a>
            <?php if (!$is_self): ?>
                <form method="post" style="display:inline">
                    <input type="hidden" name="action" value="toggle_active">
                    <input type="hidden" name="id" value="<?= $s['id'] ?>">
                    <?php if ($s['is_active']): ?>
                        <button type="submit" class="btn btn-small btn-warning"
                            onclick="return confirm('Vô hiệu hóa <?= h(addslashes($s['name'])) ?>? Người này sẽ không đăng nhập được và không được giao việc nữa.')">Vô hiệu hóa</button>
                    <?php else: ?>
                        <button type="submit" class="btn btn-small btn-green">Kích hoạt</button>
                    <?php endif; ?>
                </form>
                <form method="post" style="display:inline">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= $s['id'] ?>">
                    <button type="submit" class="btn btn-small btn-danger"
                        onclick="return confirm('Xóa hẳn tài khoản <?= h(addslashes($s['name'])) ?>? Không thể hoàn tác.')">Xóa</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
<?php if (empty($staff_list)): ?>
<tr><td colspan="7" class="empty">Chưa có nhân sự nào.</td></tr>
<?php endif; ?>
</table>
</div>

<p class="note">
    "Vô hiệu hóa": tài khoản không đăng nhập được và không được giao việc nữa, nhưng vẫn giữ lịch sử để báo cáo. Có thể kích hoạt lại bất cứ lúc nào.
    "Xóa": xóa hẳn, chỉ dùng cho tài khoản tạo nhầm hoặc tạo trùng, chưa từng xử lý yêu cầu nào.
</p>

<h3>Thêm nhân sự mới</h3>
<form method="post" class="staff-form">
    <input type="hidden" name="action" value="add">
    <label>Họ tên</label>
    <input type="text" name="name" required>
    <label>Tên đăng nhập</label>
    <input type="text" name="username" required>
    <label>Mật khẩu</label>
    <input type="text" name="password" required>

    <?php if (is_admin()): ?>
        <label>Vai trò</label>
        <select name="role" id="role-select" onchange="document.getElementById('dept-field').style.display = this.value === 'admin' ? 'none' : 'block'">
            <option value="staff">Nhân sự</option>
            <option value="dept_admin">Quản trị phòng ban (tự quản lý nhân sự/tài liệu/báo cáo của phòng mình)</option>
            <option value="admin">Quản trị tổng (xem được mọi phòng ban)</option>
        </select>
        <div id="dept-field">
            <label>Phòng ban (bắt buộc, trừ khi là Quản trị tổng)</label>
            <select name="department_id">
                <option value="">-- Chọn phòng ban --</option>
                <?php foreach ($departments as $d): ?>
                    <option value="<?= $d['id'] ?>"><?= h($d['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php else: ?>
        <p class="note">Tài khoản mới sẽ là "Nhân sự" thuộc phòng ban của bạn.</p>
    <?php endif; ?>

    <button type="submit" class="btn btn-primary">Thêm nhân sự</button>
</form>

<?php require __DIR__ . '/includes/footer.php'; ?>
