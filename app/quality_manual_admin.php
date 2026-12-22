<?php
// ============================================================
// TRANG QUẢN TRỊ SỔ TAY CHẤT LƯỢNG - tách riêng khỏi trang "Tài liệu / Bot" (documents.php)
// vì đây là loại tài liệu khác: có mã số, phiên bản, file Word/PDF/Excel đính kèm, hiển thị
// công khai ở trang tra cứu manual.php. Dùng CHUNG bảng "documents" với bot LINE, chỉ khác là
// luôn có category (en/vn/template) - xem PHẦN 5D trong includes/functions.php.
// ============================================================

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_dept_manager();

$error = '';
$my_department_id = (int) ($_SESSION['department_id'] ?? 0);

// Kiểm tra quyền thao tác trên 1 tài liệu: quản trị tổng thao tác được mọi tài liệu,
// quản trị phòng ban chỉ thao tác được tài liệu CỦA ĐÚNG PHÒNG BAN MÌNH
function can_manage_manual_document($mysqli, $id, $my_department_id)
{
    if (is_admin()) {
        return true;
    }
    $stmt = $mysqli->prepare("SELECT department_id FROM documents WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $target = $stmt->get_result()->fetch_assoc();
    return $target && (int) $target['department_id'] === $my_department_id;
}

// Thêm tài liệu mới vào Tài liệu Công ty
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
    $title = trim($_POST['title'] ?? '');
    $code = trim($_POST['code'] ?? '');
    $version = trim($_POST['version'] ?? '');
    $category = $_POST['category'] ?? '';
    $content = trim($_POST['content'] ?? '');

    $department_id = is_admin()
        ? (($_POST['department_id'] ?? '') !== '' ? (int) $_POST['department_id'] : null)
        : $my_department_id;

    $upload = handle_quality_manual_upload($_FILES['file'] ?? null);

    if ($title === '' || $code === '' || $category === '' || $content === '') {
        $error = 'Vui lòng điền đầy đủ Tiêu đề, Mã số tài liệu, Loại tài liệu và Nội dung.';
    } elseif (isset($upload['error'])) {
        $error = $upload['error'];
    } else {
        $file_link = $upload['path'] ?? '';
        // Cột "keywords" trong bảng bắt buộc phải có giá trị (dùng cho bot) - tài liệu Tài liệu
        // Công ty không cần từ khóa bot, nên tự lấy tiêu đề làm giá trị mặc định cho đủ điều kiện.
        $keywords = $title;
        $stmt = $mysqli->prepare(
            "INSERT INTO documents (department_id, code, version, category, title, keywords, answer_content, file_link)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('isssssss', $department_id, $code, $version, $category, $title, $keywords, $content, $file_link);
        $stmt->execute();
        $_SESSION['flash_message'] = 'Đã thêm tài liệu vào Tài liệu Công ty.';
        header('Location: quality_manual_admin.php');
        exit;
    }
}

// Sửa 1 tài liệu trong Tài liệu Công ty
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
    $id = (int) $_POST['id'];

    if (!can_manage_manual_document($mysqli, $id, $my_department_id)) {
        die('Bạn không có quyền thao tác trên tài liệu này.');
    }

    $title = trim($_POST['title'] ?? '');
    $code = trim($_POST['code'] ?? '');
    $version = trim($_POST['version'] ?? '');
    $category = $_POST['category'] ?? '';
    $content = trim($_POST['content'] ?? '');

    $upload = handle_quality_manual_upload($_FILES['file'] ?? null);

    if ($title === '' || $code === '' || $category === '' || $content === '') {
        $error = 'Vui lòng điền đầy đủ Tiêu đề, Mã số tài liệu, Loại tài liệu và Nội dung.';
    } elseif (isset($upload['error'])) {
        $error = $upload['error'];
    } else {
        $keywords = $title;

        // Chỉ đổi file_link khi có file mới tải lên - không thì giữ nguyên file cũ đang có.
        $stmt = $mysqli->prepare("SELECT file_link FROM documents WHERE id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $old_file_link = $stmt->get_result()->fetch_assoc()['file_link'] ?? '';

        if ($upload !== null) {
            $file_link = $upload['path'];
            delete_quality_manual_file_if_local($old_file_link); // xóa file cũ để không rác server
        } else {
            $file_link = $old_file_link;
        }

        if (is_admin()) {
            $department_id = ($_POST['department_id'] ?? '') !== '' ? (int) $_POST['department_id'] : null;
            $stmt = $mysqli->prepare(
                "UPDATE documents SET department_id = ?, code = ?, version = ?, category = ?, title = ?, keywords = ?, answer_content = ?, file_link = ? WHERE id = ?"
            );
            $stmt->bind_param('isssssssi', $department_id, $code, $version, $category, $title, $keywords, $content, $file_link, $id);
        } else {
            $stmt = $mysqli->prepare(
                "UPDATE documents SET code = ?, version = ?, category = ?, title = ?, keywords = ?, answer_content = ?, file_link = ? WHERE id = ?"
            );
            $stmt->bind_param('sssssssi', $code, $version, $category, $title, $keywords, $content, $file_link, $id);
        }
        $stmt->execute();
        $_SESSION['flash_message'] = 'Đã lưu thay đổi.';
        header('Location: quality_manual_admin.php');
        exit;
    }
}

// Xóa 1 tài liệu trong Tài liệu Công ty (kèm xóa luôn file đính kèm nếu có)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    $id = (int) $_POST['id'];

    if (!can_manage_manual_document($mysqli, $id, $my_department_id)) {
        die('Bạn không có quyền thao tác trên tài liệu này.');
    }

    $stmt = $mysqli->prepare("SELECT file_link FROM documents WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $file_link = $stmt->get_result()->fetch_assoc()['file_link'] ?? '';
    delete_quality_manual_file_if_local($file_link);

    $stmt = $mysqli->prepare("DELETE FROM documents WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $_SESSION['flash_message'] = 'Đã xóa tài liệu.';
    header('Location: quality_manual_admin.php');
    exit;
}

// Danh sách Tài liệu Công ty: CHỈ lấy category IS NOT NULL (khác với documents.php)
$search = trim($_GET['q'] ?? '');

$where = ['d.category IS NOT NULL'];
$params = [];
$types = '';

if (!is_admin()) {
    $where[] = '(d.department_id = ? OR d.department_id IS NULL)';
    $params[] = $my_department_id;
    $types .= 'i';
}
if ($search !== '') {
    $where[] = '(d.title LIKE ? OR d.code LIKE ? OR d.answer_content LIKE ?)';
    $like = "%$search%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'sss';
}

$where_sql = 'WHERE ' . implode(' AND ', $where);
$stmt = $mysqli->prepare(
    "SELECT d.*, dep.name AS department_name FROM documents d
     LEFT JOIN departments dep ON dep.id = d.department_id
     $where_sql
     ORDER BY d.code ASC"
);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$documents = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$departments = $mysqli->query("SELECT id, name FROM departments ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC);

// Nếu đang sửa 1 tài liệu (?edit=ID trên URL), lấy dữ liệu tài liệu đó để điền sẵn vào form
$editing = null;
$editing_id = (int) ($_GET['edit'] ?? 0);
if ($editing_id) {
    if (!can_manage_manual_document($mysqli, $editing_id, $my_department_id)) {
        die('Bạn không có quyền sửa tài liệu này.');
    }
    $stmt = $mysqli->prepare("SELECT * FROM documents WHERE id = ?");
    $stmt->bind_param('i', $editing_id);
    $stmt->execute();
    $editing = $stmt->get_result()->fetch_assoc();
}

require __DIR__ . '/includes/header.php';
?>

<h2>Tài liệu Công ty (Quản trị)</h2>
<p class="note">
    Quản lý tài liệu hiển thị công khai ở trang tra cứu <a href="manual.php">Tài liệu Công ty</a>
    (không cần đăng nhập). Muốn quản lý câu trả lời tự động (bot) thay vì tài liệu chính thức?
    Vào trang <a href="documents.php">Tài liệu / Bot</a>.
</p>

<?php if ($error): ?><div class="error"><?= h($error) ?></div><?php endif; ?>

<form method="get" class="filter-form">
    <input type="text" name="q" value="<?= h($search) ?>" placeholder="Tìm theo tiêu đề, mã số, nội dung...">
    <button type="submit" class="btn btn-small btn-gray">Tìm</button>
    <?php if ($search !== ''): ?><a href="quality_manual_admin.php" class="note">Xóa tìm kiếm</a><?php endif; ?>
</form>

<div class="table-scroll">
<table class="ticket-table">
<tr>
    <th>Mã số</th>
    <th>Tiêu đề</th>
    <th>Loại</th>
    <th>Áp dụng cho</th>
    <th>File</th>
    <th></th>
</tr>
<?php foreach ($documents as $d): ?>
<tr>
    <td class="col-wrap"><?= h($d['code']) ?> <?= h($d['version']) ?></td>
    <td class="col-wrap"><?= h($d['title']) ?></td>
    <td><span class="tag tag-<?= h($d['category']) ?>"><?= h(category_label($d['category'])) ?></span></td>
    <td><?= h($d['department_name'] ?? 'Mọi phòng ban') ?></td>
    <td>
        <?php if (!empty($d['file_link'])): ?>
            <a href="<?= h($d['file_link']) ?>" target="_blank">Xem file</a>
        <?php else: ?>
            <span class="note">(chưa có)</span>
        <?php endif; ?>
    </td>
    <td>
        <?php if (is_admin() || (int) $d['department_id'] === $my_department_id): ?>
            <a href="quality_manual_admin.php?edit=<?= $d['id'] ?>" class="btn btn-small btn-gray">Sửa</a>
            <form method="post" style="display:inline" onsubmit="return confirm('Xóa tài liệu này? File đính kèm cũng sẽ bị xóa. Không thể hoàn tác.');">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $d['id'] ?>">
                <button type="submit" class="btn btn-small btn-gray">Xóa</button>
            </form>
        <?php else: ?>
            <span class="note">(của phòng ban khác)</span>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
<?php if (empty($documents)): ?>
<tr><td colspan="6" class="empty">Không tìm thấy tài liệu nào.</td></tr>
<?php endif; ?>
</table>
</div>

<?php if ($editing): ?>
    <h3>Sửa tài liệu #<?= $editing['id'] ?></h3>
    <form method="post" class="staff-form" enctype="multipart/form-data">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="id" value="<?= $editing['id'] ?>">
        <label>Tiêu đề</label>
        <input type="text" name="title" value="<?= h($editing['title']) ?>" required>
        <?php if (is_admin()): ?>
            <label>Áp dụng cho phòng ban</label>
            <select name="department_id">
                <option value="">-- Mọi phòng ban --</option>
                <?php foreach ($departments as $dep): ?>
                    <option value="<?= $dep['id'] ?>" <?= (int) $editing['department_id'] === (int) $dep['id'] ? 'selected' : '' ?>><?= h($dep['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <label>Mã số tài liệu (ví dụ: QA-BM-11)</label>
        <input type="text" name="code" value="<?= h($editing['code'] ?? '') ?>" required>
        <label>Phiên bản (ví dụ: VER06)</label>
        <input type="text" name="version" value="<?= h($editing['version'] ?? '') ?>">
        <label>Loại tài liệu</label>
        <?php $cur_cat = $editing['category'] ?? ''; ?>
        <select name="category" required>
            <option value="" disabled <?= $cur_cat === '' ? 'selected' : '' ?>>-- Chọn loại --</option>
            <option value="en" <?= $cur_cat === 'en' ? 'selected' : '' ?>>Tài liệu Tiếng Anh</option>
            <option value="vn" <?= $cur_cat === 'vn' ? 'selected' : '' ?>>Tài liệu Tiếng Việt</option>
            <option value="template" <?= $cur_cat === 'template' ? 'selected' : '' ?>>Template / Biểu mẫu</option>
        </select>
        <label>Nội dung tài liệu (dùng để tìm kiếm và hiển thị đoạn trích ở trang tra cứu)</label>
        <textarea name="content" rows="6" required><?= h($editing['answer_content']) ?></textarea>
        <label>
            File đính kèm (Word / PDF / Excel)
            <?php if (!empty($editing['file_link'])): ?>
                - hiện có: <a href="<?= h($editing['file_link']) ?>" target="_blank">xem file hiện tại</a>
            <?php endif; ?>
        </label>
        <input type="file" name="file" accept=".pdf,.doc,.docx,.xls,.xlsx">
        <p class="note">Để trống nếu không muốn đổi file. Chọn file mới sẽ thay thế file cũ.</p>

        <button type="submit" class="btn btn-primary">Lưu thay đổi</button>
        <a href="quality_manual_admin.php" class="btn btn-gray">Hủy</a>
    </form>
<?php else: ?>
    <h3>Thêm tài liệu mới</h3>
    <form method="post" class="staff-form" enctype="multipart/form-data">
        <input type="hidden" name="action" value="add">
        <label>Tiêu đề</label>
        <input type="text" name="title" placeholder="Ví dụ: Quy trình kiểm tra lỗi" required>
        <?php if (is_admin()): ?>
            <label>Áp dụng cho phòng ban</label>
            <select name="department_id">
                <option value="">-- Mọi phòng ban --</option>
                <?php foreach ($departments as $dep): ?>
                    <option value="<?= $dep['id'] ?>"><?= h($dep['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php else: ?>
            <p class="note">Tài liệu này sẽ áp dụng cho phòng ban của bạn.</p>
        <?php endif; ?>
        <label>Mã số tài liệu (ví dụ: QA-BM-11)</label>
        <input type="text" name="code" required>
        <label>Phiên bản (ví dụ: VER06)</label>
        <input type="text" name="version">
        <label>Loại tài liệu</label>
        <select name="category" required>
            <option value="" disabled selected>-- Chọn loại --</option>
            <option value="en">Tài liệu Tiếng Anh</option>
            <option value="vn">Tài liệu Tiếng Việt</option>
            <option value="template">Template / Biểu mẫu</option>
        </select>
        <label>Nội dung tài liệu (dùng để tìm kiếm và hiển thị đoạn trích ở trang tra cứu)</label>
        <textarea name="content" rows="6" placeholder="Nội dung chính hoặc tóm tắt của tài liệu..." required></textarea>
        <label>File đính kèm (Word / PDF / Excel)</label>
        <input type="file" name="file" accept=".pdf,.doc,.docx,.xls,.xlsx">

        <button type="submit" class="btn btn-primary">Thêm tài liệu</button>
    </form>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
