<?php
/**
 * IDD Recon — bootstrap comum (web + CLI)
 * Uses data from the WhatsMyName project (CC BY-SA 4.0), Sherlock (MIT) and Maigret (MIT).
 */
declare(strict_types=1);

define('APP_NAME', 'IDD Recon');
define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', trim((string)@file_get_contents(APP_ROOT . '/VERSION')) ?: '1.0.0');
define('DATA_DIR', APP_ROOT . '/data');
define('DB_FILE', DATA_DIR . '/iddrecon.sqlite');
define('IS_CLI', PHP_SAPI === 'cli');

date_default_timezone_set('Europe/Lisbon');
mb_internal_encoding('UTF-8');

require_once __DIR__ . '/schema.php';

/* ---------------------------------------------------------------- DB */

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0770, true);
    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    schema_migrate($pdo);
    return $pdo;
}

function q(string $sql, array $p = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st;
}

function q1(string $sql, array $p = []): ?array
{
    $r = q($sql, $p)->fetch();
    return $r === false ? null : $r;
}

function qv(string $sql, array $p = [])
{
    $r = q($sql, $p)->fetchColumn();
    return $r === false ? null : $r;
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

/* ---------------------------------------------------------- Settings */

function setting_defaults(): array
{
    return [
        'concurrency'      => '40',
        'timeout'          => '12',
        'connect_timeout'  => '6',
        'user_agent'       => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        'proxy'            => '',
        'max_body_kb'      => '512',
        'cache_hours'      => '24',
        'autotest_enabled' => '1',
        'autotest_tiers'   => '2',
        'autotest_auto_disable' => '1',
        'autotest_fail_limit'   => '3',
        'src_wmn'          => 'https://raw.githubusercontent.com/WebBreacher/WhatsMyName/main/wmn-data.json',
        'src_sherlock'     => 'https://raw.githubusercontent.com/sherlock-project/sherlock/master/sherlock_project/resources/data.json',
        'src_maigret'      => 'https://raw.githubusercontent.com/soxoj/maigret/main/maigret/resources/data.json',
        'scan_limit_hour'  => '60',
        'python_bin'       => '/opt/iddrecon-venv/bin/python',
        'holehe_timeout'   => '10',
        'holehe_concurrency' => '20',
        'holehe_enabled'   => '1',
        'userscanner_enabled' => '1',
        'email_test_known' => '',
        'hibp_api_key'     => '',
        'email_autotest'   => '1',
        'retention_days'   => '180',
        'trusted_proxies'  => '',
        'github_repo'      => 'naoavr/plataforma-osint',
        'github_token'     => '',
        'tineye_api_key'   => '',
        'image_max_mb'     => '15',
        'image_share_minutes' => '30',
        'avatar_threshold' => '8',
        'avatars_auto'     => '1',
        'public_base_url'  => '',
        'audit_retention_days' => '365',
    ];
}

function setting(string $k): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = setting_defaults();
        foreach (q('SELECT k, v FROM settings')->fetchAll() as $r) $cache[$r['k']] = (string)$r['v'];
    }
    return $cache[$k] ?? '';
}

function setting_set(string $k, string $v): void
{
    q('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', [$k, $v]);
}

/* ------------------------------------------------------------- Audit */

function audit(string $action, string $detail = '', ?int $uid = null): void
{
    if ($uid === null && !IS_CLI) $uid = current_user()['id'] ?? null;
    q('INSERT INTO audit (user_id, action, detail, ip, created_at) VALUES (?, ?, ?, ?, ?)', [
        $uid, $action, mb_substr($detail, 0, 2000), IS_CLI ? 'cli' : client_ip(), now(),
    ]);
}

/**
 * IP do cliente. Atrás de um proxy de confiança (Cloudflare Tunnel, nginx/HAProxy à frente),
 * usa o IP real enviado pelo proxy; caso contrário usa sempre o REMOTE_ADDR.
 */
function client_ip(): string
{
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $trusted = array_filter(array_map('trim', explode(',', setting('trusted_proxies'))));
    if (!$trusted || !ip_in_list($remote, $trusted)) return $remote;
    $cand = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($cand === '' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        // o último IP que não é de confiança, a contar da direita
        $chain = array_reverse(array_map('trim', explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])));
        foreach ($chain as $ip) { if (!ip_in_list($ip, $trusted)) { $cand = $ip; break; } }
    }
    return filter_var($cand, FILTER_VALIDATE_IP) ? $cand : $remote;
}

/** IP dentro de uma lista de IPs/CIDR (IPv4 e IPv6). */
function ip_in_list(string $ip, array $list): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    foreach ($list as $net) {
        [$base, $bits] = array_pad(explode('/', $net, 2), 2, null);
        $nb = @inet_pton((string)$base);
        if ($nb === false || strlen($nb) !== strlen($bin)) continue;
        $bits = $bits === null ? strlen($bin) * 8 : max(0, min(strlen($bin) * 8, (int)$bits));
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) continue;
        if ($rem === 0) return true;
        $mask = chr((0xFF << (8 - $rem)) & 0xFF);
        if ((($bin[$bytes] ^ $nb[$bytes]) & $mask) === "\0") return true;
    }
    return false;
}

