<?php
// Staff area API for the Hostinger site. Same jobs as the old Worker version:
// password sign-in, site text and logo, the staff list, email settings and an
// audit trail. Everything is stored in small files under ./data, which is kept
// outside the web through a .htaccess deny rule and never executed as content
// because every data file starts with an exit statement.
declare(strict_types=1);

const SESSION_COOKIE = 'staff_session';
const SESSION_DAYS = 14;
const CODE_MINUTES = 10;
const CODE_TRIES = 5;
const MIN_PASSWORD = 10;
const FAILURE_WINDOW_MINUTES = 15;
const MAX_FAILURES = 8;
const PASSWORD_ROUNDS = 100000;
const MAX_LOGO_BYTES = 400 * 1024;

// Who runs the place on day one. They become owner the first time they choose a
// password for this exact email address.
const BOOTSTRAP_OWNER_EMAILS = ['dannyrcollinsjr@gmail.com', 'irishboiblu@gmail.com'];

const ROLES = ['owner', 'admin', 'editor'];

// Sending mail: Google (Gmail or Google Workspace) over SMTP with an app
// password, the HTTP APIs from Brevo and Resend, or any other mail server
// typed in by hand.
const EMAIL_PROVIDERS = ['gmail', 'brevo', 'resend', 'manual'];
const GMAIL_SMTP_HOST = 'smtp.gmail.com';
const GMAIL_SMTP_PORT = 587;
const BREVO_API = 'https://api.brevo.com/v3/smtp/email';

require_once __DIR__ . '/smtp.php';

const PAGES = [
    ['home', 'Home'],
    ['about', 'About us'],
    ['adopt', 'Adoptable pets'],
    ['board', 'Become a board member'],
    ['contact', 'Contact us'],
    ['faces', 'F.A.C.E.S of FOSS'],
    ['give', 'Give'],
    ['impact-2025', 'Our impact in 2025'],
    ['newsletter', 'Newsletter'],
    ['reading-buddies', 'Reading buddies'],
    ['recognitions', 'Recognitions and certifications'],
    ['sponsors', 'Sponsors'],
    ['volunteer', 'Volunteer'],
];

function page_keys(): array
{
    $keys = [];
    foreach (PAGES as [$slug]) {
        $keys[] = "page.$slug.heading";
        $keys[] = "page.$slug.intro";
    }
    return $keys;
}

function editor_keys(): array
{
    return array_merge(page_keys(), [
        'site.name',
        'site.tagline',
        'site.logo_url',
        'header.cta_label',
        'header.cta_url',
        'header.announcement',
        'header.show_announcement',
        'footer.contact_email',
    ]);
}

function admin_keys(): array
{
    return array_merge(editor_keys(), [
        'email.provider',
        'email.from_name',
        'email.from_address',
        'email.reply_to',
        'email.api_key',
        'email.smtp_host',
        'email.smtp_port',
        'email.smtp_security',
        'email.smtp_user',
        'email.smtp_pass',
        'google.client_id',
        'google.client_secret',
        'cloudflare.account_id',
        'cloudflare.zone_id',
        'cloudflare.api_token',
    ]);
}

function secret_keys(): array
{
    return ['email.api_key', 'email.smtp_pass', 'google.client_secret', 'cloudflare.api_token'];
}

function defaults(): array
{
    $out = [
        'site.name' => 'Friends of the Stokes Shelter',
        'site.tagline' =>
            'We are a nonprofit adoption center. Every dog and cat in our care comes from the Stokes County Animal Shelter, and every one of them is waiting for a family to call their own.',
        'site.logo_url' => '/staff/api/logo',
        'header.cta_label' => 'Meet adoptable pets',
        'header.cta_url' => '/adopt/all/',
        'header.announcement' => '',
        'header.show_announcement' => 'false',
        'footer.contact_email' => 'hello@foss.bluhuskyinc.com',
        'email.provider' => 'resend',
        'email.from_name' => 'Friends of the Stokes Shelter',
        'email.from_address' => '',
        'email.reply_to' => '',
        'email.api_key' => '',
        // Any other mail server, set up by hand: host, port, security
        // (starttls, ssl or none), username and password.
        'email.smtp_host' => '',
        'email.smtp_port' => '587',
        'email.smtp_security' => 'starttls',
        'email.smtp_user' => '',
        'email.smtp_pass' => '',
        // 'true' only after a test message actually goes out, so a mistyped key
        // can never switch sign-in codes on and lock everyone out.
        'email.verified' => 'false',
        // Sign in with Google. Both values come from a Google Cloud OAuth
        // client; while they are blank the Google button stays hidden.
        'google.client_id' => '',
        'google.client_secret' => '',
        'cloudflare.account_id' => '',
        'cloudflare.zone_id' => '',
        'cloudflare.api_token' => '',
    ];
    foreach (page_keys() as $key) {
        $out[$key] = '';
    }
    return $out;
}

/* ------------------------------------------------------------------ storage */

function data_dir(): string
{
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return $dir;
}

function store_path(string $name): string
{
    return data_dir() . '/' . $name . '.php';
}

// Data files start with an exit statement so requesting one in a browser prints
// nothing, even if the server ever ignores the .htaccess deny rule.
const STORE_PREFIX = "<?php exit; ?>\n";

function read_store(string $name, $fallback)
{
    $path = store_path($name);
    if (!is_file($path)) {
        return $fallback;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return $fallback;
    }
    $body = substr($raw, strlen(STORE_PREFIX));
    $data = json_decode($body, true);
    return is_array($data) ? $data : $fallback;
}

function write_store(string $name, $value): void
{
    $path = store_path($name);
    $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    $payload = STORE_PREFIX . json_encode($value, JSON_PRETTY_PRINT);
    if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
        throw new RuntimeException('Could not save data.');
    }
    @chmod($tmp, 0660);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Could not save data.');
    }
}

