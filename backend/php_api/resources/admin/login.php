<?php
/** @var array $flash */
/** @var \App\Admin\AdminTranslator $translator */
/** @var string $locale */
/** @var string $dir */
/** @var array $locales */
$adminCssVersion = (string) filemtime(__DIR__ . '/../../public/admin/assets/admin.css');
?>
<!doctype html>
<html lang="<?= htmlspecialchars($locale) ?>" dir="<?= htmlspecialchars($dir) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars($translator->t('Admin Login')) ?> - AppChat</title>
  <link rel="stylesheet" href="assets/admin.css?v=<?= htmlspecialchars($adminCssVersion) ?>">
</head>
<body class="login-page">
  <form class="locale-form login-locale" method="get">
    <input type="hidden" name="page" value="login">
    <label>
      <span><?= htmlspecialchars($translator->t('Language')) ?></span>
      <select name="admin_locale" onchange="this.form.submit()">
        <?php foreach ($locales as $code => $name): ?>
          <option value="<?= htmlspecialchars($code) ?>"<?= $code === $locale ? ' selected' : '' ?>><?= htmlspecialchars($name) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </form>
  <form class="login-card" method="post">
    <h1>AppChat Admin</h1>
    <?php foreach ($flash as $item): ?>
      <div class="alert <?= htmlspecialchars($item['type']) ?>"><?= htmlspecialchars($translator->t($item['message'])) ?></div>
    <?php endforeach; ?>
    <input type="hidden" name="action" value="login">
    <label><?= htmlspecialchars($translator->t('Email')) ?><input type="email" name="email" autocomplete="username" required></label>
    <label><?= htmlspecialchars($translator->t('Password')) ?><input type="password" name="password" autocomplete="current-password" required></label>
    <button><?= htmlspecialchars($translator->t('Login')) ?></button>
  </form>
</body>
</html>
