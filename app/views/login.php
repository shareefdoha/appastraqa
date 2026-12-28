<?php defined('KNZ_APP') or exit; ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>KNZ Quotations · Sign in</title><meta name="robots" content="noindex,nofollow"><link rel="icon" href="<?= knz_e(knz_asset('assets/favicon/favicon.ico')) ?>" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="<?= knz_e(knz_asset('assets/favicon/favicon-32x32.png')) ?>"><link rel="icon" type="image/png" sizes="16x16" href="<?= knz_e(knz_asset('assets/favicon/favicon-16x16.png')) ?>"><link rel="apple-touch-icon" href="<?= knz_e(knz_asset('assets/favicon/apple-touch-icon.png')) ?>"><link rel="stylesheet" href="<?= knz_e(knz_asset('assets/app.css')) ?>"><link rel="stylesheet" href="<?= knz_e(knz_asset('assets/auth.css')) ?>"></head>
<body class="auth"><div class="auth-box">
<div class="auth-brand astra-brand"><div class="astra-logo-crop"><img src="assets/astra-logo.jpeg" alt="Astra Technologies and Services"></div></div>
<div class="card auth-card">
<?php if ($change): ?>
  <h1>Change password</h1>
  <p class="sub">Confirm your current password, then choose a new one.</p>
  <?php if ($error !== ''): ?><div class="auth-error" role="alert"><?= knz_e($error) ?></div><?php endif; ?>
  <form method="post" action="login.php?change=1" autocomplete="off">
    <?= KnzSecurity::csrfField() ?><input type="hidden" name="action" value="change">
    <div class="field"><label for="email">Email address</label><input id="email" name="email" type="email" required maxlength="160" autocomplete="username" value="<?= knz_e($email) ?>" autofocus></div>
    <div class="field"><label for="current">Current password</label><input id="current" name="current" type="password" required maxlength="200" autocomplete="current-password"></div>
    <div class="field"><label for="password">New password</label><input id="password" name="password" type="password" required minlength="<?= KNZ_MIN_PASSWORD ?>" maxlength="200" autocomplete="new-password"></div>
    <div class="field"><label for="confirm">Repeat new password</label><input id="confirm" name="confirm" type="password" required minlength="<?= KNZ_MIN_PASSWORD ?>" maxlength="200" autocomplete="new-password"></div>
    <p class="sub" style="font-size:11px">At least <?= KNZ_MIN_PASSWORD ?> characters, with letters and a number or symbol.</p>
    <button class="btn primary" type="submit">Change password</button>
  </form>
  <p style="text-align:center;margin:14px 0 0"><a class="btn small" href="login.php" style="text-decoration:none">Back</a></p>
<?php elseif ($pending): ?>
  <h1>Choose your password</h1>
  <p class="sub">You signed in with a temporary password, <?= knz_e($pending['name']) ?>. Set your own to continue.</p>
  <?php if ($error !== ''): ?><div class="auth-error" role="alert"><?= knz_e($error) ?></div><?php endif; ?>
  <form method="post" action="login.php" autocomplete="off">
    <?= KnzSecurity::csrfField() ?><input type="hidden" name="action" value="setpassword">
    <div class="field"><label for="password">New password</label><input id="password" name="password" type="password" required minlength="<?= KNZ_MIN_PASSWORD ?>" maxlength="200" autocomplete="new-password" autofocus></div>
    <div class="field"><label for="confirm">Repeat new password</label><input id="confirm" name="confirm" type="password" required minlength="<?= KNZ_MIN_PASSWORD ?>" maxlength="200" autocomplete="new-password"></div>
    <p class="sub" style="font-size:11px">At least <?= KNZ_MIN_PASSWORD ?> characters, with letters and a number or symbol.</p>
    <button class="btn primary" type="submit">Save password and continue</button>
  </form>
  <form method="post" action="login.php" style="text-align:center;margin-top:14px"><?= KnzSecurity::csrfField() ?><input type="hidden" name="action" value="cancel"><button class="btn small" type="submit">Cancel</button></form>
<?php else: ?>
  <h1>Sign in</h1>
  <p class="sub">Use your KNZ quotation workspace account.</p>
  <?php if ($error !== ''): ?><div class="auth-error" role="alert"><?= knz_e($error) ?></div><?php endif; ?>
  <form method="post" action="login.php">
    <?= KnzSecurity::csrfField() ?><input type="hidden" name="action" value="login">
    <div class="field"><label for="email">Email address</label><input id="email" name="email" type="email" required maxlength="160" autocomplete="username" value="<?= knz_e($email) ?>" <?= $email === '' ? 'autofocus' : '' ?>></div>
    <div class="field"><label for="password">Password</label><input id="password" name="password" type="password" required maxlength="200" autocomplete="current-password" <?= $email !== '' ? 'autofocus' : '' ?>></div>
    <button class="btn primary" type="submit">Sign in</button>
  </form>
<?php endif; ?>
</div>
<p class="auth-foot">KNZ Middle East · Quotation workspace<br>Forgotten your password? Ask a workspace Admin to reset it. · <a href="login.php?change=1" style="color:inherit">Change password</a></p>
</div></body></html>
