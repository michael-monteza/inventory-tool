<?php
/**
 * Shared header/sidebar. Expects $pageTitle and optional $pageSub to be set
 * by the including page. Requires auth.php to already be loaded.
 */
$user = current_user();
$current = basename($_SERVER['SCRIPT_NAME']);
function nav_active($file, $current) { return $file === $current ? 'active' : ''; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($pageTitle ?? APP_NAME) ?> · <?= APP_NAME ?></title>
<link rel="stylesheet" href="<?= APP_BASE_URL ?>assets/css/style.css">
</head>
<body>
<div class="app-shell">
  <aside class="sidebar">
    <div class="brand">
      <img class="logo-mark" src="<?= APP_BASE_URL ?>assets/img/logo-mark.svg" alt="Service IT+">
      <div class="brand-text">Service IT+<small>ASSET INVENTORY</small></div>
    </div>
    <nav>
      <a href="<?= APP_BASE_URL ?>index.php" class="<?= nav_active('index.php', $current) ?>">📊 Dashboard</a>
      <a href="<?= APP_BASE_URL ?>machines.php" class="<?= nav_active('machines.php', $current) ?> <?= nav_active('machine_detail.php', $current) ?>">💻 Machines</a>
      <a href="<?= APP_BASE_URL ?>network_devices.php" class="<?= nav_active('network_devices.php', $current) ?> <?= nav_active('network_device_detail.php', $current) ?>">🌐 Network Devices</a>
      <a href="<?= APP_BASE_URL ?>assets.php" class="<?= nav_active('assets.php', $current) ?> <?= nav_active('asset_detail.php', $current) ?> <?= nav_active('asset_import.php', $current) ?>">🗄️ IT Assets</a>
      <a href="<?= APP_BASE_URL ?>lifecycle_history.php" class="<?= nav_active('lifecycle_history.php', $current) ?> <?= nav_active('lifecycle_new.php', $current) ?>">📄 Lifecycle Documents</a>
      <a href="<?= APP_BASE_URL ?>employees.php" class="<?= nav_active('employees.php', $current) ?>">🧑‍💼 Employees</a>
      <a href="<?= APP_BASE_URL ?>upload.php" class="<?= nav_active('upload.php', $current) ?>">⬆️ Upload Scans</a>
      <a href="<?= APP_BASE_URL ?>change_log.php" class="<?= nav_active('change_log.php', $current) ?>">🕘 Change History</a>
      <?php if ($user && $user['role'] === 'admin'): ?>
      <a href="<?= APP_BASE_URL ?>users.php" class="<?= nav_active('users.php', $current) ?>">🔐 Users</a>
      <?php endif; ?>
    </nav>
    <div class="spacer"></div>
    <?php if ($user): ?>
    <div class="user-box">
      <strong><?= h($user['full_name']) ?></strong>
      <?= h(ucfirst($user['role'])) ?> · <a href="<?= APP_BASE_URL ?>logout.php">Log out</a>
    </div>
    <?php endif; ?>
  </aside>
  <div class="main">
    <div class="topbar">
      <div>
        <h1><?= h($pageTitle ?? '') ?></h1>
        <?php if (!empty($pageSub)): ?><div class="topbar-sub"><?= h($pageSub) ?></div><?php endif; ?>
      </div>
      <div style="display:flex; align-items:center; gap:14px;">
        <form class="global-search" method="get" action="<?= APP_BASE_URL ?>global_search.php">
          <input type="text" name="q" placeholder="Search everything… (machine, device, asset, employee)" value="<?= $current === 'global_search.php' ? h($_GET['q'] ?? '') : '' ?>">
        </form>
        <?= $topbarRight ?? '' ?>
      </div>
    </div>
    <div class="content">
      <?php if (!empty($_SESSION['flash'])): ?>
        <div class="flash flash-<?= h($_SESSION['flash']['type']) ?>"><?= h($_SESSION['flash']['msg']) ?></div>
        <?php unset($_SESSION['flash']); ?>
      <?php endif; ?>
