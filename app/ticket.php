<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$ticket_id = (int) ($_GET['id'] ?? 0);

$stmt = $mysqli->prepare(
    "SELECT t.*, s.name AS staff_name, d.name AS department_name FROM tickets t
     LEFT JOIN staff s ON s.id = t.assigned_to
     JOIN departments d ON d.id = t.department_id
     WHERE t.id = ?"
);
$stmt->bind_param('i', $ticket_id);
$stmt->execute();
$ticket = $stmt->get_result()->fetch_assoc();

if (!$ticket) {
    die('Không tìm thấy yêu cầu này.');
}

// Nhân sự thường chỉ được xem ticket của đúng phòng ban mình, admin xem được tất cả
if (!is_admin() && (int) $ticket['department_id'] !== (int) $_SESSION['department_id']) {
    die('Yêu cầu này không thuộc phòng ban của bạn.');
}

$stmt = $mysqli->prepare("SELECT * FROM ticket_messages WHERE ticket_id = ? ORDER BY id ASC");
$stmt->bind_param('i', $ticket_id);
$stmt->execute();
$messages = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Danh sách nhân sự đang hoạt động TRONG CÙNG PHÒNG BAN với ticket, để gán tay
$stmt = $mysqli->prepare("SELECT id, name FROM staff WHERE is_active = 1 AND department_id = ? ORDER BY name ASC");
$stmt->bind_param('i', $ticket['department_id']);
$stmt->execute();
$staff_list = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

require __DIR__ . '/includes/header.php';
?>

<h2>Yêu cầu #<?= $ticket['id'] ?></h2>

<div class="ticket-info">
    <p><strong>Phòng ban:</strong> <?= h($ticket['department_name']) ?></p>
    <p><strong>Khách hàng:</strong> <?= h($ticket['customer_name']) ?></p>
    <p><strong>Trạng thái:</strong> <span class="status status-<?= h($ticket['status']) ?>"><?= h(status_label($ticket['status'])) ?></span></p>
    <p><strong>Người xử lý:</strong>
        <?php if ($ticket['assignment_type'] === 'bot'): ?>
            Bot tự động trả lời
        <?php else: ?>
            <?= h($ticket['staff_name'] ?? 'Chưa gán') ?>
        <?php endif; ?>
    </p>
    <p><strong>Thời gian tạo:</strong> <?= h($ticket['created_at']) ?></p>
</div>

<div class="conversation">
<?php foreach ($messages as $m): ?>
    <div class="msg msg-<?= h($m['sender']) ?>">
        <span class="msg-sender"><?= ['customer' => 'Khách hàng', 'staff' => 'Nhân sự', 'bot' => 'Bot tự động'][$m['sender']] ?? $m['sender'] ?></span>
        <div class="msg-text"><?= nl2br(h($m['message'])) ?></div>
        <span class="msg-time"><?= h($m['created_at']) ?></span>
    </div>
<?php endforeach; ?>
</div>

<div class="actions-box">

    <?php if ($ticket['assigned_to'] === null && $ticket['status'] !== 'done'): ?>
        <form method="post" action="ticket_action.php">
            <input type="hidden" name="action" value="claim">
            <input type="hidden" name="ticket_id" value="<?= $ticket['id'] ?>">
            <button type="submit" class="btn btn-primary">Nhận việc này</button>
        </form>
    <?php endif; ?>

    <?php if ($ticket['assigned_to'] == current_staff_id() && $ticket['status'] !== 'done'): ?>
        <form method="post" action="ticket_action.php" class="reply-form">
            <input type="hidden" name="action" value="reply">
            <input type="hidden" name="ticket_id" value="<?= $ticket['id'] ?>">
            <textarea name="message" placeholder="Nhập nội dung trả lời khách..." required></textarea>
            <button type="submit" class="btn btn-primary">Gửi trả lời</button>
        </form>

        <form method="post" action="ticket_action.php" style="display:inline">
            <input type="hidden" name="action" value="set_status">
            <input type="hidden" name="ticket_id" value="<?= $ticket['id'] ?>">
            <input type="hidden" name="status" value="in_progress">
            <button type="submit" class="btn btn-gray">Đánh dấu Đang xử lý</button>
        </form>

        <form method="post" action="ticket_action.php" style="display:inline">
            <input type="hidden" name="action" value="set_status">
            <input type="hidden" name="ticket_id" value="<?= $ticket['id'] ?>">
            <input type="hidden" name="status" value="done">
            <button type="submit" class="btn btn-green">Đánh dấu Hoàn tất</button>
        </form>

        <form method="post" action="ticket_action.php" style="display:inline">
            <input type="hidden" name="action" value="release">
            <input type="hidden" name="ticket_id" value="<?= $ticket['id'] ?>">
            <button type="submit" class="btn btn-gray">Trả về hàng chờ</button>
        </form>
    <?php endif; ?>

    <?php if (can_manage_department()): ?>
        <form method="post" action="ticket_action.php" class="assign-form">
            <input type="hidden" name="action" value="manual_assign">
            <input type="hidden" name="ticket_id" value="<?= $ticket['id'] ?>">
            <select name="staff_id" required>
                <option value="">-- Gán cho nhân sự khác --</option>
                <?php foreach ($staff_list as $s): ?>
                    <option value="<?= $s['id'] ?>"><?= h($s['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-gray">Gán tay</button>
        </form>
    <?php endif; ?>

</div>

<script>
// Tự động kiểm tra tin nhắn mới mỗi 4 giây, không cần bấm F5.
// Nếu trạng thái/người xử lý thay đổi thì tải lại cả trang để nút bấm hiện đúng.
(function () {
    var ticketId = <?= (int) $ticket['id'] ?>;
    var lastMessageId = <?= (int) ($messages ? end($messages)['id'] : 0) ?>;
    var knownStatus = <?= json_encode($ticket['status']) ?>;
    var knownAssignedTo = <?= json_encode($ticket['assigned_to']) ?>;

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function checkForUpdates() {
        fetch('poll.php?ticket_id=' + ticketId + '&after_id=' + lastMessageId)
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.error) return;

                if (data.status !== knownStatus || data.assigned_to != knownAssignedTo) {
                    location.reload();
                    return;
                }

                var box = document.querySelector('.conversation');
                data.messages.forEach(function (m) {
                    lastMessageId = m.id;
                    var div = document.createElement('div');
                    div.className = 'msg msg-' + m.sender;
                    var senderLabels = { customer: 'Khách hàng', staff: 'Nhân sự', bot: 'Bot tự động' };
                    div.innerHTML =
                        '<span class="msg-sender">' + (senderLabels[m.sender] || m.sender) + '</span>' +
                        '<div class="msg-text">' + escapeHtml(m.message).replace(/\n/g, '<br>') + '</div>' +
                        '<span class="msg-time">' + m.created_at + '</span>';
                    box.appendChild(div);
                });
            })
            .catch(function () { /* mất mạng tạm thời -> bỏ qua, thử lại lần sau */ });
    }

    setInterval(checkForUpdates, 4000);
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
