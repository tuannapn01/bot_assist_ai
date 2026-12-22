"""Điền số liệu THẬT từ results/metrics.json vào slide và README, để tài liệu không lệch với log.

Chạy sau eval/analyze.py:   python eval/build_docs.py
Ra: slides/index.html (từ slides/template.html), bảng kết quả trong README.md
"""
import csv, json, sys
from collections import Counter
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
M = json.loads((ROOT / "results" / "metrics.json").read_text(encoding="utf-8"))
OFF = json.loads((ROOT / "results" / "offline_experiments.json").read_text(encoding="utf-8"))
DEPLOY = "test_llm120b_full"          # cấu hình triển khai (docs/REPORT.md mục 7)
REQ_PER_DAY = 100                      # giả định lưu lượng toàn công ty, xem REPORT mục 7

ROWS = [  # (run, nhãn hiển thị)
    ("keyword", "Từ khóa (cách cũ, baseline)"),
    ("bm25", "BM25 + ngưỡng (cổ điển)"),
    ("test_llm20b_full", "LLM 20b · prompt v1"),
    ("test_llm120b_full", "LLM 120b · prompt v1 (triển khai)"),
    ("test_llm20b_full_v2", "LLM 20b · prompt v2"),
    ("test_llm20b_full_v2_rulefix", "LLM 20b · v2 + luật bổ sung*"),
]
EXTRA_README = [
    ("test_qwen_full_v2", "LLM qwen3.8-27b (preview) · v2 · toàn bộ tài liệu"),
    ("test_qwen_topk5_v2", "LLM qwen3.8-27b (preview) · v2 · BM25 top-5"),
]


def p(x, d=1):
    return "-" if x is None else f"{100 * x:.{d}f}%".replace(".0%", "%")


