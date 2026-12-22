<?php
// Thí nghiệm KHÔNG gọi API (chạy bao nhiêu lần cũng được):
//  1. Recall@K của BM25: tài liệu đúng có nằm trong K ứng viên đưa cho LLM không (chế độ topk)
//  2. Mô phỏng cache: tỉ lệ tin nhắn trùng lặp (sau chuẩn hóa) trong dữ liệu thật -> số lượt LLM tiết kiệm được
// Chạy: php eval/offline_experiments.php  -> results/offline_experiments.json
require __DIR__ . '/../app/config.php';
require __DIR__ . '/../app/includes/functions.php';
$root = dirname(__DIR__);
$kb = json_decode(file_get_contents("$root/data/knowledge_base.json"), true)['documents'];
$docs_for = function ($dept) use ($kb) {
    return array_values(array_filter($kb, function ($d) use ($dept) {
        return $d['department_id'] === null || (int) $d['department_id'] === (int) $dept;
    }));
};
$fh = fopen("$root/data/eval_set.csv", 'r');
$head = fgetcsv($fh);
$head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]); // bỏ BOM (có để Excel đọc đúng tiếng Việt)
$items = [];
while (($row = fgetcsv($fh)) !== false) {
    $items[] = array_combine($head, $row);
}
$out = ['recall_at_k' => [], 'docs_per_department' => []];
foreach ([1, 2, 3, 5, 8, 10] as $k) {
    foreach (['dev', 'test', 'all'] as $split) {
        $hit = 0;
        $n = 0;
        foreach ($items as $r) {
            if ((int) $r['gold_id'] === 0 || ($split !== 'all' && $r['split'] !== $split)) {
                continue;
            }
            $ranked = bm25_rank($docs_for($r['department_id']), $r['text']);
            $ids = array_map(function ($x) { return (int) $x['doc']['id']; }, array_slice($ranked, 0, $k));
            if ((int) $r['gold_id'] === 301) {
                $ids[] = 301; // chế độ topk luôn kèm tài liệu Lời chào
            }
            $hit += in_array((int) $r['gold_id'], $ids, true);
            $n++;
        }
        $out['recall_at_k'][$split][$k] = round($hit / $n, 4);
    }
}
foreach ([1, 2] as $d) {
    $out['docs_per_department'][$d] = count($docs_for($d));
}
// Cache: dữ liệu thật có n_occurrences = số lần câu đó (sau chuẩn hóa) xuất hiện trong 169 tin nhắn đầu
$total = 0;
$unique = 0;
foreach ($items as $r) {
    if ($r['origin'] === 'real_pilot') {
        $total += (int) $r['n_occurrences'];
        $unique++;
    }
}
$out['cache'] = ['real_first_messages' => $total, 'unique_after_normalization' => $unique,
                 'hit_rate_upper_bound' => round(1 - $unique / $total, 4)];
file_put_contents("$root/results/offline_experiments.json", json_encode($out, JSON_PRETTY_PRINT));
echo json_encode($out, JSON_PRETTY_PRINT), "\n";
