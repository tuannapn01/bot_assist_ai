"""Bước 2 của pipeline dữ liệu: gộp nhãn thật + câu mô phỏng, chia dev/test.

Đầu vào : data/labels_real.csv      (107 câu thật đã ẩn danh, đã gán nhãn)
          data/synthetic_cases.csv  (câu mô phỏng phủ các chủ đề dữ liệu thật thiếu)
Đầu ra  : data/eval_set.csv

Chia tập: phân tầng theo (nguồn, nhóm nhãn) với nhóm nhãn = escalate (0) / greeting (301) / tài liệu.
Seed cố định 42. Tập test 40 câu (giới hạn bởi hạn mức 100 lượt/ngày/model của Groq free tier,
xem docs/REPORT.md mục 2). Tập dev dùng để phân tích lỗi và chỉnh ngưỡng; tập test chỉ dùng để báo cáo.
"""
import csv, random, sys
from collections import Counter, defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parent
SEED, TEST_SIZE = 42, 40

def load(path, origin):
    rows = []
    for r in csv.DictReader(path.open(encoding="utf-8-sig")):
        rows.append({
            "origin": origin,
            "department_id": int(r["department_id"]),
            "text": r["text"],
            "gold_id": int(r["gold_id"]),
            "category": r["category"],
            "ambiguous": int(r.get("ambiguous") or 0),
            "n_occurrences": int(r.get("n_occurrences") or 1),
        })
    return rows

def bucket(r):
    g = r["gold_id"]
    return (r["origin"], "escalate" if g == 0 else "greeting" if g == 301 else "document")

def main():
    sys.stdout.reconfigure(encoding="utf-8")
    rows = load(ROOT / "labels_real.csv", "real_pilot") + load(ROOT / "synthetic_cases.csv", "synthetic")
    rng = random.Random(SEED)
    groups = defaultdict(list)
    for r in rows:
        groups[bucket(r)].append(r)
    total = len(rows)
    test_ids = set()
    # phân bổ số câu test cho từng tầng theo tỉ lệ, làm tròn, rồi chỉnh cho đủ TEST_SIZE
    quotas = {b: round(len(g) * TEST_SIZE / total) for b, g in groups.items()}
    diff = TEST_SIZE - sum(quotas.values())
    for b in sorted(groups, key=lambda b: -len(groups[b]))[:abs(diff)]:
        quotas[b] += 1 if diff > 0 else -1
    for b, g in sorted(groups.items()):
        g = sorted(g, key=lambda r: (r["department_id"], r["text"]))
        rng.shuffle(g)
        for r in g[:quotas[b]]:
            test_ids.add(id(r))
    out = []
    for i, r in enumerate(sorted(rows, key=lambda r: (r["origin"], r["department_id"], r["text"])), start=1):
        r = dict(r, id=f"q{i:03d}", split="test" if id(r) in test_ids else "dev")
        out.append(r)
    # id() đổi khi copy -> gán lại split bằng khóa
    keys = {(r["origin"], r["department_id"], r["text"]) for r in rows if id(r) in test_ids}
    for r in out:
        r["split"] = "test" if (r["origin"], r["department_id"], r["text"]) in keys else "dev"
    fields = ["id", "split", "origin", "department_id", "text", "gold_id", "category", "ambiguous", "n_occurrences"]
    with (ROOT / "eval_set.csv").open("w", encoding="utf-8-sig", newline="") as f:
        w = csv.DictWriter(f, fieldnames=fields); w.writeheader(); w.writerows({k: r[k] for k in fields} for r in out)
    print(f"Tổng {len(out)} câu -> eval_set.csv")
    for s in ("dev", "test"):
        part = [r for r in out if r["split"] == s]
        print(f"  {s}: {len(part)} câu | nguồn {dict(Counter(r['origin'] for r in part))} | "
              f"escalate {sum(r['gold_id']==0 for r in part)} greeting {sum(r['gold_id']==301 for r in part)} "
              f"tài liệu {sum(r['gold_id'] not in (0,301) for r in part)} | mơ hồ {sum(r['ambiguous'] for r in part)}")

if __name__ == "__main__":
    main()
