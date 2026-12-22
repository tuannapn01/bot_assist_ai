<?php
// ============================================================
// ĐIỂM NHẬN WEBHOOK TỪ ZALO OA - DÙNG CHUNG CHO MỌI PHÒNG BAN
// Mỗi phòng ban có thể gắn 1 Zalo OA riêng (song song với LINE OA), phân biệt qua ?dept= trên URL.
// Đặt URL này vào developers.zalo.me -> ứng dụng của OA -> Webhook,
// ví dụ phòng IT: https://ten-mien-cua-ban.com/webhook_zalo.php?dept=it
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

// Phòng ban này chưa được mở kênh Zalo (xem dòng ZALO_DEPARTMENTS trong config.php) -> từ chối
if (!is_zalo_enabled_for_department($department['slug'])) {
    http_response_code(404);
    echo 'Zalo is not enabled for this department';
    exit;
}

$body = file_get_contents('php://input');

// Zalo (hoặc trình duyệt) gọi kiểm tra URL mà không gửi dữ liệu -> chỉ cần trả OK
if ($body === '' || $body === false) {
    http_response_code(200);
    echo 'OK';
    exit;
}

$data = json_decode($body, true);

// Kiểm tra chữ ký bằng App Secret CỦA ĐÚNG PHÒNG BAN này, để chắc chắn dữ liệu thật sự do Zalo gửi tới
$signature = $_SERVER['HTTP_X_ZEVENT_SIGNATURE'] ?? '';
$timestamp = $data['timestamp'] ?? '';
if (!verify_zalo_signature($body, $signature, $department['zalo_app_id'], $timestamp, $department['zalo_app_secret'])) {
    http_response_code(400);
    echo 'Invalid signature';
    exit;
}

$event_name = $data['event_name'] ?? '';
$zalo_user_id = $data['sender']['id'] ?? null;

if ($zalo_user_id) {
    if ($event_name === 'user_send_text') {
        $text = $data['message']['text'] ?? '';
        if ($text !== '') {
            handle_incoming_customer_message($mysqli, $department, 'zalo', $zalo_user_id, $text);
        }
    } elseif (strpos($event_name, 'user_send_') === 0) {
        // Khách gửi ảnh, sticker, file... -> vẫn tạo/ghi nhận ticket, không có nội dung chữ
        $kind = substr($event_name, strlen('user_send_'));
        handle_incoming_customer_message($mysqli, $department, 'zalo', $zalo_user_id, "[Khách đã gửi $kind]");
    }
    // Các sự kiện khác (follow, seen...) -> bỏ qua
}

http_response_code(200);
echo 'OK';
