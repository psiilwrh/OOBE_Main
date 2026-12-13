<?php
/*
 * Contact form handler for oobe.ca on cPanel (PHP 8.1+, tested on 8.3, written for 8.4).
 * Receives the intake form as JSON and emails it to the OOBE inbox through Resend.
 * The browser posts to /api/contact; .htaccess sends that address here.
 *
 * Keys live in oobe-config.php OUTSIDE public_html (normally /home/<user>/oobe-config.php),
 * so they can never be downloaded. Copy oobe-config.sample.php there and fill it in.
 *
 * Checks, in order: POST only, size limit, JSON only, same-site Origin, per-address rate limit,
 * honeypot field, Turnstile token, field validation. One-line fields lose line breaks; the email
 * body is escaped. Same behaviour as the Vercel version in api/contact.js.
 */

declare(strict_types=1);

const RATE_MAX = 5;                  // requests per address ...
const RATE_WINDOW = 600;             // ... per 10 minutes
const MAX_BODY = 65536;              // bytes
const TURNSTILE_ACTION = 'contact';
const MAX_INTERESTS = 12;
const MAX = ['name' => 120, 'company' => 160, 'email' => 200, 'phone' => 40, 'message' => 5000, 'interest' => 400];
// Plain addresses only: no spaces, commas, quotes or angle brackets, so the value can only ever
// name one mailbox when it is used as the reply-to address.
const EMAIL_RE = '/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/D';

// Cloudflare's published address ranges (https://www.cloudflare.com/ips/). The visitor address is
// taken from CF-Connecting-IP only when the request really comes from Cloudflare.
const CLOUDFLARE_RANGES = [
    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
    '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
    '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
    '2a06:98c0::/29', '2c0f:f248::/32',
];

function respond(int $status, array $body, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($headers as $k => $v) {
        header($k . ': ' . $v);
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

function log_line(string $msg): void
{
    error_log('contact: ' . $msg);
}

// The cPanel account's home folder (/home/<user>), or '' when it cannot be found.
function home_dir(): string
{
    $home = getenv('HOME') ?: '';
    if ($home === '' && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $home = (string) (posix_getpwuid(posix_geteuid())['dir'] ?? '');
    }
    return rtrim($home, '/');
}

// Finds oobe-config.php outside the web folder. Returns [settings, path or '', problem or ''].
function load_config(): array
{
    $home = home_dir();
    $docRoot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = array_values(array_unique(array_filter([
        getenv('OOBE_CONFIG') ?: '',
        dirname(__DIR__, 2) . '/oobe-config.php',            // /home/<user>/oobe-config.php when the site is in public_html
        $docRoot !== '' ? dirname($docRoot) . '/oobe-config.php' : '',
        $home !== '' ? $home . '/oobe-config.php' : '',
    ])));
    foreach ($candidates as $path) {
        if (!@is_file($path)) {
            continue;
        }
        if (!@is_readable($path)) {
            return [[], $path, 'config_unreadable'];
        }
        // a file that does not start with <?php would be printed to the visitor by require: refuse it
        $head = (string) @file_get_contents($path, false, null, 0, 64);
        if (!preg_match('/^\s*<\?php\b/', ltrim($head, "\xEF\xBB\xBF"))) {
            return [[], $path, 'config_invalid'];
        }
        ob_start();
        $cfg = require $path;
        ob_end_clean();
        return is_array($cfg) ? [$cfg, $path, ''] : [[], $path, 'config_invalid'];
    }
    log_line('oobe-config.php not found. Looked in: ' . implode(', ', $candidates));
    return [[], '', 'config_not_found'];
}

function ip_in_cidr(string $ip, string $cidr): bool
{
    [$net, $bits] = explode('/', $cidr);
    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton($net);
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
        return false;
    }
    $bits = (int) $bits;
    $bytes = intdiv($bits, 8);
    if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
        return false;
    }
    $rest = $bits % 8;
    if ($rest === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
}

function client_ip(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
        foreach (CLOUDFLARE_RANGES as $range) {
            if (ip_in_cidr($remote, $range)) {
                return $cf;
            }
        }
    }
    return $remote;
}

// File-based limit, shared by every PHP process on the account. Stops bursts; Turnstile does the
// real filtering.
function rate_limited(string $ip, string $dir): bool
{
    if ($ip === '' || $dir === '') {
        return false;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        log_line('rate limit folder not writable: ' . $dir);
        return false;
    }
    $now = time();
    $file = $dir . '/' . hash('sha256', $ip) . '.json';
    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        return false;
    }
    flock($fh, LOCK_EX);
    $list = json_decode((string) stream_get_contents($fh), true);
    $list = array_values(array_filter(is_array($list) ? $list : [], fn ($t) => is_int($t) && $now - $t < RATE_WINDOW));
    $limited = count($list) >= RATE_MAX;
    if (!$limited) {
        $list[] = $now;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($list));
    flock($fh, LOCK_UN);
    fclose($fh);

    // now and then, remove files of addresses that have been quiet for a while
    if (random_int(1, 100) === 1) {
        foreach (glob($dir . '/*.json') ?: [] as $old) {
            if ($now - (int) @filemtime($old) > RATE_WINDOW * 2) {
                @unlink($old);
            }
        }
    }
    return $limited;
}

