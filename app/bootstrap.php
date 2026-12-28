<?php
/**
 * KNZ Quotations - application bootstrap.
 * Loaded by every public entry point (index.php, login.php, api/*, install/*).
 */
declare(strict_types=1);

if (!defined('KNZ_APP')) {
    define('KNZ_APP', true);
}

define('KNZ_ROOT', dirname(__DIR__));
define('KNZ_STORAGE', KNZ_ROOT . '/storage');
define('KNZ_CONFIG_FILE', KNZ_STORAGE . '/config.php');
define('KNZ_LOCK_FILE', KNZ_STORAGE . '/installed.lock');
define('KNZ_MIN_PASSWORD', 10);
define('KNZ_SCHEMA_VERSION', '15');
define('KNZ_TEMP_PASSWORD_HOURS', 72);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('serialize_precision', '-1');
date_default_timezone_set('Asia/Dubai'); // UAE time for sign-ins, logs and dates; the database session uses the same (knz_pdo)
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

require __DIR__ . '/Security.php';
require __DIR__ . '/Auth.php';
require __DIR__ . '/Repository.php';

/** True once the installer has completed. Either marker blocks the installer for good. */
function knz_installed(): bool
{
    return is_file(KNZ_LOCK_FILE) || is_file(KNZ_CONFIG_FILE);
}

function knz_config(): array
{
    static $config = null;
    if ($config === null) {
        if (!is_file(KNZ_CONFIG_FILE)) {
            knz_fatal('The application is installed but its configuration file is missing. Restore storage/config.php from your backup.');
        }
        $config = require KNZ_CONFIG_FILE;
        if (!is_array($config)) {
            knz_fatal('The configuration file is damaged. Restore storage/config.php from your backup.');
        }
    }
    return $config;
}

function knz_pdo(string $host, string $name, string $user, string $pass): PDO
{
    $port = '';
    if (preg_match('/^\[(.+)\]:(\d{2,5})$/', $host, $m)) {
        $host = $m[1];
        $port = ';port=' . $m[2];
    } elseif (substr_count($host, ':') === 1 && preg_match('/^(.+):(\d{2,5})$/', $host, $m)) {
        $host = $m[1];
        $port = ';port=' . $m[2];
    }
    $dsn = 'mysql:host=' . $host . $port . ';dbname=' . $name . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+04:00'");
    return $pdo;
}

function knz_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $db = knz_config()['db'];
        try {
            $pdo = knz_pdo($db['host'], $db['name'], $db['user'], $db['pass']);
        } catch (PDOException $e) {
            error_log('KNZ database connection failed: ' . $e->getMessage());
            knz_fatal('The database is not reachable right now. Please try again shortly.');
        }
        knz_migrate($pdo);
    }
    return $pdo;
}

/**
 * Bring an existing database up to the schema this code expects. Runs once after an
 * update (a marker file in storage/ records the version); every step is idempotent.
 */
