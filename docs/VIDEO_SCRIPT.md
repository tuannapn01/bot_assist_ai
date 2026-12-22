# Kịch bản video 8 đến 12 phút

Trình bày như đang đề xuất sản phẩm với lãnh đạo: vấn đề, giải pháp, kết quả, giới hạn và rủi ro, sau đó demo chạy thật.

## Chuẩn bị trước khi quay

1. Bật Apache và MySQL trong XAMPP.
2. Kiểm tra `app/config.local.php` có `GROQ_API_KEY`.
3. Mở sẵn 4 tab:
   - `http://localhost/bot_assist_ai/slides/index.html`
   - `http://localhost/bot_assist_ai/app/demo.php`
   - `http://localhost/bot_assist_ai/app/ai_monitor.php?days=1` (đăng nhập `admin` / `admin123`)
   - [results/metrics.md](../results/metrics.md) trên GitHub
4. Groq miễn phí cho mỗi model 100 lượt gọi một ngày, hồi lại khoảng 4 lượt mỗi giờ. Phần demo chỉ cần khoảng 10 lượt. Nếu bị giới hạn, bot tự chuyển sang từ khóa dự phòng và trang giám sát ghi nhận. Đó cũng là một điểm đáng demo.

## Phân cảnh

| Thời gian | Màn hình | Nội dung nói |
|---|---|---|
| 0:00 - 1:00 | Slide 1 | Tôi là ..., làm IT. Bài toán thật ở công ty: IT và HR nhận yêu cầu qua chat rời rạc, câu hỏi lặp lại, người giỏi gánh người yếu. Kết quả: bot đúng 90% trên tập test giữ riêng, không trả lời sai chủ đề lần nào, khoảng 1,7 USD mỗi tháng. |
| 1:00 - 2:00 | Slide 2, 3 | Ai đang gặp vấn đề, giai đoạn chạy thử tháng 7 có 169 yêu cầu. Metric kinh doanh và metric kỹ thuật. Nguyên tắc: trả lời sai tệ hơn chuyển người, nên ngưỡng quan trọng nhất là tỉ lệ trả lời sai ≤ 5%. |
| 2:00 - 3:00 | Slide 4 | Dữ liệu: 107 câu thật đã ẩn danh và 56 câu mô phỏng. Dev 123, test 40. Nói rõ tập test nhỏ vì hạn mức API, nên luôn kèm khoảng tin cậy. Nhãn cần người rà lại. |
| 3:00 - 4:00 | Slide 5, 6 | Kiến trúc 5 bước. Vì sao không fine-tune: dữ liệu ít, kho tài liệu đổi hằng tuần. LLM chỉ được chọn ID, không được viết nội dung mới. |
| 4:00 - 5:30 | Slide 7, 8 | Baseline từ khóa 70% và trả lời sai 12,5%. BM25 trả lời sai 22,5%. Thí nghiệm có kiểm soát chỉ đổi model: 120b hơn 20b 15 điểm, chi phí gấp đôi, cả hai không trả lời sai. |
| 5:30 - 6:30 | Slide 9, 10 | Phân tích lỗi trên dev: prompt v1 làm model chuyển người thừa với câu chào và câu ngắn. Prompt v2 tăng độ chính xác của 20b từ 75% lên 87,5%, nhưng sinh 2 ca trả lời sai. Vì vậy chọn triển khai 120b với prompt v1. |
| 6:30 - 9:30 | **Demo** `demo.php` | Xem mục bên dưới |
| 9:30 - 10:30 | Slide 11 + `ai_monitor.php` | Độ trễ khoảng 1 giây, chi phí. Sự cố thật: Groq gỡ model Llama, bot cũ âm thầm chạy bằng từ khóa. Mở trang giám sát để chỉ cảnh báo lỗi LLM. |
| 10:30 - 11:30 | Slide 12, 13, 14 | Responsible AI, human-in-the-loop, ý tưởng riêng là báo cáo "Làm thay". Giới hạn, rủi ro, và đề xuất triển khai rồi giám sát 1 tháng. |

## Câu gõ khi demo

Chọn phòng IT và chế độ "AI (BM25 lọc + LLM)", trừ chỗ có ghi khác:

1. `máy tôi bật không lên`: trả lời đúng tài liệu máy không lên nguồn. Chỉ panel giải thích: top 5 BM25, từ khớp, độ trễ, token.
2. `quen mat khau may tinh`: gõ không dấu vẫn đúng.
3. Đổi sang chế độ **"Từ khóa (cách cũ)"**, gõ `tôi không quên mật khẩu đâu chỉ cần cài phần mềm đọc PDF`. Cách cũ trả lời nhầm tài liệu mật khẩu.
4. Đổi lại **AI**, gõ đúng câu đó. AI chọn tài liệu Cài đặt phần mềm.
5. `tôi cần hỗ trợ gấp`: câu mơ hồ, bot chuyển cho nhân viên.
6. `cho tôi gặp nhân viên`: luật chặn chuyển người ngay, không gọi LLM.
7. Chọn phòng **Nhân sự**, gõ `vợ mình sắp sinh có được nghỉ không`: đúng tài liệu thai sản.
8. Chọn phòng **Nhân sự**, gõ `máy in hết mực rồi`: chủ đề của phòng khác, bot chuyển người, không đoán bừa.
9. Bấm 👍 hoặc 👎 dưới một câu trả lời, rồi mở trang giám sát để thấy phản hồi được ghi nhận.

Nếu muốn demo sự cố model bị gỡ, chạy lệnh sau rồi tải lại trang giám sát:

```bash
php database/simulate_incident.php
```

## Câu chốt

Một hệ thống nhỏ, chạy thật, đo trung thực và biết rõ điểm yếu: tập test nhỏ, nhãn cần rà lại, phụ thuộc nhà cung cấp API. Đề xuất triển khai gpt-oss-120b với prompt v1, giám sát 1 tháng, đo lại trên log thật trước khi mở rộng.
