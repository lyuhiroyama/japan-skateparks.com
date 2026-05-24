<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lang/loader.php';
require_once __DIR__ . '/includes/mailer.php';

// ============================================================
// submit.php — public submission form
//   ?type=edit&id=N  — suggest an edit to an existing skatepark
//   ?type=new        — submit a brand-new skatepark
// Submissions land in the `submissions` table for admin review.
// ============================================================

$type = isset($_GET['type']) && $_GET['type'] === 'edit' ? 'edit' : 'new';
$sp   = null;

if ($type === 'edit') {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) { header('Location: ' . BASE_URL . '/index.php'); exit; }
    $sp = db_run("SELECT id, slug, name, name_ja FROM skateparks WHERE id = ?", [$id])
            ->get_result()->fetch_assoc();
    if (!$sp) { http_response_code(404); exit('Skatepark not found.'); }
}

$prefectures = db()->query("SELECT id, name, name_ja FROM prefectures ORDER BY name")
                   ->fetch_all(MYSQLI_ASSOC);

$errors  = [];
$success = false;
$data    = [
    'park_name'     => '',
    'park_name_ja'  => '',
    'prefecture_id' => '',
    'city'          => '',
    'message'       => '',
    'contact_email' => '',
];

// ---- Image upload limits ----
const SUBMIT_MAX_IMG_BYTES = 5 * 1024 * 1024;          // 5 MB
const SUBMIT_ALLOWED_MIME  = ['image/jpeg', 'image/png', 'image/webp'];
const SUBMIT_EXT_BY_MIME   = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];

function save_uploaded_image(array $file, array &$errors): ?string {
    // No file uploaded — that's fine, image is optional.
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) return null;

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = __('submit_err_upload_failed');
        return null;
    }
    if ($file['size'] > SUBMIT_MAX_IMG_BYTES) {
        $errors[] = __('submit_err_image_too_big');
        return null;
    }

    // 1) Detect MIME from file contents (don't trust the browser's $file['type']).
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']) ?: '';
    if (!in_array($mime, SUBMIT_ALLOWED_MIME, true)) {
        $errors[] = __('submit_err_image_type');
        return null;
    }

    // 2) Second check: getimagesize() must confirm it's a real image.
    $info = @getimagesize($file['tmp_name']);
    if (!$info || empty($info['mime']) || !in_array($info['mime'], SUBMIT_ALLOWED_MIME, true)) {
        $errors[] = __('submit_err_image_type');
        return null;
    }

    // 3) Generate a random filename. Never reuse the uploaded name.
    $dir = __DIR__ . '/images/submissions';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    $ext      = SUBMIT_EXT_BY_MIME[$mime];
    $basename = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest     = $dir . '/' . $basename;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        $errors[] = __('submit_err_upload_failed');
        return null;
    }

    return '/images/submissions/' . $basename;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---- Honeypot: bots fill hidden fields. Pretend success, drop submission. ----
    if (!empty($_POST['website_url'] ?? '')) {
        $success = true; // misdirection
        goto render;
    }

    foreach (array_keys($data) as $k) {
        $data[$k] = isset($_POST[$k]) ? trim($_POST[$k]) : '';
    }

    // ---- Validation ----
    if ($data['message'] === '') {
        $errors[] = __('submit_err_message_required');
    }
    if ($type === 'new') {
        if ($data['park_name'] === '')             $errors[] = __('submit_err_name_required');
        if ((int) $data['prefecture_id'] <= 0)     $errors[] = __('submit_err_prefecture_required');
    }
    if ($data['contact_email'] !== '' && !filter_var($data['contact_email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = __('submit_err_email_invalid');
    }

    // ---- Image (optional) ----
    $image_path = null;
    if (empty($errors)) {
        $image_path = isset($_FILES['image']) ? save_uploaded_image($_FILES['image'], $errors) : null;
    }

    // ---- Insert ----
    if (empty($errors)) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        db_run("
            INSERT INTO submissions
                (submission_type, skatepark_id, park_name, park_name_ja, prefecture_id,
                 city, message, image_path, contact_email, submitter_ip)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ", [
            $type,
            $type === 'edit' ? $sp['id'] : null,
            $type === 'new'  ? $data['park_name']    : null,
            $type === 'new'  ? ($data['park_name_ja'] ?: null) : null,
            $type === 'new'  ? ($data['prefecture_id'] ?: null) : null,
            $type === 'new'  ? ($data['city'] ?: null) : null,
            $data['message'],
            $image_path,
            $data['contact_email'] ?: null,
            $ip,
        ]);
        $submission_id = (int) db()->insert_id;

        // Best-effort admin email; failure does not affect the user.
        $park_label = $type === 'edit' ? $sp['name'] : $data['park_name'];
        @notify_admin_new_submission($submission_id, $type, $park_label);

        $success = true;
    }
}

render:

$page_title = $type === 'edit'
    ? __('submit_edit_page_title')
    : __('submit_new_page_title');

require_once __DIR__ . '/includes/header.php';
?>

<?php if ($success): ?>

