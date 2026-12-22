# Báo cáo đồ án: Trợ lý hỗ trợ nội bộ qua LINE có đo lường

Mọi con số trong báo cáo lấy từ log thật trong `results/runs/`, tổng hợp bằng `eval/analyze.py` ra [results/metrics.md](../results/metrics.md). Danh sách từng ca sai nằm ở [results/errors/](../results/errors/).

Tóm tắt cho lãnh đạo:

- **Bài toán:** phòng IT và Nhân sự nhận yêu cầu qua chat rời rạc, nhiều câu hỏi lặp lại, nhân sự giỏi gánh việc của người yếu, quản lý không đo được.
- **Giải pháp:** bot LINE chọn câu trả lời trong kho tài liệu đã duyệt. Không chắc chắn thì chuyển cho nhân viên kèm ticket để theo dõi.
- **Kết quả trên tập test giữ riêng (40 câu):** cấu hình triển khai đúng **90%**, **không trả lời sai chủ đề lần nào**. Cách làm cũ bằng từ khóa đúng 70% và trả lời sai 12,5%.
- **Ứng viên tiếp theo:** model qwen3.8-27b với prompt v2 đúng 40/40 câu test, nhưng đang là model preview, cần đo lại trên dữ liệu mới.
- **Chi phí:** khoảng **0,58 USD cho 1.000 yêu cầu**, tức khoảng 1,7 USD mỗi tháng ở mức 100 yêu cầu mỗi ngày. Độ trễ LLM p95 khoảng 1 giây.
- **Rủi ro chính:** tập test nhỏ, nhãn cần người rà lại, phụ thuộc nhà cung cấp API. Model cũ của bot đã bị nhà cung cấp gỡ, và bản mới có giám sát để bắt được việc này.

---

## 1. Bài toán doanh nghiệp

### Ai đang gặp vấn đề

| Đối tượng | Vấn đề |
|---|---|
| Nhân viên các phòng ban | Cần hỗ trợ IT (máy không lên nguồn, mật khẩu, email, máy in...) và Nhân sự (BHXH, thai sản, phép năm, lương). Phải nhắn riêng từng người, không biết yêu cầu đang ở đâu. |
| Nhân sự IT và HR | Trả lời đi trả lời lại cùng một câu hỏi quy trình. Trình độ không đồng đều: người giỏi gánh việc của người yếu, và không ai nhìn thấy điều đó. |
| Trưởng phòng IT | Không đo được khối lượng việc, thời gian xử lý, ai làm thay ai. |

### Hiện họ xử lý thế nào và tốn gì

- **Trước khi có hệ thống:** yêu cầu đến qua chat riêng, điện thoại và gặp trực tiếp. Không có hàng đợi chung và không có lịch sử.
- **Phiên bản 1, chạy thật từ 07/2026:** LINE OA tạo ticket, gán nhân viên xoay vòng, bot so khớp từ khóa rồi thêm LLM. Trong giai đoạn chạy thử từ 04 đến 20/07/2026 có **169 yêu cầu đầu tiên**, và **106 yêu cầu (63%) được bot trả lời ngay**. Số liệu chạy thử có lẫn tin nhắn thử nên chỉ dùng để định hướng.
- **Chi phí ẩn đã xác định được:**
  - **Thời gian nhân sự** trả lời câu lặp lại. Giả định 5 phút cho mỗi câu đơn giản, cần đo lại bằng log ticket sau khi triển khai.
  - **Lỗi trả lời sai quy trình:** bot từ khóa trả lời sai chủ đề 12,5% trên tập test.
  - **Hạn mức LINE:** gói miễn phí chỉ có 500 tin chủ động mỗi tháng. Tin trả lời bằng reply token thì miễn phí.
  - **Rủi ro vận hành:** model LLM của bot bị nhà cung cấp gỡ, bot âm thầm quay về từ khóa mà không ai biết. Xem mục 7.

### Metric kỹ thuật và metric kinh doanh

| Metric kỹ thuật | Định nghĩa | Liên hệ kinh doanh | Ngưỡng đủ tốt |
|---|---|---|---|
| Tỉ lệ trả lời sai chủ đề | Bot trả lời nhưng sai tài liệu, trên tổng số câu | Người dùng làm theo hướng dẫn sai, mất niềm tin vào bot | **≤ 5%** |
| Chuyển người đúng | Trong các câu phải chuyển người, tỉ lệ bot chuyển | Việc cần người không bị bot giữ lại | **≥ 90%** |
| Tự động hóa | Trong các câu có tài liệu trả lời được, tỉ lệ bot trả lời đúng | Phần việc lặp lại nhân sự không phải làm | **≥ 60%** |
| Độ chính xác | Dự đoán trùng nhãn, gồm cả chuyển người đúng | Chỉ số tổng hợp để so sánh cấu hình | Tham khảo |
| Độ trễ p95 | Thời gian gọi LLM | Phải trả lời trong 1 phút để dùng reply token miễn phí | **< 3 giây** |
| Chi phí | USD cho mỗi 1.000 yêu cầu | Ngân sách IT nội bộ | **< 5 USD/tháng** |

