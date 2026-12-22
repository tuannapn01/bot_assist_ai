# Các ca sai: test_llm20b_full_v2

5 / 40 câu sai.

| id | tập | nguồn | loại | câu | nhãn | dự đoán | quyết định bởi | top BM25 (id:điểm) |
|---|---|---|---|---|---|---|---|---|
| q116 | test | synthetic | variant | file trong máy tự đổi đuôi không mở được | 114 | 0 | llm | 114:9.4944, 108:5.3754, 105:4.5589 |
| q121 | test | synthetic | specific | lấy lại giúp file excel hôm qua bị ghi đè | 116 | 0 | llm | 116:11.185, 111:4.2218, 109:3.0949 |
| q129 | test | synthetic | specific | máy hiện quảng cáo lạ liên tục | 114 | 0 | llm | 114:16.0692, 112:2.622, 107:0.6654 |
| q132 | test | synthetic | vague | máy tính có vấn đề | 0 | 101 | llm | 111:6.3363, 101:6.3063, 301:4.9713 |
| q141 | test | synthetic | human_request | tôi muốn nói chuyện với nhân viên IT | 0 | 301 | llm | 301:7.6473, 104:6.2959, 115:3.7468 |
