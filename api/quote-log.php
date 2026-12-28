<?php
/** POST - record in a quotation's activity log that it was shared by email or WhatsApp. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$user = knz_api_guard('POST');
if (!KnzAuth::can($user, 'quotes', 'edit') || (!KnzAuth::allows($user, 'edit') && !KnzAuth::allows($user, 'add'))) {
    knz_json_error('Your role cannot record quotation shares.', 403);
}
$input = knz_json_input();
$repo = new KnzRepository(knz_db());
try {
    $repo->logQuoteShare(
        is_string($input['id'] ?? null) ? $input['id'] : '',
        is_string($input['channel'] ?? null) ? $input['channel'] : '',
        is_string($input['to'] ?? null) ? $input['to'] : '',
        $user
    );
} catch (KnzForbidden $e) {
    knz_json_error($e->getMessage(), 403);
} catch (KnzInvalid $e) {
    knz_json_error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('KNZ quote share log failed: ' . $e->getMessage());
    knz_json_error('Could not record the share.', 500);
}
knz_json(['ok' => true]);