Hai loại lỗi có giá khác nhau. **Trả lời sai** làm hỏng việc của người dùng. **Chuyển người thừa** chỉ tốn vài phút của nhân viên. Vì vậy ngưỡng an toàn đặt cho tỉ lệ trả lời sai, còn tự động hóa là mục tiêu tối ưu trong giới hạn đó.

**Ước tính giá trị:** công thức là số yêu cầu mỗi ngày nhân tỉ lệ câu có tài liệu, nhân tỉ lệ tự động hóa, nhân số phút mỗi câu. Trên tập test, 75% câu có tài liệu, và cấu hình triển khai tự động hóa 86,7% số đó, tức khoảng 65% tổng yêu cầu. Ở mức 100 yêu cầu mỗi ngày và 5 phút mỗi câu, hệ thống tiết kiệm khoảng **5,4 giờ công nhân sự mỗi ngày**. Hai số 100 yêu cầu và 5 phút là giả định, cần đo lại sau 1 tháng triển khai.

---

## 2. Dữ liệu

### Nguồn và số lượng

| Nguồn | Số câu | Ghi chú |
|---|---|---|
| Tin nhắn thật, giai đoạn chạy thử | 169 tin nhắn đầu, còn **107 câu** sau ẩn danh và gộp trùng | Lấy tin nhắn đầu tiên của mỗi ticket. Script: `data/prepare_real.py` |
| Câu mô phỏng | **56 câu** | Phủ các chủ đề dữ liệu thật thiếu, kèm câu bẫy: phủ định, không dấu, tiếng Anh, câu của phòng ban khác. File: `data/synthetic_cases.csv` |
| Kho tài liệu | **22 tài liệu**: 15 IT, 6 HR, 1 dùng chung | Mô phỏng theo danh mục SOP thật, nội dung viết lại chung chung. File: `data/knowledge_base.json` |

Mỗi câu được gán một tài liệu đúng, hoặc `0` nếu phải chuyển người. Hướng dẫn gán nhãn nằm ở [data/labeling_guideline.md](../data/labeling_guideline.md).

### Cách chia tập

Script `data/build_eval_set.py` chia phân tầng theo nguồn và nhóm nhãn (chuyển người, chào hỏi, tài liệu), với seed 42:

| Tập | Số câu | Thật / mô phỏng | Chuyển người / chào / tài liệu | Dùng để |
|---|---|---|---|---|
| dev | 123 | 81 / 42 | 29 / 17 / 77 | Chọn ngưỡng BM25, phân tích lỗi, thiết kế prompt v2 |
| test | 40 | 26 / 14 | 10 / 6 / 24 | Chỉ để báo cáo, không dùng để chỉnh |

Tập test chỉ có 40 câu vì Groq miễn phí cho mỗi model 100 lượt gọi một ngày. Mỗi cấu hình LLM tốn 40 lượt trên tập test. Vì vậy mọi độ chính xác đều kèm khoảng tin cậy 95% Wilson, và chênh lệch vài điểm giữa hai cấu hình chưa chắc có ý nghĩa.

Câu trùng được gộp trước khi chia, nên một câu không thể nằm ở cả dev và test.

### Chất lượng nhãn

- Nhãn do trợ lý AI gán theo hướng dẫn viết sẵn. **Chủ dự án cần rà lại.** Đây là giới hạn lớn nhất của phần dữ liệu.
- 14 câu gắn cờ `ambiguous`, ví dụ "mật khẩu", "máy hỏng", "tôi là [TÊN] it đây". Kết quả được báo cáo cả khi bỏ các câu này.

### Mất cân bằng

| Nhãn trong dữ liệu thật | Số câu |
|---|---|
| Chuyển người | 28 |
| Lời chào | 23 |
| Bảo hiểm xã hội | 18 |
| Máy không lên nguồn | 12 |
| Mật khẩu | 9 |
| 7 chủ đề còn lại | 17 |

Lời chào và BHXH chiếm phần lớn vì đây là các câu người dùng gõ thử. Nhiều chủ đề IT như Outlook, Zoom, máy in, Wisdom và virus không có câu thật nào, nên phải bổ sung câu mô phỏng. Hệ quả là độ chính xác trên câu thật và câu mô phỏng khác nhau (mục 6), và kết quả trên các chủ đề hiếm chủ yếu phản ánh câu mô phỏng.

### Rủi ro quyền riêng tư và thiên lệch

