<?php
// ============================================================
// CẤU HÌNH bot_assist_ai
// Không có bí mật nào trong file này. Giá trị thật lấy theo thứ tự:
//   1. Biến môi trường (Docker / server)        ví dụ GROQ_API_KEY=...
//   2. File config.local.php (KHÔNG commit, đã có trong .gitignore)
//   3. Giá trị mặc định bên dưới (chạy được ngay với XAMPP + database demo)
// ============================================================

if (file_exists(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}

function cfg($name, $default)
{
    if (defined($name)) {
        return constant($name);
    }
    $env = getenv($name);
    $value = ($env !== false && $env !== '') ? $env : $default;
    define($name, $value);
    return $value;
}

// ----- MySQL: database riêng cho bản demo, không dùng chung với hệ thống thật -----
cfg('DB_HOST', 'localhost');
cfg('DB_PORT', 3306);
cfg('DB_USER', 'root');
cfg('DB_PASS', '');
cfg('DB_NAME', 'bot_assist_demo');

// ----- AI -----
// AI_PROVIDER: 'groq' hoặc '' (tắt AI, chỉ dùng so khớp từ khóa)
cfg('AI_PROVIDER', 'groq');
// KHÔNG điền khóa ở đây: file này được đưa lên GitHub. Điền vào config.local.php.
cfg('GROQ_API_KEY', '');
// Cấu hình triển khai chọn theo kết quả trên tập test (docs/REPORT.md mục 5 và 7):
// gpt-oss-120b + prompt v1: độ chính xác cao nhất đã đo và KHÔNG có câu trả lời sai chủ đề.
// Muốn giảm một nửa chi phí: gpt-oss-20b + prompt v2 (độ chính xác gần bằng, đánh đổi tỉ lệ trả lời sai).
cfg('GROQ_MODEL', 'openai/gpt-oss-120b');
cfg('AI_PROMPT_VERSION', 'v1');
// AI_CONTEXT_MODE: 'full' = gửi toàn bộ tài liệu vào prompt (cách làm ban đầu)
//                  'topk' = BM25 lọc trước AI_TOP_K tài liệu liên quan nhất rồi mới gửi (bản cải tiến)
// Kho hiện có ~20 tài liệu/phòng ban nên mặc định 'full'; khi kho lớn hơn ~50 tài liệu nên chuyển 'topk'
// (BM25 top-5 có recall 99%, xem results/offline_experiments.json).
cfg('AI_CONTEXT_MODE', 'full');
cfg('AI_TOP_K', 5);
cfg('AI_TIMEOUT_SECONDS', 15);
// Ghi nhật ký mỗi quyết định của bot vào bảng ai_logs (phục vụ giám sát)
cfg('AI_LOGGING', 1);
// Token đơn giản cho API /api/match.php. Để trống = chỉ cho phép gọi từ localhost.
cfg('API_TOKEN', '');
// 1 = cho phép gọi API không cần token từ dải IP nội bộ (dùng cho Docker trên máy cá nhân). Mặc định tắt.
cfg('API_ALLOW_PRIVATE', 0);

// Gemini giữ lại cho tương thích code cũ, mặc định tắt
cfg('GEMINI_API_KEY', '');

// ----- Zalo OA: '' = tắt -----
cfg('ZALO_DEPARTMENTS', '');

date_default_timezone_set('Asia/Ho_Chi_Minh');

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_name('BOTASSISTAI');
    session_start();
}
