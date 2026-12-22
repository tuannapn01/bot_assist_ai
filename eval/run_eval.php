<?php
// ============================================================
// CHẠY ĐÁNH GIÁ OFFLINE
// Gọi ĐÚNG các hàm của ứng dụng (app/includes/ai_pipeline.php), không viết lại logic,
// để kết quả phản ánh hệ thống thật. Kho tài liệu đọc từ data/knowledge_base.json nên
// không cần database.
//
// Ví dụ:
//   php eval/run_eval.php --method=keyword --split=all --run=keyword
//   php eval/run_eval.php --method=bm25 --tune                 (chọn ngưỡng trên dev)
//   php eval/run_eval.php --method=bm25 --threshold=4.2 --split=all --run=bm25
//   php eval/run_eval.php --method=pipeline --model=openai/gpt-oss-20b --context=full --split=test --run=llm20b_full
//
// Kết quả: results/runs/<run>.jsonl (mỗi câu 1 dòng) + <run>.meta.json (cấu hình, thời điểm).
// Chạy lại cùng --run sẽ BỎ QUA các câu đã có -> an toàn khi bị giới hạn tốc độ / mất mạng.
// ============================================================

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require __DIR__ . '/../app/config.php';
require __DIR__ . '/../app/includes/functions.php';

$opt = getopt('', ['method:', 'model:', 'context:', 'k:', 'split:', 'run:', 'threshold:', 'prompt:', 'limit:', 'tune', 'ids:']);
$method = $opt['method'] ?? 'pipeline';
$split = $opt['split'] ?? 'test';
$root = dirname(__DIR__);

// --- dữ liệu ---
$kb = json_decode(file_get_contents("$root/data/knowledge_base.json"), true)['documents'];
$docs_for = function ($dept) use ($kb) {
    return array_values(array_filter($kb, function ($d) use ($dept) {
        return $d['department_id'] === null || (int) $d['department_id'] === (int) $dept;
    }));
};
$items = [];
$fh = fopen("$root/data/eval_set.csv", 'r');
$head = fgetcsv($fh);
$head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]); // bỏ BOM (có để Excel đọc đúng tiếng Việt)
while (($row = fgetcsv($fh)) !== false) {
    $r = array_combine($head, $row);
    if ($split === 'all' || $r['split'] === $split) {
        $items[] = $r;
    }
}
fclose($fh);
if (!empty($opt['ids'])) {
    $want = array_flip(explode(',', $opt['ids']));
    $items = array_values(array_filter($items, function ($r) use ($want) { return isset($want[$r['id']]); }));
}
if (!empty($opt['limit'])) {
    $items = array_slice($items, 0, (int) $opt['limit']);
}

// --- chọn ngưỡng BM25 trên dev: không gọi API ---
if (isset($opt['tune'])) {
    $dev = [];
    $fh = fopen("$root/data/eval_set.csv", 'r');
    $head = fgetcsv($fh);
$head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]); // bỏ BOM (có để Excel đọc đúng tiếng Việt)
    while (($row = fgetcsv($fh)) !== false) {
        $r = array_combine($head, $row);
        if ($r['split'] === 'dev') {
            $dev[] = $r;
        }
    }
    $pre = [];
    foreach ($dev as $r) {
        $d = ai_decide($docs_for($r['department_id']), $r['text'], ['method' => 'bm25', 'bm25_threshold' => 0]);
        $pre[] = ['gold' => (int) $r['gold_id'], 'rule' => $d['decided_by'] !== 'bm25', 'top' => $d['retrieval'][0] ?? null];
    }
    $best = null;
    echo "Ngưỡng  | Accuracy dev | Trả lời sai (wrong answer rate)\n";
    for ($th = 0.0; $th <= 12.0; $th += 0.25) {
        $ok = 0;
        $wrong = 0;
        foreach ($pre as $p) {
            $pred = ($p['rule'] || !$p['top'] || $p['top']['score'] < $th) ? 0 : $p['top']['id'];
            $ok += ($pred === $p['gold']);
            $wrong += ($pred !== 0 && $pred !== $p['gold']);
        }
        $acc = $ok / count($pre);
        if (fmod($th, 1.0) == 0.0) {
            printf("%6.2f  | %.3f        | %.3f\n", $th, $acc, $wrong / count($pre));
        }
        if (!$best || $acc > $best['acc'] + 1e-9) {
            $best = ['th' => $th, 'acc' => $acc, 'wrong' => $wrong / count($pre)];
        }
    }
    printf("\nNgưỡng tốt nhất trên dev: %.2f (accuracy %.3f, trả lời sai %.3f)\n", $best['th'], $best['acc'], $best['wrong']);
    file_put_contents("$root/results/bm25_threshold.json", json_encode($best, JSON_PRETTY_PRINT));
    exit(0);
}

