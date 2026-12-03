<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/admin-session.php';
header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; frame-ancestors 'self'; base-uri 'none'; form-action 'self'");
try {
    $config=\SyzozManagementAuth\configuration();
    \SyzozManagementAuth\transport($config); \SyzozManagementAuth\start($config);
    \SyzozManagementAuth\requireAdmin($config); $csrf=$_SESSION['csrf']; session_write_close();
} catch (\SyzozManagementAuth\SessionError $e) {
    http_response_code($e->status);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Sign in required</title><p>Please <a href="./#sync" target="_top">sign in to Licensing</a> to manage sync activity.</p></html>';
    exit;
}
?><!doctype html><html lang="en" data-theme="dark"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="sync-csrf" content="<?= htmlspecialchars($csrf,ENT_QUOTES,'UTF-8') ?>"><title>Catalog pipeline · Syzoz</title><link rel="stylesheet" href="assets/pipeline-panel.css?v=c479e47b7e43"><script src="assets/pipeline-panel.js?v=06dd7e1afa27" defer></script></head><body class="pipeline-page"><?php readfile(dirname(__DIR__).'/app/sync-view.html'); ?></body></html>