function hostnames(array $cfg): array
{
    $list = $cfg['hostnames'] ?? 'oobe.ca,www.oobe.ca';
    $list = is_array($list) ? $list : explode(',', (string) $list);
    return array_values(array_filter(array_map(fn ($h) => strtolower(trim((string) $h)), $list)));
}

// Browsers send Origin on POST. A request from another website is refused; a request without
// Origin (curl, server to server) still has to pass Turnstile.
function origin_allowed(array $cfg): bool
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return true;
    }
    $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
    if ($host === '') {
        return false;
    }
    $extra = $cfg['test_hostnames'] ?? [];
    $extra = is_array($extra) ? array_map('strtolower', $extra) : [];
    return in_array($host, hostnames($cfg), true) || in_array($host, $extra, true);
}

function http_post(string $url, string $body, array $headers, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        // HTTPS only. Plain HTTP is accepted only for a local test server named in the config.
        CURLOPT_PROTOCOLS => preg_match('#^http://127\.0\.0\.1[:/]#', $url) ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $out = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$status, $out === false ? '' : (string) $out, $err];
}

// True only when Cloudflare confirms the token for this form and this site. Anything else (bad
// token, timeout, network error, odd response) counts as a failure.
function verify_turnstile(string $secret, $token, string $ip, array $cfg): bool
{
    if (!is_string($token) || $token === '' || strlen($token) > 2048) {
        return false;
    }
    $params = ['secret' => $secret, 'response' => $token];
    if ($ip !== '') {
        $params['remoteip'] = $ip;
    }
    $url = $cfg['turnstile_url'] ?? 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    [$status, $raw, $err] = http_post($url, http_build_query($params), ['Content-Type: application/x-www-form-urlencoded'], 10);
    if ($status !== 200) {
        log_line('Turnstile siteverify failed ' . $status . ' ' . $err);
        return false;
    }
    $out = json_decode($raw, true);
    if (!is_array($out) || ($out['success'] ?? false) !== true) {
        log_line('Turnstile rejected ' . implode(',', (array) ($out['error-codes'] ?? [])));
        return false;
    }
    if (($out['action'] ?? '') !== TURNSTILE_ACTION) {
        log_line('Turnstile action mismatch');
        return false;
    }
    $allowed = array_merge(hostnames($cfg), (array) ($cfg['test_hostnames'] ?? []));
    if (!in_array(strtolower((string) ($out['hostname'] ?? '')), $allowed, true)) {
        log_line('Turnstile hostname not allowed: ' . (string) ($out['hostname'] ?? ''));
        return false;
    }
    return true;
}

function cut(string $s, int $max): string
{
    return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
}

function clean($value, int $max): string
{
    if (!is_string($value)) {
        return '';
    }
    // strip control characters (keeps line breaks and tabs); invalid UTF-8 becomes empty
    $v = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}]/u', '', $value);
    return $v === null ? '' : cut(trim($v), $max);
}

// One-line fields also lose line breaks, so they cannot add lines to the email subject.
function clean_line($value, int $max): string
{
    $v = clean($value, $max * 2);
    $v = (string) preg_replace('/[\r\n\t\x{2028}\x{2029}]+/u', ' ', $v);
    $v = (string) preg_replace('/ {2,}/', ' ', $v);
    return cut(trim($v), $max);
}

function esc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/* ---------- request ---------- */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'method_not_allowed'], ['Allow' => 'POST']);
}
$length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($length > MAX_BODY) {
    respond(413, ['ok' => false, 'error' => 'too_large']);
}
$ctype = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (!str_starts_with($ctype, 'application/json')) {
    respond(415, ['ok' => false, 'error' => 'unsupported_media_type']);
}

[$cfg, $cfgPath, $cfgProblem] = load_config();
if (!origin_allowed($cfg)) {
    respond(403, ['ok' => false, 'error' => 'forbidden']);
}

$ip = client_ip();
// rate limit counters live in the home folder, never under a web folder (oobe.ca may itself
// sit inside public_html/oobe.ca)
$dataDir = (string) ($cfg['data_dir'] ?? ((home_dir() ?: dirname(__DIR__, 2)) . '/oobe-data'));
if (rate_limited($ip, rtrim($dataDir, '/') . '/ratelimit')) {
    respond(429, ['ok' => false, 'error' => 'rate_limited'], ['Retry-After' => (string) RATE_WINDOW]);
}

