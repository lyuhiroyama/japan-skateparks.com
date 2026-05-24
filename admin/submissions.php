<?php
require_once __DIR__ . '/../config/db.php';

// ============================================================
// admin/submissions.php — review queue for public submissions.
//   GET           — list pending
//   GET ?show=all — list everything (pending + approved + rejected)
//   POST action=approve_edit  &id=N — mark edit submission approved
//   POST action=approve_new   &id=N — create draft skatepark from new submission,
//                                     redirect to edit.php to flesh out
//   POST action=reject        &id=N — mark rejected, delete uploaded image
// ============================================================

function make_slug(string $str): string {
    $str = mb_strtolower($str);
    $str = preg_replace('/[^a-z0-9\s-]/', '', $str);
    $str = preg_replace('/[\s-]+/', '-', trim($str));
    return $str;
}

function unique_slug(string $base): string {
    $base = $base ?: 'skatepark';
    $try  = $base;
    $i    = 2;
    while (true) {
        $cnt = (int) db_run("SELECT COUNT(*) FROM skateparks WHERE slug = ?", [$try])
                      ->get_result()->fetch_row()[0];
        if ($cnt === 0) return $try;
        $try = $base . '-' . $i++;
    }
}

function delete_submission_image(?string $rel_path): void {
    if (!$rel_path) return;
    // Defensive: only delete files within /images/submissions/.
    if (strpos($rel_path, '/images/submissions/') !== 0) return;
    $abs = __DIR__ . '/..' . $rel_path;
    if (is_file($abs)) @unlink($abs);
}

// ---- POST actions ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id     = (int) ($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';

    $sub = $id ? db_run("SELECT * FROM submissions WHERE id = ?", [$id])
                   ->get_result()->fetch_assoc()
               : null;

    if ($sub && $action === 'reject') {
        delete_submission_image($sub['image_path']);
        db_run("UPDATE submissions SET status='rejected', reviewed_at=NOW(), image_path=NULL WHERE id = ?", [$id]);
        header('Location: submissions.php?msg=rejected'); exit;
    }

    if ($sub && $action === 'approve_edit' && $sub['submission_type'] === 'edit') {
        db_run("UPDATE submissions SET status='approved', reviewed_at=NOW() WHERE id = ?", [$id]);
        $target_id = (int) ($sub['skatepark_id'] ?? 0);
        if ($target_id > 0) {
            header('Location: edit.php?id=' . $target_id . '&from_sub=' . $id); exit;
        }
        header('Location: submissions.php?msg=approved'); exit;
    }

    if ($sub && $action === 'approve_new' && $sub['submission_type'] === 'new') {
        // Build a minimal draft park row from the submission so admin can edit it.
        $slug = unique_slug(make_slug($sub['park_name'] ?? ''));

        // If the submitter uploaded an image, move it from /images/submissions/
        // to /images/skateparks/ with a clean filename, so it survives the
        // submission cleanup and matches the convention used elsewhere.
        $image_url = null;
        if (!empty($sub['image_path']) && strpos($sub['image_path'], '/images/submissions/') === 0) {
            $src = __DIR__ . '/..' . $sub['image_path'];
            if (is_file($src)) {
                $ext   = pathinfo($src, PATHINFO_EXTENSION);
                $fname = preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($sub['park_name'] ?? 'skatepark'));
                $fname = trim($fname, '_') ?: 'skatepark';
                $dest_rel  = '/images/skateparks/' . $fname . '_' . substr(bin2hex(random_bytes(4)), 0, 6) . '.' . $ext;
                $dest_abs  = __DIR__ . '/..' . $dest_rel;
                if (@rename($src, $dest_abs)) {
                    $image_url = $dest_rel;
                }
            }
        }

        db_run("
            INSERT INTO skateparks
                (slug, name, name_ja, prefecture_id, city, description, image_url, park_type)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'outdoor')
        ", [
            $slug,
            $sub['park_name'],
            $sub['park_name_ja'] ?: null,
            $sub['prefecture_id'] ?: null,
            $sub['city'] ?: null,
            $sub['message'],
            $image_url,
        ]);
        $new_id = (int) db()->insert_id;

        db_run("UPDATE submissions SET status='approved', reviewed_at=NOW(), image_path=NULL WHERE id = ?", [$id]);
        header('Location: edit.php?id=' . $new_id . '&from_sub=' . $id); exit;
    }

    header('Location: submissions.php'); exit;
}

// ---- List view ----
$show_all = !empty($_GET['show']) && $_GET['show'] === 'all';
$where    = $show_all ? '' : "WHERE s.status = 'pending'";