| Rủi ro | Cách xử lý |
|---|---|
| Tin nhắn chứa tên, số điện thoại, đường link nội bộ | Che tên đã biết, URL, IP, số điện thoại, email trước khi gán nhãn. Bỏ mã ticket và mã người dùng LINE. File thô nằm trong `data/raw/`, bị `.gitignore` chặn |
| Lộ khóa API hoặc dữ liệu thật qua Git | Bài nộp là repo riêng, chỉ có dữ liệu mô phỏng và dữ liệu đã ẩn danh; quét khóa API và mã người dùng LINE trước khi đẩy lên |
| Tài liệu nội bộ của công ty | Kho tài liệu là bản mô phỏng, không chép tài liệu thật |
| Nhật ký vận hành | Hàm `mask_pii()` che thông tin cá nhân trước khi ghi `ai_logs`. Đề xuất giữ 90 ngày |
| Người dùng giai đoạn chạy thử chủ yếu là IT và HR gõ thử | Câu thật lệch về câu ngắn, câu chào. Báo cáo tách riêng kết quả câu thật và câu mô phỏng |
| Câu mô phỏng do AI viết có thể "dễ đoán" hơn câu thật | Mô phỏng có chủ đích các kiểu khó: phủ định, không dấu, tiếng Anh, câu của phòng ban khác |

---

## 3. Giải pháp và kiến trúc

![Kiến trúc](architecture.svg)

### Từng thành phần: tự làm, cổ điển hay LLM

| Thành phần | Cách làm | Vì sao |
|---|---|---|
| Kênh vào | Webhook LINE, Zalo; API JSON `api/match.php` | Người dùng không phải đổi thói quen; API cho demo và tích hợp khác |
| [1] Luật chặn trước | Danh sách cụm từ cố định | Đòi gặp nhân viên, đòi tạo ticket, gửi ảnh: phải chuyển người 100%, không để model quyết định |
| [2] Truy xuất | **BM25 tự viết** trên chữ bỏ dấu, có từ dừng và bigram âm tiết | Không cần GPU hay thư viện; chạy dưới 5 ms; giải thích được bằng "từ khớp" |
| [3] Chọn tài liệu | **LLM qua API** (Groq, gpt-oss), temperature 0, seed 42, ép JSON | Hiểu sai chính tả, không dấu, phủ định, diễn đạt khác mà không cần dữ liệu huấn luyện |
| [4] Kiểm tra | ID trả về phải nằm trong danh sách đã gửi | Chống bịa: model chỉ được chọn, không được viết nội dung mới |
| [5] Dự phòng | So khớp từ khóa (cách cũ) | API lỗi, hết hạn mức hay model bị gỡ thì vẫn phục vụ được |
| Nhật ký, giám sát | Bảng `ai_logs`, trang `ai_monitor.php`, `api/health.php` | Phát hiện sự cố và trôi dữ liệu |

**Không fine-tune hay tự huấn luyện:** chỉ có 163 câu có nhãn và 22 tài liệu, và kho tài liệu được thêm mới hằng tuần. Một model phân loại tự huấn luyện sẽ phải huấn luyện lại mỗi lần thêm tài liệu. LLM chọn trong danh sách động không có vấn đề này.

**Không dùng embedding cho truy xuất:** recall@3 của BM25 đã đạt 99,2% (mục 7). Embedding tiếng Việt cần thêm model hoặc API, trong khi không còn chỗ để cải thiện.

### Baseline

1. **Từ khóa:** chính là cách bot đã chạy trước khi có LLM, và vẫn là phương án dự phòng.
2. **BM25 với ngưỡng:** mô hình truy xuất cổ điển. Chọn tài liệu có điểm cao nhất nếu vượt ngưỡng, nếu không thì chuyển người. Ngưỡng 2,75 được chọn trên dev, cho độ chính xác dev cao nhất ở mức 85,4%.

### Thí nghiệm có kiểm soát

Thí nghiệm chính chỉ đổi đúng một biến là **model** (gpt-oss-20b so với gpt-oss-120b). Các yếu tố còn lại được giữ cố định:

- Cùng prompt v1, cùng toàn bộ tài liệu trong ngữ cảnh, cùng 40 câu test.
- Temperature 0, seed 42, ép JSON.
- `eval/run_eval.php` gọi đúng hàm `ai_decide()` của ứng dụng.
- Log từng câu ở `results/runs/test_llm20b_full.jsonl` và `test_llm120b_full.jsonl`; cấu hình và thời điểm ở file `.meta.json` đi kèm.

Hai thí nghiệm một biến khác:

- **Cải tiến prompt:** đổi v1 sang v2, giữ nguyên model 20b. Xem mục 5.
- **Ngữ cảnh:** toàn bộ tài liệu so với BM25 top-5, giữ nguyên model và prompt. Xem mục 7.

---

## 4. Đánh giá và phân tích lỗi

### Metric theo thành phần

| Thành phần | Metric | Kết quả |
|---|---|---|
| Luật chặn đòi gặp người | Precision, recall trên 163 câu | Bắt 4 câu, cả 4 đúng nhãn chuyển người. Bỏ sót câu "tôi muốn nói chuyện với nhân viên IT", đã sửa ở mục 5. Mọi lượt chạy trong bảng dùng bộ luật gốc, để so sánh công bằng |
| Truy xuất BM25 | Recall@K: tài liệu đúng nằm trong K ứng viên | @1: 94,4% · @3: 99,2% · @5: 99,2% (trên 124 câu có tài liệu) |
| LLM chọn tài liệu | Độ chính xác, tỉ lệ trả lời sai, ID không hợp lệ | Bảng dưới. **0 ID không hợp lệ** trong mọi lượt chạy |
| Cả pipeline | Như trên, chạy từ tin nhắn tới quyết định cuối, gồm luật và dự phòng | Mọi lượt LLM đều đo cả pipeline |

