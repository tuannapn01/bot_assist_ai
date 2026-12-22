<?php
// ============================================================
// PIPELINE AI CỦA BOT (bản cho bài nộp AI Engineer)
//
//   tin nhắn ──► [1] Luật chặn trước ──► [2] Lọc ngữ cảnh ──► [3] LLM chọn tài liệu ──► [4] Kiểm tra ──► trả lời / chuyển người
//                 (tin không phải chữ,     (full: mọi tài liệu    (Groq, temperature 0,     (ID phải nằm trong
//                  đòi gặp người thật)      topk: BM25 top-K)      seed 42, ép JSON)         danh sách đã gửi)
//                                                        │ lỗi API / timeout / model bị gỡ
//                                                        └──► [5] Dự phòng: so khớp từ khóa
//
// Mọi bước đều trả về kết quả có cấu trúc (decided_by, llm_status, latency, token) để ghi vào
// bảng ai_logs, phục vụ đánh giá (eval/run_eval.php) và giám sát (ai_monitor.php).
// File này không phụ thuộc database: nhận danh sách tài liệu dạng mảng, nên dùng được cho
// webhook LINE/Zalo, API /api/match.php và script đánh giá offline.
// ============================================================

// ---------------------------------------------------
// 1. XỬ LÝ CHỮ TIẾNG VIỆT
// ---------------------------------------------------