function now_iso(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function stamp_from_ms(int $ms): string
{
    return gmdate('Y-m-d\TH:i:s\Z', intdiv($ms, 1000));
}

/* ------------------------------------------------------------------ helpers */

function json_out($data, int $status = 200, array $extra = []): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($extra as $key => $value) {
        header($key . ': ' . $value);
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body(): ?array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function read_settings(): array
{
    $rows = read_store('settings', []);
    $out = defaults();
    foreach ($rows as $key => $value) {
        if (array_key_exists($key, $out) && is_string($value)) {
            $out[$key] = $value;
        }
    }
    // Saved before the staff area lived at /staff.
    if ($out['site.logo_url'] === '/api/logo') {
        $out['site.logo_url'] = '/staff/api/logo';
    }
    return $out;
}

function redact(array $settings): array
{
    $out = [];
    foreach ($settings as $key => $value) {
        if (in_array($key, secret_keys(), true)) {
            $out[$key] = $value !== '' ? '••••' . substr((string) $value, -4) : '';
            $out[$key . '__set'] = $value !== '';
        } else {
            $out[$key] = $value;
        }
    }
    return $out;
}

function audit(string $action, ?string $detail, ?string $actor = null): void
{
    $rows = read_store('audit', []);
    array_unshift($rows, ['at' => now_iso(), 'actor' => $actor ?? 'system', 'action' => $action, 'detail' => $detail]);
    if (count($rows) > 500) {
        $rows = array_slice($rows, 0, 500);
    }
    write_store('audit', $rows);
}

function origin_base(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host;
}

// Pages served with `Referrer-Policy: no-referrer` post `Origin: null` even to
// themselves; `Sec-Fetch-Site` is browser-set and cannot be forged by script.
function is_same_origin(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && $origin !== 'null') {
        return rtrim($origin, '/') === origin_base();
    }
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    return $site === 'same-origin';
}

function read_cookie(string $name): ?string
{
    $raw = $_SERVER['HTTP_COOKIE'] ?? '';
    $found = [];
    foreach (explode(';', $raw) as $part) {
        $part = trim($part);
        if (str_starts_with($part, $name . '=')) {
            $found[] = substr($part, strlen($name) + 1);
        }
    }
    if (count($found) !== 1) {
        return null;
    }
    $value = $found[0];
    return ($value !== '' && strlen($value) <= 4000) ? $value : null;
}

function session_cookie(string $token, int $max_age): string
{
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? '; Secure' : '';
    $value = $token === '' ? '' : $token;
    return sprintf(
        '%s=%s; Path=/staff; HttpOnly; SameSite=Lax; Max-Age=%d%s',
        SESSION_COOKIE,
        $value,
        $max_age,
        $secure
    );
}

function random_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function safe_equal(string $left, string $right): bool
{
    return hash_equals($left, $right);
}

function hash_password(string $password): string
{
    $salt = random_bytes(16);
    $bits = hash_pbkdf2('sha256', $password, $salt, PASSWORD_ROUNDS, 32, true);
    return 'pbkdf2$' . PASSWORD_ROUNDS . '$' . base64_encode($salt) . '$' . base64_encode($bits);
}

function check_password(string $password, ?string $stored): bool
{
    $parts = explode('$', (string) $stored);
    if (count($parts) !== 4 || $parts[0] !== 'pbkdf2') {
        return false;
    }
    $rounds = (int) $parts[1];
    if ($rounds < 1000) {
        return false;
    }
    $salt = base64_decode($parts[2], true);
    if ($salt === false) {
        return false;
    }
    $bits = hash_pbkdf2('sha256', $password, $salt, $rounds, 32, true);
    return safe_equal(base64_encode($bits), $parts[3]);
}

/* -------------------------------------------------------------------- users */

function all_users(): array
{
    return read_store('users', []);
}

function save_users(array $users): void
{
    write_store('users', array_values($users));
}

function all_invites(): array
{
    return read_store('invites', []);
}

function save_invites(array $invites): void
{
    write_store('invites', array_values($invites));
}

function find_user_by_email(string $email): ?array
{
    foreach (all_users() as $user) {
        if (mb_strtolower((string) ($user['email'] ?? '')) === $email) {
            return $user;
        }
    }
    return null;
}

function find_invite(string $email): ?array
{
    foreach (all_invites() as $invite) {
        if (mb_strtolower((string) ($invite['email'] ?? '')) === $email) {
            return $invite;
        }
    }
    return null;
}

function staff_for(string $email): array
{
    $user = find_user_by_email($email);
    $invite = find_invite($email);
    // The people named at the top always have a way in, even before the first
    // invitation is written to disk.
    if ($user === null && $invite === null && in_array($email, BOOTSTRAP_OWNER_EMAILS, true)) {
        $invite = ['email' => $email, 'role' => 'admin', 'invited_by' => 'setup', 'created_at' => now_iso()];
    }
    return [$user, $invite];
}

// First run on a fresh account: the owners are invited so somebody can get in.
function ensure_seed(): void
{
    if (is_file(store_path('invites'))) {
        return;
    }
    $invites = [];
    foreach (BOOTSTRAP_OWNER_EMAILS as $email) {
        $invites[] = ['email' => $email, 'role' => 'admin', 'invited_by' => 'setup', 'created_at' => now_iso()];
    }
    write_store('invites', $invites);
}

function next_user_id(array $users): int
{
    $max = 0;
    foreach ($users as $user) {
        $max = max($max, (int) ($user['id'] ?? 0));
    }
    return $max + 1;
}

function permissions(string $role): array
{
    $staff = in_array($role, ['owner', 'admin', 'editor'], true);
    return [
        'editSite' => $staff,
        'editPages' => $staff,
        'editSettings' => $role === 'owner' || $role === 'admin',
        'manageStaff' => $role === 'owner' || $role === 'admin',
        'owner' => $role === 'owner',
    ];
}

/* ----------------------------------------------------------------- sessions */

function start_session(int $user_id): void
{
    $sessions = read_store('sessions', []);
    $now = time();
    $sessions = array_values(array_filter($sessions, fn ($row) => (int) ($row['expires'] ?? 0) > $now));
    $token = random_token();
    $sessions[] = [
        'token_hash' => hash('sha256', $token),
        'user_id' => $user_id,
        'created' => now_iso(),
        'expires' => $now + SESSION_DAYS * 86400,
    ];
    write_store('sessions', $sessions);
    header('Set-Cookie: ' . session_cookie($token, SESSION_DAYS * 86400), false);
}

function current_staff(): ?array
{
    $token = read_cookie(SESSION_COOKIE);
    if ($token === null) {
        return null;
    }
    $hash = hash('sha256', $token);
    $now = time();
    foreach (read_store('sessions', []) as $row) {
        if (($row['token_hash'] ?? '') === $hash && (int) ($row['expires'] ?? 0) > $now) {
            foreach (all_users() as $user) {
                if ((int) ($user['id'] ?? 0) === (int) ($row['user_id'] ?? 0)) {
                    return ($user['status'] ?? 'active') === 'active' ? $user : null;
                }
            }
        }
    }
    return null;
}

function drop_session(): void
{
    $token = read_cookie(SESSION_COOKIE);
    if ($token === null) {
        return;
    }
    $hash = hash('sha256', $token);
    $sessions = array_values(array_filter(
        read_store('sessions', []),
        fn ($row) => ($row['token_hash'] ?? '') !== $hash
    ));
    write_store('sessions', $sessions);
}

/* -------------------------------------------------------------- email codes */

// STARTTLS, SSL/TLS and plain each have their own usual port, and a port from
// the wrong pair never works; keep the two settings in step wherever they are
// read or saved.
function smtp_usual_port(string $security): int
{
    return ['ssl' => 465, 'none' => 25][$security] ?? 587;
}

function smtp_port_for(string $security, $port): int
{
    if (!in_array($security, ['starttls', 'ssl', 'none'], true)) {
        $security = 'starttls';
    }
    $port = trim((string) $port);
    if ($port === '' || preg_match('/^\d+$/', $port) !== 1) {
        return smtp_usual_port($security);
    }
    // Ports that cannot carry the chosen security: SSL/TLS needs an encrypted
    // port from the start (465), STARTTLS needs one that offers the upgrade.
    $impossible = ['starttls' => [465], 'ssl' => [587, 25], 'none' => [465]][$security];
    if (in_array((int) $port, $impossible, true)) {
        return smtp_usual_port($security);
    }
    return (int) $port;
}

function manual_ready(array $settings): bool
{
    return trim((string) ($settings['email.smtp_host'] ?? '')) !== ''
        && trim((string) ($settings['email.from_address'] ?? '')) !== ''
        && trim((string) ($settings['email.smtp_user'] ?? '')) !== ''
        && (string) ($settings['email.smtp_pass'] ?? '') !== '';
}

function email_connected(array $settings): bool
{
    if (($settings['email.provider'] ?? 'resend') === 'manual') {
        return manual_ready($settings) && $settings['email.verified'] === 'true';
    }
    return $settings['email.api_key'] !== ''
        && $settings['email.from_address'] !== ''
        && $settings['email.verified'] === 'true';
}

function http_post_json(string $url, array $payload, array $headers): array
{
    $body = json_encode($payload);
    $all = array_merge($headers, ['content-type: application/json']);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $all,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $text = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, is_string($text) ? $text : ''];
    }
    $stream = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $all),
            'content' => $body,
            'timeout' => 20,
            'ignore_errors' => true,
        ],
    ]);
    $text = @file_get_contents($url, false, $stream);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, is_string($text) ? $text : ''];
}

function http_get_json(string $url, array $headers): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $text = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, is_string($text) ? $text : ''];
    }
    $stream = stream_context_create([
        'http' => ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => 20, 'ignore_errors' => true],
    ]);
    $text = @file_get_contents($url, false, $stream);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, is_string($text) ? $text : ''];
}

function http_post_form(string $url, array $fields): array
{
    $body = http_build_query($fields);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['content-type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $text = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, is_string($text) ? $text : ''];
    }
    $stream = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => 'content-type: application/x-www-form-urlencoded',
            'content' => $body,
            'timeout' => 20,
            'ignore_errors' => true,
        ],
    ]);
    $text = @file_get_contents($url, false, $stream);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, is_string($text) ? $text : ''];
}

/* ----------------------------------------------------------- google sign in */

const GOOGLE_AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const GOOGLE_USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';
const GOOGLE_STATE_COOKIE = 'staff_oauth';

function google_configured(array $settings): bool
{
    return $settings['google.client_id'] !== '' && $settings['google.client_secret'] !== '';
}

