<?php
// GET /api/health.php -> kiểm tra database và model LLM đang cấu hình còn dùng được không.
// Đây là kiểm tra đã thiếu ở hệ thống cũ: khi Groq gỡ model Llama, bot âm thầm rơi về từ khóa.
require __DIR__ . '/_common.php';
$out = ['time' => date('c'), 'database' => 'ok', 'model' => GROQ_MODEL, 'model_available' => null, 'context_mode' => AI_CONTEXT_MODE];
try {
    $mysqli->query('SELECT 1');
} catch (Throwable $e) {
    $out['database'] = 'error';
}
if (AI_PROVIDER === 'groq' && GROQ_API_KEY !== '') {
    $ch = curl_init('https://api.groq.com/openai/v1/models');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . GROQ_API_KEY]]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $ids = array_column(json_decode((string) $body, true)['data'] ?? [], 'id');
    $out['provider_http'] = $code;
    $out['model_available'] = in_array(GROQ_MODEL, $ids, true);
}
$healthy = $out['database'] === 'ok' && $out['model_available'] !== false;
api_json($out + ['status' => $healthy ? 'healthy' : 'degraded'], $healthy ? 200 : 503);
