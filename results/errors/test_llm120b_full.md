# Các ca sai: test_llm120b_full

4 / 40 câu sai.

| id | tập | nguồn | loại | câu | nhãn | dự đoán | quyết định bởi | top BM25 (id:điểm) |
|---|---|---|---|---|---|---|---|---|
| q006 | test | real_pilot | greeting | Hiii | 301 | 0 | llm | 101:0, 102:0, 104:0 |
| q047 | test | real_pilot | specific | nhờ bạn sửa máy | 112 | 0 | llm | 112:9.2392, 107:0.6654, 111:0.6642 |
| q116 | test | synthetic | variant | file trong máy tự đổi đuôi không mở được | 114 | 0 | llm | 114:9.4944, 108:5.3754, 105:4.5589 |
| q162 | test | synthetic | specific | vợ mình sắp sinh mình có được nghỉ không | 202 | 0 | llm | 202:7.3004, 204:1.835, 203:1.7492 |