// --- chạy ---
$run = $opt['run'] ?? ($method . '_' . date('Ymd_His'));
$out_path = "$root/results/runs/$run.jsonl";
$done = [];
if (file_exists($out_path)) {
    foreach (file($out_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $done[json_decode($line, true)['id']] = true;
    }
}
$decide_opts = [
    'method' => $method,
    'model' => $opt['model'] ?? GROQ_MODEL,
    'context' => $opt['context'] ?? 'full',
    'top_k' => (int) ($opt['k'] ?? 5),
    'prompt_version' => $opt['prompt'] ?? 'v1',
    'bm25_threshold' => isset($opt['threshold']) ? (float) $opt['threshold'] : 3.0,
];
file_put_contents("$root/results/runs/$run.meta.json", json_encode([
    'run' => $run, 'split' => $split, 'n_items' => count($items), 'options' => $decide_opts,
    'temperature' => 0, 'seed' => 42, 'started_at' => date('c'), 'php' => PHP_VERSION,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

$out = fopen($out_path, 'a');
$n = 0;
foreach ($items as $r) {
    if (isset($done[$r['id']])) {
        continue;
    }
    $docs = $docs_for($r['department_id']);
    for ($attempt = 1; $attempt <= 10; $attempt++) {
        $d = ai_decide($docs, $r['text'], $decide_opts);
        $st = $d['llm']['status'] ?? null;
        if ($st === 'rate_limited') {
            $wait = max(5, (float) ($d['llm']['retry_after'] ?? 10)) + 1;
            fwrite(STDERR, "  [{$r['id']}] 429, đợi {$wait}s (lần $attempt)\n");
            sleep((int) ceil($wait));
            continue;
        }
        break;
    }
    if (($d['llm']['status'] ?? '') === 'rate_limited') {
        // Hết lượt thử mà vẫn bị giới hạn: KHÔNG ghi kết quả dự phòng vào log (sẽ làm sai số liệu của model).
        // Bỏ qua câu này; chạy lại cùng --run sẽ thử lại.
        fwrite(STDERR, "  [{$r['id']}] vẫn bị giới hạn sau 10 lần, bỏ qua, chạy lại sau\n");
        continue;
    }
    if (($d['llm']['status'] ?? '') === 'model_unavailable') {
        fwrite(STDERR, "Model không dùng được: {$d['llm']['error']}\n");
        exit(2);
    }
    $gold = (int) $r['gold_id'];
    $rec = [
        'id' => $r['id'], 'split' => $r['split'], 'origin' => $r['origin'], 'department_id' => (int) $r['department_id'],
        'category' => $r['category'], 'ambiguous' => (int) $r['ambiguous'], 'text' => $r['text'],
        'gold' => $gold, 'pred' => $d['matched_id'], 'correct' => $d['matched_id'] === $gold,
        'decided_by' => $d['decided_by'], 'llm_status' => $d['llm']['status'] ?? null,
        'llm_matched_id' => $d['llm']['matched_id'] ?? null, 'http_code' => $d['llm']['http_code'] ?? null,
        'latency_ms' => $d['latency_ms'], 'llm_latency_ms' => $d['llm']['latency_ms'] ?? 0,
        'prompt_tokens' => $d['llm']['prompt_tokens'] ?? 0, 'completion_tokens' => $d['llm']['completion_tokens'] ?? 0,
        'candidate_ids' => $d['candidate_ids'], 'gold_in_candidates' => $gold === 0 || in_array($gold, $d['candidate_ids'], true),
        'retrieval_top3' => array_map(function ($x) { return [$x['id'], $x['score']]; }, array_slice($d['retrieval'], 0, 3)),
        'reply' => mb_substr($d['reply'], 0, 400), 'error' => $d['llm']['error'] ?? '',
    ];
    fwrite($out, json_encode($rec, JSON_UNESCAPED_UNICODE) . "\n");
    fflush($out);
    $n++;
    printf("%s %-5s gold=%-3d pred=%-3d %-16s %5dms %s\n", $r['id'], $rec['correct'] ? 'OK' : 'SAI', $gold, $d['matched_id'],
        $d['decided_by'] . ($st && $st !== 'ok' ? "($st)" : ''), $d['latency_ms'], mb_substr($r['text'], 0, 50));
}
fclose($out);
echo "Xong $run: thêm $n câu -> $out_path\n";
