<?php
// Dùng chung cho các API: nạp cấu hình, kiểm tra quyền gọi, trả JSON
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';

function api_json($data, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Có API_TOKEN thì bắt buộc header X-Api-Token; không có thì chỉ cho gọi từ chính máy chủ (demo local)
function api_require_auth()
{
    if (API_TOKEN !== '') {
        if (!hash_equals(API_TOKEN, $_SERVER['HTTP_X_API_TOKEN'] ?? '')) {
            api_json(['error' => 'unauthorized'], 401);
        }
        return;
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $is_local = in_array($ip, ['127.0.0.1', '::1'], true);
    // Trong Docker, trình duyệt trên máy host đi vào qua gateway mạng nội bộ (172.x) -> cho phép khi API_ALLOW_PRIVATE=1
    $is_private = API_ALLOW_PRIVATE && filter_var($ip, FILTER_VALIDATE_IP) && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE);
    if (!$is_local && !$is_private) {
        api_json(['error' => 'API chỉ mở cho localhost khi chưa đặt API_TOKEN'], 403);
    }
}

function api_input()
{
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    return is_array($json) ? $json : $_POST;
}
