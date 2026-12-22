#!/bin/sh
# Đợi MariaDB sẵn sàng, cài database demo (bỏ qua nếu đã có), rồi chạy Apache
set -e
# Client MariaDB 11 mặc định đòi SSL; DB demo chạy trong mạng nội bộ Docker nên tắt SSL cho lệnh ping
echo "Đợi database $DB_HOST..."
until mysqladmin ping --skip-ssl -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" --silent; do sleep 2; done
php database/install.php
exec "$@"