def t(run):
    return M.get(run, {}).get("test")


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    dep, kw = t(DEPLOY), t("keyword")
    m20, m120 = t("test_llm20b_full"), t("test_llm120b_full")
    v2, rf = t("test_llm20b_full_v2"), t("test_llm20b_full_v2_rulefix")
    qf, qk = t("test_qwen_full_v2"), t("test_qwen_topk5_v2")
    invalid = sum(t(r).get("llm_errors", {}).get("invalid_id", 0) for r, _ in ROWS if t(r))
    kpi = {
        "dep_acc": p(dep["accuracy"]), "dep_wrong": p(dep["wrong_answer_rate"]), "kw_wrong": p(kw["wrong_answer_rate"]),
        "dep_cost": f"{dep['usd_per_1000_requests']:.2f}",
        "month_cost": f"{dep['usd_per_1000_requests'] * REQ_PER_DAY * 30 / 1000:.2f}",
        "dep_lat": f"{dep['latency_p50_ms']} / {dep['latency_p95_ms']}",
        "model_gain": f"{100 * (m120['accuracy'] - m20['accuracy']):.1f}".replace(".0", ""),
        "model_cost_x": f"{m120['usd_per_1000_requests'] / m20['usd_per_1000_requests']:.1f}".replace(".0", ""),
        "rulefix_acc": p(rf["accuracy"]) if rf else "-", "rulefix_wrong": p(rf["wrong_answer_rate"]) if rf else "-",
        "recall5": p(OFF["recall_at_k"]["all"]["5"]),
        "topk_tok": (p(1 - qk["avg_prompt_tokens"] / qf["avg_prompt_tokens"], 0) if qf and qk and qf["n"] == qk["n"] == 40 else "-"),
        "cache": p(OFF["cache"]["hit_rate_upper_bound"], 0),
        "invalid_ids": str(invalid),
        "pilot_tickets": "169", "pilot_bot_rate": "63%",
    }
    main_rows = []
    for run, label in ROWS:
        x = t(run)
        if not x:
            continue
        main_rows.append({"label": label, "acc": x["accuracy"], "ci": x["acc_ci95"], "wrong": x["wrong_answer_rate"],
                          "esc": x["escalation_recall"], "auto": x["automation_rate"], "p95": x.get("latency_p95_ms"),
                          "cost": x.get("usd_per_1000_requests"), "hl": run == DEPLOY})

    def rows_cmp(a, b):
        return [
            ["Độ chính xác", p(a["accuracy"]), p(b["accuracy"])],
            ["Trả lời sai chủ đề", p(a["wrong_answer_rate"]), p(b["wrong_answer_rate"])],
            ["Chuyển người đúng", p(a["escalation_recall"]), p(b["escalation_recall"])],
            ["Tự động hóa", p(a["automation_rate"]), p(b["automation_rate"])],
            ["Độ trễ p50 / p95 (ms)", f"{a['latency_p50_ms']} / {a['latency_p95_ms']}", f"{b['latency_p50_ms']} / {b['latency_p95_ms']}"],
            ["USD / 1.000 yêu cầu", f"{a['usd_per_1000_requests']:.3f}", f"{b['usd_per_1000_requests']:.3f}"],
        ]
    v2_rows = rows_cmp(m20, v2)
    g1 = M["test_llm20b_full"]["test_by_category"].get("greeting", {})
    g2 = M["test_llm20b_full_v2"]["test_by_category"].get("greeting", {})
    v2_rows.insert(1, ["Riêng câu chào hỏi", p(g1.get("accuracy")), p(g2.get("accuracy"))])

    D = M[DEPLOY]
    cat = D["test_by_category"]
    fair = [
        ["Câu thật (đã ẩn danh)", D["test_real"]["n"], p(D["test_real"]["accuracy"])],
        ["Câu mô phỏng", D["test_synthetic"]["n"], p(D["test_synthetic"]["accuracy"])],
        ["Diễn đạt chuẩn (specific)", cat.get("specific", {}).get("n", 0), p(cat.get("specific", {}).get("accuracy"))],
        ["Không dấu / sai chính tả / bẫy (variant)", cat.get("variant", {}).get("n", 0), p(cat.get("variant", {}).get("accuracy"))],
        ["Bỏ câu gắn cờ mơ hồ", D["test_unambiguous"]["n"], p(D["test_unambiguous"]["accuracy"])],
    ]
    # phân bố loại câu trong bộ đánh giá
    rows = list(csv.DictReader((ROOT / "data" / "eval_set.csv").open(encoding="utf-8-sig")))
    cnt = Counter((r["category"], r["origin"]) for r in rows)
    cats = sorted({r["category"] for r in rows}, key=lambda c: -(cnt[(c, "real_pilot")] + cnt[(c, "synthetic")]))
    data_dist = [[c, cnt[(c, "real_pilot")], cnt[(c, "synthetic")]] for c in cats]

    R = {"kpi": kpi, "main": main_rows, "model_rows": rows_cmp(m20, m120), "v2_rows": v2_rows,
         "fair_rows": fair, "data_dist": data_dist}
    tpl = (ROOT / "slides" / "template.html").read_text(encoding="utf-8")
    (ROOT / "slides" / "index.html").write_text(tpl.replace("/*RESULTS_JSON*/null", json.dumps(R, ensure_ascii=False)), encoding="utf-8")

    # bảng README
    lines = ["| Cấu hình | Độ chính xác (CI 95%) | Trả lời sai chủ đề | Chuyển người đúng | Tự động hóa | p95 LLM | USD / 1.000 yêu cầu |",
             "|---|---|---|---|---|---|---|"]
    readme_rows = main_rows + [{"label": l, "acc": t(r)["accuracy"], "ci": t(r)["acc_ci95"], "wrong": t(r)["wrong_answer_rate"], "esc": t(r)["escalation_recall"], "auto": t(r)["automation_rate"], "p95": t(r).get("latency_p95_ms"), "cost": t(r).get("usd_per_1000_requests"), "hl": False} for r, l in EXTRA_README if t(r)]
    for r in readme_rows:
        lines.append(f"| {'**' + r['label'] + '**' if r['hl'] else r['label']} | {p(r['acc'])} ({100 * r['ci'][0]:.0f}-{100 * r['ci'][1]:.0f}) | "
                     f"{p(r['wrong'])} | {p(r['esc'])} | {p(r['auto'])} | {str(r['p95']) + ' ms' if r['p95'] else '-'} | {r['cost'] if r['cost'] else '-'} |")
    lines.append("")
    lines.append("\\* Tính sau trên log (không gọi lại API) sau khi thêm luật chặn rút ra từ một lỗi trên tập test, nên lạc quan.")
    readme = (ROOT / "README.md").read_text(encoding="utf-8")
    start, end = "<!-- RESULTS_TABLE -->", "<!-- /RESULTS_TABLE -->"
    if end in readme:
        readme = readme[:readme.index(start)] + start + "\n" + "\n".join(lines) + "\n" + readme[readme.index(end):]
    else:
        readme = readme.replace(start, start + "\n" + "\n".join(lines) + "\n" + end)
    (ROOT / "README.md").write_text(readme, encoding="utf-8")
    print(json.dumps(kpi, ensure_ascii=False, indent=1))


if __name__ == "__main__":
    main()
