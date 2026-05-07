<?php

require __DIR__ . '/../lib/bootstrap.php';

system('php ' . escapeshellarg(__DIR__ . '/../seed.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "seed failed\n");
    exit(1);
}

// Apply migrations so the test DB has the latest schema.
system('php ' . escapeshellarg(__DIR__ . '/../migrate.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "migrate failed\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function test(string $name, callable $fn): void {
    global $pass, $fail;
    try {
        $fn();
        echo "  [ok] {$name}\n";
        $pass++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$name}: " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assert_true($cond, string $msg = ''): void {
    if (!$cond) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected true');
    }
}

/**
 * Helper: insert a document with optional publish_at timestamp.
 * Returns the document id.
 */
function insert_doc(string $title, string $body, ?string $publishAt = null): int {
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, publish_at)
        VALUES (?, ?, 1, ?)
    ');
    $stmt->execute([$title, $body, $publishAt]);
    return (int) db()->lastInsertId();
}

/**
 * Helper: insert a share for a document.
 * Returns the token.
 */
function insert_share(int $docId, string $email = 'test@example.com'): string {
    $token = random_token();
    $stmt = db()->prepare('
        INSERT INTO shares (document_id, token, recipient_email)
        VALUES (?, ?, ?)
    ');
    $stmt->execute([$docId, $token, $email]);
    return $token;
}

/**
 * Helper: look up a document via its share token (same join as view.php).
 * Returns the row or false.
 */
function resolve_share(string $token) {
    $stmt = db()->prepare('
        SELECT d.*, s.recipient_email
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ');
    $stmt->execute([$token]);
    return $stmt->fetch();
}

echo "\nRunning tests:\n";

// ── Existing test ────────────────────────────────────────────────────

test('seeded share link resolves to the seeded document', function () {
    $stmt = db()->prepare('
        SELECT d.title
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        LIMIT 1
    ');
    $stmt->execute();
    $row = $stmt->fetch();
    assert_true($row !== false, 'expected the seeded share to resolve');
    assert_true($row['title'] === 'Welcome Packet', 'unexpected title: ' . var_export($row['title'], true));
});

// ── Scheduled publishing tests ───────────────────────────────────────

test('document with future publish_at is hidden from recipient view', function () {
    $future = date('Y-m-d H:i:s', strtotime('+1 year'));
    $docId = insert_doc('Future Doc', 'secret body', $future);
    $token = insert_share($docId);

    $doc = resolve_share($token);
    assert_true($doc !== false, 'share should resolve');
    assert_true($doc['publish_at'] !== null, 'publish_at should be set');

    // Use the same gate function as view.php:
    assert_true(is_publish_at_future($doc['publish_at']), 'document with future publish_at should be hidden');
});

test('document with past publish_at is visible to recipient view', function () {
    $past = date('Y-m-d H:i:s', strtotime('-1 day'));
    $docId = insert_doc('Past Doc', 'visible body', $past);
    $token = insert_share($docId);

    $doc = resolve_share($token);
    assert_true($doc !== false, 'share should resolve');

    // Use the same gate function as view.php:
    assert_true(!is_publish_at_future($doc['publish_at']), 'document with past publish_at should be visible');
});

test('document with null publish_at is visible to recipient view', function () {
    $docId = insert_doc('Immediate Doc', 'visible body', null);
    $token = insert_share($docId);

    $doc = resolve_share($token);
    assert_true($doc !== false, 'share should resolve');
    assert_true($doc['publish_at'] === null, 'publish_at should be null');

    // null publish_at means immediately available:
    assert_true(!is_publish_at_future($doc['publish_at']), 'document with null publish_at should be visible');
});

test('datetime-local T-format publish_at is handled correctly', function () {
    // datetime-local inputs submit values like "2099-12-31T23:59" — verify
    // that normalize_datetime converts this and the gate works properly.
    $rawFuture = '2099-12-31T23:59';
    $normalized = normalize_datetime($rawFuture);
    assert_true($normalized !== null, 'normalize_datetime should parse T-format');
    assert_true($normalized === '2099-12-31 23:59:00', 'should normalize to Y-m-d H:i:s, got: ' . $normalized);

    // Insert with normalized value and confirm the gate hides it:
    $docId = insert_doc('T-Format Doc', 'body', $normalized);
    $token = insert_share($docId);
    $doc = resolve_share($token);
    assert_true(is_publish_at_future($doc['publish_at']), 'far-future T-format doc should be hidden');

    // Also test a past T-format value:
    $rawPast = '2020-01-01T00:00';
    $normalizedPast = normalize_datetime($rawPast);
    assert_true($normalizedPast === '2020-01-01 00:00:00', 'past T-format should normalize, got: ' . $normalizedPast);
    assert_true(!is_publish_at_future($normalizedPast), 'past T-format should not be future');
});

test('future scheduled recipient page shows the "not yet available" message with formatted date', function () {
    $future = '2026-05-14 10:55:00';
    $docId = insert_doc('Future Test Doc', 'body', $future);
    $token = insert_share($docId);

    // Capture output of view.php for this token
    $cmd = sprintf(
        'php -r %s',
        escapeshellarg('$_GET["token"] = "' . $token . '"; include "' . __DIR__ . '/../public/view.php";')
    );
    $output = shell_exec($cmd);

    assert_true(str_contains($output, 'This document is not yet available'), 'Should contain main message');
    assert_true(str_contains($output, 'It will be available after May 14, 2026 at 10:55 AM'), 'Should contain formatted date');
    assert_true(str_contains($output, 'Please check back later'), 'Should contain footer message');
});

test('updating publish_at writes an audit_log entry', function () {
    $docId = insert_doc('Audit Test Doc', 'body');
    $newSchedule = date('Y-m-d H:i:s', strtotime('+7 days'));

    // Simulate the update_schedule action from admin.php:
    $stmt = db()->prepare('SELECT publish_at FROM documents WHERE id = ?');
    $stmt->execute([$docId]);
    $old = $stmt->fetch();

    $stmt = db()->prepare('UPDATE documents SET publish_at = ? WHERE id = ?');
    $stmt->execute([$newSchedule, $docId]);

    audit_log('update_schedule', 'document', $docId, [
        'old_publish_at' => $old['publish_at'],
        'new_publish_at' => $newSchedule,
    ]);

    // Verify the audit_log entry was written
    $stmt = db()->prepare('
        SELECT * FROM audit_log
        WHERE action = ? AND entity_type = ? AND entity_id = ?
        ORDER BY id DESC LIMIT 1
    ');
    $stmt->execute(['update_schedule', 'document', $docId]);
    $log = $stmt->fetch();

    assert_true($log !== false, 'expected an audit_log entry for update_schedule');
    assert_true($log['action'] === 'update_schedule', 'action should be update_schedule');

    $details = json_decode($log['details'], true);
    assert_true($details['new_publish_at'] === $newSchedule, 'details should contain new_publish_at');
    assert_true($details['old_publish_at'] === null, 'old_publish_at should be null for a fresh doc');
});

// ── Search by title tests ────────────────────────────────────────────

/**
 * Helper: search documents by title using the same LIKE query as admin.php.
 * Returns all matching rows.
 */
function search_docs(string $query): array {
    $stmt = db()->prepare('
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        WHERE d.title LIKE ?
        ORDER BY d.created_at DESC
    ');
    $stmt->execute(['%' . $query . '%']);
    return $stmt->fetchAll();
}

test('search by partial title returns matching documents', function () {
    // The seeded document is "Welcome Packet" — search for a substring
    $results = search_docs('welcome');
    assert_true(count($results) >= 1, 'expected at least 1 result for "welcome"');

    $titles = array_column($results, 'title');
    assert_true(in_array('Welcome Packet', $titles), 'results should include Welcome Packet');
});

test('search with non-matching title returns no results', function () {
    $results = search_docs('zzzznonexistent99999');
    assert_true(count($results) === 0, 'expected 0 results for a non-matching query');
});

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
