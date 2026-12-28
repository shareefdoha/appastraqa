<?php
/** KNZ Quotations - main workspace. */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

if (!knz_installed()) {
    knz_redirect('install/');
}
$user = KnzAuth::user();
if (!$user) {
    knz_redirect('login.php');
}
$repo = new KnzRepository(knz_db());
$boot = [
    'data' => $repo->all($user),
    'csrf' => KnzSecurity::csrfToken(),
    'user' => KnzAuth::publicUser($user),
    'pdfLib' => knz_asset('assets/vendor/html2pdf.bundle.min.js'),
];
knz_headers();
require __DIR__ . '/app/views/app.php';