// This exact address has to be typed into the Google Cloud OAuth client.
function google_redirect_uri(): string
{
    return origin_base() . '/staff/api/auth/google/callback';
}

function clear_state_cookie(): void
{
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? '; Secure' : '';
    header('Set-Cookie: ' . GOOGLE_STATE_COOKIE . '=; Path=/staff; HttpOnly; SameSite=Lax; Max-Age=0' . $secure, false);
}

function send_mail(array $settings, string $to, string $subject, string $text): array
{
    $from_name = $settings['email.from_name'] !== '' ? $settings['email.from_name'] : 'Friends of the Stokes Shelter';
    $provider = $settings['email.provider'] ?? 'resend';

    if ($provider === 'gmail') {
        $sent = smtp_send([
            'host' => GMAIL_SMTP_HOST,
            'port' => GMAIL_SMTP_PORT,
            'tls' => true,
            'user' => $settings['email.from_address'],
            'pass' => $settings['email.api_key'],
            'from_name' => $from_name,
            'from_address' => $settings['email.from_address'],
            'reply_to' => $settings['email.reply_to'],
            'to' => $to,
            'subject' => $subject,
            'text' => $text,
        ]);
        if ($sent['ok']) {
            return ['ok' => true];
        }
        return ['ok' => false, 'detail' => gmail_error_text($sent)];
    }

    if ($provider === 'manual') {
        $security = (string) ($settings['email.smtp_security'] ?? 'starttls');
        if (!in_array($security, ['starttls', 'ssl', 'none'], true)) {
            $security = 'starttls';
        }
        $port = smtp_port_for($security, $settings['email.smtp_port'] ?? '');
        $sent = smtp_send([
            'host' => $settings['email.smtp_host'],
            'port' => $port,
            'security' => $security,
            'user' => $settings['email.smtp_user'],
            'pass' => $settings['email.smtp_pass'],
            'from_name' => $from_name,
            'from_address' => $settings['email.from_address'],
            'reply_to' => $settings['email.reply_to'],
            'to' => $to,
            'subject' => $subject,
            'text' => $text,
        ]);
        if ($sent['ok']) {
            return ['ok' => true];
        }
        return ['ok' => false, 'detail' => manual_error_text($sent)];
    }

    if ($provider === 'brevo') {
        $payload = [
            'sender' => ['name' => $from_name, 'email' => $settings['email.from_address']],
            'to' => [['email' => $to]],
            'subject' => $subject,
            'textContent' => $text,
        ];
        if ($settings['email.reply_to'] !== '') {
            $payload['replyTo'] = ['email' => $settings['email.reply_to']];
        }
        [$status, $body] = http_post_json(
            BREVO_API,
            $payload,
            ['api-key: ' . $settings['email.api_key'], 'accept: application/json']
        );
        if ($status < 200 || $status >= 300) {
            return ['ok' => false, 'detail' => brevo_error_text($status, $body)];
        }
        return ['ok' => true];
    }

    $payload = [
        'from' => $from_name . ' <' . $settings['email.from_address'] . '>',
        'to' => [$to],
        'subject' => $subject,
        'text' => $text,
    ];
    if ($settings['email.reply_to'] !== '') {
        $payload['reply_to'] = $settings['email.reply_to'];
    }
    [$status, $body] = http_post_json(
        'https://api.resend.com/emails',
        $payload,
        ['authorization: Bearer ' . $settings['email.api_key']]
    );
    if ($status < 200 || $status >= 300) {
        return ['ok' => false, 'detail' => substr($body, 0, 300)];
    }
    return ['ok' => true];
}

// Google's replies are precise but cryptic; say what the fix is instead.
function gmail_error_text(array $sent): string
{
    $stage = $sent['stage'] ?? '';
    $server = (string) ($sent['detail'] ?? '');
    if ($stage === 'connect' || $stage === 'tls') {
        return trim(
            ($server !== '' ? $server . ' ' : '') .
            'The host may be blocking outgoing mail on port 587. Resend works over ordinary web traffic if Google keeps failing.'
        );
    }
    if ($stage === 'auth') {
        return 'Google refused the sign-in. Check the app password (16 letters, no spaces) and that 2-step verification is on for that account. Google said: ' . $server;
    }
    if ($stage === 'sender') {
        return 'Google will not send as that from-address. Use the Gmail or Workspace address itself. Google said: ' . $server;
    }
    if ($stage === 'recipient') {
        return 'Google would not accept that recipient address. Google said: ' . $server;
    }
    return $server !== '' ? 'Google said: ' . $server : 'The message could not be handed to Google.';
}

// A hand-typed mail server answers with codes too; name the setting to check.
function manual_error_text(array $sent): string
{
    $stage = (string) ($sent['stage'] ?? '');
    $server = (string) ($sent['detail'] ?? '');
    if ($stage === 'connect') {
        return trim(
            'The site could not reach that mail server. Check the server name and port, and that your host allows outgoing mail on that port. ' . $server
        );
    }
    if ($stage === 'tls' || $stage === 'starttls') {
        return 'The secure connection to the mail server failed. Try the other security choice (STARTTLS is usually port 587, SSL/TLS usually port 465). ' . $server;
    }
    if ($stage === 'auth') {
        return 'The mail server refused that username or password. Check both, and use an app password if the mailbox has 2-step verification on. Server said: ' . $server;
    }
    if ($stage === 'sender') {
        return 'The mail server will not send as that from-address. Use the address the mailbox belongs to. Server said: ' . $server;
    }
    if ($stage === 'recipient') {
        return 'The mail server would not accept that recipient address. Server said: ' . $server;
    }
    return $server !== '' ? 'The mail server said: ' . $server : 'The message could not be handed to the mail server.';
}

// Brevo's replies are short codes; say what the fix is instead.
function brevo_error_text(int $status, string $body): string
{
    $parsed = json_decode($body, true);
    $message = is_array($parsed) ? (string) ($parsed['message'] ?? '') : '';
    if ($message === '' && is_array($parsed)) {
        $message = (string) ($parsed['code'] ?? '');
    }
    $said = $message !== '' ? ' Brevo said: ' . $message : '';
    if ($status === 0) {
        return 'The site could not reach Brevo at all. The host may be blocking outgoing web requests.';
    }
    if ($status === 401 || $status === 403) {
        return 'Brevo did not accept the API key. Copy it again from Brevo under Settings, SMTP & API, API keys (it starts with xkeysib-).' . $said;
    }
    if ($status === 400 && stripos($body . ' ' . $message, 'sender') !== false) {
        return 'Brevo will not send as that from-address. Add and verify it under Senders in Brevo, then use the same address here.' . $said;
    }
    if ($status === 400 && stripos($body . ' ' . $message, 'recipient') !== false) {
        return 'Brevo would not accept that recipient address.' . $said;
    }
    if ($status === 402 || $status === 429) {
        return 'Brevo stopped the message: the account has hit a sending limit or run out of credit.' . $said;
    }
    return 'Brevo refused the message.' . $said;
}

function code_hash(string $email, string $purpose, string $code): string
{
    return hash('sha256', $email . '|' . $purpose . '|' . $code);
}

function issue_code(array $settings, string $email, string $purpose): array
{
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $codes = read_store('codes', []);
    $codes = array_values(array_filter($codes, fn ($row) => ($row['email'] ?? '') !== $email));
    $codes[] = [
        'email' => $email,
        'purpose' => $purpose,
        'code_hash' => code_hash($email, $purpose, $code),
        'expires' => time() + CODE_MINUTES * 60,
        'tries' => 0,
        'created' => now_iso(),
    ];
    write_store('codes', $codes);
    $sent = send_mail(
        $settings,
        $email,
        'Your sign-in code: ' . $code,
        "Your Friends of the Stokes Shelter sign-in code is {$code}.\n\nIt works once and expires in " . CODE_MINUTES . " minutes. If you did not ask for it, you can ignore this email."
    );
    if (!$sent['ok']) {
        $codes = array_values(array_filter(
            read_store('codes', []),
            fn ($row) => ($row['email'] ?? '') !== $email
        ));
        write_store('codes', $codes);
        return ['ok' => false, 'error' => 'The email service would not send the code.', 'detail' => $sent['detail'] ?? ''];
    }
    return ['ok' => true];
}

