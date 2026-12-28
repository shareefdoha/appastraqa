<?php
/** Sign out (POST + CSRF so another site cannot log a user out). */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

if (!knz_installed()) {
    knz_redirect('install/');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && KnzSecurity::csrfValid($_POST['csrf'] ?? '')) {
    $user = KnzAuth::user();
    if ($user) {
        KnzSecurity::log(knz_db(), $user['id'], 'logout');
    }
    KnzAuth::logout();
    knz_redirect('login.php');
}
knz_redirect('index.php');
