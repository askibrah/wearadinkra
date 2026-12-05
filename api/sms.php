<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

/**
 * Intek SMS gateway sender.
 * Payload matches Intek's documented format: sender_id, title, message, recipients.
 */
function wa_normalise_sms_number(string $phone): string
{
    $digits = preg_replace('/\D/', '', $phone) ?: '';
    if (str_starts_with($digits, '233')) {
        $rest = substr($digits, 3);
        $digits = str_starts_with($rest, '0') ? $rest : '0' . $rest;
    }
    if (strlen($digits) === 10 && str_starts_with($digits, '0')) return $digits;
    if (strlen($digits) === 9) return '0' . $digits;
    return '';
}

function wa_sms_request(array $payload): array
{
    $key = defined('SMS_API_KEY') ? (string)SMS_API_KEY : '';
    $url = defined('SMS_API_URL') ? (string)SMS_API_URL : '';
    if ($key === '' || $url === '') return [0, '', 'SMS is not configured'];

    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $headers = [
        'Authorization: Bearer ' . $key,
        'Api-Key: ' . $key,
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ];
        if (defined('SMS_CA_BUNDLE') && SMS_CA_BUNDLE !== '') $opts[CURLOPT_CAINFO] = SMS_CA_BUNDLE;
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $error = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($error !== '') return [$code, (string)$response, $error];
        return [$code, (string)$response, ''];
    }

    // No cURL fallback
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $headers),
        'content' => $body,
        'timeout' => 25,
        'ignore_errors' => true,
    ]]);
    $response = @file_get_contents($url, false, $context);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int)$m[1];
    return [$code, (string)$response, $response === false ? 'SMS request failed' : ''];
}

function wa_sms_looks_ok(int $code, string $response): bool
{
    if ($code >= 400 || $response === '') return false;
    $data = json_decode($response, true);
    if (is_array($data)) {
        if (array_key_exists('ok', $data) && empty($data['ok'])) return false;
        $status = strtolower((string)($data['status'] ?? $data['message'] ?? ''));
        if (in_array($status, ['error', 'failed', 'fail', 'invalid'], true)) return false;
    }
    return true;
}

function wa_sms_payload(array $numbers, string $message, string $title, bool $isOtp = false): array
{
    $sender = 'wearadinkra';
    if ($isOtp && defined('SMS_OTP_SENDER') && SMS_OTP_SENDER !== '') $sender = (string)SMS_OTP_SENDER;
    elseif (defined('SMS_SENDER') && SMS_SENDER !== '') $sender = (string)SMS_SENDER;
    $payload = ['title' => $title, 'message' => $message, 'recipients' => array_values($numbers)];
    // Intek expects a numeric sender_id OR an approved sender name — never a
    // non-numeric value in sender_id (that returns 422).
    if (ctype_digit($sender)) $payload['sender_id'] = (int)$sender;
    else $payload['sender'] = $sender;
    if ($isOtp) {
        $payload['is_otp'] = true;
        $otpUrl = defined('SMS_OTP_URL') && SMS_OTP_URL !== '' ? (string)SMS_OTP_URL : (defined('APP_URL') ? (string)APP_URL : '');
        if ($otpUrl !== '') $payload['otp_url'] = $otpUrl;
    }
    return $payload;
}

function wa_sms_send_batch(array $numbers, string $message, string $title, bool $isOtp = false): array
{
    [$code, $response, $error] = wa_sms_request(wa_sms_payload($numbers, $message, $title, $isOtp));
    // Some accounts validate local 0XXXXXXXXXX only; retry in 233XXXXXXXXX form.
    if ($error === '' && str_contains($response, 'No valid recipients')) {
        $intl = [];
        foreach ($numbers as $n) $intl[] = '233' . ltrim($n, '0');
        [$code, $response, $error] = wa_sms_request(wa_sms_payload($intl, $message, $title, $isOtp));
    }
    return [$code, $response, $error];
}

function wa_send_sms(string $phone, string $message, string $title = 'wearadinkra', bool $isOtp = false): array
{
    $to = wa_normalise_sms_number($phone);
    if ($to === '') {
        wa_log('api/storage/sms.log', date('c') . " !! SMS SKIPPED (invalid recipient) -> {$phone}" . PHP_EOL);
        return ['ok' => false, 'error' => 'Invalid phone number'];
    }
    [$code, $response, $error] = wa_sms_send_batch([$to], $message, $title, $isOtp);
    $ok = $error === '' && wa_sms_looks_ok($code, $response);
    wa_log('api/storage/sms.log', date('c') . ' -> ' . $to . ' | ' . ($isOtp ? 'OTP' : 'SMS') . ' | HTTP ' . $code . ' | ' . ($response ?: $error) . PHP_EOL);
    return ['ok' => $ok, 'http_code' => $code, 'response' => $response, 'error' => $error];
}

/** Send one message to many recipients in batches (Intek accepts arrays). */
function wa_send_sms_bulk(array $phones, string $message, string $title = 'wearadinkra'): array
{
    $numbers = [];
    foreach ($phones as $phone) {
        $n = wa_normalise_sms_number((string)$phone);
        if ($n !== '') $numbers[$n] = $n;
    }
    $numbers = array_values($numbers);
    if (!$numbers) return ['sent' => 0, 'failed' => 0, 'total' => 0];
    $sender = defined('SMS_SENDER') && SMS_SENDER !== '' ? SMS_SENDER : 'BGI SMS';
    $sent = 0; $failed = 0;
    foreach (array_chunk($numbers, 50) as $batch) {
        [$code, $response, $error] = wa_sms_send_batch($batch, $message, $title);
        $ok = $error === '' && wa_sms_looks_ok($code, $response);
        wa_log('api/storage/sms.log', date('c') . ' -> BULK ' . count($batch) . ' | HTTP ' . $code . ' | ' . ($response ?: $error) . PHP_EOL);
        if ($ok) $sent += count($batch); else $failed += count($batch);
    }
    return ['sent' => $sent, 'failed' => $failed, 'total' => count($numbers)];
}

/** Send a personalised broadcast: "Hello {name}!" or "Hello Our cherish customer!". */
function wa_send_personalized_sms(array $recipients, string $message, string $title = 'wearadinkra'): array
{
    $byPhone = [];
    foreach ($recipients as $row) {
        $phone = wa_normalise_sms_number((string)(is_array($row) ? ($row['phone'] ?? '') : $row));
        if ($phone === '') continue;
        $name = trim((string)(is_array($row) ? ($row['name'] ?? '') : ''));
        if (!isset($byPhone[$phone]) || (trim((string)$byPhone[$phone]['name']) === '' && $name !== '')) {
            $byPhone[$phone] = ['phone' => $phone, 'name' => $name];
        }
    }
    $sent = 0; $failed = 0;
    foreach ($byPhone as $person) {
        $greeting = 'Hello ' . ($person['name'] !== '' ? $person['name'] : 'Our cherish customer') . '!';
        $result = wa_send_sms($person['phone'], $greeting . ' ' . $message, $title);
        if ($result['ok']) $sent++; else $failed++;
    }
    return ['sent' => $sent, 'failed' => $failed, 'total' => count($byPhone)];
}

function wa_log(string $relative, string $line): void
{
    $path = __DIR__ . '/../' . $relative;
    @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
}