$subs = db()->query("
    SELECT s.*, p.name AS park_name_resolved, pr.name AS pref_name
    FROM submissions s
    LEFT JOIN skateparks  p  ON p.id = s.skatepark_id
    LEFT JOIN prefectures pr ON pr.id = s.prefecture_id
    $where
    ORDER BY s.created_at DESC
    LIMIT 200
")->fetch_all(MYSQLI_ASSOC);

$pending_count = (int) db()->query("SELECT COUNT(*) FROM submissions WHERE status='pending'")
                            ->fetch_row()[0];

$page_title = 'Admin — Submissions';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="admin-header">
    <h1>🛹 Submissions <small style="font-weight:normal;opacity:.7;">(<?= $pending_count ?> pending)</small></h1>
    <nav>
        <a href="<?= BASE_URL ?>/admin/index.php">← Manage Skateparks</a>
        <a href="<?= BASE_URL ?>/admin/add.php">+ Add Skatepark</a>
        <a href="<?= BASE_URL ?>/index.php">View Site</a>
    </nav>
</div>

<?php if (isset($_GET['msg'])): ?>
<div class="notice-box" style="background:#efe;border-color:#9c9;margin-bottom:.8rem;">
    <span class="notice-icon">✅</span>
    <span>
    <?php
    switch ($_GET['msg']) {
        case 'approved': echo 'Submission approved.'; break;
        case 'rejected': echo 'Submission rejected.'; break;
        default:         echo 'Done.';
    }
    ?>
    </span>
</div>
<?php endif; ?>

<p style="margin-bottom:.8rem;">
    <a href="?<?= $show_all ? '' : 'show=all' ?>">
        <?= $show_all ? 'Show pending only' : 'Show all submissions' ?>
    </a>
</p>

<?php if (!$subs): ?>
<p style="color:#777;">No submissions yet.</p>
<?php endif; ?>

<?php foreach ($subs as $s):
    $is_edit = $s['submission_type'] === 'edit';
    $park_label = $is_edit ? ($s['park_name_resolved'] ?? '(park deleted)') : $s['park_name'];
?>
<div style="border:1px solid #eaecf0;background:#fff;padding:.8rem 1rem;margin-bottom:.8rem;font-size:.88rem;">

    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.4rem;">
        <strong>
            #<?= (int) $s['id'] ?>
            ·
            <?= $is_edit ? 'Edit suggestion for' : 'New park submission:' ?>
            <?= htmlspecialchars($park_label) ?>
            <?php if (!$is_edit && $s['pref_name']): ?>
            <span style="font-weight:normal;color:#777;">(<?= htmlspecialchars($s['pref_name']) ?><?= $s['city'] ? ' / ' . htmlspecialchars($s['city']) : '' ?>)</span>
            <?php endif; ?>
        </strong>
        <span style="font-size:.78rem;color:#777;">
            <?= htmlspecialchars($s['status']) ?>
            · <?= date('Y-m-d H:i', strtotime($s['created_at'])) ?>
            <?php if ($s['submitter_ip']): ?>· <?= htmlspecialchars($s['submitter_ip']) ?><?php endif; ?>
        </span>
    </div>

    <div style="display:flex;gap:1rem;align-items:flex-start;">
        <?php if (!empty($s['image_path'])): ?>
        <a href="<?= htmlspecialchars($s['image_path']) ?>" target="_blank" rel="noopener" style="flex-shrink:0;">
            <img src="<?= htmlspecialchars($s['image_path']) ?>" alt="submitted image"
                 style="width:140px;height:100px;object-fit:cover;border:1px solid #ddd;">
        </a>
        <?php endif; ?>

        <div style="flex:1;min-width:0;">
            <div style="white-space:pre-wrap;line-height:1.5;"><?= htmlspecialchars($s['message']) ?></div>

            <?php if ($s['contact_email']): ?>
            <p style="margin-top:.5rem;font-size:.8rem;color:#555;">
                Contact: <a href="mailto:<?= htmlspecialchars($s['contact_email']) ?>"><?= htmlspecialchars($s['contact_email']) ?></a>
            </p>
            <?php endif; ?>

            <?php if ($s['status'] === 'pending'): ?>
            <div style="margin-top:.6rem;display:flex;gap:.4rem;flex-wrap:wrap;">
                <?php if ($is_edit && $s['skatepark_id']): ?>
                    <form method="post" style="display:inline;">
                        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                        <input type="hidden" name="action" value="approve_edit">
                        <button class="btn btn-primary" type="submit">Approve & open editor</button>
                    </form>
                <?php elseif (!$is_edit): ?>
                    <form method="post" style="display:inline;"
                          onsubmit="return confirm('Create a draft park from this submission?');">
                        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                        <input type="hidden" name="action" value="approve_new">
                        <button class="btn btn-primary" type="submit">Approve &amp; create draft</button>
                    </form>
                <?php endif; ?>
                <form method="post" style="display:inline;"
                      onsubmit="return confirm('Reject submission #<?= (int)$s['id'] ?>?');">
                    <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                    <input type="hidden" name="action" value="reject">
                    <button class="btn btn-danger" type="submit">Reject</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endforeach; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
