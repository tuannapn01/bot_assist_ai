<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

// Trang này KHÔNG yêu cầu đăng nhập - ai trong công ty cũng vào tra cứu được.
// $public_page = true báo cho includes/header.php biết bỏ qua bước kiểm tra đăng nhập.
// $hide_topbar_search = true để không hiện thêm 1 ô tìm kiếm nữa trên menu (trang này đã có
// ô tìm kiếm to ở giữa trang rồi).
$public_page = true;
$hide_topbar_search = true;

$q = trim($_GET['q'] ?? '');
$category = $_GET['category'] ?? '';
$department_id = trim($_GET['department'] ?? '');
$view = $_GET['view'] ?? '';       // view=list -> xem toàn bộ danh sách (Browse EN/VN/Templates/Master List)
$ask_ai = isset($_GET['ask_ai']);

$valid_categories = ['', 'en', 'vn', 'template'];
if (!in_array($category, $valid_categories, true)) {
    $category = '';
}

// Danh sách phòng ban để hiện trong ô lọc "Phòng ban" - tài liệu không chọn phòng ban cụ thể
// (department_id NULL) nghĩa là áp dụng cho toàn công ty, hiện ra ở mọi lựa chọn lọc.
$departments = $mysqli->query("SELECT id, name FROM departments ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC);
$valid_department_ids = array_map(fn($d) => (string) $d['id'], $departments);
if ($department_id !== '' && !in_array($department_id, $valid_department_ids, true)) {
    $department_id = '';
}

// 3 ô số liệu ở trang chủ
$count_en = count_manual_documents_by_category($mysqli, 'en');
$count_vn = count_manual_documents_by_category($mysqli, 'vn');
$count_template = count_manual_documents_by_category($mysqli, 'template');

$results = [];
$words = [];
$ai_answer = null;
$is_listing = false; // true khi đang xem danh sách (search hoặc browse), false khi đang ở trang chủ chưa làm gì

if ($q !== '') {
    // Đang tìm kiếm theo câu hỏi/từ khóa
    $is_listing = true;
    $words = split_into_words($q);
    $documents = get_manual_documents($mysqli, $category, $department_id);
    $results = search_manual_documents($documents, $words);

    if ($ask_ai && !empty($results)) {
        $top_documents = array_slice($results, 0, 5); // chỉ gửi 5 tài liệu liên quan nhất cho AI đọc, tránh câu hỏi quá dài
        $ai_answer = ask_ai_about_manual($top_documents, $q);
    }
} elseif ($view === 'list') {
    // Đang xem toàn bộ danh sách theo loại/phòng ban (Browse EN/VN/Templates/Master List), không tìm theo từ khóa
    $is_listing = true;
    $results = get_manual_documents($mysqli, $category, $department_id);
}

$example_titles = get_manual_example_titles($mysqli, 3);

require __DIR__ . '/includes/header.php';
?>

<div class="search-hero">
    <h1>Find the right document</h1>
    <p class="search-hero-sub">Tìm quy trình, tài liệu, form của các phòng ban và toàn công ty</p>

    <form method="get" class="search-form">
        <input type="text" name="q" value="<?= h($q) ?>"
               placeholder="what is the seam allowance allowed in children products?" autofocus>
        <select name="category">
            <option value="" <?= $category === '' ? 'selected' : '' ?>>All / Tất cả</option>
            <option value="en" <?= $category === 'en' ? 'selected' : '' ?>>English</option>
            <option value="vn" <?= $category === 'vn' ? 'selected' : '' ?>>Vietnamese</option>
            <option value="template" <?= $category === 'template' ? 'selected' : '' ?>>Template</option>
        </select>
        <select name="department">
            <option value="" <?= $department_id === '' ? 'selected' : '' ?>>Mọi phòng ban / All departments</option>
            <?php foreach ($departments as $dep): ?>
                <option value="<?= $dep['id'] ?>" <?= $department_id === (string) $dep['id'] ? 'selected' : '' ?>><?= h($dep['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-primary">Search</button>
    </form>

    <div class="tabs">
        <a href="manual.php?view=list&category=en">Browse EN</a>
        <a href="manual.php?view=list&category=vn">Browse VN</a>
        <a href="manual.php?view=list&category=template">Templates</a>
        <a href="manual.php?view=list&category=">Master List</a>
    </div>

    <?php if (!empty($example_titles)): ?>
        <p class="examples">
            Examples:
            <?php foreach ($example_titles as $i => $title): ?>
                <?= $i > 0 ? ' - ' : '' ?><a href="manual.php?q=<?= urlencode($title) ?>"><?= h($title) ?></a>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>

    <div class="stat-cards">
        <div class="stat-card">
            <div class="stat-number"><?= $count_en ?></div>
            <div class="stat-label">English documents</div>
        </div>
        <div class="stat-card">
            <div class="stat-number"><?= $count_vn ?></div>
            <div class="stat-label">Vietnamese documents</div>
        </div>
        <div class="stat-card">
            <div class="stat-number"><?= $count_template ?></div>
            <div class="stat-label">Templates / Biểu mẫu</div>
        </div>
    </div>

    <?php if (defined('AI_PROVIDER') && AI_PROVIDER !== ''): ?>
        <p class="ai-note">✨ AI answers are enabled on this server.</p>
    <?php endif; ?>
</div>

<?php if ($is_listing): ?>
    <div class="results-section">
        <?php if ($q !== ''): ?>
            <?php if (defined('AI_PROVIDER') && AI_PROVIDER !== '' && !empty($results)): ?>
                <form method="get" class="ask-ai-form">
                    <input type="hidden" name="q" value="<?= h($q) ?>">
                    <input type="hidden" name="category" value="<?= h($category) ?>">
                    <input type="hidden" name="department" value="<?= h($department_id) ?>">
                    <input type="hidden" name="ask_ai" value="1">
                    <button type="submit" class="btn btn-ai">✨ Ask AI to answer from company documents</button>
                </form>
            <?php endif; ?>

            <?php if ($ai_answer !== null): ?>
                <div class="ai-answer-box">
                    <strong>AI trả lời (dựa trên tài liệu công ty):</strong>
                    <p><?= nl2br(h($ai_answer)) ?></p>
                </div>
            <?php endif; ?>

            <p class="result-count"><?= count($results) ?> document(s) found for "<?= h($q) ?>"</p>
        <?php else: ?>
            <p class="result-count">
                <?= count($results) ?> document(s) - <?= $category === '' ? 'Master List' : h(category_label($category)) ?>
            </p>
        <?php endif; ?>

        <?php foreach ($results as $doc): ?>
            <div class="doc-card">
                <div class="doc-title">
                    <?php if (!empty($doc['file_link'])): ?>
                        <a href="<?= h($doc['file_link']) ?>" target="_blank"><?= h($doc['code']) ?> <?= h($doc['version']) ?> - <?= h($doc['title']) ?></a>
                    <?php else: ?>
                        <?= h($doc['code']) ?> <?= h($doc['version']) ?> - <?= h($doc['title']) ?>
                    <?php endif; ?>
                    <span class="tag tag-<?= h($doc['category']) ?>"><?= h(category_label($doc['category'])) ?></span>
                    <span class="tag tag-dept"><?= h($doc['department_name'] ?? 'Toàn công ty') ?></span>
                </div>
                <?php if ($q !== ''): ?>
                    <p class="doc-snippet"><?= highlight_manual_snippet(build_manual_snippet($doc['content'], $words), $words) ?></p>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?php if (empty($results)): ?>
            <p class="empty">Không tìm thấy tài liệu nào phù hợp. / No documents found.</p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<p class="footer-note">
    Internal use only — answers are based exclusively on company documents.<br>
    Chỉ sử dụng nội bộ — kết quả chỉ dựa trên tài liệu của công ty.
</p>

<?php require __DIR__ . '/includes/footer.php'; ?>
