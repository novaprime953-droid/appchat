<?php
/** @var array $admin */
$profileName = trim((string) ($admin['name'] ?? ''));
$profileWords = preg_split('/\s+/u', $profileName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
$profileInitials = $profileWords ? mb_substr($profileWords[0], 0, 1, 'UTF-8') : 'A';
if (count($profileWords) > 1) $profileInitials .= mb_substr($profileWords[count($profileWords) - 1], 0, 1, 'UTF-8');
$profileReference = $admin['profile_image'] ?? null;
?>
<?php if ((new \App\Admin\AdminProfileImages())->exists($profileReference)): ?>
  <img src="?page=profile_image&amp;v=<?= htmlspecialchars($profileReference, ENT_QUOTES, 'UTF-8') ?>" alt="" width="44" height="44">
<?php else: ?>
  <span aria-hidden="true"><?= htmlspecialchars(mb_strtoupper($profileInitials, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></span>
<?php endif; ?>
