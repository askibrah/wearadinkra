<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mailer.php';

/* Names for manually added subscribers are stored on the subscriber record. */
try { $pdo->exec('ALTER TABLE newsletter_subscribers ADD COLUMN name VARCHAR(150) NULL'); } catch (PDOException $e) { /* already there */ }

/* Move any recipients created by the earlier SMS-only UI into the subscriber list. */
try {
    $legacy = $pdo->query('SELECT name, phone FROM sms_recipients')->fetchAll();
    foreach ($legacy as $row) {
        $legacyPhone = wa_normalise_sms_number((string)$row['phone']);
        if ($legacyPhone === '') continue;
        $legacyDigits = preg_replace('/\D/', '', $legacyPhone) ?: $legacyPhone;
        $legacyEmail = 'sms_' . $legacyDigits . '@local';
        $migrate = $pdo->prepare('INSERT INTO newsletter_subscribers (name, email, phone, created_at) VALUES (?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE name = VALUES(name), phone = VALUES(phone)');
        $migrate->execute([mb_substr(trim((string)$row['name']), 0, 150), $legacyEmail, $legacyPhone]);
    }
} catch (PDOException $e) { /* no legacy table */ }

/* Every registered account is part of the mailing list. Keep that in sync
   whenever this endpoint is used, so older accounts are included too. */
function wa_sync_subscribers(PDO $pdo): void
{
    try { $pdo->exec('ALTER TABLE newsletter_subscribers ADD COLUMN phone VARCHAR(40) NULL'); } catch (PDOException $e) { /* already there */ }
    try {
        $pdo->exec('INSERT IGNORE INTO newsletter_subscribers (email, created_at) SELECT email, NOW() FROM users WHERE email <> ""');
        $pdo->exec('UPDATE newsletter_subscribers s JOIN users u ON u.email = s.email SET s.phone = u.phone WHERE (s.phone IS NULL OR s.phone = "") AND u.phone IS NOT NULL AND u.phone <> ""');
    } catch (PDOException $e) { /* ignore */ }
}

wa_sync_subscribers($pdo);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = wa_input();
$action = isset($input['action']) ? (string)$input['action'] : ($_GET['action'] ?? '');

if ($method === 'GET' || $action === 'list') {
    if (empty($_SESSION['admin_id'])) wa_json(['ok' => false, 'message' => 'Admin sign-in required.'], 401);
    wa_sync_subscribers($pdo);
    $rows = $pdo->query('SELECT id, name, email, phone, created_at FROM newsletter_subscribers ORDER BY id DESC')->fetchAll();
    wa_json(['ok' => true, 'subscribers' => $rows, 'total' => count($rows)]);
}

if ($method !== 'POST') wa_json(['ok' => false, 'message' => 'Method not allowed.'], 405);

if ($action === 'subscribe') {
    if (!wa_valid_csrf($input)) wa_json(['ok' => false, 'message' => 'Invalid security token. Please reload.'], 403);
    $email = strtolower(trim((string)($input['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) wa_json(['ok' => false, 'message' => 'Please enter a valid email address.'], 422);
    $check = $pdo->prepare('SELECT id FROM newsletter_subscribers WHERE email = ? LIMIT 1');
    $check->execute([$email]);
    if ($check->fetch()) wa_json(['ok' => false, 'already' => true, 'message' => 'You are already subscribed.']);
    $phone = trim((string)($input['phone'] ?? ''));
    $stmt = $pdo->prepare('INSERT IGNORE INTO newsletter_subscribers (email, phone, created_at) VALUES (?, ?, NOW())');
    $stmt->execute([$email, $phone]);
    wa_json(['ok' => true, 'message' => 'Email subscribed successfully.']);
}

if (empty($_SESSION['admin_id'])) wa_json(['ok' => false, 'message' => 'Admin sign-in required.'], 401);
if (!wa_valid_csrf($input)) wa_json(['ok' => false, 'message' => 'Invalid security token. Please reload.'], 403);

if (!in_array($action, ['send', 'send_sms', 'sms_recipient_add'], true)) {
    wa_json(['ok' => false, 'message' => 'Unknown action.'], 400);
}

wa_sync_subscribers($pdo);

if ($action === 'sms_recipient_add') {
    $name = mb_substr(trim((string)($input['name'] ?? '')), 0, 150);
    $phone = wa_normalise_sms_number((string)($input['phone'] ?? ''));
    if ($name === '' || $phone === '') wa_json(['ok' => false, 'message' => 'Enter a name and a valid Ghana phone number.'], 422);
    $digits = preg_replace('/\D/', '', $phone) ?: $phone;
    $email = 'sms_' . $digits . '@local';
    $stmt = $pdo->prepare('INSERT INTO newsletter_subscribers (name, email, phone, created_at) VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE name = VALUES(name), phone = VALUES(phone)');
    $stmt->execute([$name, $email, $phone]);
    wa_json(['ok' => true, 'message' => 'Subscriber added.']);
}

if ($action === 'send_sms') {
    $message = trim((string)($input['message'] ?? ''));
    if ($message === '') wa_json(['ok' => false, 'message' => 'Message is required.'], 422);
    $fromUsers = $pdo->query('SELECT name, phone FROM users WHERE phone IS NOT NULL AND phone <> "" AND phone NOT LIKE "+000%"')->fetchAll(PDO::FETCH_ASSOC);
    $fromSubs = $pdo->query('SELECT name, phone FROM newsletter_subscribers WHERE phone IS NOT NULL AND phone <> ""')->fetchAll(PDO::FETCH_ASSOC);
    $result = wa_send_personalized_sms(array_merge($fromUsers, $fromSubs), $message, 'wearadinkra');
    wa_json([
        'ok' => true,
        'message' => "SMS sent to {$result['sent']} recipient(s)." . ($result['failed'] ? " {$result['failed']} failed — check api/storage/sms.log." : ''),
        'sent' => $result['sent'], 'failed' => $result['failed'], 'total' => $result['total'],
    ]);
}

$subject = trim((string)($input['subject'] ?? ''));
$message = trim((string)($input['message'] ?? ''));
if ($subject === '' || $message === '') wa_json(['ok' => false, 'message' => 'Subject and message are required.'], 422);

$rows = $pdo->query('SELECT email FROM newsletter_subscribers ORDER BY id ASC')->fetchAll();
if (!$rows) wa_json(['ok' => true, 'sent' => 0, 'total' => 0, 'message' => 'No subscribers yet. Registering customers and footer sign-ups are added automatically.']);

$sent = 0; $failed = 0;
foreach ($rows as $row) {
    $ok = wa_email_newsletter((string)$row['email'], $subject, $message);
    if ($ok) $sent++; else $failed++;
    if (!$ok) wa_log('api/storage/mail.log', date('c') . ' !! NEWSLETTER FAILED -> ' . (string)$row['email'] . PHP_EOL);
}
wa_json(['ok' => true, 'sent' => $sent, 'failed' => $failed, 'total' => count($rows), 'message' => "Newsletter sent to {$sent} of " . count($rows) . " subscriber(s)." . ($failed ? " {$failed} failed — check api/storage/mail.log." : '')]);
