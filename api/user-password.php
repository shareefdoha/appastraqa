<?php
/**
 * POST - an Admin sets another user's password from User management (no email or link).
 * Body: {"id": user id, "password": "" to generate one, "mustChange": bool}
 */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$user = knz_api_guard('POST');
$input = knz_json_input();
$repo = new KnzRepository(knz_db());
try {
    $result = $repo->adminSetPassword(
        is_string($input['id'] ?? null) ? $input['id'] : '',
        is_string($input['password'] ?? null) ? $input['password'] : '',
        !empty($input['mustChange']),
        $user
    );
} catch (KnzForbidden $e) {
    knz_json_error($e->getMessage(), 403);
} catch (KnzInvalid $e) {
    knz_json_error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('KNZ password reset failed: ' . $e->getMessage());
    knz_json_error('Could not change the password. Please try again.', 500);
}
knz_json(['ok' => true, 'email' => $result['email'], 'password' => $result['password'], 'mustChange' => $result['mustChange'], 'expiresHours' => KNZ_TEMP_PASSWORD_HOURS]);
