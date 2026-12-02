<?php
/** @var string $title */
/** @var string $body */
/** @var array $admin */
/** @var array $nav */
/** @var \App\Admin\AdminTranslator $translator */
/** @var string $locale */
/** @var string $dir */
/** @var array $locales */
$adminCssVersion = (string) filemtime(__DIR__ . '/../../public/admin/assets/admin.css');
$adminJsVersion = (string) filemtime(__DIR__ . '/../../public/admin/assets/admin.js');
$currentPage = (string) ($_GET['page'] ?? 'dashboard');
?>
<!doctype html>
<html lang="<?= htmlspecialchars($locale) ?>" dir="<?= htmlspecialchars($dir) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars($title) ?> - AppChat Admin</title>
  <link rel="stylesheet" href="assets/admin.css?v=<?= htmlspecialchars($adminCssVersion) ?>">
  <script src="assets/admin.js?v=<?= htmlspecialchars($adminJsVersion) ?>" defer></script>
</head>
<body class="admin-layout">
  <header class="mobile-header" id="mobile-header">
    <button type="button" class="navigation-toggle" id="navigation-toggle" aria-controls="admin-navigation" aria-expanded="false" aria-label="<?= htmlspecialchars($translator->t('Open navigation')) ?>">
      <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
    </button>
    <span class="mobile-brand">AppChat Admin</span>
    <a class="profile-avatar mobile-profile-avatar" href="?page=profile" aria-label="<?= htmlspecialchars($translator->t('Profile settings')) ?>"<?= $currentPage === 'profile' ? ' aria-current="page"' : '' ?>>
      <?php require __DIR__ . '/avatar.php'; ?>
    </a>
  </header>
  <div class="navigation-backdrop" id="navigation-backdrop" hidden aria-hidden="true"></div>
  <aside class="sidebar" id="admin-navigation" aria-labelledby="navigation-brand" tabindex="-1">
    <div class="sidebar-heading">
      <div class="brand" id="navigation-brand">AppChat Admin</div>
      <button type="button" class="navigation-close" id="navigation-close" aria-label="<?= htmlspecialchars($translator->t('Close navigation')) ?>">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="m6 6 12 12M6 18 18 6"/></svg>
      </button>
    </div>
    <nav aria-label="<?= htmlspecialchars($translator->t('Main navigation')) ?>">
      <?php foreach ($nav as [$pageKey, $label, $permission]): ?>
        <?php if ($this->auth->can($permission)): ?>
          <a class="<?= $currentPage === $pageKey ? 'active' : '' ?>"<?= $currentPage === $pageKey ? ' aria-current="page"' : '' ?> href="?page=<?= htmlspecialchars($pageKey) ?>"><?= htmlspecialchars($translator->t($label)) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
  </aside>
  <main class="main">
    <header class="topbar">
      <div>
        <h1><?= htmlspecialchars($title) ?></h1>
        <span><?= htmlspecialchars($admin['name'] ?? '') ?></span>
      </div>
      <div class="topbar-actions">
        <form class="locale-form" method="get">
          <input type="hidden" name="page" value="<?= htmlspecialchars($currentPage) ?>">
          <?php foreach ($_GET as $queryKey => $queryValue): ?>
            <?php if (in_array((string) $queryKey, ['page', 'admin_locale'], true) || is_array($queryValue)) { continue; } ?>
            <input type="hidden" name="<?= htmlspecialchars((string) $queryKey) ?>" value="<?= htmlspecialchars((string) $queryValue) ?>">
          <?php endforeach; ?>
          <label>
            <select name="admin_locale" onchange="this.form.submit()">
              <?php foreach ($locales as $code => $name): ?>
                <option value="<?= htmlspecialchars($code) ?>"<?= $code === $locale ? ' selected' : '' ?>><?= htmlspecialchars($name) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
        </form>
        <a class="button" href="?page=logout"><?= htmlspecialchars($translator->t('Logout')) ?></a>
        <a class="profile-avatar desktop-profile-avatar" href="?page=profile" aria-label="<?= htmlspecialchars($translator->t('Profile settings')) ?>"<?= $currentPage === 'profile' ? ' aria-current="page"' : '' ?>>
          <?php require __DIR__ . '/avatar.php'; ?>
        </a>
      </div>
    </header>
    <?php foreach ($this->flash as $item): ?>
      <div class="alert <?= htmlspecialchars($item['type']) ?>" role="<?= $item['type'] === 'danger' ? 'alert' : 'status' ?>"><?= htmlspecialchars($translator->t($item['message'])) ?></div>
    <?php endforeach; ?>
    <?= $body ?>
  </main>
</body>
</html>
