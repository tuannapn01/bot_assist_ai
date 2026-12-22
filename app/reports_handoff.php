<?php
// Báo cáo "Làm thay": cho biết ai đang gánh việc của ai, dựa trên nhật ký ticket có sẵn.
// Cách tính nằm ở hàm build_handoff_report() trong includes/functions.php (PHẦN 9).
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_dept_manager();

// Khoảng thời gian (theo ngày tạo ticket), mặc định từ đầu tháng tới hôm nay - giống trang Báo cáo hiệu suất
$from = $_GET['from'] ?? date('Y-m-01');
$to = $_GET['to'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $from = date('Y-m-01'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $to = date('Y-m-d'); }

// Quản trị phòng ban CHỈ xem được phòng mình, không được đổi qua GET
$department_id = is_admin()
    ? (($_GET['department_id'] ?? '') !== '' ? (int) $_GET['department_id'] : null)
    : (int) ($_SESSION['department_id'] ?? 0);

$report = build_handoff_report($mysqli, $department_id, $from, $to);
$stats = $report['stats'];
$pairs = $report['pairs'];

// Tên + phòng ban của mọi nhân sự (kể cả đã khóa, vì họ có thể xuất hiện trong dữ liệu cũ)
$staff_info = [];
$res = $mysqli->query("SELECT s.id, s.name, s.role, s.is_active, s.department_id, d.name AS department_name
                       FROM staff s LEFT JOIN departments d ON d.id = s.department_id");
while ($row = $res->fetch_assoc()) {
    $staff_info[(int) $row['id']] = $row;
}

// Luôn hiện đủ nhân sự đang hoạt động của phạm vi đang xem (kể cả người chưa có số liệu nào)
foreach ($staff_info as $id => $s) {
    $in_scope = !$department_id || (int) $s['department_id'] === $department_id;
    if ($in_scope && (int) $s['is_active'] === 1 && $s['role'] !== 'admin' && !isset($stats[$id])) {
        $stats[$id] = [
            'assigned' => 0, 'self_done' => 0, 'released' => 0, 'was_covered' => 0,
            'got_reply_help' => 0, 'covered_for' => 0, 'reply_help' => 0,
        ];
    }
}

// Tỉ lệ tự xử lý = trong số ticket mình từng giữ và đã Hoàn tất, bao nhiêu % do chính mình hoàn tất
function handoff_self_rate($s)
{
    $closed = $s['self_done'] + $s['was_covered'];
    return $closed > 0 ? round($s['self_done'] * 100 / $closed) : null;
}

function handoff_staff_name($staff_info, $id)
{
    return isset($staff_info[$id]) ? $staff_info[$id]['name'] : "Nhân sự #$id";
}

// Danh sách link tới ticket để quản lý bấm vào xem bằng chứng cụ thể (tối đa 15 link)
function handoff_ticket_links($ids)
{
    $ids = array_values(array_unique($ids));
    $shown = array_slice($ids, 0, 15);
    $links = array_map(function ($id) {
        return '<a href="ticket.php?id=' . (int) $id . '">#' . (int) $id . '</a>';
    }, $shown);
    $more = count($ids) - count($shown);
    return implode(', ', $links) . ($more > 0 ? " và $more ticket khác" : '');
}

// Người bị làm thay nhiều nhất lên đầu, để quản lý nhìn thấy ngay
uksort($stats, function ($a, $b) use ($stats) {
    return [$stats[$b]['was_covered'], $stats[$b]['assigned']] <=> [$stats[$a]['was_covered'], $stats[$a]['assigned']];
});

$total_self = 0;
$total_covered = 0;
$total_released = 0;
$total_reply_help = 0;
foreach ($stats as $s) {
    $total_self += $s['self_done'];
    $total_covered += $s['covered_for'];
    $total_released += $s['released'];
    $total_reply_help += $s['reply_help'];
}
$total_closed = $total_self + $total_covered;
$covered_rate = $total_closed > 0 ? round($total_covered * 100 / $total_closed) : 0;

$departments = $mysqli->query("SELECT id, name FROM departments ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC);

require __DIR__ . '/includes/header.php';
?>

<div class="tabs">
    <a href="reports.php?<?= h(http_build_query(['from' => $from, 'to' => $to, 'department_id' => $department_id ?? ''])) ?>">Hiệu suất</a>
    <a href="reports_handoff.php?<?= h(http_build_query(['from' => $from, 'to' => $to, 'department_id' => $department_id ?? ''])) ?>" class="active">Làm thay</a>
</div>

<h2>Báo cáo làm thay: ai đang gánh việc của ai</h2>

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
                <option value="<?= $d['id'] ?>" <?= $department_id === (int) $d['id'] ? 'selected' : '' ?>><?= h($d['name']) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>
    <button type="submit" class="btn btn-gray">Xem</button>
</form>

<div class="stat-cards">
    <div class="stat-card">
        <div class="stat-number"><?= $total_closed ?></div>
        <div class="stat-label">Ticket nhân sự đã hoàn tất</div>
    </div>
    <div class="stat-card">
        <div class="stat-number"><?= $total_covered ?></div>
        <div class="stat-label">Do người khác hoàn tất thay (<?= $covered_rate ?>%)</div>
    </div>
    <div class="stat-card">
        <div class="stat-number"><?= $total_reply_help ?></div>
        <div class="stat-label">Ticket có người trả lời hộ</div>
    </div>
    <div class="stat-card">
        <div class="stat-number"><?= $total_released ?></div>
        <div class="stat-label">Lần trả ticket về hàng chờ</div>
    </div>
</div>

<h3>Theo từng nhân sự</h3>
<div class="table-scroll">
<table class="ticket-table">
<tr>
    <th>Nhân sự</th>
    <th>Phòng ban</th>
    <th>Từng được giao</th>
    <th>Tự hoàn tất</th>
    <th>Bị người khác hoàn tất thay</th>
    <th>Được trả lời hộ</th>
    <th>Trả về hàng chờ</th>
    <th>Hoàn tất thay người khác</th>
    <th>Trả lời hộ người khác</th>
    <th>Tỉ lệ tự xử lý</th>
</tr>
<?php foreach ($stats as $id => $s): ?>
    <?php $rate = handoff_self_rate($s); $closed = $s['self_done'] + $s['was_covered']; ?>
<tr>
    <td><?= h(handoff_staff_name($staff_info, $id)) ?></td>
    <td><?= h($staff_info[$id]['department_name'] ?? '') ?></td>
    <td><?= $s['assigned'] ?></td>
    <td><?= $s['self_done'] ?></td>
    <td<?= $s['was_covered'] > 0 ? ' style="color: var(--color-danger); font-weight: bold"' : '' ?>><?= $s['was_covered'] ?></td>
    <td><?= $s['got_reply_help'] ?></td>
    <td><?= $s['released'] ?></td>
    <td<?= $s['covered_for'] > 0 ? ' style="color: var(--color-success); font-weight: bold"' : '' ?>><?= $s['covered_for'] ?></td>
    <td><?= $s['reply_help'] ?></td>
    <td>
        <?php if ($rate === null): ?>
            -
        <?php else: ?>
            <span<?= ($rate < 50 && $closed >= 3) ? ' style="color: var(--color-danger); font-weight: bold"' : '' ?>><?= $rate ?>%</span>
            <div class="bar-track"><div class="bar-fill" style="width: <?= $rate ?>%"></div></div>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
</table>
</div>

<h3>Ai làm thay ai</h3>
<?php if (empty($pairs)): ?>
    <p class="empty">Chưa có trường hợp làm thay nào trong khoảng thời gian này.</p>
<?php else: ?>
<div class="table-scroll">
<table class="ticket-table">
<tr>
    <th>Người làm thay</th>
    <th>Người được làm thay</th>
    <th>Số ticket</th>
    <th>Hoàn tất thay</th>
    <th>Trả lời hộ</th>
</tr>
<?php foreach ($pairs as $p): ?>
<tr>
    <td><?= h(handoff_staff_name($staff_info, $p['helper_id'])) ?></td>
    <td><?= h(handoff_staff_name($staff_info, $p['helped_id'])) ?></td>
    <td><strong><?= $p['total'] ?></strong></td>
    <td><?= $p['done_ids'] ? handoff_ticket_links($p['done_ids']) : '-' ?></td>
    <td><?= $p['reply_ids'] ? handoff_ticket_links($p['reply_ids']) : '-' ?></td>
</tr>
<?php endforeach; ?>
</table>
</div>
<?php endif; ?>

<p class="note">
    Cách tính: hệ thống đọc lại nhật ký từng ticket theo thứ tự thời gian.
    "Hoàn tất thay" là khi một người bấm Hoàn tất ticket mà trước đó người khác đã được giao, kể cả khi ticket được trả về hàng chờ hoặc quản lý giao lại.
    "Trả lời hộ" là khi một người trả lời khách trên ticket người khác đang giữ.
    "Tỉ lệ tự xử lý" tính trên các ticket mình từng giữ và đã hoàn tất.
    Việc giúp đỡ bên ngoài hệ thống, ví dụ làm giúp rồi để người kia tự bấm Hoàn tất, thì báo cáo không đo được.
    Muốn số liệu đúng, người thực sự xử lý nên tự nhận ticket hoặc được quản lý giao lại trên hệ thống.
</p>

<?php require __DIR__ . '/includes/footer.php'; ?>