### Kết quả trên tập test (40 câu)

| Cấu hình | Độ chính xác (CI 95%) | Trả lời sai | Chuyển người đúng | Tự động hóa | p50 / p95 LLM | USD / 1.000 |
|---|---|---|---|---|---|---|
| Từ khóa (cách cũ) | 70,0% (55-82) | 12,5% | 80% | 66,7% | - | 0 |
| BM25 + ngưỡng | 72,5% (57-84) | **22,5%** | 20% | 90,0% | - | 0 |
| LLM 20b, prompt v1 | 75,0% (60-86) | 0% | 100% | 66,7% | 791 / 1200 ms | 0,287 |
| **LLM 120b, prompt v1** | **90,0% (77-96)** | **0%** | **100%** | 86,7% | 741 / 1005 ms | 0,576 |
| LLM 20b, prompt v2 | 87,5% (74-95) | 5,0% | 80% | 90,0% | 745 / 943 ms | 0,292 |

Trên dev, xu hướng giống như vậy. Từ khóa đạt 78,0%, BM25 đạt 85,4%, nhưng ngưỡng BM25 được chọn chính trên dev nên con số này lạc quan. Model 120b với prompt v1 đạt 85,0% trên 40 câu dev thăm dò, không có câu trả lời sai nào.

Khi bỏ 4 câu gắn cờ mơ hồ, còn 36 câu:

| Cấu hình | Độ chính xác |
|---|---|
| Từ khóa | 75,0% |
| BM25 | 72,2% |
| 20b v1 | 75,0% |
| 120b v1 | 94,4% |
| 20b v2 | 91,7% |

### Kết quả theo loại câu (test, độ chính xác)

| Loại (n) | Từ khóa | BM25 | 20b v1 | 120b v1 | 20b v2 |
|---|---|---|---|---|---|
| Diễn đạt chuẩn (15) | 80% | 100% | 80% | 87% | 87% |
| Không dấu, sai chính tả, bẫy (9) | **33%** | 89% | 89% | 89% | 89% |
| Chào hỏi (6) | 83% | 67% | **0%** | 83% | 100% |
| Chuyển người: mơ hồ, nối tiếp, đòi gặp người, ngoài phạm vi, phòng ban khác, tin rác (10) | 80% | **20%** | 100% | 100% | 80% |

### Các mẫu lỗi lặp lại

**Từ khóa: so khớp chuỗi con, không hiểu ngữ nghĩa**

- **Chuỗi con khớp nhầm:** từ khóa "hi" của tài liệu Lời chào khớp vào "g**hi** đè" và "bảo **hi**ểm". Vì vậy "lấy lại giúp file excel hôm qua bị ghi đè" và "tra cuu qua trinh dong bao hiem" bị trả lời bằng lời chào.
- **Không hiểu phủ định:** câu "tôi không quên mật khẩu đâu chỉ cần cài phần mềm đọc PDF" vẫn bị trả lời bằng tài liệu mật khẩu.
- **Không bắt được biến thể:** "forgot my password", "không lên máy" và "laptop cắm sạc mà không lên đèn" không khớp từ khóa nào, nên bị chuyển người thừa.

**BM25: trả lời mọi câu có từ trùng, không biết lúc nào nên im lặng**

- "Dữ liệu này bạn lấy từ đâu?" bị trả lời bằng tài liệu Sao lưu dữ liệu, vì trùng chữ "dữ liệu".
- "test yêu cầu" bị trả lời bằng tài liệu Cấp tài khoản ERP, vì trùng chữ "yêu cầu".
- "tôi muốn khiếu nại trưởng bộ phận" bị trả lời bằng tài liệu Nghỉ ốm, vì trùng chữ "bộ phận".
- Điểm cao chỉ cho biết có từ trùng, không cho biết người dùng có hỏi đúng chủ đề đó. Vì vậy BM25 chỉ chuyển đúng 2/10 câu cần chuyển người.

**LLM với prompt v1: chỉ có lỗi an toàn, tức chuyển người thừa**

- Mọi lỗi của cả 20b và 120b đều là chuyển người thừa, không có lỗi trả lời sai.
- **Lời chào:** model 20b chuyển người cả 6/6 câu chào hỏi như "Helo", "Hiii", "xin chào bạn".
- **Câu ngắn có quy trình phù hợp:** "nhờ bạn sửa máy" có tài liệu Báo hỏng và sửa chữa, nhưng bị chuyển người.
- **Câu cần suy luận:** "vợ mình sắp sinh mình có được nghỉ không" thuộc tài liệu thai sản; "file trong máy tự đổi đuôi" là dấu hiệu nhiễm mã độc.
- **Nguyên nhân gốc,** tìm ra trên dev trước: prompt v1 bắt trả 0 cho mọi câu chung chung, lấy ví dụ đúng "máy tính bị lỗi". Điều này mâu thuẫn với việc kho có sẵn tài liệu quy trình tiếp nhận cho đúng loại câu đó. Prompt v1 cũng không nói gì về câu chỉ chào hỏi.

