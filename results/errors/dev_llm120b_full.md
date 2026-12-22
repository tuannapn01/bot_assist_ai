# Các ca sai: dev_llm120b_full

6 / 40 câu sai.

| id | tập | nguồn | loại | câu | nhãn | dự đoán | quyết định bởi | top BM25 (id:điểm) |
|---|---|---|---|---|---|---|---|---|
| q004 | dev | real_pilot | greeting | Hi IT | 301 | 0 | llm | 301:4.2013, 101:0, 102:0 |
| q033 | dev | real_pilot | specific | máy hỏng | 112 | 0 | llm | 112:9.3477, 107:0.6654, 111:0.6642 |
| q046 | dev | real_pilot | specific | mật khẩu | 102 | 0 | llm | 102:9.3009, 105:6.7313, 114:4.0163 |
| q054 | dev | real_pilot | greeting | tôi là [TÊN] it đây | 301 | 0 | llm | 101:2.0704, 105:1.8496, 114:1.295 |
| q128 | dev | synthetic | specific | màn hình bị sọc ngang | 112 | 0 | llm | 109:5.2088, 105:4.9777, 106:1.3373 |
| q148 | dev | synthetic | specific | công ty có chế độ du lịch hằng năm không | 206 | 0 | llm | 206:8.8991, 202:4.0918, 203:3.9356 |
