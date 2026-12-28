<?php
/** GET - current workspace records and the CSRF token for the signed-in user. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$user = knz_api_guard('GET');
$repo = new KnzRepository(knz_db());
knz_json([
    'ok' => true,
    'data' => $repo->all($user),
    'csrf' => KnzSecurity::csrfToken(),
    'user' => KnzAuth::publicUser($user),
]);
