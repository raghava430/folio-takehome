<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

$staff = current_staff();
$error = null;

// ── Handle POST: create document or update schedule ──────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'create';

    if ($action === 'create') {
        $title = trim($_POST['title'] ?? '');
        $body = trim($_POST['body'] ?? '');
        $publishAt = trim($_POST['publish_at'] ?? '');

        if ($title === '' || $body === '') {
            $error = 'Title and body are required.';
        } else {
            $publishAtValue = $publishAt !== '' ? $publishAt : null;

            $stmt = db()->prepare('
                INSERT INTO documents (title, body, created_by, publish_at)
                VALUES (?, ?, ?, ?)
            ');
            $stmt->execute([$title, $body, $staff['id'], $publishAtValue]);
            $docId = (int) db()->lastInsertId();

            audit_log('create', 'document', $docId, [
                'title' => $title,
                'publish_at' => $publishAtValue,
            ]);

            header('Location: /admin.php?created=' . $docId);
            exit;
        }
    } elseif ($action === 'update_schedule') {
        $docId = (int) ($_POST['doc_id'] ?? 0);
        $publishAt = trim($_POST['publish_at'] ?? '');
        $publishAtValue = $publishAt !== '' ? $publishAt : null;

        $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
        $stmt->execute([$docId]);
        $doc = $stmt->fetch();

        if ($doc) {
            $oldPublishAt = $doc['publish_at'];

            $stmt = db()->prepare('UPDATE documents SET publish_at = ? WHERE id = ?');
            $stmt->execute([$publishAtValue, $docId]);

            audit_log('update_schedule', 'document', $docId, [
                'old_publish_at' => $oldPublishAt,
                'new_publish_at' => $publishAtValue,
            ]);

            header('Location: /admin.php?schedule_updated=' . $docId);
            exit;
        } else {
            $error = 'Document not found.';
        }
    }
}

// ── Fetch documents (with optional search) ──────────────────────────

$searchQuery = trim($_GET['q'] ?? '');

if ($searchQuery !== '') {
    $stmt = db()->prepare('
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        WHERE d.title LIKE ?
        ORDER BY d.created_at DESC
    ');
    $stmt->execute(['%' . $searchQuery . '%']);
    $docs = $stmt->fetchAll();
} else {
    $docs = db()->query('
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        ORDER BY d.created_at DESC
    ')->fetchAll();
}

render_header('Admin', $staff);
?>

<h1 class="page-title">Admin</h1>
<p class="page-subtitle">Create documents and generate share links for recipients.</p>

<?php if (!empty($_GET['created'])): ?>
    <div class="banner banner-success">Document #<?= (int) $_GET['created'] ?> created.</div>
<?php endif ?>

<?php if (!empty($_GET['schedule_updated'])): ?>
    <div class="banner banner-success">Schedule updated for document #<?= (int) $_GET['schedule_updated'] ?>.</div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">New document</h2>
    <form method="post">
        <input type="hidden" name="action" value="create">
        <div class="form-field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" required>
        </div>
        <div class="form-field">
            <label for="body">Body</label>
            <textarea id="body" name="body" required></textarea>
        </div>
        <div class="form-field">
            <label for="publish_at">Publish at <small>(leave blank to publish immediately)</small></label>
            <input type="datetime-local" id="publish_at" name="publish_at">
        </div>
        <button type="submit" class="btn">Create document</button>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Documents</h2>

    <form method="get" class="search-bar" id="search-form">
        <input type="text" id="search" name="q" placeholder="Search by title…" value="<?= h($searchQuery) ?>">
        <button type="submit" class="btn">Search</button>
        <?php if ($searchQuery !== ''): ?>
            <a href="/admin.php" class="btn-link">Clear</a>
        <?php endif ?>
    </form>

    <?php if ($searchQuery !== ''): ?>
        <p class="search-results-info">Showing results for "<?= h($searchQuery) ?>"<?= empty($docs) ? ' — no matches found.' : '.' ?></p>
    <?php endif ?>
    <?php if (empty($docs)): ?>
        <p class="empty"><?= $searchQuery !== '' ? 'No matching documents found.' : 'No documents yet.' ?></p>
    <?php else: ?>
        <table class="data">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Title</th>
                    <th>Creator</th>
                    <th>Created</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($docs as $d): ?>
                    <?php
                    $isScheduled = $d['publish_at'] !== null;
                    $isFuture = $isScheduled && $d['publish_at'] > date('Y-m-d H:i:s');
                    ?>
                    <tr>
                        <td class="id">#<?= (int) $d['id'] ?></td>
                        <td><?= h($d['title']) ?></td>
                        <td><?= h($d['creator_name']) ?></td>
                        <td><?= h($d['created_at']) ?></td>
                        <td>
                            <?php if ($isFuture): ?>
                                <span class="status status-scheduled">Scheduled: <?= h($d['publish_at']) ?></span>
                            <?php else: ?>
                                <span class="status status-published">Published</span>
                            <?php endif ?>
                        </td>
                        <td>
                            <a href="/share.php?doc=<?= (int) $d['id'] ?>" class="btn-link">Create share →</a>
                        </td>
                    </tr>
                    <tr class="schedule-row">
                        <td colspan="6">
                            <form method="post" class="inline-schedule-form">
                                <input type="hidden" name="action" value="update_schedule">
                                <input type="hidden" name="doc_id" value="<?= (int) $d['id'] ?>">
                                <label for="publish_at_<?= (int) $d['id'] ?>">Publish at:</label>
                                <input type="datetime-local"
                                       id="publish_at_<?= (int) $d['id'] ?>"
                                       name="publish_at"
                                       value="<?= $d['publish_at'] ? h(date('Y-m-d\TH:i', strtotime($d['publish_at']))) : '' ?>">
                                <button type="submit" class="btn-link">Update schedule</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
</section>

<?php render_footer(); ?>
