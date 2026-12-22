<?php
// Trang giám sát AI (quản trị tổng + quản trị phòng ban). Đọc bảng ai_logs.
// Ngưỡng cảnh báo lấy từ docs/REPORT.md mục 7.
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_dept_manager();

$days = in_array((int) ($_GET['days'] ?? 7), [1, 7, 30], true) ? (int) ($_GET['days'] ?? 7) : 7;
$dept_filter = is_admin() ? '' : ' AND department_id = ' . (int) $_SESSION['department_id'];
$where = "created_at >= NOW() - INTERVAL $days DAY AND source <> 'eval'$dept_filter";

$s = $mysqli->query("SELECT
    COUNT(*) total,
    SUM(matched_document_id IS NOT NULL) answered,
    SUM(matched_document_id IS NULL) escalated,
    SUM(decided_by = 'keyword_fallback') fallback,
    SUM(llm_status NOT IN ('ok','skipped','disabled')) llm_errors,
    SUM(llm_status = 'ok') llm_ok,
    SUM(decided_by LIKE 'rule%') rules,
    AVG(NULLIF(prompt_tokens,0)) avg_pt, AVG(NULLIF(completion_tokens,0)) avg_ct,
    SUM(feedback = 0) fb_bad, SUM(feedback IS NOT NULL) fb_total,
    SUM(top_retrieval_score < 2.75 AND decided_by NOT LIKE 'rule%') low_retrieval
    FROM ai_logs WHERE $where")->fetch_assoc();
$total = (int) $s['total'];
$rate = function ($x) use ($total) { return $total ? $x / $total : 0; };

// p50 / p95 độ trễ LLM
$lat = array_map('intval', array_column($mysqli->query("SELECT llm_latency_ms FROM ai_logs WHERE $where AND llm_status = 'ok' ORDER BY llm_latency_ms")->fetch_all(MYSQLI_ASSOC), 'llm_latency_ms'));
$pct = function ($q) use ($lat) { return $lat ? $lat[min(count($lat) - 1, max(0, (int) ceil($q / 100 * count($lat)) - 1))] : 0; };

// Chi phí ước tính: giá gpt-oss-20b trên Groq (USD / 1 triệu token), quy ra 30 ngày
$cost_period = ((float) $s['avg_pt'] * 0.17 + (float) $s['avg_ct'] * 0.36) / 1e6 * (int) $s['llm_ok'];
$cost_month = $days ? $cost_period * 30 / $days : 0;

$alerts = [];
if ($total >= 10 && $rate($s['llm_errors']) > 0.05) {
    $alerts[] = sprintf('Tỉ lệ lỗi LLM %.0f%% vượt ngưỡng 5%%. Kiểm tra model còn tồn tại và hạn mức API.', 100 * $rate($s['llm_errors']));
}
if ($pct(95) > 5000) {
    $alerts[] = "Độ trễ p95 của LLM {$pct(95)} ms vượt ngưỡng 5.000 ms.";
}
if ((int) $s['fb_total'] >= 5 && $s['fb_bad'] / $s['fb_total'] > 0.2) {
    $alerts[] = sprintf('%.0f%% phản hồi của người dùng là "không hữu ích" (ngưỡng 20%%). Rà lại các câu bị chấm sai.', 100 * $s['fb_bad'] / $s['fb_total']);
}
if ($total >= 20 && $rate($s['low_retrieval']) > 0.4) {
    $alerts[] = sprintf('%.0f%% câu hỏi có điểm BM25 thấp (có thể là chủ đề mới chưa có trong kho tài liệu: data drift).', 100 * $rate($s['low_retrieval']));
}

$by_status = $mysqli->query("SELECT decided_by, llm_status, COUNT(*) n FROM ai_logs WHERE $where GROUP BY decided_by, llm_status ORDER BY n DESC")->fetch_all(MYSQLI_ASSOC);
$daily = $mysqli->query("SELECT DATE(created_at) d, COUNT(*) n, SUM(matched_document_id IS NOT NULL) answered,
    SUM(llm_status NOT IN ('ok','skipped','disabled')) errors, ROUND(AVG(NULLIF(llm_latency_ms,0))) avg_lat
    FROM ai_logs WHERE $where GROUP BY DATE(created_at) ORDER BY d DESC")->fetch_all(MYSQLI_ASSOC);
$top_docs = $mysqli->query("SELECT l.matched_document_id id, d.title, COUNT(*) n, SUM(l.feedback = 0) bad
    FROM ai_logs l LEFT JOIN documents d ON d.id = l.matched_document_id
    WHERE " . str_replace('created_at', 'l.created_at', $where) . " AND l.matched_document_id IS NOT NULL
    GROUP BY l.matched_document_id, d.title ORDER BY n DESC LIMIT 10")->fetch_all(MYSQLI_ASSOC);
$recent_err = $mysqli->query("SELECT created_at, model, llm_status, http_code, error_message FROM ai_logs
    WHERE $where AND llm_status NOT IN ('ok','skipped','disabled') ORDER BY id DESC LIMIT 10")->fetch_all(MYSQLI_ASSOC);
$low = $mysqli->query("SELECT created_at, message_masked, top_retrieval_score, decided_by FROM ai_logs
    WHERE $where AND matched_document_id IS NULL AND decided_by NOT LIKE 'rule%' ORDER BY id DESC LIMIT 10")->fetch_all(MYSQLI_ASSOC);

require __DIR__ . '/includes/header.php';
?>
<h2>Giám sát AI</h2>
<div class="tabs">
    <?php foreach ([1 => '24 giờ', 7 => '7 ngày', 30 => '30 ngày'] as $d => $label): ?>
        <a href="?days=<?= $d ?>" class="<?= $d === $days ? 'active' : '' ?>"><?= $label ?></a>
    <?php endforeach; ?>
    <a href="#" onclick="checkHealth(); return false;">Kiểm tra model ngay</a>
    <span id="health" class="note"></span>
</div>

<?php foreach ($alerts as $a): ?><div class="error"><?= h($a) ?></div><?php endforeach; ?>
<?php if (!$alerts): ?><p class="note">Không có cảnh báo trong khoảng thời gian này.</p><?php endif; ?>

<div class="stat-cards">
    <div class="stat-card"><div class="stat-number"><?= $total ?></div><div class="stat-label">Yêu cầu</div></div>
    <div class="stat-card"><div class="stat-number"><?= round(100 * $rate($s['answered'])) ?>%</div><div class="stat-label">Bot tự trả lời</div></div>
    <div class="stat-card"><div class="stat-number"><?= round(100 * $rate($s['escalated'])) ?>%</div><div class="stat-label">Chuyển nhân viên</div></div>
    <div class="stat-card"><div class="stat-number"><?= round(100 * $rate($s['llm_errors'])) ?>%</div><div class="stat-label">Lỗi LLM (dùng dự phòng)</div></div>
    <div class="stat-card"><div class="stat-number"><?= $pct(50) ?> / <?= $pct(95) ?></div><div class="stat-label">Độ trễ LLM p50 / p95 (ms)</div></div>
    <div class="stat-card"><div class="stat-number">$<?= number_format($cost_month, 2) ?></div><div class="stat-label">Chi phí LLM ước tính / tháng</div></div>
    <div class="stat-card"><div class="stat-number"><?= (int) $s['fb_total'] ? round(100 * $s['fb_bad'] / $s['fb_total']) . '%' : '-' ?></div><div class="stat-label">Người dùng chấm "không hữu ích"</div></div>
</div>

<h3>Theo ngày</h3>
<div class="table-scroll"><table class="ticket-table">
<tr><th>Ngày</th><th>Yêu cầu</th><th>Bot trả lời</th><th>Lỗi LLM</th><th>Độ trễ LLM TB (ms)</th></tr>
<?php foreach ($daily as $r): ?><tr><td><?= h($r['d']) ?></td><td><?= $r['n'] ?></td><td><?= $r['answered'] ?></td><td><?= $r['errors'] ?></td><td><?= $r['avg_lat'] ?? '-' ?></td></tr><?php endforeach; ?>
</table></div>

<h3>Ai quyết định</h3>
<div class="table-scroll"><table class="ticket-table">
<tr><th>Quyết định bởi</th><th>Trạng thái LLM</th><th>Số lần</th></tr>
<?php foreach ($by_status as $r): ?><tr><td><?= h($r['decided_by']) ?></td><td><?= h($r['llm_status']) ?></td><td><?= $r['n'] ?></td></tr><?php endforeach; ?>
</table></div>

<h3>Tài liệu được dùng nhiều nhất</h3>
<div class="table-scroll"><table class="ticket-table">
<tr><th>#</th><th>Tài liệu</th><th>Lần dùng</th><th>Bị chấm sai</th></tr>
<?php foreach ($top_docs as $r): ?><tr><td><?= $r['id'] ?></td><td><?= h($r['title']) ?></td><td><?= $r['n'] ?></td><td><?= (int) $r['bad'] ?></td></tr><?php endforeach; ?>
</table></div>

<h3>Lỗi LLM gần đây</h3>
<div class="table-scroll"><table class="ticket-table">
<tr><th>Thời điểm</th><th>Model</th><th>Trạng thái</th><th>HTTP</th><th>Thông báo</th></tr>
<?php foreach ($recent_err as $r): ?><tr><td><?= h($r['created_at']) ?></td><td><?= h($r['model']) ?></td><td><?= h($r['llm_status']) ?></td><td><?= $r['http_code'] ?></td><td><?= h($r['error_message']) ?></td></tr><?php endforeach; ?>
<?php if (!$recent_err): ?><tr><td colspan="5" class="empty">Không có lỗi.</td></tr><?php endif; ?>
</table></div>

<h3>Câu bot chuyển cho nhân viên gần đây</h3>
<p class="note">Nguồn để bổ sung tài liệu mới: câu lặp lại nhiều lần mà kho chưa có thì nên viết thêm tài liệu.</p>
<div class="table-scroll"><table class="ticket-table">
<tr><th>Thời điểm</th><th>Tin nhắn (đã che thông tin cá nhân)</th><th>Điểm BM25 cao nhất</th><th>Quyết định bởi</th></tr>
<?php foreach ($low as $r): ?><tr><td><?= h($r['created_at']) ?></td><td><?= h($r['message_masked']) ?></td><td><?= $r['top_retrieval_score'] ?></td><td><?= h($r['decided_by']) ?></td></tr><?php endforeach; ?>
</table></div>

<script>
async function checkHealth() {
    const el = document.getElementById('health'); el.textContent = 'Đang kiểm tra...';
    try { const d = await (await fetch('api/health.php')).json();
          el.textContent = `Model ${d.model}: ${d.model_available ? 'còn dùng được' : 'KHÔNG còn tồn tại'} · database ${d.database} · ${d.status}`;
    } catch (e) { el.textContent = 'Không gọi được health check'; }
}
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