### Công cụ giải thích

- **Bảng top-5 BM25 kèm từ khớp** cho mỗi quyết định. Bảng này có trong phản hồi API và trên web demo. Nó cho thấy BM25 trả lời "Dữ liệu này bạn lấy từ đâu?" chỉ vì cặp từ `du_lieu`.
- **Trường `decided_by` và `llm_status`** cho biết ai quyết định: luật, LLM hay dự phòng, và LLM có lỗi không.
- **Phân tích theo loại câu và theo nguồn** ở bảng trên, để tìm nhóm câu model yếu.
- **Danh sách từng ca sai** kèm điểm truy xuất, ở `results/errors/<run>.md`.

---

## 5. Cải tiến

### Hướng 1: prompt v2, rút ra từ lỗi trên dev

Từ các lỗi ở mục 4, prompt v2 chỉ thay phần quy tắc chọn, còn danh sách tài liệu, định dạng JSON và quy tắc chống bịa giữ nguyên. Prompt v2 thêm ba quy tắc:

- Tin nhắn chỉ chào hỏi thì chọn tài liệu Lời chào.
- Sự cố chung có tài liệu quy trình tiếp nhận thì chọn tài liệu đó.
- Câu rất ngắn nhưng rõ chủ đề, như "mật khẩu", thì vẫn chọn.

Prompt v2 vẫn giữ các trường hợp phải trả 0: câu mơ hồ, câu nối tiếp, câu ngoài danh sách, và khi phân vân. Code nằm ở `ai_build_prompt()` trong `app/includes/ai_pipeline.php`.

**Trước và sau, cùng model 20b, cùng 40 câu test, chỉ đổi prompt:**

| | Prompt v1 | Prompt v2 |
|---|---|---|
| Độ chính xác | 75,0% | **87,5%** |
| Riêng câu chào hỏi | 0% | **100%** |
| Câu thật (26) | 69,2% | **100%** |
| Câu mô phỏng (14) | 85,7% | 64,3% |
| Tự động hóa | 66,7% | **90,0%** |
| Trả lời sai | **0%** | 5,0% (2 câu) |
| Chuyển người đúng | **100%** | 80% |

Prompt v2 sửa đúng mẫu lỗi đã thấy trên dev, nhưng sinh ra **hai lỗi mới thuộc loại nguy hiểm**:

1. **"tôi muốn nói chuyện với nhân viên IT"** bị trả lời bằng Lời chào. Câu này đáng lẽ phải bị luật chặn bắt, nhưng danh sách cụm từ không có "nói chuyện với nhân viên". Quy tắc chào hỏi mới của v2 khiến model hiểu đây là câu chào.
2. **"máy tính có vấn đề"**, câu đã gắn cờ mơ hồ, bị đoán là máy không lên nguồn.

### Hướng 2: bổ sung luật chặn

Mình thêm các cụm "nói chuyện với nhân viên", "nói chuyện với nhân sự", "người trả lời trực tiếp" và "gặp trực tiếp", có và không dấu. Kiểm tra trên cả 163 câu cho thấy luật mới bắt thêm đúng 1 câu, chính là câu lỗi, và không bắt nhầm câu nào.

Vì luật chạy trước LLM, có thể tính lại kết quả từ log mà không gọi lại API, bằng `eval/posthoc_rules.php`:

| | 20b v2 | 20b v2 + luật bổ sung |
|---|---|---|
| Độ chính xác | 87,5% | 90,0% |
| Trả lời sai | 5,0% | 2,5% |
| Chuyển người đúng | 80% | 90% |

**Lưu ý trung thực:** lỗi này được tìm ra trên tập test, nên con số sau khi sửa là lạc quan. Cần đo lại trên dữ liệu mới.

### Quyết định triển khai

| Lựa chọn | Độ chính xác | Trả lời sai | USD / 1.000 | Ghi chú |
|---|---|---|---|---|
| **120b + prompt v1 (chọn)** | 90,0% | **0%** | 0,58 | Model production của Groq |
| 20b + prompt v2 + luật | 90,0%* | 2,5%* | 0,29 | *Tính sau, lạc quan |
| qwen3.8-27b + prompt v2 | 100% | 0% | 1,32 (full) / 0,90 (top-5) | Model **preview**, Groq ghi chỉ dùng để đánh giá |

Qwen với prompt v2 đạt điểm cao nhất, đúng 40/40 câu test. Mình vẫn không chọn nó làm cấu hình triển khai vì hai lý do:

- **Rủi ro model bị gỡ:** Groq xếp model này vào nhóm preview, chỉ dùng để đánh giá. Bot thật vừa hỏng chính vì nhà cung cấp gỡ model (mục 7).
- **Thiên lệch do chọn lựa:** mình đã so 6 cấu hình LLM trên cùng 40 câu test. Chọn cấu hình có điểm test cao nhất sẽ làm điểm đó lạc quan hơn thực tế.