$raw = (string) file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if (strlen($raw) > MAX_BODY) {
    respond(413, ['ok' => false, 'error' => 'too_large']);
}
try {
    $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    $body = null;
}
if (!is_array($body)) {
    respond(400, ['ok' => false, 'error' => 'invalid_request']);
}

// Honeypot: real visitors never see or fill this field. Pretend success so bots move on.
if (clean($body['website'] ?? '', 200) !== '') {
    respond(200, ['ok' => true]);
}

// The reason codes below name the setup problem only (no paths or values), so the owner can see
// what is missing from the browser.
if ($cfgProblem !== '') {
    if ($cfgPath !== '') {
        log_line($cfgProblem . ': ' . $cfgPath);
    }
    respond(503, ['ok' => false, 'error' => 'not_configured', 'reason' => $cfgProblem]);
}
$turnstileSecret = trim((string) ($cfg['turnstile_secret_key'] ?? ''));
if ($turnstileSecret === '') {
    log_line('turnstile_secret_key is empty in ' . $cfgPath);
    respond(503, ['ok' => false, 'error' => 'not_configured', 'reason' => 'turnstile_key_missing']);
}
if (!verify_turnstile($turnstileSecret, $body['cf-turnstile-response'] ?? null, $ip, $cfg)) {
    respond(403, ['ok' => false, 'error' => 'verification_failed']);
}

$interests = $body['interest'] ?? [];
$interests = is_array($interests) ? $interests : [$interests];
$interests = array_slice(array_values(array_filter($interests, 'is_string')), 0, MAX_INTERESTS);
$data = [
    'name' => clean_line($body['name'] ?? '', MAX['name']),
    'company' => clean_line($body['company'] ?? '', MAX['company']),
    'email' => clean_line($body['email'] ?? '', MAX['email']),
    'phone' => clean_line($body['phone'] ?? '', MAX['phone']),
    'message' => clean($body['message'] ?? '', MAX['message']),
    'interest' => clean_line(implode(', ', $interests), MAX['interest']),
];

$missing = [];
if ($data['name'] === '') {
    $missing[] = 'name';
}
if (!preg_match(EMAIL_RE, $data['email'])) {
    $missing[] = 'email';
}
if ($missing) {
    respond(422, ['ok' => false, 'error' => 'invalid_fields', 'fields' => $missing]);
}

$apiKey = trim((string) ($cfg['resend_api_key'] ?? ''));
if ($apiKey === '') {
    log_line('resend_api_key is empty in ' . $cfgPath);
    respond(503, ['ok' => false, 'error' => 'not_configured', 'reason' => 'resend_key_missing']);
}
$to = (string) ($cfg['contact_to'] ?? 'info@oobe.ca');
$from = (string) ($cfg['contact_from'] ?? 'OOBE Website <website@oobe.ca>');

$rows = [
    ['Name', $data['name']],
    ['Company', $data['company'] ?: 'Not given'],
    ['Email', $data['email']],
    ['Phone', $data['phone'] ?: 'Not given'],
    ['Interested in', $data['interest'] ?: 'Not specified'],
];
$message = $data['message'] ?: '(no message)';

$text = implode("\n", array_map(fn ($r) => $r[0] . ': ' . $r[1], $rows))
    . "\n\nMessage:\n" . $message . "\n\nSent from the contact form on www.oobe.ca";

$html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#0E2A47">'
    . '<h2 style="margin:0 0 12px">New consultation request</h2>'
    . '<table cellpadding="6" style="border-collapse:collapse">'
    . implode('', array_map(fn ($r) => '<tr><td style="color:#5b6b78;vertical-align:top">' . $r[0] . '</td><td><b>' . esc($r[1]) . '</b></td></tr>', $rows))
    . '</table>'
    . '<p style="margin:16px 0 4px;color:#5b6b78">Message</p>'
    . '<p style="white-space:pre-wrap;margin:0">' . esc($message) . '</p>'
    . '<p style="margin-top:20px;font-size:12px;color:#8a97a3">Sent from the contact form on www.oobe.ca. Reply to this email to answer ' . esc($data['name']) . ' directly.</p>'
    . '</div>';

$payload = json_encode([
    'from' => $from,
    'to' => [$to],
    'reply_to' => $data['email'],
    'subject' => 'Consultation request from ' . $data['name'] . ($data['company'] !== '' ? ' (' . $data['company'] . ')' : ''),
    'text' => $text,
    'html' => $html,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$resendUrl = $cfg['resend_url'] ?? 'https://api.resend.com/emails';
[$status, $out, $err] = http_post($resendUrl, (string) $payload, [
    'Authorization: Bearer ' . $apiKey,
    'Content-Type: application/json',
], 15);

if ($status < 200 || $status >= 300) {
    log_line('Resend error ' . $status . ' ' . $err . ' ' . substr($out, 0, 500));
    respond(502, ['ok' => false, 'error' => 'send_failed']);
}
respond(200, ['ok' => true]);
