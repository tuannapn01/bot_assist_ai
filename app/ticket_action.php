<?php
// File này không hiển thị giao diện, chỉ xử lý các form gửi lên rồi chuyển hướng lại.
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$action = $_POST['action'] ?? '';
$staff_id = current_staff_id();
$redirect = 'index.php';

if ($action === 'claim') {
    $ticket_id = (int) $_POST['ticket_id'];

    // Chỉ cho nhận nếu ticket vẫn chưa ai nhận (tránh 2 người bấm cùng lúc)
    // và ticket đó phải thuộc đúng phòng ban của mình (trừ admin xem được mọi phòng ban)
    $stmt = $mysqli->prepare("SELECT assigned_to, department_id FROM tickets WHERE id = ?");
    $stmt->bind_param('i', $ticket_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();

    $same_department = is_admin() || (int) $row['department_id'] === (int) $_SESSION['department_id'];

    if ($row && $row['assigned_to'] === null && $same_department) {
        assign_ticket($mysqli, $ticket_id, $staff_id, 'self_claim');
        $_SESSION['flash_message'] = "Bạn đã nhận yêu cầu #$ticket_id.";
    } elseif ($row && !$same_department) {
        $_SESSION['flash_message'] = 'Yêu cầu này không thuộc phòng ban của bạn.';
    } else {
        $_SESSION['flash_message'] = 'Yêu cầu này đã có người nhận trước.';
    }
    $redirect = "ticket.php?id=$ticket_id";

} elseif ($action === 'release') {
    $ticket_id = (int) $_POST['ticket_id'];
    release_ticket($mysqli, $ticket_id, $staff_id);
    $_SESSION['flash_message'] = "Đã trả yêu cầu #$ticket_id về hàng chờ.";
    $redirect = 'index.php';

} elseif ($action === 'manual_assign') {
    require_dept_manager();
    $ticket_id = (int) $_POST['ticket_id'];
    $target_staff_id = (int) $_POST['staff_id'];

    // Quản trị phòng ban chỉ được gán tay ticket của ĐÚNG phòng ban mình
    $stmt = $mysqli->prepare("SELECT department_id FROM tickets WHERE id = ?");
    $stmt->bind_param('i', $ticket_id);
    $stmt->execute();
    $target_ticket = $stmt->get_result()->fetch_assoc();

    if (!$target_ticket || (!is_admin() && (int) $target_ticket['department_id'] !== (int) $_SESSION['department_id'])) {
        die('Bạn không có quyền thao tác trên yêu cầu này.');
    }

    assign_ticket($mysqli, $ticket_id, $target_staff_id, 'manual');
    $_SESSION['flash_message'] = "Đã gán yêu cầu #$ticket_id.";
    $redirect = "ticket.php?id=$ticket_id";

} elseif ($action === 'set_status') {
    $ticket_id = (int) $_POST['ticket_id'];
    $status = $_POST['status'];
    $allowed = ['assigned', 'in_progress', 'done', 'cancelled'];
    if (in_array($status, $allowed, true)) {
        update_ticket_status($mysqli, $ticket_id, $staff_id, $status);
        $_SESSION['flash_message'] = "Đã cập nhật trạng thái yêu cầu #$ticket_id.";

        // Khi đánh dấu Hoàn tất, tự động báo cho khách hàng (qua đúng kênh LINE/Zalo) biết vấn đề đã được xử lý
        if ($status === 'done') {
            $stmt = $mysqli->prepare("SELECT line_user_id, source, department_id FROM tickets WHERE id = ?");
            $stmt->bind_param('i', $ticket_id);
            $stmt->execute();
            $ticket = $stmt->get_result()->fetch_assoc();

            if ($ticket) {
                $department = get_department_by_id($mysqli, $ticket['department_id']);
                $notify_text = 'Vấn đề của bạn đã được xử lý. Cảm ơn bạn đã liên hệ!';
                save_message($mysqli, $ticket_id, 'bot', $notify_text);
                push_message_to_customer($mysqli, $department, $ticket, $notify_text);
            }
        }
    }
    $redirect = "ticket.php?id=$ticket_id";

} elseif ($action === 'reply') {
    $ticket_id = (int) $_POST['ticket_id'];
    $message = trim($_POST['message'] ?? '');

    if ($message !== '') {
        $stmt = $mysqli->prepare("SELECT line_user_id, source, department_id FROM tickets WHERE id = ?");
        $stmt->bind_param('i', $ticket_id);
        $stmt->execute();
        $ticket = $stmt->get_result()->fetch_assoc();

        if ($ticket) {
            $department = get_department_by_id($mysqli, $ticket['department_id']);
            save_message($mysqli, $ticket_id, 'staff', $message);
            push_message_to_customer($mysqli, $department, $ticket, $message);
            log_action($mysqli, $ticket_id, $staff_id, 'replied', 'Nhân sự trả lời khách qua ' . strtoupper($ticket['source'] ?? 'line'));
        }
    }
    $redirect = "ticket.php?id=$ticket_id";

} elseif ($action === 'toggle_availability') {
    $new_value = empty($_SESSION['is_available']) ? 1 : 0;
    $stmt = $mysqli->prepare("UPDATE staff SET is_available = ? WHERE id = ?");
    $stmt->bind_param('ii', $new_value, $staff_id);
    $stmt->execute();
    $_SESSION['is_available'] = (bool) $new_value;
    $redirect = $_SERVER['HTTP_REFERER'] ?? 'index.php';
}

header('Location: ' . $redirect);
exit;