function check_code(string $email, string $purpose, string $code): array
{
    $codes = read_store('codes', []);
    $found = null;
    foreach ($codes as $row) {
        if (($row['email'] ?? '') === $email) {
            $found = $row;
        }
    }
    if ($found === null || ($found['purpose'] ?? '') !== $purpose) {
        return ['ok' => false, 'error' => 'That code has expired. Ask for a new one.'];
    }
    $drop = function () use ($email) {
        $left = array_values(array_filter(
            read_store('codes', []),
            fn ($row) => ($row['email'] ?? '') !== $email
        ));
        write_store('codes', $left);
    };
    if ((int) $found['expires'] <= time()) {
        $drop();
        return ['ok' => false, 'error' => 'That code has expired. Ask for a new one.'];
    }
    if ((int) $found['tries'] >= CODE_TRIES) {
        $drop();
        return ['ok' => false, 'error' => 'Too many tries with that code. Ask for a new one.'];
    }
    if (!safe_equal(code_hash($email, $purpose, $code), (string) $found['code_hash'])) {
        foreach ($codes as $index => $row) {
            if (($row['email'] ?? '') === $email) {
                $codes[$index]['tries'] = (int) $row['tries'] + 1;
            }
        }
        write_store('codes', array_values($codes));
        return ['ok' => false, 'error' => 'That code is not right.'];
    }
    $drop();
    return ['ok' => true];
}

/* --------------------------------------------------------------- throttling */

function too_many_failures(string $key): bool
{
    $rows = read_store('failures', []);
    if (!isset($rows[$key])) {
        return false;
    }
    $row = $rows[$key];
    $window_start = time() - FAILURE_WINDOW_MINUTES * 60;
    return (int) $row['first'] >= $window_start && (int) $row['count'] >= MAX_FAILURES;
}

function note_failure(string $key): void
{
    $rows = read_store('failures', []);
    $window_start = time() - FAILURE_WINDOW_MINUTES * 60;
    if (!isset($rows[$key]) || (int) $rows[$key]['first'] < $window_start) {
        $rows[$key] = ['count' => 1, 'first' => time()];
    } else {
        $rows[$key]['count'] = (int) $rows[$key]['count'] + 1;
    }
    write_store('failures', $rows);
}

function clear_failures(string $key): void
{
    $rows = read_store('failures', []);
    if (isset($rows[$key])) {
        unset($rows[$key]);
        write_store('failures', $rows);
    }
}

/* ------------------------------------------------------------------- routes */

