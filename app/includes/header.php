<?php
// Header dùng chung cho các trang trong dashboard (đã đăng nhập).
// Trang manual.php (Tìm kiếm Tài liệu Công ty) là trang CÔNG KHAI, không cần đăng nhập - trang đó
// đặt biến $public_page = true TRƯỚC KHI include file này để bỏ qua bước kiểm tra đăng nhập ở dưới.
// Mọi trang khác include file này như cũ thì vẫn bắt buộc đăng nhập bình thường.
if (empty($public_page)) {
    require_login();
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>LINE Assistant</title>
<link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/../assets/style.css') ?>">
</head>
<body>
<div class="topbar">
    <div class="topbar-left">
        <strong>LINE Assistant</strong>
        <a href="index.php">Request List</a>
        <a href="manual.php">Document Search</a>
        <a href="demo.php">Bot Demo</a>
        <?php if (can_manage_department()): ?>
            <a href="staff.php">Users</a>
            <a href="departments.php">Departments</a>
            <a href="documents.php">Document / Bot</a>
            <a href="quality_manual_admin.php">Company Documents</a>
            <a href="reports.php">Performance Report</a>
            <a href="ai_monitor.php">AI Monitor</a>
        <?php endif; ?>
    </div>
    <?php if (empty($hide_topbar_search)): ?>
        <div class="topbar-search">
            <form method="get" action="manual.php">
                <input type="text" name="q" placeholder="🔍 Tìm quy trình / tài liệu">
                <button type="submit">Search</button>
            </form>
        </div>
    <?php endif; ?>
    <div class="topbar-right">
        <?php if (!empty($_SESSION['staff_id'])): ?>
            <span>Welcome, <?= h($_SESSION['staff_name']) ?></span>

            <form method="post" action="ticket_action.php" style="display:inline">
                <input type="hidden" name="action" value="toggle_availability">
                <?php if (!empty($_SESSION['is_available'])): ?>
                    <button type="submit" class="btn btn-small btn-green">Available</button>
                <?php else: ?>
                    <button type="submit" class="btn btn-small btn-gray">Busy</button>
                <?php endif; ?>
            </form>

            <a href="logout.php">Logout</a>
        <?php else: ?>
            <a href="login.php">Login</a>
        <?php endif; ?>
    </div>
</div>
<div class="container">
<?php if (!empty($_SESSION['flash_message'])): ?>
    <div class="flash"><?= h($_SESSION['flash_message']) ?></div>
    <?php unset($_SESSION['flash_message']); ?>
<?php endif; ?>
