"""Tính metric cho mọi lượt chạy trong results/runs/ và xuất bảng + danh sách lỗi.

Chạy:  python eval/analyze.py
Ra:    results/metrics.json, results/metrics.md, results/errors/<run>.md

Metric (giải thích chi tiết ở docs/REPORT.md mục 1 và 4):
- accuracy           : dự đoán trùng nhãn vàng (tài liệu đúng, hoặc 0 = chuyển người đúng lúc)
- wrong_answer_rate  : bot TRẢ LỜI nhưng sai chủ đề (pred != 0 và pred != gold). Lỗi đắt nhất:
                       người dùng nhận hướng dẫn sai. Ngưỡng chấp nhận đặt ở mục 1.
- escalation_recall  : trong các câu PHẢI chuyển người (gold = 0), tỉ lệ bot chuyển đúng
- automation_rate    : trong các câu CÓ tài liệu trả lời (gold != 0), tỉ lệ bot tự trả lời đúng
                       -> metric kinh doanh: phần việc nhân sự không phải làm
- latency p50/p95, token trung bình, chi phí ước tính mỗi 1.000 yêu cầu (giá Groq trong PRICES)
Khoảng tin cậy 95% của accuracy theo Wilson (tập test chỉ 40 câu nên khoảng khá rộng).
"""
import csv, json, math, sys
from collections import Counter, defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
RUNS = ROOT / "results" / "runs"
# USD / 1 triệu token (input, output) - trang https://console.groq.com/docs/models, đọc ngày 2026-12-22
PRICES = {"openai/gpt-oss-20b": (0.17, 0.36), "openai/gpt-oss-120b": (0.33, 0.71), "qwen/qwen3.8-27b": (0.80, 4.00)}


def wilson(k, n, z=1.96):
    if n == 0:
        return (0.0, 0.0)
    p = k / n
    d = 1 + z * z / n
    c = (p + z * z / (2 * n)) / d
    h = z * math.sqrt(p * (1 - p) / n + z * z / (4 * n * n)) / d
    return (max(0.0, c - h), min(1.0, c + h))


def pct(values, q):
    if not values:
        return 0
    v = sorted(values)
    i = min(len(v) - 1, max(0, math.ceil(q / 100 * len(v)) - 1))
    return v[i]


def metrics(rows, model=None):
    n = len(rows)
    if n == 0:
        return None
    ok = sum(r["correct"] for r in rows)
    answered = [r for r in rows if r["pred"] != 0]
    wrong = [r for r in answered if r["pred"] != r["gold"]]
    esc = [r for r in rows if r["gold"] == 0]
    doc = [r for r in rows if r["gold"] != 0]
    lo, hi = wilson(ok, n)
    llm = [r for r in rows if r.get("llm_status") == "ok"]
    m = {
        "n": n,
        "accuracy": ok / n, "acc_ci95": [lo, hi],
        "wrong_answer_rate": len(wrong) / n,
        "escalation_recall": (sum(r["pred"] == 0 for r in esc) / len(esc)) if esc else None,
        "automation_rate": (sum(r["correct"] for r in doc) / len(doc)) if doc else None,
        "answer_rate": len(answered) / n,
    }
    if llm:
        lat = [r["llm_latency_ms"] for r in llm]
        pt = sum(r["prompt_tokens"] for r in llm) / len(llm)
        ct = sum(r["completion_tokens"] for r in llm) / len(llm)
        m.update({
            "llm_calls": len(llm),
            "latency_p50_ms": pct(lat, 50), "latency_p95_ms": pct(lat, 95),
            "avg_prompt_tokens": round(pt), "avg_completion_tokens": round(ct),
        })
        if model in PRICES:
            pin, pout = PRICES[model]
            m["usd_per_1000_requests"] = round(1000 * (pt * pin + ct * pout) / 1e6, 4)
        m["gold_in_candidates"] = sum(r["gold_in_candidates"] for r in rows) / n
    m["llm_errors"] = dict(Counter(r["llm_status"] for r in rows if r.get("llm_status") not in (None, "ok")))
    m["decided_by"] = dict(Counter(r["decided_by"] for r in rows))
    return m


def load_labels():
    """Nhãn hiện tại trong data/eval_set.csv. Người rà nhãn sửa file này rồi chạy lại analyze.py là
    điểm được tính lại, không cần gọi lại LLM (dự đoán của model không phụ thuộc nhãn)."""
    with (ROOT / "data" / "eval_set.csv").open(encoding="utf-8-sig", newline="") as f:
        return {r["id"]: r for r in csv.DictReader(f)}


LABELS = load_labels()