function knz_migrate(PDO $pdo): void
{
    $marker = KNZ_STORAGE . '/schema.version';
    if (is_file($marker) && trim((string) @file_get_contents($marker)) === KNZ_SCHEMA_VERSION) {
        return;
    }
    $lock = @fopen(KNZ_STORAGE . '/migrate.lock', 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
        if (is_file($marker) && trim((string) @file_get_contents($marker)) === KNZ_SCHEMA_VERSION) {
            flock($lock, LOCK_UN);
            fclose($lock);
            return;
        }
    }
    try {
        // v2: temporary passwords expire.
        if (!$pdo->query("SHOW COLUMNS FROM knz_users LIKE 'temp_password_at'")->fetch()) {
            $pdo->exec('ALTER TABLE knz_users ADD COLUMN temp_password_at DATETIME DEFAULT NULL AFTER reset_requested_at');
            $pdo->prepare('UPDATE knz_users SET temp_password_at = ? WHERE must_change_password = 1')->execute([date('Y-m-d H:i:s')]);
        }
        // v4: per-user access permissions (NULL = the role's defaults).
        if (!$pdo->query("SHOW COLUMNS FROM knz_users LIKE 'permissions'")->fetch()) {
            $pdo->exec('ALTER TABLE knz_users ADD COLUMN permissions TEXT DEFAULT NULL AFTER active');
        }
        // v3: KNZ Middle East team accounts (only on the KNZ workspace, identified by info@knz.ae).
        knz_add_team_accounts($pdo);
        // v5: one draft order per quotation selection (blocks duplicate orders).
        if (!$pdo->query("SHOW COLUMNS FROM knz_orders LIKE 'selection_hash'")->fetch()) {
            $pdo->exec('ALTER TABLE knz_orders ADD COLUMN selection_hash CHAR(64) DEFAULT NULL AFTER status');
            $seen = [];
            $update = $pdo->prepare('UPDATE knz_orders SET selection_hash = ? WHERE seq = ?');
            foreach ($pdo->query('SELECT seq, payload FROM knz_orders ORDER BY seq')->fetchAll() as $row) {
                $doc = json_decode((string) $row['payload'], true);
                $hash = KnzRepository::selectionHash(is_array($doc) ? ($doc['selectionKey'] ?? null) : null);
                // Older duplicates keep a NULL hash so the unique key can be added; they stay listed.
                if ($hash !== null && !isset($seen[$hash])) {
                    $seen[$hash] = true;
                    $update->execute([$hash, $row['seq']]);
                }
            }
        }
        if (!$pdo->query("SHOW INDEX FROM knz_orders WHERE Key_name = 'uq_orders_selection'")->fetch()) {
            $pdo->exec('ALTER TABLE knz_orders ADD UNIQUE KEY uq_orders_selection (selection_hash)');
        }
        // v6: named roles. Users point at a role; per-user custom access becomes its own role.
        $pdo->exec("CREATE TABLE IF NOT EXISTS knz_roles (seq INT UNSIGNED NOT NULL AUTO_INCREMENT, id VARCHAR(64) NOT NULL, name VARCHAR(80) NOT NULL,
            modules TEXT, actions TEXT, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (seq), UNIQUE KEY uq_roles_id (id))
            ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$pdo->query("SHOW COLUMNS FROM knz_users LIKE 'role_id'")->fetch()) {
            $pdo->exec('ALTER TABLE knz_users ADD COLUMN role_id VARCHAR(64) DEFAULT NULL AFTER role');
        }
        knz_convert_custom_access($pdo);
        // v7: customer VAT / TRN number and default payment terms.
        if (!$pdo->query("SHOW COLUMNS FROM knz_customers LIKE 'trn'")->fetch()) {
            $pdo->exec("ALTER TABLE knz_customers ADD COLUMN trn VARCHAR(40) NOT NULL DEFAULT '' AFTER phone");
        }
        if (!$pdo->query("SHOW COLUMNS FROM knz_customers LIKE 'payment_terms'")->fetch()) {
            $pdo->exec("ALTER TABLE knz_customers ADD COLUMN payment_terms VARCHAR(250) NOT NULL DEFAULT '' AFTER trn");
        }
        // v8: customer active / inactive status.
        if (!$pdo->query("SHOW COLUMNS FROM knz_customers LIKE 'active'")->fetch()) {
            $pdo->exec("ALTER TABLE knz_customers ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1 AFTER payment_terms");
        }
        // v9: product active / inactive status.
        if (!$pdo->query("SHOW COLUMNS FROM knz_products LIKE 'active'")->fetch()) {
            $pdo->exec("ALTER TABLE knz_products ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1 AFTER category");
        }
        // v10: secondary contact person for customers (contact/email/phone stay the primary contact).
        foreach (['contact2' => "VARCHAR(150) NOT NULL DEFAULT '' AFTER phone", 'email2' => "VARCHAR(254) NOT NULL DEFAULT '' AFTER contact2", 'phone2' => "VARCHAR(60) NOT NULL DEFAULT '' AFTER email2"] as $col => $def) {
            if (!$pdo->query("SHOW COLUMNS FROM knz_customers LIKE '$col'")->fetch()) {
                $pdo->exec("ALTER TABLE knz_customers ADD COLUMN $col $def");
            }
        }
        // v11: product group.
        if (!$pdo->query("SHOW COLUMNS FROM knz_products LIKE 'product_group'")->fetch()) {
            $pdo->exec("ALTER TABLE knz_products ADD COLUMN product_group VARCHAR(120) NOT NULL DEFAULT '' AFTER brand");
        }
        // v12: user mobile number (printed in the quotation "Prepared by" line).
        if (!$pdo->query("SHOW COLUMNS FROM knz_users LIKE 'mobile'")->fetch()) {
            $pdo->exec("ALTER TABLE knz_users ADD COLUMN mobile VARCHAR(40) NOT NULL DEFAULT '' AFTER email");
        }
        // v13: product data sheet (PDF kept in storage/datasheets, streamed by api/datasheet.php).
        foreach (['datasheet_file' => "VARCHAR(80) NOT NULL DEFAULT '' AFTER description", 'datasheet_name' => "VARCHAR(255) NOT NULL DEFAULT '' AFTER datasheet_file", 'datasheet_size' => "INT UNSIGNED NOT NULL DEFAULT 0 AFTER datasheet_name"] as $col => $def) {
            if (!$pdo->query("SHOW COLUMNS FROM knz_products LIKE '$col'")->fetch()) {
                $pdo->exec("ALTER TABLE knz_products ADD COLUMN $col $def");
            }
        }
        // v14: product video (a YouTube link shown with the data sheet).
        if (!$pdo->query("SHOW COLUMNS FROM knz_products LIKE 'video_url'")->fetch()) {
            $pdo->exec("ALTER TABLE knz_products ADD COLUMN video_url VARCHAR(500) NOT NULL DEFAULT '' AFTER datasheet_size");
        }
        // v15: missing lookup indexes and unique guards for product code / role name (added only when clean).
        foreach ([
            ['knz_users', 'ix_users_role_id', 'KEY ix_users_role_id (role_id)'],
            ['knz_quotations', 'ix_quotations_created_by', 'KEY ix_quotations_created_by (created_by)'],
            ['knz_quotations', 'ix_quotations_follow_up', 'KEY ix_quotations_follow_up (follow_up_date)'],
            ['knz_quotations', 'ix_quotations_date', 'KEY ix_quotations_date (quote_date)'],
            ['knz_orders', 'ix_orders_customer', 'KEY ix_orders_customer (customer_id)'],
            ['knz_orders', 'ix_orders_created_by', 'KEY ix_orders_created_by (created_by)'],
            ['knz_login_attempts', 'ix_attempts_at', 'KEY ix_attempts_at (attempted_at)'],
        ] as [$tbl, $idx, $ddl]) {
            if (!$pdo->query("SHOW INDEX FROM $tbl WHERE Key_name = '$idx'")->fetch()) {
                $pdo->exec("ALTER TABLE $tbl ADD $ddl");
            }
        }
        if (!$pdo->query("SHOW INDEX FROM knz_products WHERE Key_name = 'uq_products_code'")->fetch()) {
            if (!$pdo->query('SELECT 1 FROM knz_products GROUP BY LOWER(code) HAVING COUNT(*) > 1 LIMIT 1')->fetch()) {
                $pdo->exec('ALTER TABLE knz_products ADD UNIQUE KEY uq_products_code (code)');
            }
        }
        if (!$pdo->query("SHOW INDEX FROM knz_roles WHERE Key_name = 'uq_roles_name'")->fetch()) {
            if (!$pdo->query('SELECT 1 FROM knz_roles GROUP BY LOWER(name) HAVING COUNT(*) > 1 LIMIT 1')->fetch()) {
                $pdo->exec('ALTER TABLE knz_roles ADD UNIQUE KEY uq_roles_name (name)');
            }
        }
        @file_put_contents($marker, KNZ_SCHEMA_VERSION, LOCK_EX);
    } catch (PDOException $e) {
        error_log('KNZ schema upgrade failed: ' . $e->getMessage());
        knz_fatal('The database could not be updated for this version. Check that the database user may alter tables, then reload.');
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/**
 * Create the KNZ team accounts that do not exist yet, and name the info@ account.
 * New accounts get no password: they cannot sign in until an Admin presses
 * "Reset password" on User management, which shows a temporary password once.
 * Runs at most once per KNZ workspace (identified by info@knz.ae) so later upgrades
 * never re-create deleted accounts.
 */
function knz_add_team_accounts(PDO $pdo): void
{
    $done = $pdo->prepare("SELECT value FROM knz_settings WHERE name = 'system.team_accounts_v3'");
    $done->execute();
    if ($done->fetchColumn() === '1') {
        return;
    }
    $q = $pdo->prepare('SELECT name FROM knz_users WHERE email = ?');
    $q->execute(['info@knz.ae']);
    $info = $q->fetch();
    if (!$info) {
        return;
    }
    if (trim((string) $info['name']) === 'Kabeer') {
        $pdo->prepare('UPDATE knz_users SET name = ? WHERE email = ?')->execute(['Rahul Isaac', 'info@knz.ae']);
    }
    $team = [
        ['Habiba Fazil', 'finance@knz.ae', 'Admin'],
        ['Uday Thaker', 'sales@knz.ae', 'Sales'],
        ['Sanu Joseph', 'marketing@knz.ae', 'Sales'],
    ];
    $exists = $pdo->prepare('SELECT COUNT(*) FROM knz_users WHERE email = ?');
    $insert = $pdo->prepare('INSERT INTO knz_users (id, name, email, role, active, password_hash, must_change_password) VALUES (?, ?, ?, ?, 1, NULL, 1)');
    foreach ($team as [$name, $email, $role]) {
        $exists->execute([$email]);
        if ((int) $exists->fetchColumn() === 0) {
            $insert->execute(['u' . bin2hex(random_bytes(8)), $name, $email, $role]);
        }
    }
    $pdo->prepare("INSERT INTO knz_settings (name, value) VALUES ('system.team_accounts_v3', '1') ON DUPLICATE KEY UPDATE value = '1'")->execute();
}

/**
 * Turn per-user custom access (the older "permissions" column) into named roles so nobody
 * gains or loses access on upgrade. Users whose access matches their role's defaults keep
 * the built-in Sales / Viewer role.
 */
function knz_convert_custom_access(PDO $pdo): void
{
    $rows = $pdo->query("SELECT id, name, role, permissions FROM knz_users WHERE role <> 'Admin' AND permissions IS NOT NULL AND role_id IS NULL")->fetchAll();
    $insert = $pdo->prepare('INSERT INTO knz_roles (id, name, modules, actions) VALUES (?, ?, ?, ?)');
    $assign = $pdo->prepare('UPDATE knz_users SET role_id = ?, permissions = NULL WHERE id = ?');
    foreach ($rows as $u) {
        $perms = json_decode((string) $u['permissions'], true);
        $defaults = KnzAuth::ROLE_DEFAULTS[$u['role']] ?? KnzAuth::ROLE_DEFAULTS['Viewer'];
        if (!is_array($perms)) {
            $assign->execute([$u['role'] === 'Viewer' ? 'role-viewer' : 'role-sales', $u['id']]);
            continue;
        }
        $perms += $defaults;
        $builtin = $u['role'] === 'Viewer' ? 'role-viewer' : 'role-sales';
        if ($perms == $defaults) {
            $assign->execute([$builtin, $u['id']]);
            continue;
        }
        $open = ['dashboard'];
        $viewOnly = [];
        $edits = false;
        foreach (['quotes', 'orders', 'customers', 'products'] as $area) {
            if (($perms[$area] ?? 'none') !== 'none') {
                $open[] = $area;
                if ($perms[$area] === 'view') {
                    $viewOnly[] = $area;
                } else {
                    $edits = true;
                }
            }
        }
        if (($perms['settings'] ?? 'none') === 'view') {
            $open[] = 'settings';
        }
        $actions = $edits ? ['add', 'edit', 'createOrders', 'seeAll', 'export'] : ['seeAll', 'export'];
        $roleId = 'role-u-' . substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $u['id']), 0, 50);
        $insert->execute([$roleId, mb_substr('Custom: ' . $u['name'], 0, 80), json_encode(['open' => $open, 'viewOnly' => $viewOnly]), json_encode($actions)]);
        $assign->execute([$roleId, $u['id']]);
    }
}

