<?php
// Tái hiện sự cố THẬT đã xảy ra với bot đang chạy: Groq gỡ model llama-3.3-70b-versatile,
// mọi lời gọi trả HTTP 404, bot cũ âm thầm rơi về so khớp từ khóa mà không ai biết.
// Script gửi vài tin nhắn qua pipeline với model cũ (lời gọi 404 không tốn hạn mức),
// ghi vào ai_logs như yêu cầu thật -> trang ai_monitor.php phải bật cảnh báo lỗi LLM.
// Chạy: php database/simulate_incident.php
if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require __DIR__ . '/../app/includes/db.php';
require __DIR__ . '/../app/includes/functions.php';
$messages = ['máy tôi bật không lên', 'quên mật khẩu', 'outlook không gửi được mail', 'máy in kẹt giấy', 'hello',
             'cài giúp phần mềm autocad', 'wifi chập chờn', 'tôi cần hỗ trợ gấp', 'xin máy tính mới', 'lỡ xóa file báo cáo'];
foreach ($messages as $text) {
    $docs = get_documents_for_department($mysqli, 1);
    $d = ai_decide($docs, $text, ['model' => 'llama-3.3-70b-versatile', 'context' => 'topk']);
    ai_log($mysqli, $d, ['source' => 'demo', 'department_id' => 1, 'text' => $text]);
    printf("%-28s -> %-17s llm_status=%s http=%d\n", $text, $d['decided_by'], $d['llm']['status'] ?? '-', $d['llm']['http_code'] ?? 0);
}
echo "Mở ai_monitor.php?days=1 để xem cảnh báo.\n";