/* -------------------------------------------------------------- Web */

if (!IS_CLI) {
    session_name('IDDRECON');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

function current_user(): ?array
{
    static $u = false;
    if ($u !== false) return $u;
    $u = null;
    if (!empty($_SESSION['uid'])) {
        $u = q1('SELECT * FROM users WHERE id = ? AND active = 1', [(int)$_SESSION['uid']]);
        if (!$u) unset($_SESSION['uid']);
    }
    return $u;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        if (is_ajax()) json_out(['error' => 'Sessão expirada'], 401);
        header('Location: login.php');
        exit;
    }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        if (is_ajax()) json_out(['error' => 'Sem permissão'], 403);
        http_response_code(403);
        exit('Sem permissão.');
    }
    return $u;
}

function is_admin(): bool
{
    return (current_user()['role'] ?? '') === 'admin';
}

function is_ajax(): bool
{
    return (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest')
        || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    $t = (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? '');
    if (!hash_equals(csrf_token(), $t)) {
        if (is_ajax()) json_out(['error' => 'Token CSRF inválido'], 400);
        http_response_code(400);
        exit('Pedido inválido (CSRF). Recarregue a página.');
    }
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function post(string $k, string $d = ''): string
{
    return trim((string)($_POST[$k] ?? $d));
}

function get(string $k, string $d = ''): string
{
    return trim((string)($_GET[$k] ?? $d));
}

/* ------------------------------------------------------------ Jobs */

function job_add(string $type, array $payload = [], ?int $uid = null): int
{
    q('INSERT INTO jobs (type, payload, status, created_at, created_by) VALUES (?, ?, ?, ?, ?)', [
        $type, json_encode($payload, JSON_UNESCAPED_UNICODE), 'queued', now(), $uid,
    ]);
    return (int)db()->lastInsertId();
}

function job_running(string $type): ?array
{
    return q1("SELECT * FROM jobs WHERE type = ? AND status IN ('queued','running') ORDER BY id DESC LIMIT 1", [$type]);
}

function worker_alive(string $which = 'scan'): bool
{
    $hb = (int)setting_raw('worker_heartbeat_' . $which);
    return $hb > 0 && (time() - $hb) < 30;
}

function setting_raw(string $k): string
{
    return (string)(qv('SELECT v FROM settings WHERE k = ?', [$k]) ?? '');
}

/* ---------------------------------------------------------- Helpers */

function jdec(?string $s): array
{
    if ($s === null || $s === '') return [];
    $d = json_decode($s, true);
    return is_array($d) ? $d : [];
}

function jenc($v): ?string
{
    if ($v === null || $v === [] || $v === '') return null;
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function status_label(string $s): string
{
    return [
        'found'     => 'Encontrado',
        'not_found' => 'Não encontrado',
        'uncertain' => 'Incerto',
        'error'     => 'Erro',
        'invalid'   => 'Username inválido',
        'queued'    => 'Em fila',
        'running'   => 'A correr',
        'done'      => 'Concluído',
        'cancelled' => 'Cancelado',
        'ok'        => 'OK',
        'fail'      => 'Falha',
        'untested'  => 'Por testar',
        'unconfirmed' => 'Sem confirmação',
    ][$s] ?? $s;
}

function profile_label(string $p): string
{
    return ['quick' => 'Rápido', 'normal' => 'Normal', 'full' => 'Completo', 'email' => 'Email'][$p] ?? $p;
}

function source_label(string $s): string
{
    return ['wmn' => 'WhatsMyName', 'sherlock' => 'Sherlock', 'maigret' => 'Maigret', 'custom' => 'Manual'][$s] ?? $s;
}

function fmt_dt(?string $d): string
{
    if (!$d) return '—';
    $t = strtotime($d);
    return $t ? date('d/m/Y H:i', $t) : h($d);
}

function valid_username_query(string $u): bool
{
    return $u !== '' && mb_strlen($u) <= 100 && !preg_match('/[\s\/\\\\<>"\'`]/u', $u);
}

/** Administradores veem tudo; utilizadores veem as suas pesquisas e as que pertencem a casos. */
function can_view_scan(array $scan): bool
{
    $u = current_user();
    if (!$u) return false;
    return $u['role'] === 'admin' || (int)$scan['user_id'] === (int)$u['id'] || !empty($scan['case_id']);
}

/** Domínio para mostrar (sem o sufixo «|origem:serviço» dos serviços separados). */
function site_host(?string $key): string
{
    $key = (string)$key;
    $p = strpos($key, '|');
    return $p === false ? $key : substr($key, 0, $p);
}

/** Só deixa passar links http(s) (o resto vira texto sem link). */
function safe_url(?string $u): string
{
    $u = (string)$u;
    return preg_match('~^https?://~i', $u) ? $u : '';
}

/** Evita que o Excel interprete um valor exportado como fórmula. */
function csv_safe($v)
{
    if (is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) return "'" . $v;
    return $v;
}

/** Há uma release mais recente (segundo a última verificação guardada)? Sem pedidos à rede. */
function update_available_cached(): bool
{
    $j = json_decode(setting_raw('update_latest'), true);
    return is_array($j) && isset($j['version']) && version_compare((string)$j['version'], APP_VERSION, '>');
}