Qwen với prompt v2 là **ứng viên số một cần đo lại trên dữ liệu mới**. Kết quả của nó cũng cho thấy prompt v2 không có lỗi thiết kế: hai lỗi trả lời sai của 20b với v2 là do model nhỏ.

Giữa hai cấu hình dùng model production, 120b với prompt v1 và 20b với prompt v2 có độ chính xác ngang nhau. Theo nguyên tắc trả lời sai tệ hơn chuyển người, mình chọn **120b + prompt v1**, vì đây là cấu hình model production duy nhất vừa đạt ngưỡng, vừa không có câu trả lời sai nào trên test. Chi phí gấp đôi nhưng vẫn chỉ khoảng 1,7 USD mỗi tháng. Prompt v2 được giữ làm tùy chọn qua `AI_PROMPT_VERSION`, chờ đo trên dữ liệu thật sau triển khai. Luật chặn bổ sung được áp dụng cho mọi cấu hình.

So với ngưỡng ở mục 1, cấu hình chọn đạt cả năm ngưỡng:

| Metric | Ngưỡng | Kết quả |
|---|---|---|
| Trả lời sai | ≤ 5% | 0% |
| Chuyển người đúng | ≥ 90% | 100% |
| Tự động hóa | ≥ 60% | 86,7% |
| Độ trễ p95 | < 3 giây | 1,0 giây |
| Chi phí | < 5 USD/tháng | khoảng 1,7 USD/tháng |

---

## 6. Responsible AI

### Ảo giác (hallucination)

- **Chống bịa theo thiết kế:** model chỉ được trả về ID tài liệu, và ID phải nằm trong danh sách đã gửi. Nội dung gửi người dùng là tài liệu đã duyệt, được model diễn đạt lại.
- **Kết quả đo:** trên hơn 200 lượt gọi LLM thành công, gồm 40 câu dev và 5 lượt trên test với 3 model khác nhau, số ID không hợp lệ bằng **0**.
- **Rủi ro còn lại:** model diễn đạt lại có thể thêm chi tiết nhỏ. Prompt cấm điều này, nhưng chưa đo tự động. Đề xuất dùng nguyên văn tài liệu cho các quy trình nhạy cảm như lương và BHXH.

### Công bằng giữa các nhóm

Cấu hình triển khai, độ chính xác trên test:

| Nhóm | n | Độ chính xác |
|---|---|---|
| Câu thật | 26 | 92,3% |
| Câu mô phỏng | 14 | 85,7% |
| Diễn đạt chuẩn | 15 | 86,7% |
| Không dấu, sai chính tả, bẫy | 9 | 88,9% |
| Tin nhắn gửi phòng IT | 24 | 87,5% |
| Tin nhắn gửi phòng HR | 16 | 93,8% |

Người gõ không dấu hoặc sai chính tả không bị thiệt so với người gõ chuẩn. Đây là khác biệt lớn so với cách cũ: từ khóa chỉ đúng **33%** với nhóm này. Mẫu còn nhỏ nên chưa kết luận chắc.

### Bảo vệ dữ liệu cá nhân

- Ẩn danh dữ liệu đánh giá: xem mục 2.
- Che thông tin cá nhân trước khi ghi `ai_logs`.
- **Rủi ro:** tin nhắn của nhân viên được gửi tới API Groq ở nước ngoài. Phương án giảm rủi ro là chạy che thông tin cá nhân trước khi gửi, hoặc tự host model gpt-oss-20b. Model này có trọng số mở, cần GPU khoảng 16 GB.

### Khi nào phải chuyển cho con người (human-in-the-loop)

| Trường hợp | Cơ chế |
|---|---|
| Người dùng đòi gặp nhân viên, đòi tạo ticket | Luật chặn, trước LLM |
| Gửi ảnh, sticker, file | Luật chặn |
| Câu mơ hồ, câu nối tiếp, chủ đề ngoài kho, chủ đề phòng ban khác | LLM trả 0 theo prompt |
| LLM phân vân giữa hai tài liệu | LLM trả 0 theo prompt |
| LLM lỗi và từ khóa không khớp | Dự phòng không khớp thì chuyển người |
| Người dùng nhắn tiếp sau khi bot đã trả lời | Ticket đã mở, tin nhắn vào thẳng ticket cho nhân viên |

### Giải thích cho người dùng cuối

- **Người dùng:** câu trả lời là nội dung tài liệu công ty đã duyệt, không phải ý kiến của AI.
- **Quản trị viên:** xem được vì sao bot chọn trên web demo và trong nhật ký, gồm tài liệu ứng viên, từ khớp và ai quyết định.

---

## 7. Triển khai và vận hành

### Đóng gói

| Thành phần | Đường dẫn |
|---|---|
| API | `POST api/match.php`, `POST api/feedback.php`, `GET api/health.php` |
| Web demo | `demo.php`: khung chat giống LINE, có panel giải thích, nút chuyển giữa AI, từ khóa và BM25, nút đánh giá hữu ích |
| Hệ thống đầy đủ | Webhook LINE và Zalo, quản lý ticket, nhân sự, báo cáo hiệu suất, báo cáo "Làm thay", trang giám sát AI |
| Docker | `docker compose up --build`: PHP 8.2, Apache, MariaDB 10.11, tự cài database demo. Đã chạy thử trên máy tác giả |

