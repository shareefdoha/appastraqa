<?php
/**
 * One-time installation wizard.
 * Runs only while storage/config.php and storage/installed.lock do not exist.
 * After a successful run it can never be shown again from the browser.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

if (knz_installed()) {
    knz_redirect('../index.php');
}

$values = [
    'db_host' => 'localhost', 'db_name' => '', 'db_user' => '',
    'admin_name' => '', 'admin_email' => '',
];
$errors = [];

/* ---------- Environment checks ---------- */
$blockers = [];
if (PHP_VERSION_ID < 70400) {
    $blockers[] = 'PHP 7.4 or newer is required (this server runs ' . PHP_VERSION . '). Change it in hPanel → Advanced → PHP Configuration.';
}
if (!extension_loaded('pdo_mysql')) {
    $blockers[] = 'The PHP extension pdo_mysql is not enabled. Enable it in hPanel → Advanced → PHP Configuration → Extensions.';
}
foreach (['mbstring', 'dom', 'json', 'session'] as $ext) {
    if (!extension_loaded($ext)) {
        $blockers[] = 'The PHP extension ' . $ext . ' is not enabled. Enable it in hPanel → Advanced → PHP Configuration → Extensions.';
    }
}
if (!is_dir(KNZ_STORAGE)) {
    @mkdir(KNZ_STORAGE, 0750, true);
}
if (!is_dir(KNZ_STORAGE) || !is_writable(KNZ_STORAGE)) {
    $blockers[] = 'The folder "storage" is not writable. Set its permissions to 750 (or 755) in the File Manager.';
}

