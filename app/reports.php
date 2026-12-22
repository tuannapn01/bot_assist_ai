<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_dept_manager();

// Khoảng thời gian xem báo cáo, mặc định là từ đầu tháng tới hôm nay
$from = $_GET['from'] ?? date('Y-m-01');
$to = $_GET['to'] ?? date('Y-m-d');

// Quản trị phòng ban CHỈ xem được báo cáo của phòng mình, không được đổi qua GET
$department_id = is_admin()
    ? (($_GET['department_id'] ?? '') !== '' ? (int) $_GET['department_id'] : null)
    : (int) ($_SESSION['department_id'] ?? 0);

$department_filter_sql = $department_id ? "AND s.department_id = $department_id" : '';

$sql = "
    SELECT
        s.id,
        s.name,
        d.name AS department_name,
        COUNT(t.id) AS total_tickets,
        SUM(t.status = 'done') AS done_tickets,
        SUM(t.status IN ('assigned','in_progress')) AS active_tickets,
        AVG(CASE WHEN t.status = 'done' THEN TIMESTAMPDIFF(MINUTE, t.assigned_at, t.completed_at) END) AS avg_minutes
    FROM staff s
    LEFT JOIN departments d ON d.id = s.department_id
    LEFT JOIN tickets t
        ON t.assigned_to = s.id
        AND DATE(t.created_at) BETWEEN ? AND ?
    WHERE s.is_active = 1 AND s.role = 'staff' $department_filter_sql
    GROUP BY s.id, s.name, d.name
    ORDER BY total_tickets DESC
";

$stmt = $mysqli->prepare($sql);
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$departments = $mysqli->query("SELECT id, name FROM departments ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC);

// Đếm số ticket được bot tự động trả lời (không tốn công nhân sự), để thấy hiệu quả tự động hóa
$bot_department_filter_sql = $department_id ? "AND t.department_id = $department_id" : '';
$sql_bot = "
    SELECT COUNT(*) AS bot_count FROM tickets t
    WHERE t.assignment_type = 'bot' AND DATE(t.created_at) BETWEEN ? AND ? $bot_department_filter_sql
";
$stmt = $mysqli->prepare($sql_bot);
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
$bot_count = (int) $stmt->get_result()->fetch_assoc()['bot_count'];

$max_total = 1;
foreach ($rows as $r) {
    $max_total = max($max_total, (int) $r['total_tickets']);
}

require __DIR__ . '/includes/header.php';
?>

<div class="tabs">
    <a href="reports.php?<?= h(http_build_query(['from' => $from, 'to' => $to, 'department_id' => $department_id ?? ''])) ?>" class="active">Hiệu suất</a>
    <a href="reports_handoff.php?<?= h(http_build_query(['from' => $from, 'to' => $to, 'department_id' => $department_id ?? ''])) ?>">Làm thay</a>
</div>

<h2>Báo cáo hiệu suất nhân sự</h2>

<form method="get" class="filter-form">
    <label>Từ ngày</label>
    <input type="date" name="from" value="<?= h($from) ?>">
    <label>Đến ngày</label>
    <input type="date" name="to" value="<?= h($to) ?>">
    <?php if (is_admin()): ?>
        <label>Phòng ban</label>
        <select name="department_id">
            <option value="">-- Tất cả phòng ban --</option>
            <?php foreach ($departments as $d): ?>
                <option value="<?= $d['id'] ?>" <?= $department_id === $d['id'] ? 'selected' : '' ?>><?= h($d['name']) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>
    <button type="submit" class="btn btn-gray">Xem</button>
</form>

<p class="note">Bot tự động trả lời <strong><?= $bot_count ?></strong> yêu cầu trong khoảng thời gian này, không cần nhân sự xử lý.</p>

<div class="table-scroll">
<table class="ticket-table">
<tr>
    <th>Nhân sự</th>
    <th>Phòng ban</th>
    <th>Tổng số yêu cầu</th>
    <th>Đã hoàn tất</th>
    <th>Đang xử lý</th>
    <th>Thời gian xử lý TB (phút)</th>
    <th>Mức độ (so với người nhiều nhất)</th>
</tr>
<?php foreach ($rows as $r): ?>
<tr>
    <td><?= h($r['name']) ?></td>
    <td><?= h($r['department_name']) ?></td>
    <td><?= (int) $r['total_tickets'] ?></td>
    <td><?= (int) $r['done_tickets'] ?></td>
    <td><?= (int) $r['active_tickets'] ?></td>
    <td><?= $r['avg_minutes'] !== null ? round($r['avg_minutes']) : '-' ?></td>
    <td>
        <div class="bar-track">
            <div class="bar-fill" style="width: <?= round(($r['total_tickets'] / $max_total) * 100) ?>%"></div>
        </div>
    </td>
</tr>
<?php endforeach; ?>
</table>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
