-- Cấu trúc database của bot_assist_ai (sinh từ hệ thống thật, chỉ cấu trúc, không có dữ liệu)
-- + bảng ai_logs mới cho giám sát AI. Chạy qua: php database/install.php
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `departments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `slug` varchar(50) NOT NULL,
  `line_channel_secret` varchar(255) NOT NULL,
  `line_channel_access_token` varchar(255) NOT NULL,
  `line_notify_group_id` varchar(100) DEFAULT NULL,
  `assignment_mode` enum('round_robin','self_claim') NOT NULL DEFAULT 'round_robin',
  `last_assigned_staff_id` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  `zalo_app_id` varchar(50) NOT NULL DEFAULT '',
  `zalo_app_secret` varchar(255) NOT NULL DEFAULT '',
  `zalo_access_token` text DEFAULT NULL,
  `zalo_refresh_token` text DEFAULT NULL,
  `zalo_token_expires_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `department_id` int(11) DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','dept_admin','staff') NOT NULL DEFAULT 'staff',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_available` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  KEY `department_id` (`department_id`),
  CONSTRAINT `staff_ibfk_1` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tickets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `department_id` int(11) NOT NULL,
  `source` varchar(20) NOT NULL DEFAULT 'line',
  `line_user_id` varchar(100) NOT NULL,
  `customer_name` varchar(150) DEFAULT NULL,
  `status` enum('pending','assigned','in_progress','done','cancelled') NOT NULL DEFAULT 'pending',
  `assignment_type` enum('round_robin','self_claim','manual','bot') DEFAULT NULL,
  `bot_matched_document_id` int(11) DEFAULT NULL,
  `assigned_to` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `assigned_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `assigned_to` (`assigned_to`),
  KEY `department_id` (`department_id`),
  CONSTRAINT `tickets_ibfk_1` FOREIGN KEY (`assigned_to`) REFERENCES `staff` (`id`),
  CONSTRAINT `tickets_ibfk_2` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ticket_id` int(11) NOT NULL,
  `sender` enum('customer','staff','bot') NOT NULL,
  `message` text NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `ticket_id` (`ticket_id`),
  CONSTRAINT `ticket_messages_ibfk_1` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ticket_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ticket_id` int(11) NOT NULL,
  `staff_id` int(11) DEFAULT NULL,
  `action` varchar(50) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `documents` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `department_id` int(11) DEFAULT NULL,
  `code` varchar(50) DEFAULT NULL,
  `version` varchar(20) DEFAULT NULL,
  `category` enum('en','vn','template') DEFAULT NULL,
  `title` varchar(200) NOT NULL,
  `keywords` varchar(500) NOT NULL,
  `answer_content` text NOT NULL,
  `file_link` varchar(500) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `department_id` (`department_id`),
  CONSTRAINT `documents_ibfk_1` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings` (
  `name` varchar(50) NOT NULL,
  `value` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nhật ký mỗi quyết định của bot: dùng cho trang giám sát ai_monitor.php và phân tích lỗi.
-- Tin nhắn đã được che thông tin cá nhân (mask_pii) trước khi lưu. Đề xuất giữ 90 ngày.
CREATE TABLE IF NOT EXISTS `ai_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `source` varchar(10) NOT NULL DEFAULT 'line',
  `department_id` int(11) DEFAULT NULL,
  `ticket_id` int(11) DEFAULT NULL,
  `message_masked` varchar(500) NOT NULL DEFAULT '',
  `context_mode` varchar(10) NOT NULL DEFAULT '',
  `candidate_ids` varchar(255) NOT NULL DEFAULT '',
  `model` varchar(60) NOT NULL DEFAULT '',
  `decided_by` varchar(30) NOT NULL,
  `matched_document_id` int(11) DEFAULT NULL,
  `llm_status` varchar(30) NOT NULL DEFAULT 'skipped',
  `http_code` int(11) NOT NULL DEFAULT 0,
  `error_message` varchar(255) NOT NULL DEFAULT '',
  `latency_ms` int(11) NOT NULL DEFAULT 0,
  `llm_latency_ms` int(11) NOT NULL DEFAULT 0,
  `prompt_tokens` int(11) NOT NULL DEFAULT 0,
  `completion_tokens` int(11) NOT NULL DEFAULT 0,
  `top_retrieval_score` decimal(8,4) NOT NULL DEFAULT 0,
  `feedback` tinyint(4) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `created_at` (`created_at`),
  KEY `department_id` (`department_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