/** Security headers for HTML pages and API responses. */
function knz_headers(bool $json = false): void
{
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store, max-age=0');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    if (knz_is_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
    header('Content-Type: ' . ($json ? 'application/json' : 'text/html') . '; charset=utf-8');
}

function knz_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);
}

function knz_e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function knz_redirect(string $to): void
{
    header('Location: ' . $to, true, 302);
    exit;
}

function knz_asset(string $path): string
{
    $file = KNZ_ROOT . '/' . $path;
    return $path . '?v=' . (is_file($file) ? filemtime($file) : '1');
}

function knz_fatal(string $message, int $status = 500): void
{
    if (!headers_sent()) {
        http_response_code($status);
        $isApi = strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false;
        if ($isApi) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $message]);
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><meta charset="utf-8"><title>KNZ Quotations</title><body style="font:14px/1.5 system-ui,Arial,sans-serif;background:#f2f5fa;color:#1e2d45;display:grid;place-items:center;min-height:100vh;margin:0"><div style="background:#fff;border:1px solid #e4eaf3;border-radius:13px;padding:28px 32px;max-width:520px"><h1 style="font-size:18px;margin:0 0 8px">KNZ Quotations</h1><p style="margin:0">' . knz_e($message) . '</p></div></body>';
    exit;
}