$request_path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$script_dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/staff/api.php')), '/');
$base = $script_dir; // e.g. /staff
$route = $request_path;
if (str_starts_with($route, $base . '/api')) {
    $route = substr($route, strlen($base . '/api'));
} elseif (str_starts_with($route, '/api')) {
    $route = substr($route, 4);
}
$route = '/' . ltrim($route, '/');
if ($route !== '/' && str_ends_with($route, '/')) {
    $route = rtrim($route, '/');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

ensure_seed();
$settings = read_settings();

/* ------------------------------------------------------------ public routes */

// The public pages ask for their header, name and logo here.
if ($route === '/public-config') {
    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    $pages = [];
    foreach (PAGES as [$slug]) {
        $pages[$slug] = [
            'heading' => $settings["page.$slug.heading"] ?? '',
            'intro' => $settings["page.$slug.intro"] ?? '',
        ];
    }
    header('Cache-Control: public, max-age=60');
    json_out([
        'siteName' => $settings['site.name'],
        'tagline' => $settings['site.tagline'],
        'logoUrl' => $settings['site.logo_url'],
        'ctaLabel' => $settings['header.cta_label'],
        'ctaUrl' => $settings['header.cta_url'],
        'announcement' => $settings['header.show_announcement'] === 'true' ? $settings['header.announcement'] : '',
        'contactEmail' => $settings['footer.contact_email'],
        'pages' => $pages,
    ]);
}

if ($route === '/logo' && ($method === 'GET' || $method === 'HEAD')) {
    $meta_path = data_dir() . '/logo.php';
    if (is_file($meta_path . '.bin')) {
        $meta = read_store('logo', ['type' => 'image/png']);
        $file = $meta_path . '.bin';
    } else {
        $meta = ['type' => 'image/png'];
        $file = __DIR__ . '/logo-default.png';
    }
    if (!is_file($file)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . ($meta['type'] ?? 'image/png'));
    header('Cache-Control: public, max-age=300');
    header('Content-Length: ' . (string) filesize($file));
    if ($method === 'GET') {
        readfile($file);
    }
    exit;
}

if ($route === '/health') {
    json_out(['ok' => true]);
}

/* ------------------------------------------------------------------ sign in */

if ($route === '/auth/state' && $method === 'GET') {
    json_out([
        'emailConnected' => email_connected($settings),
        'googleLogin' => google_configured($settings),
        'googleRedirect' => google_redirect_uri(),
    ]);
}

// Sign in with Google. The state value is kept in a short-lived cookie so a
// reply from anywhere other than the page that started the sign-in is refused.
if ($route === '/auth/google/start' && $method === 'GET') {
    if (!google_configured($settings)) {
        header('Location: /staff/?google=off');
        exit;
    }
    $state = random_token();
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? '; Secure' : '';
    header(
        'Set-Cookie: ' . GOOGLE_STATE_COOKIE . '=' . $state . '; Path=/staff; HttpOnly; SameSite=Lax; Max-Age=600' . $secure,
        false
    );
    audit('auth.google_start', 'sent to Google');
    header('Location: ' . GOOGLE_AUTH_URL . '?' . http_build_query([
        'client_id' => $settings['google.client_id'],
        'redirect_uri' => google_redirect_uri(),
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'prompt' => 'select_account',
    ]));
    exit;
}

if ($route === '/auth/google/callback' && $method === 'GET') {
    $back = function (string $why): void {
        clear_state_cookie();
        header('Location: /staff/?google=' . $why);
        exit;
    };
    if (!google_configured($settings)) {
        $back('off');
    }
    $state = (string) ($_GET['state'] ?? '');
    $cookie = read_cookie(GOOGLE_STATE_COOKIE);
    if ($cookie === null || $state === '' || !safe_equal($cookie, $state)) {
        $back('state');
    }
    if ((string) ($_GET['error'] ?? '') !== '') {
        $back('cancelled');
    }
    $code = (string) ($_GET['code'] ?? '');
    if ($code === '') {
        $back('state');
    }

    [$tstatus, $tbody] = http_post_form(GOOGLE_TOKEN_URL, [
        'code' => $code,
        'client_id' => $settings['google.client_id'],
        'client_secret' => $settings['google.client_secret'],
        'redirect_uri' => google_redirect_uri(),
        'grant_type' => 'authorization_code',
    ]);
    $token = json_decode($tbody, true);
    if ($tstatus < 200 || $tstatus >= 300 || !is_array($token) || empty($token['access_token'])) {
        audit('auth.google_failed', 'token exchange failed');
        $back('token');
    }

    // Google answers this over TLS in reply to our own client secret, so the
    // address is trustworthy without checking a token signature by hand.
    [$ustatus, $ubody] = http_get_json(GOOGLE_USERINFO_URL, ['authorization: Bearer ' . $token['access_token']]);
    $info = json_decode($ubody, true);
    $email = mb_strtolower(trim((string) (is_array($info) ? ($info['email'] ?? '') : '')));
    $verified = is_array($info) && ($info['email_verified'] ?? false);
    if ($ustatus < 200 || $ustatus >= 300 || $email === '' || !$verified) {
        audit('auth.google_failed', 'no verified address');
        $back('verify');
    }

    [$user, $invite] = staff_for($email);
    if ($user === null && $invite === null) {
        audit('auth.google_denied', 'not on the staff list', $email);
        $back('notstaff');
    }
    if ($user !== null && ($user['status'] ?? 'active') !== 'active') {
        audit('auth.google_denied', 'account paused', $email);
        $back('paused');
    }

    $name = (string) ($info['name'] ?? '');
    if ($user === null) {
        // Invited but never chose a password: Google has now proved the address,
        // so the account can start here.
        $role = in_array($email, BOOTSTRAP_OWNER_EMAILS, true) ? 'owner' : (string) ($invite['role'] ?? 'editor');
        $users = all_users();
        $id = next_user_id($users);
        $users[] = [
            'id' => $id,
            'email' => $email,
            'name' => $name !== '' ? $name : null,
            'role' => $role,
            'status' => 'active',
            'created_at' => now_iso(),
            'last_seen_at' => now_iso(),
            'password_hash' => null,
            'password_updated_at' => null,
        ];
        save_users($users);
        save_invites(array_values(array_filter(
            all_invites(),
            fn ($row) => mb_strtolower((string) ($row['email'] ?? '')) !== $email
        )));
        audit('staff.google_sign_up', 'role=' . $role, $email);
    } else {
        $id = (int) $user['id'];
        $users = all_users();
        foreach ($users as $index => $row) {
            if ((int) $row['id'] === $id) {
                $users[$index]['last_seen_at'] = now_iso();
                if (($row['name'] ?? null) === null && $name !== '') {
                    $users[$index]['name'] = $name;
                }
            }
        }
        save_users($users);
        if (in_array($email, BOOTSTRAP_OWNER_EMAILS, true) && ($user['role'] ?? '') !== 'owner') {
            $users = all_users();
            foreach ($users as $index => $row) {
                if ((int) $row['id'] === $id) {
                    $users[$index]['role'] = 'owner';
                }
            }
            save_users($users);
        }
    }

    start_session($id);
    audit('auth.sign_in', 'google', $email);
    clear_state_cookie();
    header('Location: /staff/');
    exit;
}

if ($route === '/auth/login' && $method === 'POST') {
    if (!is_same_origin()) {
        json_out(['error' => 'Cross-site request refused.'], 403);
    }
    $body = read_json_body() ?? [];
    $email = mb_strtolower(trim((string) ($body['email'] ?? '')));
    $password = (string) ($body['password'] ?? '');
    if ($email === '') {
        json_out(['error' => 'Enter your email first.'], 400);
    }
    if (too_many_failures('login:' . $email)) {
        json_out(['error' => 'Too many tries. Wait ' . FAILURE_WINDOW_MINUTES . ' minutes and try again.'], 429);
    }

    [$user, $invite] = staff_for($email);
    if ($user === null && $invite === null) {
        audit('auth.no_access', 'not on the staff list', $email);
        json_out(['error' => 'That email is not on the staff list. Ask an owner to add you.'], 401);
    }
    if ($user !== null && ($user['status'] ?? 'active') !== 'active') {
        json_out(['error' => 'This account is paused. Ask an owner.'], 403);
    }
    // First visit for this address: they choose a password, so there is nothing
    // to compare yet.
    if ($user === null || empty($user['password_hash'])) {
        json_out(['step' => 'setup', 'email' => $email]);
    }
    if ($password === '') {
        json_out(['error' => 'Enter your password.'], 400);
    }
    if (!check_password($password, $user['password_hash'])) {
        note_failure('login:' . $email);
        audit('auth.failed', 'wrong password', $email);
        json_out(['error' => 'That password is not right.'], 401);
    }
    clear_failures('login:' . $email);

    if (!email_connected($settings)) {
        // No way to deliver a code yet: password only, and the screen says so.
        start_session((int) $user['id']);
        $users = all_users();
        foreach ($users as $index => $row) {
            if ((int) $row['id'] === (int) $user['id']) {
                $users[$index]['last_seen_at'] = now_iso();
            }
        }
        save_users($users);
        audit('auth.sign_in', 'password only, email not connected', $email);
        json_out(['step' => 'done', 'emailConnected' => false]);
    }
    $issued = issue_code($settings, $email, 'login');
    if (!$issued['ok']) {
        json_out(['error' => $issued['error'], 'detail' => $issued['detail'] ?? ''], 400);
    }
    audit('auth.code_sent', 'sign-in', $email);
    json_out(['step' => 'code', 'email' => $email]);
}

// Sends a code for a first password or a forgotten one.
if ($route === '/auth/start' && $method === 'POST') {
    if (!is_same_origin()) {
        json_out(['error' => 'Cross-site request refused.'], 403);
    }
    $body = read_json_body() ?? [];
    $email = mb_strtolower(trim((string) ($body['email'] ?? '')));
    if ($email === '') {
        json_out(['error' => 'Enter your email first.'], 400);
    }
    [$user, $invite] = staff_for($email);
    if ($user === null && $invite === null) {
        json_out(['error' => 'That email is not on the staff list. Ask an owner to add you.'], 401);
    }
    if ($user !== null && ($user['status'] ?? 'active') !== 'active') {
        json_out(['error' => 'This account is paused. Ask an owner.'], 403);
    }
    $purpose = ($user !== null && !empty($user['password_hash'])) ? 'reset' : 'setup';
    if (!email_connected($settings)) {
        // A first password needs no code while email is off; a reset does.
        if ($purpose === 'setup') {
            json_out(['ok' => true, 'purpose' => $purpose, 'sent' => false]);
        }
        json_out(['error' => 'Email is not connected and tested yet, so a reset code cannot be sent. An owner can set that up in the staff area.'], 400);
    }
    $issued = issue_code($settings, $email, $purpose);
    if (!$issued['ok']) {
        json_out(['error' => $issued['error'], 'detail' => $issued['detail'] ?? ''], 400);
    }
    audit('auth.code_sent', $purpose, $email);
    json_out(['ok' => true, 'purpose' => $purpose]);
}

if ($route === '/auth/set-password' && $method === 'POST') {
    if (!is_same_origin()) {
        json_out(['error' => 'Cross-site request refused.'], 403);
    }
    $body = read_json_body() ?? [];
    $email = mb_strtolower(trim((string) ($body['email'] ?? '')));
    $password = (string) ($body['password'] ?? '');
    $code = trim((string) ($body['code'] ?? ''));
    if (mb_strlen($password) < MIN_PASSWORD) {
        json_out(['error' => 'Use at least ' . MIN_PASSWORD . ' characters for the password.'], 400);
    }

    [$user, $invite] = staff_for($email);
    if ($user === null && $invite === null) {
        json_out(['error' => 'That email is not on the staff list. Ask an owner to add you.'], 401);
    }
    if ($user !== null && ($user['status'] ?? 'active') !== 'active') {
        json_out(['error' => 'This account is paused. Ask an owner.'], 403);
    }

    $with_code = email_connected($settings);
    $purpose = ($user !== null && !empty($user['password_hash'])) ? 'reset' : 'setup';
    if ($with_code) {
        if ($code === '') {
            json_out(['error' => 'Enter the code from your email.'], 400);
        }
        $checked = check_code($email, $purpose, $code);
        if (!$checked['ok']) {
            json_out(['error' => $checked['error']], 401);
        }
    }

    $now = now_iso();
    $hash = hash_password($password);
    $users = all_users();

    if ($user === null) {
        $role = in_array($email, BOOTSTRAP_OWNER_EMAILS, true) ? 'owner' : (string) ($invite['role'] ?? 'editor');
        $id = next_user_id($users);
        $users[] = [
            'id' => $id,
            'email' => $email,
            'name' => null,
            'role' => $role,
            'status' => 'active',
            'created_at' => $now,
            'last_seen_at' => $now,
            'password_hash' => $hash,
            'password_updated_at' => $now,
        ];
        save_users($users);
        audit('staff.first_sign_in', 'role=' . $role . ($with_code ? ', email code' : ', email not connected'), $email);
    } else {
        $id = (int) $user['id'];
        $had_password = !empty($user['password_hash']);
        foreach ($users as $index => $row) {
            if ((int) $row['id'] === $id) {
                $users[$index]['password_hash'] = $hash;
                $users[$index]['password_updated_at'] = $now;
                $users[$index]['last_seen_at'] = $now;
            }
        }
        save_users($users);
        audit(
            $had_password ? 'auth.password_reset' : 'auth.password_set',
            $with_code ? 'email code' : 'email not connected',
            $email
        );
    }

    // Cancel the invitation this address came from, if any.
    $invites = array_values(array_filter(
        all_invites(),
        fn ($row) => mb_strtolower((string) ($row['email'] ?? '')) !== $email
    ));
    save_invites($invites);

    // The people named at the top always run the place.
    if (in_array($email, BOOTSTRAP_OWNER_EMAILS, true)) {
        $users = all_users();
        foreach ($users as $index => $row) {
            if ((int) $row['id'] === $id) {
                $users[$index]['role'] = 'owner';
            }
        }
        save_users($users);
    }

    start_session($id);
    json_out(['ok' => true]);
}

if ($route === '/auth/verify' && $method === 'POST') {
    if (!is_same_origin()) {
        json_out(['error' => 'Cross-site request refused.'], 403);
    }
    $body = read_json_body() ?? [];
    $email = mb_strtolower(trim((string) ($body['email'] ?? '')));
    $code = trim((string) ($body['code'] ?? ''));
    if ($email === '' || $code === '') {
        json_out(['error' => 'Enter the code from your email.'], 400);
    }
    if (too_many_failures('code:' . $email)) {
        json_out(['error' => 'Too many tries. Wait ' . FAILURE_WINDOW_MINUTES . ' minutes and try again.'], 429);
    }
    $user = find_user_by_email($email);
    if ($user === null || ($user['status'] ?? 'active') !== 'active' || empty($user['password_hash'])) {
        json_out(['error' => 'Sign in with your email and password first.'], 401);
    }
    $checked = check_code($email, 'login', $code);
    if (!$checked['ok']) {
        note_failure('code:' . $email);
        json_out(['error' => $checked['error']], 401);
    }
    clear_failures('code:' . $email);
    start_session((int) $user['id']);
    $users = all_users();
    foreach ($users as $index => $row) {
        if ((int) $row['id'] === (int) $user['id']) {
            $users[$index]['last_seen_at'] = now_iso();
        }
    }
    save_users($users);
    audit('auth.sign_in', 'password + email code', $email);
    json_out(['ok' => true]);
}

if ($route === '/auth/logout' && $method === 'POST') {
    if (!is_same_origin()) {
        json_out(['error' => 'Cross-site request refused.'], 403);
    }
    drop_session();
    header('Set-Cookie: ' . session_cookie('', 0), false);
    json_out(['ok' => true]);
}

/* ---------------------------------------------------------------- the app */

$me = current_staff();

if ($route === '/me') {
    $perms = $me !== null ? permissions((string) $me['role']) : null;
    json_out([
        'signedIn' => $me !== null,
        'user' => $me !== null ? [
            'email' => $me['email'] ?? null,
            'name' => $me['name'] ?? null,
            'picture' => null,
        ] : null,
        'member' => $me !== null,
        'role' => $me['role'] ?? null,
        'permissions' => $perms,
        'googleLogin' => google_configured($settings),
        'googleRedirect' => google_redirect_uri(),
    ]);
}

if ($me === null) {
    json_out(['error' => 'Staff access required.', 'signedIn' => false], 401);
}

$perms = permissions((string) $me['role']);
$actor = (string) ($me['email'] ?? '');

if ($method !== 'GET' && !is_same_origin()) {
    json_out(['error' => 'Cross-site request refused.'], 403);
}

if ($route === '/settings' && $method === 'GET') {
    json_out(['settings' => redact(read_settings()), 'role' => $me['role'], 'permissions' => $perms]);
}

if ($route === '/settings' && $method === 'PUT') {
    $body = read_json_body();
    if ($body === null) {
        json_out(['error' => 'Expected a JSON object.'], 400);
    }
    $current = read_settings();
    $changed = [];
    $now = now_iso();
    foreach ($body as $key => $raw) {
        if (!is_string($key) || !in_array($key, admin_keys(), true)) {
            continue;
        }
        if (!$perms['editSettings'] && !in_array($key, editor_keys(), true)) {
            continue;
        }
        $value = $raw === null ? '' : (string) $raw;
        if (in_array($key, secret_keys(), true) && str_starts_with($value, '••••')) {
            continue;
        }
        if (strlen($value) > 4000) {
            json_out(['error' => $key . ' is too long.'], 400);
        }
        $current[$key] = $value;
        $changed[] = $key;
    }
    // A security choice and a port from the other pair would only ever fail, so
    // move the port onto the one that matches what was chosen.
    if (
        in_array('email.smtp_port', $changed, true)
        || in_array('email.smtp_security', $changed, true)
    ) {
        $security = (string) ($current['email.smtp_security'] ?? 'starttls');
        $fixed = (string) smtp_port_for($security, $current['email.smtp_port'] ?? '');
        if ($fixed !== (string) ($current['email.smtp_port'] ?? '')) {
            $current['email.smtp_port'] = $fixed;
            $changed[] = 'email.smtp_port';
        }
    }
    if (
        in_array('email.api_key', $changed, true)
        || in_array('email.from_address', $changed, true)
        || in_array('email.provider', $changed, true)
        || in_array('email.smtp_host', $changed, true)
        || in_array('email.smtp_port', $changed, true)
        || in_array('email.smtp_security', $changed, true)
        || in_array('email.smtp_user', $changed, true)
        || in_array('email.smtp_pass', $changed, true)
    ) {
        $current['email.verified'] = 'false';
    }
    if (!in_array($current['email.provider'], EMAIL_PROVIDERS, true)) {
        $current['email.provider'] = 'resend';
    }
    write_store('settings', $current);
    if ($changed !== []) {
        audit('settings.update', implode(', ', $changed), $actor);
    }
    json_out(['ok' => true, 'changed' => $changed, 'settings' => redact(read_settings())]);
}

if ($route === '/logo' && $method === 'POST') {
    if (!$perms['editSettings']) {
        json_out(['error' => 'Only admins can change the logo.'], 403);
    }
    $file = $_FILES['logo'] ?? null;
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json_out(['error' => 'Choose an image file.'], 400);
    }
    if ((int) $file['size'] > MAX_LOGO_BYTES) {
        json_out(['error' => 'That image is too big — keep it under 400 KB.'], 400);
    }
    $info = @getimagesize($file['tmp_name']);
    $allowed = [
        IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_GIF => 'image/gif',
        IMAGETYPE_WEBP => 'image/webp',
    ];
    $type = $info !== false ? ($allowed[$info[2]] ?? '') : '';
    if ($type === '' && preg_match('/\.svg$/i', (string) ($file['name'] ?? ''))) {
        $type = 'image/svg+xml';
    }
    if ($type === '') {
        json_out(['error' => 'Use a PNG, JPG, GIF, WebP or SVG image.'], 400);
    }
    $bin = data_dir() . '/logo.php.bin';
    if (!move_uploaded_file($file['tmp_name'], $bin)) {
        @copy($file['tmp_name'], $bin);
    }
    write_store('logo', ['type' => $type, 'bytes' => (int) $file['size']]);
    $current = read_settings();
    $current['site.logo_url'] = '/staff/api/logo';
    write_store('settings', $current);
    audit('logo.upload', $type . ' ' . (int) $file['size'] . ' bytes', $actor);
    json_out(['ok' => true, 'logoUrl' => '/staff/api/logo']);
}