def load(path):
    rows = [json.loads(l) for l in path.read_text(encoding="utf-8").splitlines() if l.strip()]
    for r in rows:
        lab = LABELS.get(r["id"])
        if lab is None or lab["text"] != r["text"]:
            raise SystemExit(f"{path.name}: câu {r['id']} không khớp eval_set.csv (chỉ được sửa cột nhãn, không sửa id/text)")
        r["gold"], r["category"], r["ambiguous"] = int(lab["gold_id"]), lab["category"], int(lab["ambiguous"])
        r["correct"] = r["pred"] == r["gold"]
        r["gold_in_candidates"] = r["gold"] == 0 or r["gold"] in r["candidate_ids"]
    return rows


def fmt(x, p=False):
    if x is None:
        return "-"
    return f"{100 * x:.1f}%" if p else str(x)


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    all_metrics = {}
    md = ["# Kết quả đánh giá", "", "Sinh tự động bởi `eval/analyze.py` từ các file `results/runs/*.jsonl`.", ""]
    (ROOT / "results" / "errors").mkdir(exist_ok=True)
    for f in sorted(RUNS.glob("*.jsonl")):
        run = f.stem
        if run.startswith("smoke"):
            continue
        rows = load(f)
        meta_p = f.with_suffix("").with_suffix(".meta.json")
        meta = json.loads(meta_p.read_text(encoding="utf-8")) if meta_p.exists() else {}
        model = meta.get("options", {}).get("model") if meta.get("options", {}).get("method") == "pipeline" else None
        res = {}
        for split in ("dev", "test"):
            part = [r for r in rows if r["split"] == split]
            if not part:
                continue
            res[split] = metrics(part, model)
            res[split + "_unambiguous"] = metrics([r for r in part if not r["ambiguous"]], model)
            res[split + "_real"] = metrics([r for r in part if r["origin"] == "real_pilot"], model)
            res[split + "_synthetic"] = metrics([r for r in part if r["origin"] == "synthetic"], model)
            by_cat = defaultdict(list)
            for r in part:
                by_cat[r["category"]].append(r)
            res[split + "_by_category"] = {c: {"n": len(v), "accuracy": sum(x["correct"] for x in v) / len(v)} for c, v in sorted(by_cat.items())}
        all_metrics[run] = {"meta": meta, "model": model, **res}

        # danh sách lỗi
        errs = [r for r in rows if not r["correct"]]
        lines = [f"# Các ca sai: {run}", "", f"{len(errs)} / {len(rows)} câu sai.", "",
                 "| id | tập | nguồn | loại | câu | nhãn | dự đoán | quyết định bởi | top BM25 (id:điểm) |", "|---|---|---|---|---|---|---|---|---|"]
        for r in errs:
            top = ", ".join(f"{i}:{s}" for i, s in r.get("retrieval_top3", []))
            lines.append(f"| {r['id']} | {r['split']} | {r['origin']} | {r['category']} | {r['text'].replace('|', '/')} | {r['gold']} | {r['pred']} | {r['decided_by']} | {top} |")
        (ROOT / "results" / "errors" / f"{run}.md").write_text("\n".join(lines) + "\n", encoding="utf-8")

    # bảng tổng hợp
    for split in ("test", "dev"):
        md += [f"## Tập {split}", "",
               "| Lượt chạy | n | Accuracy (CI 95%) | Trả lời sai | Chuyển người đúng | Tự động hóa | p50 / p95 LLM (ms) | Token vào / ra | USD / 1.000 yêu cầu |",
               "|---|---|---|---|---|---|---|---|---|"]
        for run, m in all_metrics.items():
            x = m.get(split)
            if not x:
                continue
            ci = f"{100 * x['accuracy']:.1f}% ({100 * x['acc_ci95'][0]:.0f}-{100 * x['acc_ci95'][1]:.0f})"
            lat = f"{x['latency_p50_ms']} / {x['latency_p95_ms']}" if "latency_p50_ms" in x else "-"
            tok = f"{x['avg_prompt_tokens']} / {x['avg_completion_tokens']}" if "avg_prompt_tokens" in x else "-"
            md.append(f"| {run} | {x['n']} | {ci} | {fmt(x['wrong_answer_rate'], 1)} | {fmt(x['escalation_recall'], 1)} | "
                      f"{fmt(x['automation_rate'], 1)} | {lat} | {tok} | {x.get('usd_per_1000_requests', '-')} |")
        md.append("")
    (ROOT / "results" / "metrics.json").write_text(json.dumps(all_metrics, ensure_ascii=False, indent=2), encoding="utf-8")
    (ROOT / "results" / "metrics.md").write_text("\n".join(md), encoding="utf-8")
    print("\n".join(md))


if __name__ == "__main__":
    main()