<h1 class="article-title"><?= __('submit_thanks_title') ?></h1>
<div class="notice-box" style="background:#efe;border-color:#9c9;">
    <span class="notice-icon">✅</span>
    <div class="notice-body">
        <p class="notice-main"><?= __('submit_thanks_body') ?></p>
    </div>
</div>
<p>
    <a href="<?= BASE_URL ?>/index.php"><?= __('not_found_return') ?></a>
    <?php if ($type === 'edit' && $sp): ?>
    · <a href="<?= BASE_URL ?>/skatepark.php?slug=<?= urlencode($sp['slug']) ?>"><?= htmlspecialchars($sp['name']) ?></a>
    <?php endif; ?>
</p>

<?php else: ?>

<h1 class="article-title">
    <?php if ($type === 'edit'): ?>
        <?= __('submit_edit_heading') ?>
        <small><?= htmlspecialchars($sp['name']) ?></small>
    <?php else: ?>
        <?= __('submit_new_heading') ?>
    <?php endif; ?>
</h1>

<div class="notice-box">
    <span class="notice-icon">📝</span>
    <div class="notice-body">
        <p class="notice-main">
            <?= $type === 'edit' ? __('submit_edit_intro') : __('submit_new_intro') ?>
        </p>
        <p class="notice-disclaimer"><?= __('submit_disclaimer') ?></p>
    </div>
</div>

<?php if ($errors): ?>
<div class="notice-box" style="background:#fef2f2;border-color:#f87171;">
    <span class="notice-icon">⚠️</span>
    <div class="notice-body">
        <p class="notice-main"><strong><?= __('submit_err_heading') ?></strong></p>
        <ul style="margin:.3rem 0 0 1.2rem;">
            <?php foreach ($errors as $e): ?>
            <li><?= htmlspecialchars($e) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
</div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="submit-form">

    <?php if ($type === 'new'): ?>
    <div class="form-grid">
        <div class="form-group">
            <label for="park_name"><?= __('submit_field_park_name') ?> <span style="color:#d33;">*</span></label>
            <input type="text" id="park_name" name="park_name" required
                value="<?= htmlspecialchars($data['park_name']) ?>"
                placeholder="<?= __('submit_field_park_name_ph') ?>">
        </div>
        <div class="form-group">
            <label for="park_name_ja"><?= __('submit_field_park_name_ja') ?></label>
            <input type="text" id="park_name_ja" name="park_name_ja"
                value="<?= htmlspecialchars($data['park_name_ja']) ?>"
                placeholder="<?= __('submit_field_park_name_ja_ph') ?>">
        </div>
        <div class="form-group">
            <label for="prefecture_id"><?= __('submit_field_prefecture') ?> <span style="color:#d33;">*</span></label>
            <select id="prefecture_id" name="prefecture_id" required>
                <option value="">— <?= __('filter_all_prefectures') ?> —</option>
                <?php foreach ($prefectures as $p): ?>
                <option value="<?= $p['id'] ?>" <?= (int)$data['prefecture_id'] === (int)$p['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($p['name']) ?> (<?= htmlspecialchars($p['name_ja']) ?>)
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="city"><?= __('submit_field_city') ?></label>
            <input type="text" id="city" name="city"
                value="<?= htmlspecialchars($data['city']) ?>"
                placeholder="<?= __('submit_field_city_ph') ?>">
        </div>
    </div>
    <?php endif; ?>

    <div class="form-group">
        <label for="message">
            <?= $type === 'edit' ? __('submit_field_edit_message') : __('submit_field_new_message') ?>
            <span style="color:#d33;">*</span>
        </label>
        <textarea id="message" name="message" rows="7" required
            placeholder="<?= $type === 'edit' ? __('submit_field_edit_message_ph') : __('submit_field_new_message_ph') ?>"><?= htmlspecialchars($data['message']) ?></textarea>
    </div>

    <div class="form-group">
        <label for="image"><?= __('submit_field_image') ?></label>
        <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/webp">
        <small style="color:#777;font-size:.75rem;"><?= __('submit_field_image_help') ?></small>
    </div>

    <div class="form-group">
        <label for="contact_email"><?= __('submit_field_email') ?></label>
        <input type="email" id="contact_email" name="contact_email"
            value="<?= htmlspecialchars($data['contact_email']) ?>"
            placeholder="you@example.com">
        <small style="color:#777;font-size:.75rem;"><?= __('submit_field_email_help') ?></small>
    </div>

    <!-- Honeypot: real users never see this. Bots fill every field. -->
    <div style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;" aria-hidden="true">
        <label>Website <input type="text" name="website_url" tabindex="-1" autocomplete="off"></label>
    </div>

    <div style="margin-top:1rem;display:flex;gap:.6rem;">
        <button type="submit" class="btn btn-primary"><?= __('submit_button') ?></button>
        <a href="<?= BASE_URL ?>/<?= $type === 'edit' && $sp ? 'skatepark.php?slug=' . urlencode($sp['slug']) : 'index.php' ?>"
           class="btn btn-secondary"><?= __('submit_cancel') ?></a>
    </div>
</form>

<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