if ($route === '/staff' && $method === 'GET') {
    if (!$perms['manageStaff']) {
        json_out(['error' => 'Only admins can see staff.'], 403);
    }
    $users = array_map(
        fn ($row) => [
            'id' => (int) $row['id'],
            'email' => $row['email'] ?? null,
            'name' => $row['name'] ?? null,
            'role' => $row['role'],
            'status' => $row['status'] ?? 'active',
            'created_at' => $row['created_at'] ?? null,
            'last_seen_at' => $row['last_seen_at'] ?? null,
        ],
        all_users()
    );
    json_out(['users' => $users, 'invites' => all_invites(), 'role' => $me['role']]);
}

if ($route === '/staff' && $method === 'POST') {
    if (!$perms['manageStaff']) {
        json_out(['error' => 'Only admins can add staff.'], 403);
    }
    $body = read_json_body() ?? [];
    $email = mb_strtolower(trim((string) ($body['email'] ?? '')));
    $role = (string) ($body['role'] ?? 'editor');
    if (!preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $email)) {
        json_out(['error' => 'That email address does not look right.'], 400);
    }
    if ($role !== 'admin' && $role !== 'editor') {
        json_out(['error' => 'Pick admin or editor.'], 400);
    }
    if (find_user_by_email($email) !== null) {
        json_out(['error' => 'That person is already staff.'], 409);
    }
    $invites = all_invites();
    $invites = array_values(array_filter(
        $invites,
        fn ($row) => mb_strtolower((string) ($row['email'] ?? '')) !== $email
    ));
    $invites[] = ['email' => $email, 'role' => $role, 'invited_by' => $actor, 'created_at' => now_iso()];
    save_invites($invites);
    audit('staff.invite', $email . ' as ' . $role, $actor);
    json_out(['ok' => true]);
}

