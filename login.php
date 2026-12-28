<?php
/** Sign-in, and choosing a new password after an Admin issued a temporary one. */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

if (!knz_installed()) {
    knz_redirect('install/');
}
$change = isset($_GET['change']) || (($_POST['action'] ?? '') === 'change');
if (!$change && KnzAuth::user()) {
    knz_redirect('index.php');
}

$error = '';
$email = '';
$pending = $change ? null : KnzAuth::pendingUser();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!KnzSecurity::csrfValid($_POST['csrf'] ?? '')) {
        $error = 'This form expired. Please try again.';
    } elseif ($action === 'login') {
        $email = KnzSecurity::str($_POST['email'] ?? '', 160);
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $result = KnzAuth::attempt($email, $password);
        if (!$result['ok']) {
            $error = $result['error'];
            $pending = null;
        } elseif ((int) $result['user']['must_change_password']) {
            KnzAuth::beginPasswordChange($result['user']);
            knz_redirect('login.php');
        } else {
            KnzAuth::establish($result['user']);
            knz_redirect('index.php');
        }
    } elseif ($action === 'setpassword' && $pending) {
        $new = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirm = is_string($_POST['confirm'] ?? null) ? $_POST['confirm'] : '';
        $error = KnzAuth::passwordProblem($new, $pending['email']);
        if ($error === '' && $new !== $confirm) {
            $error = 'The two passwords do not match.';
        }
        if ($error === '' && password_verify($new, (string) $pending['password_hash'])) {
            $error = 'Choose a password different from the temporary one.';
        }
        if ($error === '') {
            KnzAuth::establish(KnzAuth::setPassword($pending['id'], $new));
            knz_redirect('index.php');
        }
    } elseif ($action === 'change') {
        // Any user may replace their own password by proving the current one (rate limited like sign-in).
        $email = KnzSecurity::str($_POST['email'] ?? '', 160);
        $current = is_string($_POST['current'] ?? null) ? $_POST['current'] : '';
        $new = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirm = is_string($_POST['confirm'] ?? null) ? $_POST['confirm'] : '';
        $result = KnzAuth::attempt($email, $current);
        if (!$result['ok']) {
            $error = $result['error'];
        } else {
            $error = KnzAuth::passwordProblem($new, $result['user']['email']);
            if ($error === '' && $new !== $confirm) {
                $error = 'The two new passwords do not match.';
            }
            if ($error === '' && hash_equals($current, $new)) {
                $error = 'Choose a new password that differs from the current one.';
            }
            if ($error === '') {
                KnzAuth::establish(KnzAuth::setPassword($result['user']['id'], $new));
                knz_redirect('index.php');
            }
        }
    } elseif ($action === 'cancel') {
        KnzAuth::logout();
        knz_redirect('login.php');
    } else {
        $error = 'Please sign in again.';
        $pending = null;
    }
}

knz_headers();
require __DIR__ . '/app/views/login.php';
