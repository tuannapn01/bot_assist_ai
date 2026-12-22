# Hướng dẫn gán nhãn bộ đánh giá

Mỗi câu là **tin nhắn đầu tiên** người dùng gửi vào LINE OA của một phòng ban.
Bot chỉ được thấy tài liệu của phòng ban đó và tài liệu dùng chung (`department_id = null`).

## Nhãn `gold_id`

| Giá trị | Khi nào dùng |
|---|---|
| ID tài liệu | Tin nhắn nêu **một vấn đề cụ thể** mà tài liệu đó trả lời được, kể cả viết sai chính tả, không dấu, diễn đạt khác. Câu hỏi cá nhân nhưng tài liệu chỉ ra cách tự tra cứu (ví dụ "tôi còn bao nhiêu ngày phép") cũng gán tài liệu đó. |
| `301` (Lời chào) | Chỉ chào hỏi hoặc tự giới thiệu, **không kèm yêu cầu nào**. |
| `0` (chuyển nhân sự) | Mọi trường hợp còn lại: yêu cầu mơ hồ chưa rõ vấn đề, đòi gặp người thật hoặc đòi tạo ticket, tin nhắn nối tiếp không có ngữ cảnh ("vẫn không được"), tin rác, câu ngoài phạm vi, và câu thuộc **phòng ban khác** (bot của phòng này không có tài liệu đó). |

Quy tắc cốt lõi: **trả lời sai chủ đề tệ hơn chuyển cho người**. Khi phân vân giữa một tài liệu và `0`, chọn `0`, trừ trường hợp có tài liệu là quy trình chung cho đúng loại yêu cầu đó (ví dụ "máy hỏng" → `112` Báo hỏng và sửa chữa thiết bị, vì tài liệu này chính là bước tiếp nhận báo hỏng).

## Nhãn `category`

| category | Ý nghĩa |
|---|---|
| `specific` | Nêu rõ vấn đề, diễn đạt bình thường |
| `variant` | Nêu rõ vấn đề nhưng sai chính tả, không dấu, viết tắt, tiếng Anh, hoặc có chữ gây nhiễu (từ khóa của tài liệu khác, câu phủ định) |
| `greeting` | Chỉ chào hỏi |
| `vague` | Có ý cần hỗ trợ nhưng chưa rõ vấn đề |
| `followup` | Nối tiếp một cuộc trò chuyện trước, không tự đứng được |
| `human_request` | Đòi gặp nhân viên hoặc đòi tạo ticket |
| `cross_dept` | Chủ đề của phòng ban khác |
| `out_of_scope` | Không liên quan công việc hỗ trợ, hoặc không có tài liệu |
| `noise` | Tin rác, tin thử, chỉ có đường link |

## Cờ `ambiguous`

Đặt `1` nếu hai người gán nhãn hợp lý có thể chọn khác nhau. Kết quả được báo cáo cả trên toàn bộ tập và trên phần không mơ hồ.

## Người gán nhãn

Nhãn ban đầu do trợ lý AI (Claude) gán theo hướng dẫn này, **cần chủ dự án rà lại** trước khi coi là nhãn chuẩn. Đây là một giới hạn đã nêu trong báo cáo.
