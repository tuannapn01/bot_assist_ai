"""Bước 1 của pipeline dữ liệu: chuẩn hóa + ẩn danh tin nhắn thật.

Đầu vào : data/raw/first_messages.tsv  (KHÔNG commit - xuất từ DB thật:
          tin nhắn ĐẦU TIÊN của mỗi ticket, giai đoạn chạy thử 04-20/07/2026)
Đầu ra  : data/raw/real_candidates.csv (KHÔNG commit) - danh sách câu đã ẩn danh,
          đã gộp trùng, để gán nhãn thủ công theo data/labeling_guideline.md.

Ẩn danh: bỏ mã ticket/mã người dùng LINE, che địa chỉ IP/URL, số điện thoại, email,
tên riêng đã biết (danh sách bên dưới). Gộp các câu trùng sau khi chuẩn hóa để tránh
cùng một câu nằm ở cả tập dev và test (rò rỉ dữ liệu).
"""
import csv, re, sys, unicodedata
from pathlib import Path

ROOT = Path(__file__).resolve().parent
RAW = ROOT / "raw" / "first_messages.tsv"
OUT = ROOT / "raw" / "real_candidates.csv"

KNOWN_NAMES = ["tuấn", "tuan"]  # tên riêng xuất hiện trong dữ liệu chạy thử (không phân biệt hoa thường)
KNOWN_NAMES_CASE = ["Công"]      # phân biệt hoa thường để không che nhầm chữ "công ty"

def mask(text: str) -> str:
    t = text.replace("\r", " ").replace("\n", " ").strip()
    t = re.sub(r"https?://\S+", "[URL]", t)
    t = re.sub(r"\b\d{1,3}(\.\d{1,3}){3}\b", "[IP]", t)
    t = re.sub(r"\b0\d{9,10}\b", "[SĐT]", t)
    t = re.sub(r"\S+@\S+", "[EMAIL]", t)
    for n in KNOWN_NAMES:
        t = re.sub(rf"\b{n}\b", "[TÊN]", t, flags=re.IGNORECASE)
    for n in KNOWN_NAMES_CASE:
        t = re.sub(rf"\b{n}\b", "[TÊN]", t)
    return re.sub(r"\s+", " ", t).strip()

def norm_key(text: str) -> str:
    t = unicodedata.normalize("NFC", text).lower()
    return re.sub(r"[\s\.\!\?,]+", " ", t).strip()

def main():
    sys.stdout.reconfigure(encoding="utf-8")
    rows = list(csv.DictReader(RAW.open(encoding="utf-8"), delimiter="\t"))
    seen, out = {}, []
    for r in rows:
        msg = mask(r["message"])
        key = (r["department_id"], norm_key(msg))
        if not key[1]:
            continue
        if key in seen:
            seen[key]["n_occurrences"] += 1
            continue
        item = {"department_id": int(r["department_id"]), "text": msg, "n_occurrences": 1}
        seen[key] = item
        out.append(item)
    with OUT.open("w", encoding="utf-8-sig", newline="") as f:
        w = csv.DictWriter(f, fieldnames=["department_id", "text", "n_occurrences"])
        w.writeheader(); w.writerows(out)
    print(f"{len(rows)} tin nhắn đầu -> {len(out)} câu duy nhất sau chuẩn hóa/ẩn danh -> {OUT.name}")

if __name__ == "__main__":
    sys.exit(main())