/* ---------- JSON API helpers ---------- */

function knz_json($payload, int $status = 200): void
{
    http_response_code($status);
    knz_headers(true);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function knz_json_error(string $message, int $status, string $code = ''): void
{
    knz_json(['ok' => false, 'error' => $message, 'code' => $code], $status);
}

/** Decode the JSON request body (max 8 MB). */
function knz_json_input(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 8 * 1024 * 1024 + 1);
    if ($raw === false || strlen($raw) > 8 * 1024 * 1024) {
        knz_json_error('The request is too large.', 413);
    }
    $data = json_decode($raw, true, 64);
    if (!is_array($data)) {
        knz_json_error('Invalid request.', 400);
    }
    return $data;
}

/**
 * Common guard for API endpoints: installed, signed in, and (for writes) a valid CSRF token.
 * Returns the current user row.
 */
function knz_api_guard(string $method): array
{
    if (!knz_installed()) {
        knz_json_error('The application is not installed.', 503);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        knz_json_error('Method not allowed.', 405);
    }
    $user = KnzAuth::user();
    if (!$user) {
        knz_json_error('Your session has expired. Sign in again in a new tab, then retry.', 401);
    }
    if ($method !== 'GET' && !KnzSecurity::csrfValid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        knz_json_error('Security token expired. Please retry.', 403, 'csrf');
    }
    return $user;
}
