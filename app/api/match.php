<?php
// POST /api/match.php  {"department_id": 1, "text": "máy không lên nguồn", "method": "pipeline"}
// method: pipeline (mặc định, LLM + dự phòng) | keyword (baseline cũ) | bm25 (baseline cổ điển)
// Trả về quyết định của bot + phần giải thích (tài liệu ứng viên BM25, từ khớp) + độ trễ, token.
// Không tạo ticket, không gửi LINE: dùng cho web demo, kiểm thử và tích hợp kênh khác.
require __DIR__ . '/_common.php';
api_require_auth();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_json(['error' => 'Dùng POST'], 405);
}
$in = api_input();
$department_id = (int) ($in['department_id'] ?? 0);
$text = trim((string) ($in['text'] ?? ''));
$method = in_array($in['method'] ?? 'pipeline', ['pipeline', 'keyword', 'bm25'], true) ? ($in['method'] ?? 'pipeline') : 'pipeline';
if (!$department_id || $text === '' || mb_strlen($text) > 1000) {
    api_json(['error' => 'Cần department_id và text (tối đa 1000 ký tự)'], 400);
}

$documents = get_documents_for_department($mysqli, $department_id);
$threshold_file = __DIR__ . '/../../results/bm25_threshold.json';
$threshold = file_exists($threshold_file) ? (float) json_decode(file_get_contents($threshold_file), true)['th'] : 2.75;
$decision = ai_decide($documents, $text, ['method' => $method, 'bm25_threshold' => $threshold]);
$log_id = ai_log($mysqli, $decision, ['source' => 'api', 'department_id' => $department_id, 'text' => $text]);

$title = null;
foreach ($documents as $d) {
    if ((int) $d['id'] === $decision['matched_id']) {
        $title = $d['title'];
    }
}
$llm = $decision['llm'];
api_json([
    'log_id' => $log_id,
    'escalate' => $decision['matched_id'] === 0,
    'matched_id' => $decision['matched_id'],
    'matched_title' => $title,
    'reply' => $decision['matched_id'] ? $decision['reply'] : 'Yêu cầu đã được ghi nhận và chuyển cho nhân viên phụ trách.',
    'decided_by' => $decision['decided_by'],
    'method' => $method,
    'context_mode' => $method === 'pipeline' ? $decision['context'] : null,
    'candidate_ids' => $decision['candidate_ids'],
    'retrieval' => $decision['retrieval'],
    'llm' => $llm ? ['model' => $llm['model'], 'status' => $llm['status'], 'latency_ms' => $llm['latency_ms'],
                     'prompt_tokens' => $llm['prompt_tokens'], 'completion_tokens' => $llm['completion_tokens'], 'error' => $llm['error']] : null,
    'latency_ms' => $decision['latency_ms'],
]);