function knz_install_db_error(PDOException $e): string
{
    $code = (int) ($e->errorInfo[1] ?? 0);
    if ($code === 1045 || $code === 1044 || $code === 1698) {
        return 'MySQL rejected the username or password, or this user has no access to the database.';
    }
    if ($code === 1049) {
        return 'That database does not exist. Create it in hPanel → Databases → MySQL Databases first.';
    }
    if ($code === 2002 || $code === 2005 || $code === 2006) {
        return 'Could not reach the MySQL host. On Hostinger the host is normally "localhost".';
    }
    return 'Could not connect to MySQL. Check the four database fields.';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$blockers) {
    foreach ($values as $key => $default) {
        $values[$key] = KnzSecurity::str($_POST[$key] ?? '', 200);
    }
    $values['admin_email'] = strtolower($values['admin_email']);
    $dbPass = is_string($_POST['db_pass'] ?? null) ? $_POST['db_pass'] : '';
    $adminPass = is_string($_POST['admin_pass'] ?? null) ? $_POST['admin_pass'] : '';
    $adminConfirm = is_string($_POST['admin_confirm'] ?? null) ? $_POST['admin_confirm'] : '';

    if (!KnzSecurity::csrfValid($_POST['csrf'] ?? '')) {
        $errors[] = 'This form expired. Please submit it again.';
    }
    if ($values['db_host'] === '' || $values['db_name'] === '' || $values['db_user'] === '') {
        $errors[] = 'Enter the MySQL host, database name and username.';
    }
    if (!preg_match('/^[A-Za-z0-9_.:-]+$/', $values['db_host']) || !preg_match('/^[A-Za-z0-9_$-]*$/', $values['db_name'])) {
        $errors[] = 'The MySQL host or database name contains unsupported characters.';
    }
    if ($values['admin_name'] === '' || !filter_var($values['admin_email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter the administrator name and a valid email address.';
    }
    $problem = KnzAuth::passwordProblem($adminPass, $values['admin_email']);
    if ($problem !== '') {
        $errors[] = $problem;
    } elseif ($adminPass !== $adminConfirm) {
        $errors[] = 'The two administrator passwords do not match.';
    }

    $pdo = null;
    if (!$errors) {
        try {
            $pdo = knz_pdo($values['db_host'], $values['db_name'], $values['db_user'], $dbPass);
        } catch (PDOException $e) {
            error_log('KNZ install connect: ' . $e->getMessage());
            $errors[] = knz_install_db_error($e);
        }
    }

    if (!$errors && $pdo) {
        try {
            // 1. Tables
            $schema = (string) file_get_contents(__DIR__ . '/schema.sql');
            $schema = preg_replace('/^\s*--.*$/m', '', $schema);
            foreach (array_filter(array_map('trim', explode(';', $schema))) as $statement) {
                $pdo->exec($statement);
            }

            $repo = new KnzRepository($pdo);
            $appKey = random_bytes(32);
            $existing = (int) $pdo->query('SELECT COUNT(*) FROM knz_users')->fetchColumn();

            if ($existing > 0) {
                // The database already holds an installation: never reset it. Only an
                // existing Admin may reconnect it (for example after losing storage/config.php).
                $q = $pdo->prepare("SELECT * FROM knz_users WHERE email = ? AND role = 'Admin' AND active = 1 LIMIT 1");
                $q->execute([$values['admin_email']]);
                $row = $q->fetch();
                if (!$row || !$row['password_hash'] || !password_verify($adminPass, $row['password_hash'])) {
                    usleep(400000);
                    throw new KnzForbidden('This database already contains a KNZ Quotations installation. To reconnect it, enter the email and password of one of its existing Admin accounts. Existing data is never replaced.');
                }
                // Upgrade an older database before writing the current schema.version marker.
                knz_migrate($pdo);
            } else {
                // 2. Administrator + starter records
                $pdo->beginTransaction();
                $adminId = 'u' . bin2hex(random_bytes(6));
                $adminName = KnzSecurity::str($values['admin_name'], 100);
                $pdo->prepare('INSERT INTO knz_users (id, name, email, role, active, password_hash, must_change_password) VALUES (?, ?, ?, ?, 1, ?, 0)')
                    ->execute([$adminId, $adminName, $values['admin_email'], 'Admin', password_hash($adminPass, PASSWORD_DEFAULT)]);
                $seed = json_decode((string) file_get_contents(__DIR__ . '/seed.json'), true);
                if (is_array($seed)) {
                    $repo->seed($seed, ['id' => $adminId, 'name' => $adminName, 'role' => 'Admin']);
                }
                $repo->putSetting('installed_at', gmdate('c'));
                $pdo->commit();
            }

            // 3. Configuration file + permanent lock
            $config = [
                'db' => ['host' => $values['db_host'], 'name' => $values['db_name'], 'user' => $values['db_user'], 'pass' => $dbPass],
                'app_key' => base64_encode($appKey),
                'installed_at' => gmdate('c'),
            ];
            $php = "<?php\n// KNZ Quotations configuration - created by the installer. Keep this file private and backed up.\ndefined('KNZ_APP') or exit;\nreturn " . var_export($config, true) . ";\n";
            if (!is_file(KNZ_STORAGE . '/.htaccess')) {
                @file_put_contents(KNZ_STORAGE . '/.htaccess', "Require all denied\n");
            }
            $tmp = KNZ_CONFIG_FILE . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (file_put_contents($tmp, $php, LOCK_EX) === false || !rename($tmp, KNZ_CONFIG_FILE)) {
                @unlink($tmp);
                throw new RuntimeException('Could not write storage/config.php. Check the folder permissions and submit again.');
            }
            @chmod(KNZ_CONFIG_FILE, 0640);
            file_put_contents(KNZ_LOCK_FILE, 'Installed ' . gmdate('c') . "\nDo not delete this file.\n", LOCK_EX);
            @chmod(KNZ_LOCK_FILE, 0440);
            @file_put_contents(KNZ_STORAGE . '/schema.version', KNZ_SCHEMA_VERSION, LOCK_EX);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate(KNZ_CONFIG_FILE, true);
            }

            KnzAuth::startSession();
            session_regenerate_id(true);
            $_SESSION = [];
            knz_redirect('../login.php');
        } catch (KnzForbidden $e) {
            $errors[] = $e->getMessage();
        } catch (KnzInvalid $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('KNZ install: ' . $e->getMessage());
            $errors[] = $e instanceof PDOException
                ? 'The database user could not create the tables. Give it all privileges on this database and submit again.'
                : ($e instanceof RuntimeException ? $e->getMessage() : 'Installation failed due to a server error. Check the PHP error log.');
        }
    }
}

$csrf = KnzSecurity::csrfField();
knz_headers();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>KNZ Quotations · Installation</title><meta name="robots" content="noindex,nofollow"><link rel="icon" href="../<?= knz_e(knz_asset('assets/favicon/favicon.ico')) ?>" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="../<?= knz_e(knz_asset('assets/favicon/favicon-32x32.png')) ?>"><link rel="icon" type="image/png" sizes="16x16" href="../<?= knz_e(knz_asset('assets/favicon/favicon-16x16.png')) ?>"><link rel="apple-touch-icon" href="../<?= knz_e(knz_asset('assets/favicon/apple-touch-icon.png')) ?>"><link rel="stylesheet" href="../<?= knz_e(knz_asset('assets/app.css')) ?>"><link rel="stylesheet" href="../<?= knz_e(knz_asset('assets/auth.css')) ?>"></head>
<body class="auth"><div class="auth-box wide">
<div class="auth-brand astra-brand"><div class="astra-logo-crop"><img src="../assets/astra-logo.jpeg" alt="Astra Technologies and Services"></div></div>
<div class="card auth-card">
  <h1>Install KNZ Quotations</h1>
  <p class="sub">One-time setup. After it completes, this screen is locked permanently.</p>
  <?php foreach (array_merge($blockers, $errors) as $message): ?><div class="auth-error" role="alert"><?= knz_e($message) ?></div><?php endforeach; ?>
  <form method="post" action="./" autocomplete="off">
    <?= $csrf ?>
    <h2>1 · MySQL database</h2>
    <p class="hint">Create the database and its user in hPanel → Databases → MySQL Databases, then enter the details here.</p>
    <div class="auth-grid">
      <div class="field"><label for="db_host">MySQL host</label><input id="db_host" name="db_host" required maxlength="200" value="<?= knz_e($values['db_host']) ?>"></div>
      <div class="field"><label for="db_name">Database name</label><input id="db_name" name="db_name" required maxlength="64" placeholder="u123456789_knz" value="<?= knz_e($values['db_name']) ?>"></div>
      <div class="field"><label for="db_user">Database username</label><input id="db_user" name="db_user" required maxlength="80" placeholder="u123456789_knz" value="<?= knz_e($values['db_user']) ?>"></div>
      <div class="field"><label for="db_pass">Database password</label><input id="db_pass" name="db_pass" type="password" maxlength="200" autocomplete="new-password"></div>
    </div>
    <h2>2 · Administrator account</h2>
    <p class="hint">The first Admin. More team members are added later in User management.</p>
    <div class="auth-grid">
      <div class="field"><label for="admin_name">Full name</label><input id="admin_name" name="admin_name" required maxlength="100" value="<?= knz_e($values['admin_name']) ?>"></div>
      <div class="field"><label for="admin_email">Email address (used to sign in)</label><input id="admin_email" name="admin_email" type="email" required maxlength="160" value="<?= knz_e($values['admin_email']) ?>"></div>
      <div class="field"><label for="admin_pass">Password</label><input id="admin_pass" name="admin_pass" type="password" required minlength="<?= KNZ_MIN_PASSWORD ?>" maxlength="200" autocomplete="new-password"></div>
      <div class="field"><label for="admin_confirm">Repeat password</label><input id="admin_confirm" name="admin_confirm" type="password" required minlength="<?= KNZ_MIN_PASSWORD ?>" maxlength="200" autocomplete="new-password"></div>
    </div>
    <p class="hint">At least <?= KNZ_MIN_PASSWORD ?> characters, with letters and a number or symbol.</p>
    <button class="btn primary" type="submit" <?= $blockers ? 'disabled' : '' ?>>Install and lock setup</button>
  </form>
</div>
<p class="auth-foot">KNZ Middle East · Quotation workspace</p>
</div></body></html>