// Bỏ dấu tiếng Việt + chữ thường: "Mật khẩu" -> "mat khau". Người dùng hay gõ không dấu.
function vi_fold($text)
{
    static $map = null;
    if ($map === null) {
        $groups = [
            'a' => 'àáạảãâầấậẩẫăằắặẳẵ', 'e' => 'èéẹẻẽêềếệểễ', 'i' => 'ìíịỉĩ',
            'o' => 'òóọỏõôồốộổỗơờớợởỡ', 'u' => 'ùúụủũưừứựửữ', 'y' => 'ỳýỵỷỹ', 'd' => 'đ',
        ];
        $map = [];
        foreach ($groups as $plain => $chars) {
            foreach (preg_split('//u', $chars, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
                $map[$ch] = $plain;
            }
        }
    }
    $text = mb_strtolower($text, 'UTF-8');
    if (class_exists('Normalizer')) {
        $text = Normalizer::normalize($text, Normalizer::FORM_C);
    }
    return strtr($text, $map);
}

// Từ dừng: hư từ xuất hiện ở hầu hết tin nhắn, không mang chủ đề
function vi_stopwords()
{
    static $stop = null;
    if ($stop === null) {
        $stop = array_flip(explode(' ',
            'toi minh ban anh chi em a ah nhe nha nhi voi giup cho hoi ve muon can la thi ma va de da dang ' .
            'duoc khong co bi cua cac nhung mot nay do kia roi oi vay the nao gi sao xin vui long ho tro ' .
            'it hr phong ạ the duoc'));
    }
    return $stop;
}

// Tách token: âm tiết không dấu (bỏ từ dừng) + cặp âm tiết liền nhau (bigram).
// Tiếng Việt là ngôn ngữ đơn lập, "mat khau" mang nghĩa còn "mat" / "khau" đứng riêng thì không,
// nên bigram giúp BM25 bắt cụm từ tốt hơn mà không cần thư viện tách từ.
function vi_tokens($text)
{
    $syll = preg_split('/[^a-z0-9]+/', vi_fold($text), -1, PREG_SPLIT_NO_EMPTY);
    $stop = vi_stopwords();
    $tokens = [];
    foreach ($syll as $i => $s) {
        if (!isset($stop[$s]) && strlen($s) > 1) {
            $tokens[] = $s;
        }
        if ($i > 0) {
            $tokens[] = $syll[$i - 1] . '_' . $s;
        }
    }
    return $tokens;
}

// ---------------------------------------------------
// 2. BM25: xếp hạng tài liệu theo độ liên quan (mô hình truy xuất cổ điển, không cần huấn luyện)
// ---------------------------------------------------

// Văn bản đại diện cho 1 tài liệu: tiêu đề và từ khóa được lặp 2 lần để có trọng số cao hơn phần nội dung
function bm25_doc_text($doc)
{
    return $doc['title'] . ' ' . $doc['title'] . ' ' . $doc['keywords'] . ' ' . $doc['keywords'] . ' ' . $doc['answer_content'];
}

// Trả về mảng [['doc' => ..., 'score' => float, 'terms' => [token khớp]], ...] sắp xếp giảm dần
function bm25_rank($documents, $query, $k1 = 1.5, $b = 0.75)
{
    $q = array_unique(vi_tokens($query));
    if (empty($documents) || empty($q)) {
        return array_map(function ($d) { return ['doc' => $d, 'score' => 0.0, 'terms' => []]; }, $documents);
    }
    $tf = [];
    $len = [];
    $df = [];
    foreach ($documents as $i => $doc) {
        $toks = vi_tokens(bm25_doc_text($doc));
        $len[$i] = count($toks);
        $tf[$i] = array_count_values($toks);
        foreach (array_keys($tf[$i]) as $t) {
            $df[$t] = ($df[$t] ?? 0) + 1;
        }
    }
    $n = count($documents);
    $avg = array_sum($len) / max(1, $n);
    $ranked = [];
    foreach ($documents as $i => $doc) {
        $score = 0.0;
        $terms = [];
        foreach ($q as $t) {
            if (empty($tf[$i][$t])) {
                continue;
            }
            $idf = log(1 + ($n - $df[$t] + 0.5) / ($df[$t] + 0.5));
            $f = $tf[$i][$t];
            $score += $idf * ($f * ($k1 + 1)) / ($f + $k1 * (1 - $b + $b * $len[$i] / $avg));
            $terms[] = $t;
        }
        $ranked[] = ['doc' => $doc, 'score' => round($score, 4), 'terms' => $terms];
    }
    usort($ranked, function ($a, $b) { return $b['score'] <=> $a['score']; });
    return $ranked;
}

// Baseline "mô hình cổ điển": chọn tài liệu có BM25 cao nhất nếu vượt ngưỡng, không thì chuyển người.
// Ngưỡng được chọn trên tập dev (eval/run_eval.php --method=bm25 --tune).
function bm25_classify($documents, $text, $threshold)
{
    $ranked = bm25_rank($documents, $text);
    $top = $ranked[0] ?? null;
    if ($top && $top['score'] >= $threshold) {
        return $top['doc'];
    }
    return null;
}

// ---------------------------------------------------
// 3. GỌI LLM ĐỂ CHỌN TÀI LIỆU
// ---------------------------------------------------

// Prompt v1 = prompt đang chạy thật (build_match_prompt trong functions.php).
// Prompt v2 = sửa từ phân tích lỗi trên tập dev (docs/REPORT.md mục 4-5). Trên dev, mọi lỗi của LLM
// với v1 đều là "chuyển người thừa": v1 bắt trả 0 cho MỌI câu chung chung kiểu "máy tính bị lỗi",
// mâu thuẫn với việc kho có sẵn tài liệu quy trình tiếp nhận cho đúng loại yêu cầu đó
// ("Báo hỏng và sửa chữa thiết bị"), và v1 không nói gì về câu chỉ chào hỏi.
// v2 chỉ thay phần quy tắc chọn; danh sách tài liệu, định dạng JSON và nguyên tắc chống bịa giữ nguyên.
function ai_build_prompt($documents, $text, $version = 'v1')
{
    if ($version !== 'v2') {
        return build_match_prompt($documents, $text);
    }
    $list_text = '';
    foreach ($documents as $doc) {
        $list_text .= "ID {$doc['id']}: {$doc['title']}\nNội dung trả lời: {$doc['answer_content']}\n\n";
    }
    return "Bạn là trợ lý hỗ trợ nội bộ. Dưới đây là danh sách câu trả lời có sẵn (đã được công ty duyệt):\n\n"
        . $list_text
        . "Tin nhắn của người dùng: \"$text\"\n\n"
        . "Nhiệm vụ: chọn ĐÚNG 1 câu trả lời phù hợp, hoặc trả 0 để chuyển cho nhân viên.\n"
        . "Chọn tài liệu khi:\n"
        . "- Tin nhắn nêu một vấn đề mà tài liệu trả lời được, kể cả viết sai chính tả, không dấu, viết tắt, rất ngắn (ví dụ chỉ ghi \"mật khẩu\").\n"
        . "- Tin nhắn báo một loại sự cố chung (máy hỏng, thiết bị hư, màn hình lỗi...) VÀ danh sách có tài liệu là quy trình tiếp nhận chung cho loại sự cố đó: chọn tài liệu quy trình đó.\n"
        . "- Tin nhắn CHỈ chào hỏi hoặc tự giới thiệu, không kèm yêu cầu: chọn tài liệu Lời chào nếu có.\n"
        . "Trả 0 khi:\n"
        . "- Chưa xác định được chủ đề (\"tôi cần hỗ trợ gấp\", \"giúp tôi việc này\"), hoặc tin nối tiếp không có ngữ cảnh (\"vẫn không được\").\n"
        . "- Chủ đề không có trong danh sách (kể cả việc của phòng ban khác): KHÔNG chọn tài liệu chỉ gần giống.\n"
        . "- Phân vân giữa hai tài liệu khác chủ đề: thà chuyển nhân viên còn hơn trả lời sai.\n"
        . "Nếu chọn tài liệu: viết lại nội dung tài liệu đó cho tự nhiên trong \"reply\", CHỈ dựa trên nội dung gốc, KHÔNG thêm thông tin mới.\n\n"
        . "Chỉ trả về đúng 1 JSON: {\"matched_id\": <số>, \"reply\": \"<chuỗi>\"} - không viết gì khác ngoài JSON này.";
}

// Kết quả luôn có 'status': ok | http_error | model_unavailable | rate_limited | timeout | invalid_json | invalid_id | disabled
// Bản cũ gộp mọi lỗi thành "không khớp", nên khi Groq gỡ model Llama (HTTP 404) bot im lặng
// rơi về so khớp từ khóa mà không ai biết. Tách status là để giám sát phát hiện được việc này.
function llm_select_document($documents, $text, $opts = [])
{
    $model = $opts['model'] ?? GROQ_MODEL;
    $prompt_version = $opts['prompt_version'] ?? AI_PROMPT_VERSION;
    $res = ['status' => 'disabled', 'matched_id' => 0, 'reply' => '', 'model' => $model,
            'latency_ms' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'http_code' => 0, 'error' => ''];

    if (AI_PROVIDER !== 'groq' || GROQ_API_KEY === '' || empty($documents)) {
        return $res;
    }

    $payload = [
        'model' => $model,
        'messages' => [['role' => 'user', 'content' => ai_build_prompt($documents, $text, $prompt_version)]],
        'temperature' => 0,
        'seed' => 42,
        'response_format' => ['type' => 'json_object'],
        'max_completion_tokens' => 1024,
    ];
    if (strpos($model, 'gpt-oss') !== false) {
        $payload['reasoning_effort'] = 'low'; // model suy luận: giới hạn token suy nghĩ để giảm độ trễ và chi phí
    }

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => (int) AI_TIMEOUT_SECONDS,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . GROQ_API_KEY],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);
    $t0 = microtime(true);
    $raw = curl_exec($ch);
    $res['latency_ms'] = (int) round((microtime(true) - $t0) * 1000);
    $res['http_code'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $header_size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $curl_err = curl_errno($ch);
    curl_close($ch);

    if ($raw === false) {
        $res['status'] = ($curl_err === CURLE_OPERATION_TIMEDOUT) ? 'timeout' : 'http_error';
        $res['error'] = 'curl error ' . $curl_err;
        return $res;
    }
    $headers = substr($raw, 0, $header_size);
    $body = substr($raw, $header_size);
    if ($res['http_code'] !== 200) {
        $res['status'] = $res['http_code'] === 429 ? 'rate_limited'
            : (in_array($res['http_code'], [400, 404], true) && stripos($body, 'model') !== false ? 'model_unavailable' : 'http_error');
        $res['error'] = mb_substr(json_decode($body, true)['error']['message'] ?? $body, 0, 250);
        if (preg_match('/^retry-after:\s*([\d.]+)/mi', $headers, $m)) {
            $res['retry_after'] = (float) $m[1];
        }
        return $res;
    }

    $data = json_decode($body, true);
    $res['prompt_tokens'] = (int) ($data['usage']['prompt_tokens'] ?? 0);
    $res['completion_tokens'] = (int) ($data['usage']['completion_tokens'] ?? 0);
    $result = json_decode($data['choices'][0]['message']['content'] ?? '', true);
    if (!is_array($result) || !array_key_exists('matched_id', $result)) {
        $res['status'] = 'invalid_json';
        return $res;
    }
    $matched_id = (int) $result['matched_id'];
    if ($matched_id !== 0) {
        $valid = false;
        foreach ($documents as $doc) {
            if ((int) $doc['id'] === $matched_id) {
                $valid = true;
                break;
            }
        }
        if (!$valid) {
            // AI trả ID không có trong danh sách đã gửi -> coi như ảo giác, không dùng
            $res['status'] = 'invalid_id';
            $res['error'] = "matched_id $matched_id không có trong danh sách";
            return $res;
        }
    }
    $res['status'] = 'ok';
    $res['matched_id'] = $matched_id;
    $res['reply'] = trim((string) ($result['reply'] ?? ''));
    return $res;
}

