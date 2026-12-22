<?php
// ============================================================
// ĐIỂM NHẬN WEBHOOK TỪ LINE - DÙNG CHUNG CHO MỌI PHÒNG BAN
// Mỗi phòng ban có 1 LINE OA riêng, phân biệt qua tham số ?dept= trên URL.
// Đặt URL này vào LINE Developers Console -> Messaging API -> Webhook URL,
// ví dụ phòng IT:      https://ten-mien-cua-ban.com/webhook.php?dept=it
// ví dụ phòng Nhân sự: https://ten-mien-cua-ban.com/webhook.php?dept=hr
// (giá trị "dept" lấy từ cột "slug" trong bảng departments, quản lý ở trang departments.php)
// ============================================================

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$slug = $_GET['dept'] ?? '';
$department = get_department_by_slug($mysqli, $slug);

if (!$department) {
    http_response_code(404);
    echo 'Unknown department';
    exit;
}

$body = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '';

// Kiểm tra chữ ký bằng Channel Secret CỦA ĐÚNG PHÒNG BAN này, để chắc chắn dữ liệu thật sự do LINE gửi tới
if (!verify_line_signature($body, $signature, $department['line_channel_secret'])) {
    http_response_code(400);
    echo 'Invalid signature';
    exit;
}

$data = json_decode($body, true);

foreach (($data['events'] ?? []) as $event) {
    if ($event['type'] !== 'message') {
        continue; // bỏ qua các sự kiện khác (follow, unfollow, join...)
    }

    $line_user_id = $event['source']['userId'] ?? null;
    $reply_token = $event['replyToken'] ?? null;

    if (!$line_user_id || !$reply_token) {
        continue;
    }

    if ($event['message']['type'] === 'text') {
        $text = $event['message']['text'];
    } else {
        // Khách gửi ảnh, sticker, file... -> vẫn tạo/ghi nhận ticket, không có nội dung chữ
        $text = '[Khách đã gửi ' . $event['message']['type'] . ']';
    }

    handle_incoming_customer_message($mysqli, $department, 'line', $line_user_id, $text, $reply_token);
}

http_response_code(200);
echo 'OK';
