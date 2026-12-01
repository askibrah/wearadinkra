<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

/* Simple session-based challenge: no third-party keys required. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') wa_json(['ok' => false, 'message' => 'Method not allowed.'], 405);

$a = random_int(1, 9);
$b = random_int(1, 9);
$_SESSION['wa_captcha_answer'] = (string)($a + $b);
wa_json(['ok' => true, 'question' => 'What is ' . $a . ' + ' . $b . '?']);