// ---------------------------------------------------
// 4. PIPELINE ĐẦY ĐỦ
// ---------------------------------------------------

// $opts: method ('pipeline' | 'keyword' | 'bm25'), model, context ('full' | 'topk'), top_k,
//        prompt_version, bm25_threshold
// Trả về: matched_id (0 = chuyển người), reply, decided_by, llm (kết quả llm_select_document),
//         candidate_ids, retrieval (top 5 BM25 kèm điểm và từ khớp - dùng để giải thích), latency_ms
function ai_decide($documents, $text, $opts = [])
{
    $t0 = microtime(true);
    $method = $opts['method'] ?? 'pipeline';
    $context = $opts['context'] ?? AI_CONTEXT_MODE;
    $top_k = (int) ($opts['top_k'] ?? AI_TOP_K);
    $out = ['matched_id' => 0, 'reply' => '', 'decided_by' => '', 'llm' => null,
            'candidate_ids' => [], 'retrieval' => [], 'context' => $context, 'latency_ms' => 0];

    $ranked = bm25_rank($documents, $text);
    foreach (array_slice($ranked, 0, 5) as $r) {
        $out['retrieval'][] = ['id' => (int) $r['doc']['id'], 'title' => $r['doc']['title'], 'score' => $r['score'], 'terms' => $r['terms']];
    }
    $finish = function ($doc, $by) use (&$out, $t0) {
        $out['decided_by'] = $by;
        if ($doc) {
            $out['matched_id'] = (int) $doc['id'];
            if ($out['reply'] === '') {
                $out['reply'] = $doc['answer_content'];
            }
        }
        $out['latency_ms'] = (int) round((microtime(true) - $t0) * 1000);
        return $out;
    };

    // [1] Luật chặn trước (giống hệ thống đang chạy)
    if (trim($text) === '' || strpos($text, '[Khách đã gửi ') === 0) {
        return $finish(null, 'rule_non_text');
    }
    if (is_customer_requesting_human($text)) {
        return $finish(null, 'rule_human');
    }
    if (empty($documents)) {
        return $finish(null, 'no_documents');
    }

    if ($method === 'keyword') {
        return $finish(match_document_by_keywords($documents, $text), 'keyword');
    }
    if ($method === 'bm25') {
        return $finish(bm25_classify($documents, $text, (float) ($opts['bm25_threshold'] ?? 3.0)), 'bm25');
    }

    // [2] Lọc ngữ cảnh
    $candidates = $documents;
    if ($context === 'topk') {
        $candidates = array_map(function ($r) { return $r['doc']; }, array_slice($ranked, 0, $top_k));
        // Lời chào dùng chung luôn được đưa vào để LLM không phải chọn tài liệu khác cho câu chỉ chào hỏi
        foreach ($documents as $d) {
            if ($d['department_id'] === null && stripos($d['title'], 'chào') !== false
                && !in_array((int) $d['id'], array_map(function ($c) { return (int) $c['id']; }, $candidates), true)) {
                $candidates[] = $d;
            }
        }
    }
    $out['candidate_ids'] = array_map(function ($d) { return (int) $d['id']; }, $candidates);

    // [3] + [4] LLM chọn và kiểm tra
    $llm = llm_select_document($candidates, $text, $opts);
    $out['llm'] = $llm;
    if ($llm['status'] === 'ok') {
        if ($llm['matched_id'] === 0) {
            return $finish(null, 'llm');
        }
        foreach ($candidates as $d) {
            if ((int) $d['id'] === $llm['matched_id']) {
                $out['reply'] = $llm['reply'];
                return $finish($d, 'llm');
            }
        }
    }

    // [5] Dự phòng khi LLM lỗi: so khớp từ khóa trên toàn bộ tài liệu
    return $finish(match_document_by_keywords($documents, $text), 'keyword_fallback');
}

