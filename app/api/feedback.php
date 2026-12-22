<?php
// POST /api/feedback.php {"log_id": 12, "helpful": 1|0}  -> lưu đánh giá của người dùng vào ai_logs.feedback
require __DIR__ . '/_common.php';
api_require_auth();
$in = api_input();
$id = (int) ($in['log_id'] ?? 0);
$helpful = (int) (!empty($in['helpful']));
$stmt = $mysqli->prepare("UPDATE ai_logs SET feedback = ? WHERE id = ?");
$stmt->bind_param('ii', $helpful, $id);
$stmt->execute();
api_json(['ok' => $stmt->affected_rows === 1]);
