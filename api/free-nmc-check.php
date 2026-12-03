<?php
/**
 * 211 Marketing — Free NMC-Aware Check form handler (Hostinger / PHP).
 * Mirrors src/schemas/form.ts and src/pages/api/free-nmc-check.ts.
 *
 * Secrets: put them in a file OUTSIDE public_html, e.g.
 *   /home/<user>/domains/211marketing.com/211-config.php
 *   <?php return ['RESEND_API_KEY' => '...', 'BUSINESS_EMAIL' => 'contact@...',
 *                 'TURNSTILE_SECRET_KEY' => '', 'MAIL_FROM' => 'noreply@...'];
 * Environment variables with the same names also work.
 */
declare(strict_types=1);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const MAX_BODY = 10240;
const ENTITY_TYPES = ['Doctor', 'Clinic', 'Hospital', 'Diagnostics', 'Sports centre', 'Fitness club', 'Other'];

function cfg(string $key): string {
    static $file = null;
    if ($file === null) {
        $file = [];
        foreach ([dirname(__DIR__, 2) . '/211-config.php', dirname(__DIR__, 3) . '/211-config.php'] as $p) {
            if (is_file($p)) { $c = include $p; if (is_array($c)) { $file = $c; break; } }
        }
    }
    $v = getenv($key);
    if (is_string($v) && trim($v) !== '') return trim($v);
    return isset($file[$key]) ? trim((string)$file[$key]) : '';
}

function wants_json(): bool {
    return stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false
        || stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;
}

function reply(int $status, array $body, string $redirect): void {
    if (wants_json()) {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($body);
    } else {
        header('Location: ' . $redirect, true, 302);
    }
    exit;
}

function unavailable(): void {
    reply(503, ['success' => false, 'error' => "We couldn't send your request just now. Please message us on WhatsApp and we'll do the check from there."], '/free-nmc-check/?error=unavailable');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    reply(405, ['success' => false, 'error' => 'Method Not Allowed.'], '/free-nmc-check/');
}

// Same-origin check (CSRF)
$host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '') {
    $oh = strtolower((string)parse_url($origin, PHP_URL_HOST));
    $norm = fn(string $h) => preg_replace('/^www\./', '', $h);
    if ($oh === '' || $norm($oh) !== $norm($host)) {
        reply(403, ['success' => false, 'error' => 'Forbidden: Invalid request origin.'], '/free-nmc-check/');
    }
}

// Body (hard cap, independent of Content-Length)
$raw = file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if ($raw === false || strlen($raw) > MAX_BODY) {
    reply(413, ['success' => false, 'error' => 'Payload exceeds maximum allowed size (10KB).'], '/free-nmc-check/?error=validation');
}
$ct = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
if (str_contains($ct, 'application/json')) {
    $data = json_decode($raw, true);
    if (!is_array($data) || array_is_list($data)) {
        reply(400, ['success' => false, 'error' => 'Invalid request body.'], '/free-nmc-check/?error=validation');
    }
} elseif (str_contains($ct, 'application/x-www-form-urlencoded')) {
    parse_str($raw, $data);
} else {
    reply(415, ['success' => false, 'error' => 'Unsupported Media Type.'], '/free-nmc-check/?error=validation');
}
$s = fn(string $k) => (isset($data[$k]) && is_scalar($data[$k])) ? trim((string)$data[$k]) : '';

// Rate limit: 5 per IP per hour (file-based, outside web root when possible)
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rlDir = sys_get_temp_dir() . '/211-rl';
@mkdir($rlDir, 0700, true);
$rlFile = $rlDir . '/' . hash('sha256', $ip);
$now = time();
$hits = array_filter(array_map('intval', is_file($rlFile) ? explode(',', (string)file_get_contents($rlFile)) : []), fn($t) => $now - $t < 3600);
if (count($hits) >= 5) {
    header('Retry-After: 3600');
    reply(429, ['success' => false, 'error' => 'Too many requests. Please try again later or message us on WhatsApp.'], '/free-nmc-check/?error=validation');
}
$hits[] = $now;
@file_put_contents($rlFile, implode(',', $hits), LOCK_EX);

