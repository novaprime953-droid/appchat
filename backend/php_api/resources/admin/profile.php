<?php
/** @var array $admin */
/** @var string $name */
/** @var bool $imageUploadsAvailable */
/** @var \App\Admin\AdminTranslator $translator */
$t = static fn(string $text): string => htmlspecialchars($translator->t($text), ENT_QUOTES, 'UTF-8');
?>
<section class="panel profile-panel">
  <h2><?= $t('Your profile') ?></h2>
  <form method="post" action="?page=profile" enctype="multipart/form-data" class="profile-form">
    <?= $this->csrf() ?>
    <input type="hidden" name="action" value="profile.save">
    <div class="profile-picture-row">
      <div class="profile-avatar profile-avatar-large" role="img" aria-label="<?= $t('Your profile image') ?>">
        <?php require __DIR__ . '/avatar.php'; ?>
      </div>
      <div class="profile-picture-upload">
        <label for="profile-image"><?= $t('Profile image') ?></label>
        <div class="admin-file-upload">
          <input class="custom-file-input" id="profile-image" type="file" name="file_profile_image" accept="image/jpeg,image/png,image/webp" aria-describedby="profile-image-help"<?= $imageUploadsAvailable ? '' : ' disabled' ?>>
          <label class="admin-button admin-file-button" for="profile-image"><?= $t('Upload File') ?></label>
          <span class="admin-file-name" data-empty="<?= $t('No file selected') ?>" aria-live="polite"><?= $t('No file selected') ?></span>
        </div>
        <p id="profile-image-help" class="muted"><?= $t($imageUploadsAvailable ? 'JPEG, PNG, or WebP, up to 2 MB. A new image replaces your current image.' : 'Profile image uploads are temporarily unavailable.') ?></p>
      </div>
    </div>
    <div class="form-grid profile-details">
      <label for="profile-name"><?= $t('Display name') ?>
        <input id="profile-name" name="name" value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>" maxlength="120" autocomplete="name" required>
      </label>
      <label for="profile-email"><?= $t('Email') ?>
        <input id="profile-email" type="email" value="<?= htmlspecialchars((string) $admin['email'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" readonly aria-describedby="profile-email-help">
        <span id="profile-email-help" class="muted"><?= $t('Your email address cannot be changed.') ?></span>
      </label>
    </div>
    <fieldset class="profile-password">
      <legend><?= $t('Change password') ?></legend>
      <p class="muted" id="profile-password-help"><?= $t('Leave all password fields empty to keep your current password. Use at least 10 characters for a new password.') ?></p>
      <div class="form-grid profile-details">
        <label for="current-password"><?= $t('Current password') ?>
          <input id="current-password" name="current_password" type="password" autocomplete="current-password" aria-describedby="profile-password-help">
        </label>
        <label for="new-password"><?= $t('New password') ?>
          <input id="new-password" name="new_password" type="password" autocomplete="new-password" minlength="10" aria-describedby="profile-password-help">
        </label>
        <label for="password-confirmation"><?= $t('Confirm new password') ?>
          <input id="password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="10">
        </label>
      </div>
    </fieldset>
    <button type="submit"><?= $t('Save profile') ?></button>
  </form>
</section>
