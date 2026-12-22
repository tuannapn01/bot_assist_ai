<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $mysqli->prepare("SELECT * FROM staff WHERE username = ? AND is_active = 1");
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $staff = $stmt->get_result()->fetch_assoc();

    if ($staff && password_verify($password, $staff['password'])) {
        $_SESSION['staff_id'] = $staff['id'];
        $_SESSION['staff_name'] = $staff['name'];
        $_SESSION['staff_role'] = $staff['role'];
        $_SESSION['department_id'] = $staff['department_id']; // null với tài khoản quản trị tổng
        $_SESSION['is_available'] = (bool) $staff['is_available'];
        header('Location: index.php');
        exit;
    }

    $error = 'Sai tên đăng nhập hoặc mật khẩu.';
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Đăng nhập</title>
<link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
</head>
<body>
<div class="login-box">
    <h2>Đăng nhập hệ thống</h2>
    <?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>
    <form method="post">
        <label>Tên đăng nhập</label>
        <input type="text" name="username" required autofocus>
        <label>Mật khẩu</label>
        <input type="password" name="password" required>
        <button type="submit" class="btn btn-primary">Đăng nhập</button>
    </form>
    <p class="note" style="text-align:center; margin-top:15px;">
        Chỉ cần tra cứu Sổ tay Chất lượng? <a href="manual.php">Vào đây, không cần đăng nhập</a>.
    </p>
</div>
</body>
</html>
