<?php
// Web demo: mô phỏng khung chat LINE để thử bot mà không cần LINE OA thật.
// Gọi api/match.php (chỉ mở cho localhost khi chưa đặt API_TOKEN), hiển thị câu trả lời
// kèm phần GIẢI THÍCH: vì sao chọn tài liệu này (BM25 + từ khớp), ai quyết định, độ trễ, token.
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
$public_page = true;
$hide_topbar_search = true;
$departments = $mysqli->query("SELECT id, name FROM departments ORDER BY id")->fetch_all(MYSQLI_ASSOC);
require __DIR__ . '/includes/header.php';
?>
<style>
.demo-wrap { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 20px; }
@media (max-width: 900px) { .demo-wrap { grid-template-columns: 1fr; } }
.chat-box { background: #fff; border: 1px solid var(--color-border); border-radius: var(--radius); display: flex; flex-direction: column; height: 560px; }
.chat-head { padding: 10px 14px; background: #06c755; color: #fff; border-radius: var(--radius) var(--radius) 0 0; font-weight: bold; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
.chat-head select { padding: 3px 6px; border-radius: 4px; border: none; }
.chat-log { flex: 1; overflow-y: auto; padding: 14px; background: #8cabd9; }
.bubble { max-width: 80%; padding: 8px 12px; border-radius: 14px; margin: 6px 0; white-space: pre-wrap; line-height: 1.4; font-size: 14px; }
.bubble.user { background: #a1e56c; margin-left: auto; }
.bubble.bot { background: #fff; }
.bubble.escalate { background: #fff4e5; border: 1px solid var(--color-warning); }
.bubble .meta { display: block; font-size: 11px; color: #666; margin-top: 4px; }
.bubble .fb button { border: none; background: none; cursor: pointer; font-size: 14px; }
.chat-input { display: flex; gap: 8px; padding: 10px; border-top: 1px solid var(--color-border); }
.chat-input input { flex: 1; padding: 9px; border: 1px solid var(--color-border); border-radius: 18px; }
.explain { background: #fff; border: 1px solid var(--color-border); border-radius: var(--radius); padding: 14px; font-size: 13px; height: 560px; overflow-y: auto; }
.explain h3 { margin-top: 0; }
.explain table { width: 100%; border-collapse: collapse; margin: 8px 0; }
.explain td, .explain th { border-bottom: 1px solid var(--color-border); padding: 4px 6px; text-align: left; vertical-align: top; }
.explain tr.cand td { background: #f0f7ff; }
.explain tr.chosen td { background: #e6f6ec; font-weight: bold; }
.pill { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 11px; background: #eef; margin: 1px; }
.samples button { margin: 3px; font-size: 12px; padding: 4px 8px; border-radius: 12px; border: 1px solid var(--color-border); background: #fff; cursor: pointer; }
</style>

<h2>Demo trợ lý hỗ trợ nội bộ</h2>
<p class="note">Mô phỏng khung chat LINE. Bot chỉ được chọn câu trả lời trong kho tài liệu đã duyệt; không chắc chắn thì chuyển cho nhân viên. Bên phải là phần giải thích cho từng quyết định.</p>
<div class="samples">Thử nhanh:
    <?php foreach (['máy tôi bật không lên', 'quen mat khau may tinh', 'outlook không gửi được mail', 'tôi không quên mật khẩu đâu chỉ cần cài phần mềm đọc PDF', 'tôi cần hỗ trợ gấp', 'cho tôi gặp nhân viên', 'hello'] as $s): ?>
        <button type="button" onclick="sendText(this.textContent)"><?= h($s) ?></button>
    <?php endforeach; ?>
</div>

<div class="demo-wrap">
    <div class="chat-box">
        <div class="chat-head">
            <span>LINE OA</span>
            <select id="dept"><?php foreach ($departments as $d): ?><option value="<?= $d['id'] ?>"><?= h($d['name']) ?></option><?php endforeach; ?></select>
            <select id="method">
                <option value="pipeline">AI (BM25 lọc + LLM)</option>
                <option value="keyword">Từ khóa (cách cũ)</option>
                <option value="bm25">BM25 (mô hình cổ điển)</option>
            </select>
        </div>
        <div class="chat-log" id="log"></div>
        <form class="chat-input" onsubmit="event.preventDefault(); sendText(document.getElementById('msg').value);">
            <input id="msg" placeholder="Nhập tin nhắn..." autocomplete="off">
            <button class="btn btn-primary" type="submit">Gửi</button>
        </form>
    </div>
    <div class="explain" id="explain"><h3>Giải thích quyết định</h3><p class="note">Gửi một tin nhắn để xem bot đã cân nhắc những tài liệu nào.</p></div>
</div>

<script>
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const labels = {llm: 'LLM quyết định', keyword: 'So khớp từ khóa', keyword_fallback: 'LLM lỗi, dùng từ khóa dự phòng', bm25: 'BM25 + ngưỡng',
                rule_human: 'Luật: người dùng đòi gặp nhân viên', rule_non_text: 'Luật: không phải tin nhắn chữ', no_documents: 'Không có tài liệu'};
function bubble(html, cls) { const d = document.createElement('div'); d.className = 'bubble ' + cls; d.innerHTML = html; const log = document.getElementById('log'); log.appendChild(d); log.scrollTop = log.scrollHeight; return d; }
async function sendText(text) {
    text = (text || '').trim(); if (!text) return;
    document.getElementById('msg').value = '';
    bubble(esc(text), 'user');
    const wait = bubble('...', 'bot');
    try {
        const r = await fetch('api/match.php', {method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({department_id: +document.getElementById('dept').value, text, method: document.getElementById('method').value})});
        const d = await r.json();
        if (d.error) { wait.textContent = 'Lỗi: ' + d.error; return; }
        wait.className = 'bubble ' + (d.escalate ? 'escalate' : 'bot');
        wait.innerHTML = esc(d.escalate ? 'Mình đã chuyển yêu cầu cho nhân viên phụ trách, bạn chờ chút nhé.' : d.reply)
            + `<span class="meta">${esc(labels[d.decided_by] || d.decided_by)} · ${d.latency_ms} ms`
            + (d.log_id ? ` · <span class="fb">Hữu ích? <button title="Đúng" onclick="fb(${d.log_id},1,this)">👍</button><button title="Sai" onclick="fb(${d.log_id},0,this)">👎</button></span>` : '') + `</span>`;
        explain(d, text);
    } catch (e) { wait.textContent = 'Không gọi được API: ' + e; }
}
async function fb(id, helpful, el) {
    await fetch('api/feedback.php', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({log_id: id, helpful})});
    el.parentElement.textContent = helpful ? 'Cảm ơn bạn!' : 'Đã ghi nhận, sẽ rà lại.';
}
function explain(d, text) {
    const cand = new Set(d.candidate_ids || []);
    let h = `<h3>Giải thích quyết định</h3><p><b>Tin nhắn:</b> ${esc(text)}</p>`;
    h += `<p><b>Kết quả:</b> ${d.escalate ? '<span style="color:var(--color-warning)">Chuyển nhân viên</span>' : 'Trả lời bằng tài liệu #' + d.matched_id + ' ' + esc(d.matched_title)}<br>`;
    h += `<b>Quyết định bởi:</b> ${esc(labels[d.decided_by] || d.decided_by)}</p>`;
    if (d.llm) h += `<p><b>LLM:</b> ${esc(d.llm.model)} · trạng thái ${esc(d.llm.status)} · ${d.llm.latency_ms} ms · ${d.llm.prompt_tokens} token vào / ${d.llm.completion_tokens} token ra${d.llm.error ? '<br><span style="color:var(--color-danger)">' + esc(d.llm.error) + '</span>' : ''}</p>`;
    if (d.context_mode) h += `<p><b>Ngữ cảnh gửi cho LLM:</b> ${d.context_mode === 'topk' ? cand.size + ' tài liệu do BM25 lọc (tô xanh)' : 'toàn bộ tài liệu của phòng ban'}</p>`;
    h += `<p><b>Top 5 tài liệu theo BM25</b> (điểm càng cao càng liên quan; cột cuối là các từ trùng với tin nhắn, đã bỏ dấu):</p><table><tr><th>#</th><th>Tài liệu</th><th>Điểm</th><th>Từ khớp</th></tr>`;
    for (const r of d.retrieval || []) {
        const cls = r.id === d.matched_id ? 'chosen' : (cand.has(r.id) && d.context_mode === 'topk' ? 'cand' : '');
        h += `<tr class="${cls}"><td>${r.id}</td><td>${esc(r.title)}</td><td>${r.score}</td><td>${(r.terms || []).map(t => '<span class="pill">' + esc(t) + '</span>').join('')}</td></tr>`;
    }
    h += `</table><p class="note">Bot chỉ được chọn tài liệu trong danh sách đã duyệt. LLM trả về ID không có trong danh sách sẽ bị loại (chống bịa). Người dùng gõ "gặp nhân viên", "ticket"... thì luôn chuyển người.</p>`;
    document.getElementById('explain').innerHTML = h;
}
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
