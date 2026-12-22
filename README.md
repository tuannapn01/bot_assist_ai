# bot_assist_ai: trợ lý hỗ trợ nội bộ qua LINE, có đo lường

Đồ án cuối khóa AI Engineer. Sản phẩm là trợ lý tự động trả lời yêu cầu hỗ trợ IT và Nhân sự mà nhân viên gửi qua LINE OA. Bot chỉ được **chọn một câu trả lời đã được công ty duyệt** rồi diễn đạt lại; không chắc chắn thì **chuyển cho nhân viên** và tạo ticket để theo dõi.

Hệ thống gốc đã chạy thật tại công ty từ tháng 7/2026. Repo này là bản hoàn thiện cho bài nộp: thêm bộ dữ liệu đánh giá có nhãn, baseline, thí nghiệm có kiểm soát, phân tích lỗi, cải tiến có số liệu trước/sau, API, web demo, nhật ký và giám sát AI.

| Tài liệu | Nội dung |
|---|---|
| [docs/REPORT.md](docs/REPORT.md) | Báo cáo đầy đủ theo 8 yêu cầu của khóa |
| [slides/index.html](slides/index.html) | Slide tóm tắt (mở bằng trình duyệt) |
| [docs/architecture.svg](docs/architecture.svg) | Sơ đồ kiến trúc và luồng end-to-end |
| [docs/VIDEO_SCRIPT.md](docs/VIDEO_SCRIPT.md) | Kịch bản video 8 đến 12 phút và các câu để demo |
| [results/metrics.md](results/metrics.md) | Bảng kết quả sinh tự động từ log thật |
| [results/errors/](results/errors/) | Danh sách từng ca sai của mỗi lượt chạy |

![Kiến trúc](docs/architecture.svg)

## Kết quả chính (tập test 40 câu, giữ riêng)

<!-- RESULTS_TABLE -->
| Cấu hình | Độ chính xác (CI 95%) | Trả lời sai chủ đề | Chuyển người đúng | Tự động hóa | p95 LLM | USD / 1.000 yêu cầu |
|---|---|---|---|---|---|---|
| Từ khóa (cách cũ, baseline) | 70% (55-82) | 12.5% | 80% | 66.7% | - | - |
| BM25 + ngưỡng (cổ điển) | 72.5% (57-84) | 22.5% | 20% | 90% | - | - |
| LLM 20b · prompt v1 | 75% (60-86) | 0% | 100% | 66.7% | 1200 ms | 0.287 |
| **LLM 120b · prompt v1 (triển khai)** | 90% (77-96) | 0% | 100% | 86.7% | 1005 ms | 0.5763 |
| LLM 20b · prompt v2 | 87.5% (74-95) | 5% | 80% | 90% | 943 ms | 0.2916 |
| LLM 20b · v2 + luật bổ sung* | 90% (77-96) | 2.5% | 90% | 90% | 943 ms | 0.2916 |
| LLM qwen3.8-27b (preview) · v2 · toàn bộ tài liệu | 100% (91-100) | 0% | 100% | 100% | 1006 ms | 1.3242 |
| LLM qwen3.8-27b (preview) · v2 · BM25 top-5 | 100% (91-100) | 0% | 100% | 100% | 813 ms | 0.8957 |

\* Tính sau trên log (không gọi lại API) sau khi thêm luật chặn rút ra từ một lỗi trên tập test, nên lạc quan.
<!-- /RESULTS_TABLE -->

Chi tiết, khoảng tin cậy và giải thích ở [docs/REPORT.md](docs/REPORT.md).

## Luồng xử lý