// ---------------------------------------------------
// 5. NHẬT KÝ CHO GIÁM SÁT
// ---------------------------------------------------

// Che thông tin cá nhân trước khi lưu log: số điện thoại, email, URL, IP, dãy số dài
function mask_pii($text)
{
    $t = preg_replace('~https?://\S+~u', '[URL]', $text);
    $t = preg_replace('/\b\d{1,3}(\.\d{1,3}){3}\b/', '[IP]', $t);
    $t = preg_replace('/\S+@\S+/', '[EMAIL]', $t);
    $t = preg_replace('/\b0\d{9,10}\b/', '[SĐT]', $t);
    $t = preg_replace('/\b\d{6,}\b/', '[SỐ]', $t);
    return mb_substr($t, 0, 500);
}

function ai_log($mysqli, $decision, $meta = [])
{
    if (!AI_LOGGING || !$mysqli) {
        return 0;
    }
    $llm = $decision['llm'] ?? [];
    $stmt = $mysqli->prepare(
        "INSERT INTO ai_logs (source, department_id, ticket_id, message_masked, context_mode, candidate_ids,
            model, decided_by, matched_document_id, llm_status, http_code, error_message,
            latency_ms, llm_latency_ms, prompt_tokens, completion_tokens, top_retrieval_score)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        return 0; // bảng chưa có thì bỏ qua, không làm hỏng luồng trả lời
    }
    $source = $meta['source'] ?? 'line';
    $department_id = $meta['department_id'] ?? null;
    $ticket_id = $meta['ticket_id'] ?? null;
    $message = mask_pii($meta['text'] ?? '');
    $context = $decision['context'];
    $candidates = implode(',', $decision['candidate_ids']);
    $model = $llm['model'] ?? '';
    $decided_by = $decision['decided_by'];
    $matched = $decision['matched_id'] ?: null;
    $status = $llm['status'] ?? 'skipped';
    $http = (int) ($llm['http_code'] ?? 0);
    $error = mb_substr($llm['error'] ?? '', 0, 250);
    $latency = (int) $decision['latency_ms'];
    $llm_latency = (int) ($llm['latency_ms'] ?? 0);
    $pt = (int) ($llm['prompt_tokens'] ?? 0);
    $ct = (int) ($llm['completion_tokens'] ?? 0);
    $top_score = (float) ($decision['retrieval'][0]['score'] ?? 0);
    $stmt->bind_param('siisssssisisiiiid', $source, $department_id, $ticket_id, $message, $context, $candidates,
        $model, $decided_by, $matched, $status, $http, $error, $latency, $llm_latency, $pt, $ct, $top_score);
    $stmt->execute();
    return (int) $mysqli->insert_id;
}
