<?php
// ============================================================
// KẾT NỐI CƠ SỞ DỮ LIỆU
// File này chỉ dùng để tạo biến $mysqli, dùng chung cho cả hệ thống.
// ============================================================

require_once __DIR__ . '/../config.php';

$mysqli = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);

if ($mysqli->connect_errno) {
    die('Loi ket noi co so du lieu: ' . $mysqli->connect_error);
}

$mysqli->set_charset('utf8mb4');