if (preg_match('#^/staff/(\d+)$#', $route, $m)) {
    if (!$perms['manageStaff']) {
        json_out(['error' => 'Only admins can change staff.'], 403);
    }
    $id = (int) $m[1];
    $users = all_users();
    $target = null;
    foreach ($users as $row) {
        if ((int) $row['id'] === $id) {
            $target = $row;
        }
    }
    if ($target === null) {
        json_out(['error' => 'No such staff member.'], 404);
    }
    if (($target['role'] ?? '') === 'owner') {
        json_out(['error' => 'The owner account cannot be changed here.'], 403);
    }
    if (($target['role'] ?? '') === 'admin' && !$perms['owner']) {
        json_out(['error' => 'Only the owner can change admins.'], 403);
    }
    if ($method === 'PATCH') {
        $body = read_json_body() ?? [];
        $role = (string) ($body['role'] ?? $target['role']);
        $status = (string) ($body['status'] ?? ($target['status'] ?? 'active'));
        if (!in_array($role, ROLES, true)) {
            json_out(['error' => 'Unknown role.'], 400);
        }
        if ($status !== 'active' && $status !== 'suspended') {
            json_out(['error' => 'Unknown status.'], 400);
        }
        foreach ($users as $index => $row) {
            if ((int) $row['id'] === $id) {
                $users[$index]['role'] = $role;
                $users[$index]['status'] = $status;
            }
        }
        save_users($users);
        audit('staff.update', '#' . $id . ' role=' . $role . ' status=' . $status, $actor);
        json_out(['ok' => true]);
    }
    if ($method === 'DELETE') {
        $users = array_values(array_filter($users, fn ($row) => (int) $row['id'] !== $id));
        save_users($users);
        audit('staff.remove', '#' . $id . ' ' . ($target['email'] ?? ''), $actor);
        json_out(['ok' => true]);
    }
}

if (preg_match('#^/invites/(.+)$#', $route, $m) && $method === 'DELETE') {
    if (!$perms['manageStaff']) {
        json_out(['error' => 'Only admins can cancel invites.'], 403);
    }
    $email = mb_strtolower(urldecode($m[1]));
    if (in_array($email, BOOTSTRAP_OWNER_EMAILS, true)) {
        json_out(['error' => 'That invitation starts an owner account.'], 403);
    }
    $invites = array_values(array_filter(
        all_invites(),
        fn ($row) => mb_strtolower((string) ($row['email'] ?? '')) !== $email
    ));
    save_invites($invites);
    audit('staff.invite_cancel', $email, $actor);
    json_out(['ok' => true]);
}

if ($route === '/email/test' && $method === 'POST') {
    if (!$perms['editSettings']) {
        json_out(['error' => 'Only admins can test email.'], 403);
    }
    $current = read_settings();
    if ($current['email.provider'] === 'manual') {
        if (!manual_ready($current)) {
            json_out(['error' => 'Add the mail server, port, username, password and from address first.'], 400);
        }
    } else {
        if ($current['email.api_key'] === '') {
            json_out(['error' => 'Add the email API key or app password first.'], 400);
        }
        if ($current['email.from_address'] === '') {
            json_out(['error' => 'Add a "from" address first.'], 400);
        }
    }
    $sent = send_mail($current, $actor, 'Test message from your shelter site', 'This is a test. If you can read this, the site can send email.');
    audit('email.test', 'sent=' . ($sent['ok'] ? 'yes' : 'no'), $actor);
    if (!$sent['ok']) {
        $detail = (string) ($sent['detail'] ?? '');
        // Google's and Brevo's explanations are already written for a person;
        // Resend's is JSON.
        $error = in_array($current['email.provider'], ['gmail', 'brevo', 'manual'], true) && $detail !== ''
            ? $detail
            : 'The email service refused the message.';
        json_out(['error' => $error, 'detail' => $detail], 400);
    }
    $current['email.verified'] = 'true';
    write_store('settings', $current);
    json_out(['ok' => true, 'sentTo' => $actor, 'codesOn' => true]);
}

if ($route === '/cloudflare/check' && $method === 'POST') {
    if (!$perms['editSettings']) {
        json_out(['error' => 'Only admins can check Cloudflare.'], 403);
    }
    $current = read_settings();
    if ($current['cloudflare.api_token'] === '') {
        json_out(['error' => 'Add a Cloudflare API token first.'], 400);
    }
    $token = $current['cloudflare.api_token'];
    [$status, $body] = http_get_json(
        'https://api.cloudflare.com/client/v4/user/tokens/verify',
        ['authorization: Bearer ' . $token]
    );
    $parsed = json_decode($body, true);
    if ($status < 200 || $status >= 300 || (($parsed['success'] ?? true) === false)) {
        json_out(['error' => 'Cloudflare did not accept that token.', 'detail' => $parsed['errors'] ?? null], 400);
    }
    $zone = null;
    if ($current['cloudflare.zone_id'] !== '') {
        [$zstatus, $zbody] = http_get_json(
            'https://api.cloudflare.com/client/v4/zones/' . rawurlencode($current['cloudflare.zone_id']),
            ['authorization: Bearer ' . $token]
        );
        $zparsed = json_decode($zbody, true);
        if ($zstatus >= 200 && $zstatus < 300 && ($zparsed['success'] ?? false)) {
            $zone = ['name' => $zparsed['result']['name'] ?? null, 'status' => $zparsed['result']['status'] ?? null];
        }
    }
    audit('cloudflare.check', $zone !== null ? (string) $zone['name'] : 'token only', $actor);
    json_out(['ok' => true, 'token' => $parsed['result']['status'] ?? 'active', 'zone' => $zone]);
}

if ($route === '/audit' && $method === 'GET') {
    if (!$perms['owner']) {
        json_out(['error' => 'Owner only.'], 403);
    }
    json_out(['entries' => array_slice(read_store('audit', []), 0, 100)]);
}

/* ------------------------------------------------------------- page editing */
// Staff rewrite the published HTML files directly. Each page is plain HTML in
// the site folder, so an edit here is what visitors get, with no extra database
// and nothing to rebuild.

const PAGE_HTML_LIMIT = 2_000_000;
const MAX_PAGE_IMAGE_BYTES = 4 * 1024 * 1024;
const PAGE_BACKUPS = 5;
const PAGE_IMAGE_MAX_EDGE = 1400;

function site_root(): string
{
    $real = realpath(dirname(__DIR__));
    return $real !== false ? $real : dirname(__DIR__);
}

// Every folder that holds an index.html is a page. Pet profile pages are listed
// too, but marked, because the shelter feed rebuilds them.
function page_index(): array
{
    $root = str_replace('\\', '/', site_root());
    $pages = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $rel = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
        if ($rel === 'index.html') {
            $path = '/';
        } elseif (str_ends_with($rel, '/index.html')) {
            $path = '/' . substr($rel, 0, -strlen('/index.html')) . '/';
        } else {
            continue;
        }
        if (str_starts_with($path, '/staff/')) {
            continue;
        }
        $pages[$path] = [
            'path' => $path,
            'file' => $rel,
            'auto' => (bool) preg_match('#^/adopt/(dogs|cats|other-pets)/[^/]+/$#', $path),
        ];
    }

    foreach ($pages as $path => $row) {
        $head = (string) @file_get_contents(site_root() . '/' . $row['file'], false, null, 0, 6000);
        $title = '';
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $head, $m)) {
            $title = trim(html_entity_decode(strip_tags($m[1])));
        }
        $label = $title !== '' ? trim(explode('|', $title)[0]) : ($path === '/' ? 'Home' : $path);
        $pages[$path]['label'] = $label;
        $pages[$path]['title'] = $title;
    }

    uasort($pages, function ($a, $b) {
        if ($a['path'] === '/') {
            return -1;
        }
        if ($b['path'] === '/') {
            return 1;
        }
        if ($a['auto'] !== $b['auto']) {
            return $a['auto'] ? 1 : -1;
        }
        return strcasecmp($a['label'], $b['label']);
    });

    return array_values($pages);
}