```mermaid
flowchart LR
    U[Tin nhắn LINE / Zalo / API] --> R{Luật chặn trước<br/>ảnh, sticker,<br/>"gặp nhân viên", "ticket"}
    R -- khớp --> H[Chuyển nhân viên + ticket]
    R -- không --> B[BM25 xếp hạng tài liệu<br/>bỏ dấu + bigram<br/>full hoặc top-K]
    B --> L[LLM gpt-oss-120b chọn 1 tài liệu<br/>hoặc 0, temperature 0, seed 42, JSON]
    L -- ID hợp lệ --> A[Trả lời bằng reply token<br/>không tốn hạn mức LINE]
    L -- 0 --> H
    L -- lỗi / 404 / 429 / timeout --> K[Dự phòng: so khớp từ khóa]
    K --> A
    K --> H
    L -.-> G[(ai_logs)] -.-> M[ai_monitor.php<br/>cảnh báo, drift]
```

## Chạy bằng XAMPP (Windows, cách tác giả dùng)

Yêu cầu: XAMPP có PHP 8.0 trở lên và MySQL/MariaDB, Python 3.10 trở lên (chỉ cho phần phân tích).

1. Đặt thư mục repo vào `C:\xampp\htdocs\bot_assist_ai`.
2. Tạo file `app/config.local.php` (file này đã bị `.gitignore` chặn) với khóa Groq của bạn:

   ```php
   <?php
   define('GROQ_API_KEY', 'gsk_...');
   ```

   Không có khóa thì bot vẫn chạy, chỉ dùng so khớp từ khóa.
3. Tạo database demo `bot_assist_demo` (không đụng database nào khác):

   ```bash
   php database/install.php
   ```

4. Mở `http://localhost/bot_assist_ai/app/demo.php` để thử bot, hoặc `http://localhost/bot_assist_ai/app/login.php` để vào hệ thống quản lý ticket.

Tài khoản **demo** (chỉ có trong database demo, đổi ngay nếu triển khai thật):

| Tài khoản | Mật khẩu | Vai trò |
|---|---|---|
| `admin` | `admin123` | Quản trị tổng |
| `it_lead` | `demo123` | Quản trị phòng IT |
| `it1`, `it2`, `hr1` | `demo123` | Nhân sự |

## Chạy bằng Docker

```bash
cp .env.example .env
docker compose up --build
```

Điền `GROQ_API_KEY` trong `.env` nếu muốn dùng LLM. Mở `http://localhost:8088/demo.php`. Đổi cổng bằng `APP_PORT` trong `.env`. Container tự tạo database demo khi khởi động lần đầu. Cấu hình này đã chạy thử với Docker Desktop 29 trên Windows.

## API

```bash
curl -X POST http://localhost/bot_assist_ai/app/api/match.php \
  -H "Content-Type: application/json" \
  -d '{"department_id": 1, "text": "máy tôi bật không lên", "method": "pipeline"}'
```

| Endpoint | Mô tả |
|---|---|
| `POST api/match.php` | Trả quyết định của bot, câu trả lời, phần giải thích (top 5 BM25, từ khớp), độ trễ, token. `method`: `pipeline`, `keyword` hoặc `bm25` |
| `POST api/feedback.php` | Lưu đánh giá hữu ích hoặc không của người dùng cho một quyết định |
| `GET api/health.php` | Kiểm tra database và model LLM đang cấu hình còn tồn tại |

Khi chưa đặt `API_TOKEN`, API chỉ nhận yêu cầu từ localhost. Đặt `API_TOKEN` thì phải gửi header `X-Api-Token`.

## Tái lập toàn bộ đánh giá

