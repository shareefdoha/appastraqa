<?php
/**
 * Sessions, sign-in and role checks.
 */
declare(strict_types=1);

defined('KNZ_APP') or exit;

final class KnzAuth
{
    const IDLE_SECONDS = 43200;      // 12 hours without activity signs the user out

    private static $user = false;

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        // Scope the cookie to the folder the app is installed in.
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/');
        $base = preg_replace('#/(api|install)/[^/]*$|/[^/]*$#', '', $script);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) self::IDLE_SECONDS);
        session_name('KNZSESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => ($base === '' ? '' : $base) . '/',
            'secure' => knz_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    private static function fingerprint(array $row): string
    {
        return substr(hash('sha256', (string) $row['password_hash']), 0, 24);
    }

    /** The signed-in, active user row or null. Re-checked against the database on every request. */
    public static function user(): ?array
    {
        if (self::$user !== false) {
            return self::$user;
        }
        self::$user = null;
        self::startSession();
        if (empty($_SESSION['uid'])) {
            return null;
        }
        if (time() - (int) ($_SESSION['seen'] ?? 0) > self::IDLE_SECONDS) {
            self::logout();
            return null;
        }
        $q = knz_db()->prepare('SELECT * FROM knz_users WHERE id = ? LIMIT 1');
        $q->execute([$_SESSION['uid']]);
        $row = $q->fetch();
        // Disabled or removed accounts, and sessions older than a password change, are rejected.
        if (!$row || !(int) $row['active'] || (int) $row['must_change_password']
            || !hash_equals((string) ($_SESSION['pf'] ?? ''), self::fingerprint($row))) {
            self::logout();
            return null;
        }
        $_SESSION['seen'] = time();
        self::$user = $row;
        return $row;
    }

    /**
     * Access areas and the levels each one allows, lowest first. A user's level in each area
     * comes from their role (see access()); Super Admin has every area at its highest level.
     */
    const AREAS = [
        'quotes' => ['none', 'view', 'edit'],
        'orders' => ['none', 'view', 'edit'],
        'customers' => ['none', 'view', 'edit'],
        'products' => ['none', 'view', 'edit'],
        'settings' => ['none', 'view'],
    ];

    /** Modules a role can open. Record modules can also be limited to "view only". */
    const MODULES = ['dashboard', 'quotes', 'orders', 'customers', 'products', 'settings'];
    const RECORD_MODULES = ['quotes', 'orders', 'customers', 'products'];

    /** What a role can do. */
    const ACTIONS = ['add', 'edit', 'delete', 'createOrders', 'seeAll', 'export', 'import', 'changeSettings', 'manageUsers'];

    /** Starting roles. They can be edited (stored in knz_roles once changed) but not deleted. */
    const BUILTIN_ROLES = [
        'role-sales' => [
            'name' => 'Sales',
            'modules' => ['dashboard', 'quotes', 'orders', 'customers', 'products', 'settings'],
            'viewOnly' => [],
            'actions' => ['add', 'edit', 'createOrders', 'seeAll', 'export'],
        ],
        'role-viewer' => [
            'name' => 'Viewer',
            'modules' => ['dashboard', 'quotes', 'orders', 'customers', 'products', 'settings'],
            'viewOnly' => ['quotes', 'orders', 'customers', 'products'],
            'actions' => ['seeAll', 'export'],
        ],
    ];

    /** Legacy per-role defaults (used to convert older per-user access into roles). */
    const ROLE_DEFAULTS = [
        'Admin' => ['quotes' => 'edit', 'orders' => 'edit', 'customers' => 'edit', 'products' => 'edit', 'settings' => 'view'],
        'Sales' => ['quotes' => 'edit', 'orders' => 'edit', 'customers' => 'edit', 'products' => 'edit', 'settings' => 'view'],
        'Viewer' => ['quotes' => 'view', 'orders' => 'view', 'customers' => 'view', 'products' => 'view', 'settings' => 'view'],
    ];

    /** @var array<string,array> resolved access per user id for this request */
    private static $accessCache = [];

    /** Super Admin: every module and action, plus assigning the Super Admin role. */
    public static function isAdmin(array $user): bool
    {
        return $user['role'] === 'Admin';
    }

    /** Validate a role definition: unknown modules and actions are dropped. */
    public static function cleanRole(array $r): array
    {
        $list = function ($value, array $allowed): array {
            $out = [];
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    // Accept ["quotes", ...] or {"quotes": true, ...}
                    $key = is_int($k) ? $v : ($v ? $k : null);
                    if (is_string($key) && in_array($key, $allowed, true) && !in_array($key, $out, true)) {
                        $out[] = $key;
                    }
                }
            }
            return array_values(array_filter($allowed, function ($a) use ($out) { return in_array($a, $out, true); }));
        };
        $modules = $list($r['modules'] ?? [], self::MODULES);
        return [
            'name' => KnzSecurity::str($r['name'] ?? '', 80),
            'modules' => $modules,
            'viewOnly' => array_values(array_intersect($list($r['viewOnly'] ?? [], self::RECORD_MODULES), $modules)),
            'actions' => $list($r['actions'] ?? [], self::ACTIONS),
        ];
    }

    /** The role a non-admin user row points at (falls back to the built-in role of the legacy role name). */
    public static function roleIdFor(array $user): string
    {
        $id = (string) ($user['role_id'] ?? '');
        if ($id !== '') {
            return $id;
        }
        return ($user['role'] ?? '') === 'Viewer' ? 'role-viewer' : 'role-sales';
    }

    /** Decode a database row from knz_roles into a clean role definition. */
    public static function roleFromRow(array $row): array
    {
        $mods = json_decode((string) $row['modules'], true);
        return ['id' => $row['id'], 'builtin' => isset(self::BUILTIN_ROLES[$row['id']])] + self::cleanRole([
            'name' => $row['name'],
            'modules' => $mods['open'] ?? [],
            'viewOnly' => $mods['viewOnly'] ?? [],
            'actions' => json_decode((string) $row['actions'], true),
        ]);
    }

    /** A role definition by id, from the database or the built-in list. Null when it does not exist. */
    public static function role(string $id): ?array
    {
        try {
            $q = knz_db()->prepare('SELECT id, name, modules, actions FROM knz_roles WHERE id = ?');
            $q->execute([$id]);
            $row = $q->fetch();
        } catch (PDOException $e) {
            $row = false; // before the roles table exists (installer / upgrade)
        }
        if ($row) {
            return self::roleFromRow($row);
        }
        if (isset(self::BUILTIN_ROLES[$id])) {
            return ['id' => $id, 'builtin' => true] + self::cleanRole(self::BUILTIN_ROLES[$id]);
        }
        return null;
    }

    /** Everything a user may open and do, resolved from their role. */
    public static function access(array $user): array
    {
        $key = (string) ($user['id'] ?? '') . '|' . ($user['role'] ?? '') . '|' . ($user['role_id'] ?? '');
        if (isset(self::$accessCache[$key])) {
            return self::$accessCache[$key];
        }
        if (self::isAdmin($user)) {
            $out = ['super' => true, 'roleId' => 'super', 'roleName' => 'Super Admin', 'modules' => self::MODULES, 'viewOnly' => [], 'actions' => self::ACTIONS];
        } else {
            $role = self::role(self::roleIdFor($user)) ?? self::role('role-viewer');
            $out = ['super' => false, 'roleId' => $role['id'], 'roleName' => $role['name'], 'modules' => $role['modules'], 'viewOnly' => $role['viewOnly'], 'actions' => $role['actions']];
        }
        return self::$accessCache[$key] = $out;
    }

    public static function forgetAccess(): void
    {
        self::$accessCache = [];
    }

    /** True when the user's role includes $action (add, edit, delete, createOrders, seeAll, ...). */
    public static function allows(array $user, string $action): bool
    {
        return in_array($action, self::access($user)['actions'], true);
    }

    /** Level per area, derived from the role: module off = none, view only = view, otherwise edit. */
    public static function permissions(array $user): array
    {
        $a = self::access($user);
        $out = [];
        foreach (self::AREAS as $area => $levels) {
            $open = in_array($area, $a['modules'], true);
            if ($area === 'settings') {
                $out[$area] = $open ? 'view' : 'none';
            } else {
                $out[$area] = !$open ? 'none' : (in_array($area, $a['viewOnly'], true) ? 'view' : 'edit');
            }
        }
        return $out;
    }

    /** True when the user has at least $level in $area. */
    public static function can(array $user, string $area, string $level): bool
    {
        if (self::isAdmin($user)) {
            return true;
        }
        $levels = self::AREAS[$area] ?? [];
        $have = array_search(self::permissions($user)[$area] ?? 'none', $levels, true);
        $need = array_search($level, $levels, true);
        return $have !== false && $need !== false && $have >= $need;
    }

    /** True when the user may change anything at all (records, settings, users or roles). */
    public static function canEdit(array $user): bool
    {
        if (self::isAdmin($user)) {
            return true;
        }
        foreach (['add', 'edit', 'delete', 'createOrders', 'import', 'changeSettings', 'manageUsers'] as $action) {
            if (self::allows($user, $action)) {
                return true;
            }
        }
        return false;
    }

    public static function publicUser(array $row): array
    {
        return ['id' => $row['id'], 'name' => $row['name'], 'email' => $row['email'], 'mobile' => (string) ($row['mobile'] ?? ''), 'role' => $row['role'], 'permissions' => self::permissions($row), 'access' => self::access($row)];
    }

    /**
     * Verify credentials. Returns ['ok'=>true,'user'=>row] or ['ok'=>false,'error'=>message].
     * The session is only established by establish().
     */
    public static function attempt(string $email, string $password): array
    {
        $db = knz_db();
        $email = strtolower(trim($email));
        $wait = KnzSecurity::loginBlockedFor($db, $email);
        if ($wait > 0) {
            return ['ok' => false, 'error' => 'Too many failed sign-in attempts. Try again in ' . $wait . ' minute' . ($wait === 1 ? '' : 's') . '.'];
        }
        $q = $db->prepare('SELECT * FROM knz_users WHERE email = ? LIMIT 1');
        $q->execute([$email]);
        $row = $q->fetch();
        // Always run one hash verification so timing does not reveal whether the account exists.
        $hash = ($row && $row['password_hash']) ? $row['password_hash'] : '$2y$10$0idwvwKym/CX7Bph593miu9z5DA7toHbRdmPNwMiNwo0tUjrs2Ev2';
        $valid = password_verify($password, $hash);
        if (!$row || !$row['password_hash'] || !$valid || !(int) $row['active']) {
            KnzSecurity::recordLogin($db, $email, false);
            usleep(random_int(250000, 500000));
            return ['ok' => false, 'error' => 'The email address or password is incorrect.'];
        }
        if ((int) $row['must_change_password']
            && (!$row['temp_password_at'] || strtotime($row['temp_password_at']) < time() - KNZ_TEMP_PASSWORD_HOURS * 3600)) {
            KnzSecurity::recordLogin($db, $email, false);
            return ['ok' => false, 'error' => 'This temporary password has expired. Ask a workspace Admin to reset it.'];
        }
        KnzSecurity::recordLogin($db, $email, true);
        if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
            $row['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $db->prepare('UPDATE knz_users SET password_hash = ? WHERE id = ?')->execute([$row['password_hash'], $row['id']]);
        }
        return ['ok' => true, 'user' => $row];
    }

    /** Start an authenticated session for a verified user. */
    public static function establish(array $row): void
    {
        self::startSession();
        session_regenerate_id(true);
        unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
        $_SESSION['uid'] = $row['id'];
        $_SESSION['pf'] = self::fingerprint($row);
        $_SESSION['seen'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        knz_db()->prepare('UPDATE knz_users SET last_login_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $row['id']]);
        KnzSecurity::log(knz_db(), $row['id'], 'login');
        self::$user = false;
    }

    /** A user with a temporary password has proved who they are but must choose a new one first. */
    public static function beginPasswordChange(array $row): void
    {
        self::startSession();
        session_regenerate_id(true);
        unset($_SESSION['uid'], $_SESSION['pf']);
        $_SESSION['pending_uid'] = $row['id'];
        $_SESSION['pending_pf'] = self::fingerprint($row);
        $_SESSION['pending_at'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    public static function pendingUser(): ?array
    {
        self::startSession();
        if (empty($_SESSION['pending_uid']) || empty($_SESSION['pending_pf']) || time() - (int) ($_SESSION['pending_at'] ?? 0) > 900) {
            unset($_SESSION['pending_uid'], $_SESSION['pending_pf'], $_SESSION['pending_at']);
            return null;
        }
        $q = knz_db()->prepare('SELECT * FROM knz_users WHERE id = ? AND active = 1 AND must_change_password = 1 LIMIT 1');
        $q->execute([$_SESSION['pending_uid']]);
        $row = $q->fetch();
        if (!$row || !$row['password_hash'] || !hash_equals((string) $_SESSION['pending_pf'], self::fingerprint($row))) {
            unset($_SESSION['pending_uid'], $_SESSION['pending_pf'], $_SESSION['pending_at']);
            return null;
        }
        if (!empty($row['temp_password_at']) && strtotime((string) $row['temp_password_at']) < time() - KNZ_TEMP_PASSWORD_HOURS * 3600) {
            unset($_SESSION['pending_uid'], $_SESSION['pending_pf'], $_SESSION['pending_at']);
            return null;
        }
        return $row;
    }

    public static function passwordProblem(string $password, string $email = ''): string
    {
        if (strlen($password) < KNZ_MIN_PASSWORD) {
            return 'Use at least ' . KNZ_MIN_PASSWORD . ' characters for the password.';
        }
        if (strlen($password) > 72) {
            return 'Use 72 characters or fewer for the password.';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[^A-Za-z]/', $password)) {
            return 'Use letters together with at least one number or symbol.';
        }
        if ($email !== '' && stripos($password, strstr($email, '@', true) ?: $email) !== false && strlen(strstr($email, '@', true) ?: '') >= 4) {
            return 'The password must not contain your email name.';
        }
        return '';
    }

    public static function setPassword(string $userId, string $password): array
    {
        $db = knz_db();
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $db->prepare('UPDATE knz_users SET password_hash = ?, must_change_password = 0, reset_requested_at = NULL, temp_password_at = NULL WHERE id = ?')
            ->execute([$hash, $userId]);
        KnzSecurity::log($db, $userId, 'password_changed');
        $q = $db->prepare('SELECT * FROM knz_users WHERE id = ?');
        $q->execute([$userId]);
        $row = $q->fetch();
        if (!$row) {
            throw new RuntimeException('User account no longer exists.');
        }
        return $row;
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $p['path'],
                'secure' => $p['secure'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        session_destroy();
        self::$user = null;
    }
}
