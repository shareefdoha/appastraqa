<?php defined('KNZ_APP') or exit;
/*
 * Workspace page. The frame (sidebar + top bar) is static HTML; every page is drawn into #content by the scripts below.
 * Scripts are plain (non-module) files that share one global scope, so they must load in this order:
 * core/ first (state, access, server, shared rules and UI), then one file per sidebar page, then main.js, which starts the app.
 */
$knzScripts = [
    'core/state', 'core/access', 'core/server', 'core/quote-model', 'core/records', 'core/forms', 'core/ui', 'core/followups', 'core/router',
    'pages/dashboard', 'pages/quotations', 'pages/quote-editor', 'pages/quote-send', 'pages/preview',
    'pages/orders', 'pages/customers', 'pages/products', 'pages/product-history', 'pages/followups', 'pages/reports', 'pages/users', 'pages/settings',
    'main',
];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>KNZ Quotations · Workspace</title><meta name="description" content="KNZ Middle East quotation workspace"><meta name="robots" content="noindex,nofollow"><link rel="icon" href="<?= knz_e(knz_asset('assets/favicon/favicon.ico')) ?>" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="<?= knz_e(knz_asset('assets/favicon/favicon-32x32.png')) ?>"><link rel="icon" type="image/png" sizes="16x16" href="<?= knz_e(knz_asset('assets/favicon/favicon-16x16.png')) ?>"><link rel="apple-touch-icon" href="<?= knz_e(knz_asset('assets/favicon/apple-touch-icon.png')) ?>"><link rel="stylesheet" href="<?= knz_e(knz_asset('assets/app.css')) ?>"></head><body>
<div class="shell">
<?php readfile(__DIR__ . '/sidebar.html'); ?>
<main class="main">
<?php readfile(__DIR__ . '/topbar.html'); ?>
<div class="content" id="content"></div>
</main>
<div id="userModal" class="hidden"></div>
<div id="followPopup" class="follow-popup" role="status" hidden></div>
</div>
<script>window.KNZ_BOOT=<?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?>;</script>
<?php foreach ($knzScripts as $knzScript): ?>
<script src="<?= knz_e(knz_asset('assets/js/' . $knzScript . '.js')) ?>"></script>
<?php endforeach; ?>
</body></html>
