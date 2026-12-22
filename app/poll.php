<?php
// ============================================================
// API NHỎ CHO TRANG ticket.php GỌI BẰNG JAVASCRIPT (AJAX)
// Trả về tin nhắn mới + trạng thái ticket dưới dạng JSON, để trang
// ticket.php có thể tự cập nhật mà không cần bấm F5.
// ============================================================

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

$ticket_id = (int) ($_GET['ticket_id'] ?? 0);
$after_id = (int) ($_GET['after_id'] ?? 0);

$stmt = $mysqli->prepare("SELECT t.*, s.name AS staff_name FROM tickets t LEFT JOIN staff s ON s.id = t.assigned_to WHERE t.id = ?");
$stmt->bind_param('i', $ticket_id);
$stmt->execute();
$ticket = $stmt->get_result()->fetch_assoc();

if (!$ticket) {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);
    exit;
}

// Không cho xem trộm ticket của phòng ban khác
if (!is_admin() && (int) $ticket['department_id'] !== (int) $_SESSION['department_id']) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

$stmt = $mysqli->prepare(
    "SELECT id, sender, message, created_at FROM ticket_messages WHERE ticket_id = ? AND id > ? ORDER BY id ASC"
);
$stmt->bind_param('ii', $ticket_id, $after_id);
$stmt->execute();
$messages = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

echo json_encode([
    'status' => $ticket['status'],
    'assigned_to' => $ticket['assigned_to'],
    'messages' => $messages,
]);