### Độ trễ và chi phí

Đo trên 40 câu test, chỉ tính thời gian gọi LLM. BM25 và luật mất dưới 5 ms.

| Model | p50 | p95 | Token vào / ra | USD / 1.000 yêu cầu | USD / tháng ở 100 yêu cầu/ngày |
|---|---|---|---|---|---|
| gpt-oss-20b | 791 ms | 1.200 ms | 1.514 / 82 | 0,287 | 0,86 |
| **gpt-oss-120b** | 741 ms | 1.005 ms | 1.514 / 108 | 0,576 | **1,73** |

Giá theo trang model của Groq đọc ngày 22/12/2026:

| Model | USD / 1 triệu token vào | USD / 1 triệu token ra |
|---|---|---|
| gpt-oss-20b | 0,17 | 0,36 |
| gpt-oss-120b | 0,33 | 0,71 |

Mức 100 yêu cầu mỗi ngày là giả định cho toàn công ty. Giai đoạn chạy thử có khoảng 24 yêu cầu mỗi ngày hoạt động, chỉ với 2 phòng ban.

**Chi phí LINE:** bot trả lời bằng reply token nên không tốn hạn mức 500 tin. Tin nhân viên trả lời từ web, tin báo hoàn tất và thông báo vào group nội bộ thì tốn hạn mức. Riêng thông báo vào group bị tính theo số thành viên trong group.

### Kỹ thuật tối ưu đã thử

1. **Chọn model nhỏ hơn.** Model 20b rẻ bằng một nửa, nhưng với prompt v1 thì kém 15 điểm độ chính xác. Khoảng cách gần như được thu hẹp bằng prompt v2 (mục 5).
2. **Giới hạn suy luận:** `reasoning_effort: low` cho model gpt-oss, giữ token ra ở mức 80 đến 110 mỗi yêu cầu.
3. **BM25 top-K, chỉ đổi ngữ cảnh.** Recall@5 đạt 99,2%, nên lọc trước gần như không làm mất tài liệu đúng. Thí nghiệm dùng model qwen3.8-27b, vì hạn mức của model gpt-oss đã dùng cho các thí nghiệm chính:

   | qwen3.8-27b, prompt v2, 40 câu test | Toàn bộ tài liệu | BM25 top-5 |
   |---|---|---|
   | Độ chính xác | 100% (91-100) | 100% (91-100) |
   | Trả lời sai | 0% | 0% |
   | Token vào trung bình | 1.348 | **810 (giảm 40%)** |
   | Độ trễ p50 / p95 | 676 / 1.006 ms | **567 / 813 ms** |
   | USD / 1.000 yêu cầu | 1,32 | **0,90** |
   | Tài liệu đúng nằm trong ngữ cảnh | 100% | 100% |


   Với kho 22 tài liệu, phần tiết kiệm còn nhỏ, nên cấu hình mặc định vẫn là gửi toàn bộ tài liệu. Trên server thật đã có hơn 60 file tài liệu được tải lên. Khi kho lớn hơn khoảng 50 tài liệu, nên bật `AI_CONTEXT_MODE=topk`, vì token và chi phí tăng tuyến tính theo số tài liệu.
4. **Bộ nhớ đệm, mô phỏng trên dữ liệu thật.** 169 tin nhắn đầu chỉ có 107 câu khác nhau sau chuẩn hóa. Bộ nhớ đệm theo câu đã chuẩn hóa và phòng ban tiết kiệm tối đa **37% lượt gọi LLM**, phần lớn là câu chào. Chưa bật, vì cần xử lý việc làm mới bộ nhớ đệm khi kho tài liệu thay đổi.

### Giám sát khi chạy thật

Mỗi quyết định được ghi vào `ai_logs` với các trường: ai quyết định, trạng thái LLM, mã HTTP, độ trễ, token, điểm BM25 cao nhất, và đánh giá hữu ích hay không của người dùng. Trang `ai_monitor.php` tổng hợp theo 24 giờ, 7 ngày và 30 ngày.

| Theo dõi | Cảnh báo khi | Xử lý |
|---|---|---|
| Tỉ lệ lỗi LLM: HTTP, model bị gỡ, hết hạn mức, timeout | > 5% | Gọi `api/health.php`, đổi model hoặc khóa API |
| Độ trễ p95 của LLM | > 5 giây | Đổi model nhỏ hơn, bật top-K |
| Người dùng chấm "không hữu ích" | > 20% số đánh giá | Rà lại các câu bị chấm sai, sửa tài liệu hoặc prompt |
| Câu có điểm BM25 thấp: dấu hiệu chủ đề mới, tức data drift | > 40% số câu | Xem danh sách câu bị chuyển người, viết thêm tài liệu |
| Phân bố tài liệu được chọn | Thay đổi đột ngột | Kiểm tra tài liệu vừa sửa |

