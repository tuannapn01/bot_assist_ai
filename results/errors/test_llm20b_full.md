# Các ca sai: test_llm20b_full

10 / 40 câu sai.

| id | tập | nguồn | loại | câu | nhãn | dự đoán | quyết định bởi | top BM25 (id:điểm) |
|---|---|---|---|---|---|---|---|---|
| q003 | test | real_pilot | greeting | Helo | 301 | 0 | llm | 101:0, 102:0, 104:0 |
| q006 | test | real_pilot | greeting | Hiii | 301 | 0 | llm | 101:0, 102:0, 104:0 |
| q028 | test | real_pilot | greeting | hi anh | 301 | 0 | llm | 301:4.2013, 101:0, 102:0 |
| q047 | test | real_pilot | specific | nhờ bạn sửa máy | 112 | 0 | llm | 112:9.2392, 107:0.6654, 111:0.6642 |
| q073 | test | real_pilot | greeting | chào bạn yêu | 301 | 0 | llm | 301:6.6817, 201:1.4863, 202:0 |
| q076 | test | real_pilot | greeting | hello | 301 | 0 | llm | 301:2.8797, 201:0, 202:0 |
| q096 | test | real_pilot | specific | tôi muốn hỏi về bảo hiểm xã hội ạ | 201 | 0 | llm | 201:18.1574, 203:0.7917, 202:0.5849 |
| q105 | test | real_pilot | greeting | xin chào bạn | 301 | 0 | llm | 301:9.8955, 201:0, 202:0 |
| q116 | test | synthetic | variant | file trong máy tự đổi đuôi không mở được | 114 | 0 | llm | 114:9.4944, 108:5.3754, 105:4.5589 |
| q121 | test | synthetic | specific | lấy lại giúp file excel hôm qua bị ghi đè | 116 | 0 | llm | 116:11.185, 111:4.2218, 109:3.0949 |
