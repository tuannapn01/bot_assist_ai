<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$tab = $_GET['tab'] ?? 'pending';
$my_id = current_staff_id();

// Nhân sự thường chỉ xem được đúng phòng ban của mình.
// Admin xem được tất cả phòng ban, có thể lọc riêng 1 phòng ban qua dropdown.
if (is_admin()) {
    $filter_department_id = ($_GET['department_id'] ?? '') !== '' ? (int) $_GET['department_id'] : null;
} else {
    $filter_department_id = (int) $_SESSION['department_id'];
}
$department_filter_sql = $filter_department_id ? "AND t.department_id = $filter_department_id" : '';

// Xây câu SQL theo từng tab
if ($tab === 'pending') {
    // Các ticket chưa ai nhận -> ai cũng có thể tự nhận (self-claim), trong đúng phòng ban của mình
    $sql = "SELECT t.*, s.name AS staff_name, d.name AS department_name FROM tickets t
            LEFT JOIN staff s ON s.id = t.assigned_to
            JOIN departments d ON d.id = t.department_id
            WHERE t.assigned_to IS NULL AND t.status = 'pending' $department_filter_sql
            ORDER BY t.created_at ASC";
    $stmt = $mysqli->prepare($sql);
} elseif ($tab === 'mine') {
    $sql = "SELECT t.*, s.name AS staff_name, d.name AS department_name FROM tickets t
            LEFT JOIN staff s ON s.id = t.assigned_to
            JOIN departments d ON d.id = t.department_id
            WHERE t.assigned_to = ? AND t.status IN ('assigned','in_progress') $department_filter_sql
            ORDER BY t.created_at ASC";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('i', $my_id);
} elseif ($tab === 'done') {
    $sql = "SELECT t.*, s.name AS staff_name, d.name AS department_name FROM tickets t
            LEFT JOIN staff s ON s.id = t.assigned_to
            JOIN departments d ON d.id = t.department_id
            WHERE t.status = 'done' $department_filter_sql
            ORDER BY t.completed_at DESC LIMIT 200";
    $stmt = $mysqli->prepare($sql);
} else { // all
    $tab = 'all';
    $sql = "SELECT t.*, s.name AS staff_name, d.name AS department_name FROM tickets t
            LEFT JOIN staff s ON s.id = t.assigned_to
            JOIN departments d ON d.id = t.department_id
            WHERE 1=1 $department_filter_sql
            ORDER BY t.created_at DESC LIMIT 200";
    $stmt = $mysqli->prepare($sql);
}

$stmt->execute();
$tickets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$departments = is_admin()
    ? $mysqli->query("SELECT id, name FROM departments ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC)
    : [];

require __DIR__ . '/includes/header.php';
?>

<h2>Danh sách yêu cầu</h2>

<?php if (is_admin()): ?>
<form method="get" class="filter-form">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <label>Phòng ban</label>
    <select name="department_id" onchange="this.form.submit()">
        <option value="">-- Tất cả phòng ban --</option>
        <?php foreach ($departments as $d): ?>
            <option value="<?= $d['id'] ?>" <?= $filter_department_id === $d['id'] ? 'selected' : '' ?>><?= h($d['name']) ?></option>
        <?php endforeach; ?>
    </select>
</form>
<?php endif; ?>

<div class="tabs">
    <a href="?tab=pending&department_id=<?= (int) $filter_department_id ?>" class="<?= $tab === 'pending' ? 'active' : '' ?>">Chờ nhận</a>
    <a href="?tab=mine&department_id=<?= (int) $filter_department_id ?>" class="<?= $tab === 'mine' ? 'active' : '' ?>">Của tôi</a>
    <a href="?tab=all&department_id=<?= (int) $filter_department_id ?>" class="<?= $tab === 'all' ? 'active' : '' ?>">Tất cả</a>
    <a href="?tab=done&department_id=<?= (int) $filter_department_id ?>" class="<?= $tab === 'done' ? 'active' : '' ?>">Hoàn tất</a>
</div>

<div class="table-scroll">
<table class="ticket-table">
<tr>
    <th>#</th>
    <?php if (is_admin() && !$filter_department_id): ?><th>Phòng ban</th><?php endif; ?>
    <th>Khách hàng</th>
    <th>Trạng thái</th>
    <th>Người xử lý</th>
    <th>Thời gian tạo</th>
    <th>Hành động</th>
</tr>
<?php foreach ($tickets as $t): ?>
<tr>
    <td><a href="ticket.php?id=<?= $t['id'] ?>">#<?= $t['id'] ?></a></td>
    <?php if (is_admin() && !$filter_department_id): ?><td><?= h($t['department_name']) ?></td><?php endif; ?>
    <td><?= h($t['customer_name']) ?></td>
    <td><span class="status status-<?= h($t['status']) ?>"><?= h(status_label($t['status'])) ?></span></td>
    <td><?= $t['assignment_type'] === 'bot' ? 'Bot tự động' : h($t['staff_name'] ?? '-') ?></td>
    <td><?= h($t['created_at']) ?></td>
    <td>
        <a href="ticket.php?id=<?= $t['id'] ?>" class="btn btn-small btn-gray">Xem</a>
        <?php if ($t['status'] === 'pending' && $t['assigned_to'] === null): ?>
            <form method="post" action="ticket_action.php" style="display:inline">
                <input type="hidden" name="action" value="claim">
                <input type="hidden" name="ticket_id" value="<?= $t['id'] ?>">
                <button type="submit" class="btn btn-small btn-primary">Nhận việc</button>
            </form>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
<?php if (empty($tickets)): ?>
<tr><td colspan="7" class="empty">Không có yêu cầu nào.</td></tr>
<?php endif; ?>
</table>
</div>

<script>
// Tự động tải lại trang mỗi 15 giây để cập nhật danh sách yêu cầu mới,
// không cần bấm F5. Giữ nguyên tab và bộ lọc đang xem vì reload lại đúng URL hiện tại.
setTimeout(function () { location.reload(); }, 15000);
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
