<?php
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
  <title><?= htmlspecialchars($translator->t('Admin Setup Required')) ?> - AppChat</title>
  <link rel="stylesheet" href="assets/admin.css?v=<?= htmlspecialchars($adminCssVersion) ?>">
</head>
<body class="login-page">
  <form class="locale-form login-locale" method="get">
    <label>
      <span><?= htmlspecialchars($translator->t('Language')) ?></span>
      <select name="admin_locale" onchange="this.form.submit()">
        <?php foreach ($locales as $code => $name): ?>
          <option value="<?= htmlspecialchars($code) ?>"<?= $code === $locale ? ' selected' : '' ?>><?= htmlspecialchars($name) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </form>
  <section class="login-card">
    <h1><?= htmlspecialchars($translator->t('Admin Setup Required')) ?></h1>
    <p class="muted"><?= htmlspecialchars($translator->t('Run the SQL migration before opening the dashboard:')) ?></p>
    <code>database/migrations/004_admin_dashboard.sql</code>
    <p class="muted"><?= htmlspecialchars($translator->t('An initial admin account is seeded by the clean-install SQL. Use owner-managed credentials.')) ?></p>
  </section>
</body>
</html>

