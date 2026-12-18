<?php
/**
 * login.php — Unified entry point.
 *
 * Redirects to the canonical login page while preserving deep-link params.
 * CRITICAL FIX: Clears any stale/conflicting session before redirecting so a
 * previous user's identity cannot leak into the next login.
 *
 * IMPORTANT: This file no longer sets any shoutout/session flags. Any UI-level
 * banner logic lives in dashboard.php and is driven purely by system_settings
 * + client-side localStorage — never by PHP session state.
 */

session_name('SMARTFARMER_SESSION');
session_set_cookie_params([
    'lifetime' => 7200,
    'path'     => '/',
    'secure'   => false,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

// Always wipe identity state on the way into the login flow.
// This is what prevents the previous user's $_SESSION['user'] from surviving.
// Pass ?force=0 to keep the session (e.g. for "switch account" flows that
// explicitly want to preserve it).
if (($_GET['force'] ?? '1') !== '0') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

$redirect   = $_GET['redirect'] ?? '';
$redirectId = $_GET['id'] ?? '';

$qs = 'page=login';
if ($redirect !== '')    $qs .= '&redirect=' . urlencode($redirect);
if ($redirectId !== '')  $qs .= '&id='       . urlencode($redirectId);
if (!empty($_GET['msg'])) $qs .= '&msg='     . urlencode($_GET['msg']);

header('Location: index.php?' . $qs);
exit;