function find_page(string $path): ?array
{
    $clean = '/' . trim(rawurldecode($path), '/');
    $clean = $clean === '/' ? '/' : rtrim($clean, '/') . '/';
    foreach (page_index() as $page) {
        if ($page['path'] === $clean) {
            return $page;
        }
    }
    return null;
}

function page_backup_dir(string $path): string
{
    $dir = data_dir() . '/page-backups/' . substr(sha1($path), 0, 16);
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return $dir;
}

function keep_page_backup(string $path, string $html): void
{
    $dir = page_backup_dir($path);
    @file_put_contents($dir . '/' . time() . '-' . bin2hex(random_bytes(3)) . '.html', $html);
    $files = glob($dir . '/*.html') ?: [];
    sort($files);
    while (count($files) > PAGE_BACKUPS) {
        @unlink((string) array_shift($files));
    }
}

function write_page(string $path, string $file, string $html): bool
{
    $target = site_root() . '/' . $file;
    $tmp = $target . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $html) === false) {
        return false;
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

// What the editor sends back still carries a few hints it added to the page, and
// the <base> tag used to make styles load while editing. None of that belongs in
// the published file.
function clean_page_html(string $html): string
{
    $html = preg_replace('#<base\b[^>]*data-foss-edit[^>]*>#i', '', $html) ?? $html;
    $html = preg_replace('#<style\b[^>]*data-foss-edit[^>]*>.*?</style>#is', '', $html) ?? $html;
    $html = preg_replace('#\sdata-foss-edit(?:="[^"]*")?#i', '', $html) ?? $html;
    $html = preg_replace('#\scontenteditable(?:="[^"]*")?#i', '', $html) ?? $html;
    $html = preg_replace('#\sspellcheck="(?:true|false)"(?=[^>]*>)#i', '', $html) ?? $html;
    return $html;
}

function shrink_upload(string $file, string $type): void
{
    if ($type !== 'image/jpeg' || !function_exists('imagecreatefromjpeg')) {
        return;
    }
    $info = @getimagesize($file);
    if ($info === false || max((int) $info[0], (int) $info[1]) <= PAGE_IMAGE_MAX_EDGE) {
        return;
    }
    $source = @imagecreatefromjpeg($file);
    if ($source === false) {
        return;
    }
    $width = imagesx($source);
    $height = imagesy($source);
    $scale = PAGE_IMAGE_MAX_EDGE / max($width, $height);
    $new_w = max(1, (int) round($width * $scale));
    $new_h = max(1, (int) round($height * $scale));
    $canvas = imagecreatetruecolor($new_w, $new_h);
    imagecopyresampled($canvas, $source, 0, 0, 0, 0, $new_w, $new_h, $width, $height);
    imagejpeg($canvas, $file, 82);
    imagedestroy($canvas);
    imagedestroy($source);
}

if ($route === '/pages' && $method === 'GET') {
    if (!$perms['editPages']) {
        json_out(['error' => 'You do not have access to page editing.'], 403);
    }
    header('Cache-Control: no-store');
    json_out(['pages' => page_index()]);
}

if ($route === '/page' && $method === 'GET') {
    if (!$perms['editPages']) {
        json_out(['error' => 'You do not have access to page editing.'], 403);
    }
    $page = find_page((string) ($_GET['path'] ?? ''));
    if ($page === null) {
        json_out(['error' => 'No such page.'], 404);
    }
    $html = @file_get_contents(site_root() . '/' . $page['file']);
    if ($html === false) {
        json_out(['error' => 'That page could not be read.'], 500);
    }
    $backups = glob(page_backup_dir($page['path']) . '/*.html') ?: [];
    header('Cache-Control: no-store');
    json_out([
        'path' => $page['path'],
        'label' => $page['label'],
        'auto' => $page['auto'],
        'html' => $html,
        'canUndo' => $backups !== [],
    ]);
}

if ($route === '/page' && $method === 'POST') {
    if (!$perms['editPages']) {
        json_out(['error' => 'You do not have access to page editing.'], 403);
    }
    $body = read_json_body() ?? [];
    $page = find_page((string) ($body['path'] ?? ''));
    if ($page === null) {
        json_out(['error' => 'No such page.'], 404);
    }
    $html = clean_page_html((string) ($body['html'] ?? ''));
    if (strlen($html) < 200 || !str_contains($html, '</html>')) {
        json_out(['error' => 'That page came back empty, so nothing was saved.'], 400);
    }
    if (strlen($html) > PAGE_HTML_LIMIT) {
        json_out(['error' => 'That page is too big to save.'], 413);
    }
    if (stripos($html, '<?php') !== false) {
        json_out(['error' => 'That page contains code, so nothing was saved.'], 400);
    }
    $before = @file_get_contents(site_root() . '/' . $page['file']);
    if ($before === false) {
        json_out(['error' => 'That page could not be read.'], 500);
    }
    if ($before === $html) {
        json_out(['ok' => true, 'changed' => false, 'canUndo' => glob(page_backup_dir($page['path']) . '/*.html') !== []]);
    }
    keep_page_backup($page['path'], $before);
    if (!write_page($page['path'], $page['file'], $html)) {
        json_out(['error' => 'The page could not be written. Check that the site files are writable.'], 500);
    }
    audit('page.save', $page['path'], $actor);
    json_out(['ok' => true, 'changed' => true, 'canUndo' => true]);
}

if ($route === '/page/undo' && $method === 'POST') {
    if (!$perms['editPages']) {
        json_out(['error' => 'You do not have access to page editing.'], 403);
    }
    $body = read_json_body() ?? [];
    $page = find_page((string) ($body['path'] ?? ''));
    if ($page === null) {
        json_out(['error' => 'No such page.'], 404);
    }
    $files = glob(page_backup_dir($page['path']) . '/*.html') ?: [];
    sort($files);
    $latest = array_pop($files);
    if ($latest === null) {
        json_out(['error' => 'There is no earlier version of this page.'], 404);
    }
    $html = @file_get_contents($latest);
    if ($html === false || !write_page($page['path'], $page['file'], $html)) {
        json_out(['error' => 'The earlier version could not be restored.'], 500);
    }
    @unlink($latest);
    audit('page.undo', $page['path'], $actor);
    json_out(['ok' => true, 'html' => $html, 'canUndo' => $files !== []]);
}

if ($route === '/page/image' && $method === 'POST') {
    if (!$perms['editPages']) {
        json_out(['error' => 'You do not have access to page editing.'], 403);
    }
    $file = $_FILES['image'] ?? null;
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json_out(['error' => 'Choose a photo first.'], 400);
    }
    if ((int) $file['size'] > MAX_PAGE_IMAGE_BYTES) {
        json_out(['error' => 'That photo is over 4 MB. Try a smaller one.'], 400);
    }
    $info = @getimagesize($file['tmp_name']);
    $allowed = [
        IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
        IMAGETYPE_PNG => ['image/png', 'png'],
        IMAGETYPE_GIF => ['image/gif', 'gif'],
        IMAGETYPE_WEBP => ['image/webp', 'webp'],
    ];
    if ($info === false || !isset($allowed[$info[2]])) {
        json_out(['error' => 'Use a JPG, PNG, GIF or WebP photo.'], 400);
    }
    [$type, $ext] = $allowed[$info[2]];
    $dir = site_root() . '/assets/uploads';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $name = 'photo-' . date('Ymd') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    $target = $dir . '/' . $name;
    if (!@move_uploaded_file($file['tmp_name'], $target)) {
        if (!@copy($file['tmp_name'], $target)) {
            json_out(['error' => 'The photo could not be saved. Check that the site folder is writable.'], 500);
        }
    }
    @chmod($target, 0644);
    shrink_upload($target, $type);
    audit('page.image', '/assets/uploads/' . $name . ' ' . $type, $actor);
    json_out(['ok' => true, 'url' => '/assets/uploads/' . $name, 'bytes' => (int) @filesize($target)]);
}

json_out(['error' => 'Not found.'], 404);
