<?php
/** POST - apply the changed records sent by the browser app. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$user = knz_api_guard('POST');
$changes = knz_json_input();
$repo = new KnzRepository(knz_db());
try {
    $result = $repo->apply($changes, $user);
} catch (KnzConflict $e) {
    knz_json_error($e->getMessage(), 409, 'conflict');
} catch (KnzForbidden $e) {
    knz_json_error($e->getMessage(), 403);
} catch (KnzInvalid $e) {
    knz_json_error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('KNZ save failed: ' . $e->getMessage());
    knz_json_error('Could not save to the server. Please try again.', 500);
}
knz_json(['ok' => true, 'messages' => $result['messages'], 'versions' => $result['versions'], 'logs' => $result['logs'] ?? []]);