```bash
# 1. Dữ liệu (chỉ chạy được khi có file thật data/raw/first_messages.tsv, không có trong repo)
python data/prepare_real.py          # ẩn danh + gộp trùng
python data/build_eval_set.py        # gộp nhãn thật + câu mô phỏng, chia dev/test (seed 42)

# 2. Baseline, không cần API
php eval/run_eval.php --method=keyword --split=all --run=keyword
php eval/run_eval.php --method=bm25 --tune                       # chọn ngưỡng trên dev
php eval/run_eval.php --method=bm25 --threshold=2.75 --split=all --run=bm25
php eval/offline_experiments.php                                  # recall@K, mô phỏng cache

# 3. LLM (cần GROQ_API_KEY, mỗi lượt 40 lời gọi)
php eval/run_eval.php --method=pipeline --model=openai/gpt-oss-20b  --context=full --prompt=v1 --split=test --run=test_llm20b_full
php eval/run_eval.php --method=pipeline --model=openai/gpt-oss-120b --context=full --prompt=v1 --split=test --run=test_llm120b_full
php eval/run_eval.php --method=pipeline --model=openai/gpt-oss-20b  --context=full --prompt=v2 --split=test --run=test_llm20b_full_v2
php eval/run_eval.php --method=pipeline --model=qwen/qwen3.8-27b    --context=full --prompt=v2 --split=test --run=test_qwen_full_v2
php eval/run_eval.php --method=pipeline --model=qwen/qwen3.8-27b    --context=topk --k=5 --prompt=v2 --split=test --run=test_qwen_topk5_v2
php eval/posthoc_rules.php test_llm20b_full_v2                    # áp luật chặn bổ sung lên log, không gọi API

# 4. Tổng hợp
python eval/analyze.py               # results/metrics.md, results/errors/*.md
python eval/build_docs.py            # điền số liệu vào README và slides/index.html
```

Lượt thăm dò trên dev dùng để phân tích lỗi trước khi viết prompt v2:

```bash
php eval/run_eval.php --method=pipeline --model=openai/gpt-oss-120b --context=full --split=dev --ids=$(cat data/dev_probe_ids.txt) --run=dev_llm120b_full
```

`eval/run_eval.php` gọi đúng hàm `ai_decide()` của ứng dụng, nên kết quả đo là của hệ thống thật chứ không phải bản viết lại. Chạy lại cùng `--run` sẽ bỏ qua các câu đã có, an toàn khi bị giới hạn tốc độ.

## Cấu trúc thư mục

```
app/                    Ứng dụng PHP (webhook LINE/Zalo, quản lý ticket, báo cáo, demo, API, giám sát)
  includes/ai_pipeline.php   Lõi AI: tách từ tiếng Việt, BM25, gọi LLM, kiểm tra, dự phòng, nhật ký
  api/                  match.php, feedback.php, health.php
  demo.php              Web demo khung chat + giải thích quyết định
  ai_monitor.php        Trang giám sát AI
data/                   Kho tài liệu mô phỏng, nhãn, câu mô phỏng, script dữ liệu, hướng dẫn gán nhãn
eval/                   run_eval.php, analyze.py, offline_experiments.php, posthoc_rules.php, build_docs.py
results/                Log thật từng lượt chạy (runs/), bảng kết quả, danh sách lỗi
database/               schema.sql, install.php, simulate_incident.php (tái hiện sự cố model bị gỡ)
docker/, docker-compose.yml
docs/                   REPORT.md, architecture.svg
slides/                 index.html
```

## Dữ liệu và quyền riêng tư

- Tin nhắn thật lấy từ giai đoạn chạy thử 04 đến 20/07/2026, đã ẩn danh (che tên, URL, IP, số điện thoại, email) và gộp trùng trước khi gán nhãn. File thô không có trong repo.
- Kho tài liệu là bản **mô phỏng**: chủ đề theo danh mục SOP thật của IT và HR, nội dung viết lại chung chung, không chứa tài liệu nội bộ.
- Nhật ký `ai_logs` lưu tin nhắn đã che thông tin cá nhân.

## Giới hạn đã biết

Xem [docs/REPORT.md](docs/REPORT.md) mục 8. Ngắn gọn: tập test nhỏ (40 câu, khoảng tin cậy rộng), nhãn do trợ lý AI gán theo hướng dẫn và cần người rà lại, dữ liệu thật chỉ từ giai đoạn chạy thử nên lệch về vài chủ đề.