**Xử lý data drift:** hằng tháng, lấy mẫu 100 câu từ `ai_logs`, gán nhãn, thêm vào bộ test, rồi chạy lại `eval/run_eval.php`. Nếu độ chính xác giảm quá 5 điểm hoặc tỉ lệ trả lời sai vượt 5%, xem lại kho tài liệu và prompt trước khi đổi model.

### Sự cố thật đã gặp

Trong lúc làm bài, mình phát hiện **cả hai model Llama mà bot thật đang dùng đã bị Groq gỡ** và trả về HTTP 404. Code cũ gộp mọi lỗi thành "không khớp", nên bot âm thầm chạy bằng từ khóa trong suốt thời gian đó. Bản mới có ba lớp bảo vệ:

1. **Tách trạng thái lỗi:** `model_unavailable`, `rate_limited`, `timeout`, `invalid_json`, `invalid_id` được ghi riêng.
2. **Kiểm tra sức khỏe:** `api/health.php` hỏi nhà cung cấp xem model đang cấu hình còn tồn tại không.
3. **Cảnh báo trên trang giám sát:** sự cố được tái hiện bằng `database/simulate_incident.php`. Trang giám sát bật cảnh báo "Tỉ lệ lỗi LLM vượt ngưỡng 5%" ngay lập tức.

Một bài học vận hành khác: cơ sở dữ liệu trên server thật từng mất một bảng do thao tác sửa MySQL sai cách và không có bản sao lưu. Kế hoạch triển khai vì vậy có sao lưu cơ sở dữ liệu tự động hằng ngày.

---

## 8. Phần tự nghĩ thêm và kế hoạch tiếp theo

### Ý tưởng riêng

1. **Báo cáo "Làm thay".** Phát lại nhật ký từng ticket theo thời gian để biết ai được giao, ai thực sự bấm hoàn tất, ai trả lời hộ ai. Báo cáo có bảng "ai làm thay ai" với link tới từng ticket. Nó biến vấn đề gốc "người giỏi gánh người yếu" thành số liệu cụ thể, không cần nhân sự nhập thêm gì.
2. **Thiết kế theo chi phí của kênh LINE.** Bot trả lời ngay để dùng reply token miễn phí. Phân tích cho thấy thông báo vào group nội bộ là phần tốn hạn mức nhất, vì bị tính theo số thành viên. Đề xuất bỏ thông báo tự động, cho IT hỏi bot ngay trong group bằng lệnh như "ds" hay "nhận 123", vì bot trả lời trong group cũng miễn phí.
3. **Đánh giá chạy trên đúng code sản phẩm.** `eval/run_eval.php` gọi `ai_decide()` của ứng dụng thay vì viết lại, và chạy lại được giữa chừng khi bị giới hạn tốc độ. Kết quả đo phản ánh đúng hệ thống chạy thật.
4. **Tách lỗi an toàn và lỗi nguy hiểm.** Mọi so sánh đều báo cáo riêng tỉ lệ trả lời sai. Nhờ đó thấy được prompt v2 tốt hơn về độ chính xác nhưng kém hơn về an toàn, điều mà chỉ nhìn độ chính xác sẽ bỏ sót.

### Còn thiếu để đưa vào dùng thật

| Việc | Vì sao |
|---|---|
| Người phụ trách rà lại 163 nhãn | Nhãn hiện do trợ lý AI gán |
| Chạy 1 tháng có `ai_logs`, gán nhãn thêm vài trăm câu thật, đo lại | Tập test 40 câu còn nhỏ, câu mô phỏng chiếm 1/3 |
| Khôi phục kho tài liệu thật trên server và đo lại trên đó | Kho trong bài là bản mô phỏng |
| Sao lưu cơ sở dữ liệu tự động hằng ngày | Bài học từ sự cố mất bảng tài liệu |
| Gửi cảnh báo giám sát qua LINE hoặc Teams thay vì chỉ hiện trên web | Người trực không mở trang giám sát hằng ngày |
| Checklist Quick Reply hỏi đủ thông tin trước khi tạo ticket | Miễn phí với reply token, giảm số lần IT phải hỏi lại |
| Phân loại ticket khi đóng, rồi nối với hệ thống đánh giá kỹ năng | Biết nhân viên yếu ở mảng nào để đào tạo đúng chỗ |
| Che thông tin cá nhân trước khi gửi API, hoặc tự host model | Giảm rủi ro dữ liệu ra nước ngoài |

---

## Phụ lục: tái lập

Xem [README.md](../README.md), mục "Tái lập toàn bộ đánh giá". Các lượt chạy trong báo cáo:

| Lượt chạy | Lệnh |
|---|---|
| `keyword`, `bm25` | Không gọi API |
| `dev_llm120b_full` | 40 câu dev thăm dò, `data/dev_probe_ids.txt` |
| `test_llm20b_full`, `test_llm120b_full` | Thí nghiệm đổi model |
| `test_llm20b_full_v2` | Cải tiến prompt |
| `test_llm20b_full_v2_rulefix` | Tính sau trên log, không gọi API |
| `test_qwen_full_v2`, `test_qwen_topk5_v2` | Thí nghiệm ngữ cảnh |
