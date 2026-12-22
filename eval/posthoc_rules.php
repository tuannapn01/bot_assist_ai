<?php
// Áp LUẬT CHẶN hiện tại (is_customer_requesting_human) lên log của một lượt chạy đã có, KHÔNG gọi lại API.
// Hợp lệ vì luật chạy TRƯỚC LLM: câu nào luật bắt thì kết quả = chuyển người, câu khác giữ nguyên.
// Kết quả ghi thành lượt mới <run>_rulefix, meta đánh dấu posthoc = true.
// LƯU Ý: luật bổ sung được rút ra từ 1 lỗi trên TẬP TEST, nên con số này lạc quan; cần đo lại trên dữ liệu mới.
// Chạy: php eval/posthoc_rules.php test_llm20b_full_v2
require __DIR__ . '/../app/config.php';
require __DIR__ . '/../app/includes/functions.php';
$run = $argv[1] ?? exit("Cần tên lượt chạy\n");
$dir = dirname(__DIR__) . '/results/runs';
$out = fopen("$dir/{$run}_rulefix.jsonl", 'w');
$changed = 0;
foreach (file("$dir/$run.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $r = json_decode($line, true);
    if ($r['decided_by'] !== 'rule_human' && is_customer_requesting_human($r['text'])) {
        $r['pred'] = 0;
        $r['decided_by'] = 'rule_human';
        $r['correct'] = $r['gold'] === 0;
        $changed++;
    }
    fwrite($out, json_encode($r, JSON_UNESCAPED_UNICODE) . "\n");
}
fclose($out);
$meta = json_decode(file_get_contents("$dir/$run.meta.json"), true);
$meta['run'] = "{$run}_rulefix";
$meta['posthoc'] = true;
$meta['note'] = 'Áp luật chặn bổ sung lên log của ' . $run . ' (không gọi lại API). Luật rút ra từ lỗi trên test: số liệu lạc quan.';
file_put_contents("$dir/{$run}_rulefix.meta.json", json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "{$run}_rulefix: luật bổ sung đổi $changed câu\n";
