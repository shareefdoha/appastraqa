<?php
/**
 * Product data sheets (PDF).
 *   GET  ?id=<product id>[&download=1]   stream the PDF (signed-in users who can see products or quotations)
 *   POST multipart: id, file             upload / replace the PDF
 *   POST multipart: id, remove=1         delete the PDF
 * Files live in storage/ (not web-accessible), so they are only ever served through this script.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$rawMethod = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
if ($rawMethod !== 'GET' && $rawMethod !== 'POST') {
    header('Allow: GET, POST');
    knz_json_error('Method not allowed.', 405);
}
$method = $rawMethod;
$user = knz_api_guard($method);
$repo = new KnzRepository(knz_db());

if ($method === 'GET') {
    $id = (string) ($_GET['id'] ?? '');
    $viewer = KnzAuth::can($user, 'products', 'view') || KnzAuth::can($user, 'quotes', 'view') || KnzAuth::can($user, 'orders', 'view');
    if (!$viewer) {
        knz_json_error('Your role cannot open data sheets.', 403);
    }
    $sheet = KnzSecurity::validId($id) ? $repo->datasheet($id) : null;
    $path = $sheet ? KnzRepository::datasheetDir() . '/' . $sheet['file'] : '';
    if (!$sheet || !is_file($path)) {
        knz_json_error('This product has no data sheet.', 404);
    }
    while (ob_get_level()) {
        ob_end_clean();
    }
    $name = str_replace(['"', "\r", "\n"], '', $sheet['name']);
    knz_headers();
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($path));
    header("Content-Disposition: " . (empty($_GET['download']) ? 'inline' : 'attachment') . '; filename="' . addcslashes(preg_replace('/[^\x20-\x7e]/', '_', $name), '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

if (!KnzAuth::can($user, 'products', 'edit')) {
    knz_json_error('Your role cannot change products.', 403);
}
$id = (string) ($_POST['id'] ?? '');
$removing = !empty($_POST['remove']);
$hasExisting = KnzSecurity::validId($id) && $repo->datasheet($id) !== null;
if ($removing || $hasExisting) {
    if (!KnzAuth::allows($user, 'edit')) {
        knz_json_error('Your role cannot edit existing products or data sheets.', 403);
    }
} elseif (!KnzAuth::allows($user, 'edit') && !KnzAuth::allows($user, 'add')) {
    knz_json_error('Your role cannot add or edit product data sheets.', 403);
}
try {
    if ($removing) {
        $repo->removeDatasheet($id);
        knz_json(['ok' => true]);
    }
    $meta = $repo->saveDatasheet($id, $_FILES['file'] ?? []);
    knz_json(['ok' => true, 'datasheet' => $meta]);
} catch (KnzInvalid $e) {
    knz_json_error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('KNZ data sheet failed: ' . $e->getMessage());
    knz_json_error('Could not save the data sheet. Please try again.', 500);
}
