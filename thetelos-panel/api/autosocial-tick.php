<?php
/**
 * autosocial-tick.php — Otomatik sosyal paylaşımın zamanlayıcısı.
 * cron-tick.php her dakika bunu arka planda tetikler (?key=…); ayrıca cron gerekmez.
 * Zamanı gelen slot varsa bir gönderi hazırlar (taslak) ya da paylaşır (canlı). Hata → atla + kaydet.
 */
require_once dirname(__DIR__) . '/config.php';
$as_key = hash('sha256', WP_APP_PASS . '|tls-autosocial');
$is_cli = (PHP_SAPI === 'cli');
if (!$is_cli && !hash_equals($as_key, (string) ($_GET['key'] ?? ''))) {
    session_start(); $ok = !empty($_SESSION['tls_auth']); session_write_close();
    if (!$ok) { http_response_code(403); exit('forbidden'); }
}
@ignore_user_abort(true);
@set_time_limit(180);
header('Content-Type: application/json');

$jobs = dirname(__DIR__) . '/jobs'; if (!is_dir($jobs)) @mkdir($jobs, 0755, true);
$lk = @fopen("$jobs/.autosocial.lock", 'c');
if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) { echo json_encode(['ok' => true, 'msg' => 'busy']); exit; }
@file_put_contents("$jobs/.autosocial-last", time());

ob_start(); require_once '/home/thetelos/public_html/wp-load.php'; ob_end_clean();
require_once __DIR__ . '/_verify.php';
require_once __DIR__ . '/_autosocial.php';
$GLOBALS['tls_no_claude'] = true;   // yalnız DeepSeek (maliyet kuralı)

try { $n = as_tick(); echo json_encode(['ok' => true, 'processed' => $n]); }
catch (Throwable $t) { echo json_encode(['ok' => false, 'error' => $t->getMessage()]); }
flock($lk, LOCK_UN);