// Validation (mirrors zod schema)
$errors = [];
$name = $s('name');
if (mb_strlen($name) < 2 || mb_strlen($name) > 100 || !preg_match("/^[a-zA-Z\\s.'-]+$/", $name)) $errors['name'] = ['Please enter your name (letters only).'];
$org = $s('organisation');
if (mb_strlen($org) < 2 || mb_strlen($org) > 120) $errors['organisation'] = ['Please enter your clinic, hospital or organisation name.'];
$role = $s('entityType');
if (!in_array($role, ENTITY_TYPES, true)) $errors['entityType'] = ['Please select a valid entity type.'];
$city = $s('city');
if (mb_strlen($city) < 2 || mb_strlen($city) > 80 || !preg_match("/^[a-zA-Z\\s.'-]+$/", $city)) $errors['city'] = ['Please enter a valid city.'];
$insta = $s('instagram');
if (!preg_match('/^@?[a-zA-Z0-9._]{1,30}$/', $insta)) $errors['instagram'] = ['Please provide a valid Instagram handle (e.g. @yourclinic).'];
$site = $s('website');
if ($site !== '') {
    $u = parse_url(preg_match('#^https?://#i', $site) ? $site : "https://$site");
    if (mb_strlen($site) > 200 || !$u || empty($u['host']) || !in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true)) $errors['website'] = ['Please enter a valid website address.'];
}
$wa = preg_replace('/[\s().-]/', '', $s('whatsapp'));
if (strlen($s('whatsapp')) > 20 || !preg_match('/^(?:(?:\+|00)91|0)?[6789]\d{9}$/', $wa)) $errors['whatsapp'] = ['Please enter a valid 10-digit Indian WhatsApp number.'];
$consent = $data['consent'] ?? '';
if (!in_array($consent, [true, 'true', 'on', '1'], true)) $errors['consent'] = ['You must agree to be contacted about your free NMC check.'];
if ($s('website_url_hp') !== '') $errors['website_url_hp'] = ['Spam detected'];
$ts = $s('form_rendered_at');
if ($ts !== '') {
    $elapsed = (int)(microtime(true) * 1000) - (int)$ts;
    if (!ctype_digit($ts) || $elapsed < 2500 || $elapsed > 7200000) $errors['form_rendered_at'] = ['Submission completed abnormally fast. Please try again.'];
}
if ($errors) {
    reply(400, ['success' => false, 'error' => 'Please verify all required fields and ensure formats are correct.', 'fields' => $errors], '/free-nmc-check/?error=validation');
}

// Turnstile (only when configured)
$tsSecret = cfg('TURNSTILE_SECRET_KEY');
if ($tsSecret !== '') {
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_POSTFIELDS => http_build_query(['secret' => $tsSecret, 'response' => $s('cf-turnstile-response'), 'remoteip' => $ip])]);
    $res = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    if (empty($res['success'])) {
        reply(400, ['success' => false, 'error' => 'Security verification failed. Please refresh and try again.'], '/free-nmc-check/?error=validation');
    }
}

// Email
$to = cfg('BUSINESS_EMAIL') ?: 'contact@211marketing.com';
$from = cfg('MAIL_FROM') ?: ('noreply@' . preg_replace('/^www\./', '', $host));
$clean = fn(string $v) => trim(preg_replace('/[\r\n\t]+/', ' ', $v));
$e = fn(string $v) => htmlspecialchars($clean($v), ENT_QUOTES, 'UTF-8');
$subject = 'New Free NMC Check: ' . $clean($org) . ' (' . $clean($city) . ')';
$rows = ['Name' => $name, 'Organisation' => $org, 'Entity Type' => $role, 'City' => $city, 'Instagram Handle' => $insta, 'Website' => $site ?: 'Not provided', 'WhatsApp' => $wa];
$html = '<div style="font-family:Arial,sans-serif;max-width:600px;color:#263947"><h2 style="border-bottom:2px solid #D8D1C6;padding-bottom:12px">New Free NMC-Aware Check Request</h2><table style="width:100%;border-collapse:collapse">';
$text = "New Free NMC-Aware Check Request\n\n";
foreach ($rows as $k => $v) {
    $html .= '<tr><td style="padding:8px;font-weight:bold;border-bottom:1px solid #EFE9DF;width:35%">' . $k . ':</td><td style="padding:8px;border-bottom:1px solid #EFE9DF">' . $e($v) . '</td></tr>';
    $text .= $k . ': ' . $clean($v) . "\n";
}
$html .= '</table></div>';

$resendKey = cfg('RESEND_API_KEY');
$sent = false;
if ($resendKey !== '') {
    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $resendKey, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['from' => "211 Marketing Notifications <$from>", 'to' => [$to], 'subject' => $subject, 'html' => $html, 'text' => $text])]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $sent = $code >= 200 && $code < 300;
    if (!$sent) error_log("[211 form] Resend failed with status $code");
} else {
    // Hostinger mail(): sender must be a mailbox on this domain
    $headers = "From: 211 Marketing Notifications <$from>\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8";
    $sent = @mail($to, $subject, $html, $headers);
    if (!$sent) error_log('[211 form] mail() failed');
}
if (!$sent) unavailable();

reply(200, ['success' => true, 'message' => "Thank you. We'll send your one-page check on WhatsApp or email within 48 hours."], '/free-nmc-check/?submitted=1');
