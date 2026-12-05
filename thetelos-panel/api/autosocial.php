<?php
/**
 * autosocial.php (API) — Otomatik Sosyal Paylaşım paneli. Panel oturumu gerekir.
 *   GET  action=status                 → ayarlar, bağlantı durumu, son kayıtlar
 *   POST action=save_meta  token=…     → Meta token'ından sayfa + Instagram hesabını bulur, meta.secret.php'ye yazar
 *   POST action=set  mode=draft|live, enabled=0|1, pf_x/pf_facebook/pf_instagram=0|1
 *   POST action=sample platform=x|facebook|instagram → hemen bir TASLAK üretir (paylaşmaz)
 */
session_start();
require_once dirname(__DIR__) . '/config.php';
if (empty($_SESSION['tls_auth'])) { http_response_code(401); exit('Önce panele giriş yapın.'); }
session_write_close();
@set_time_limit(180);
ob_start(); require_once '/home/thetelos/public_html/wp-load.php'; ob_end_clean();
require_once __DIR__ . '/_verify.php';
require_once __DIR__ . '/_autosocial.php';
$GLOBALS['tls_no_claude'] = true;
header('Content-Type: application/json; charset=utf-8');
$a = $_REQUEST['action'] ?? 'status';
$out = function ($d) { exit(json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); };

if (!get_option('tls_autosocial_v2')) {   // eski tasarımla üretilmiş deneme taslaklarını temizle (bir kez)
    delete_option('tls_autosocial_log'); delete_option('tls_autosocial_slots'); update_option('tls_autosocial_v2', 1, false);
}

if ($a === 'status') {
    $cfg = as_cfg();
    $x = as_x_tok() ? 'girildi' : '';
    $m = as_meta();
    $log = array_reverse(as_log_all());
    $rows = [];
    foreach (array_slice($log, 0, 80) as $e) {
        $pid = (int) ($e['pid'] ?? 0);
        $rows[] = $e + ['when' => wp_date('Y-m-d H:i', (int) ($e['t'] ?? 0), new DateTimeZone(AS_TZ)),
                        'title' => $pid ? html_entity_decode(get_the_title($pid), ENT_QUOTES, 'UTF-8') : ''];
    }
    $births = get_option('tls_autosocial_births', []);
    $out(['ok' => true, 'cfg' => $cfg, 'slots' => AS_SLOTS,
          'x' => $x, 'meta' => $m ? ['page' => $m['page_name'] ?? $m['page_id'], 'ig' => $m['ig_username'] ?? ($m['ig_user_id'] ? $m['ig_user_id'] : '')] : null,
          'last_tick' => ($t = (int) @file_get_contents(dirname(__DIR__) . '/jobs/.autosocial-last')) ? wp_date('Y-m-d H:i', $t, new DateTimeZone(AS_TZ)) : '',
          'cron_last' => ($t2 = (int) @file_get_contents(dirname(__DIR__) . '/jobs/.cron-last')) ? wp_date('Y-m-d H:i', $t2, new DateTimeZone(AS_TZ)) : '',
          'fire_last' => ($t3 = (int) @file_get_contents(dirname(__DIR__) . '/jobs/.autosocial-fire')) ? wp_date('Y-m-d H:i', $t3, new DateTimeZone(AS_TZ)) : '',
          'clock_last' => ($t4 = (int) get_option('tls_autosocial_clock', 0)) ? wp_date('Y-m-d H:i', $t4, new DateTimeZone(AS_TZ)) : '',
          'births_known' => is_array($births) ? count(array_filter($births)) : 0, 'births_checked' => is_array($births) ? count($births) : 0,
          'log' => $rows]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); $out(['ok' => false, 'error' => 'POST gerekli']); }

if ($a === 'save_meta') {
    $tok = trim((string) ($_POST['token'] ?? ''));
    $ver = preg_match('/^v\d+\.\d+$/', (string) ($_POST['ver'] ?? '')) ? $_POST['ver'] : 'v27.0';
    if ($tok === '') $out(['ok' => false, 'error' => 'Token boş.']);
    // Token'ın yönettiği sayfalar → ilk sayfa (ya da adı "telos" geçen) + o sayfanın sayfa token'ı ve Instagram hesabı
    $r = as_http("https://graph.facebook.com/$ver/me/accounts?fields=id,name,access_token,instagram_business_account{id,username}&limit=50&access_token=" . rawurlencode($tok));
    $pages = $r[1]['data'] ?? [];
    if (!$pages) $out(['ok' => false, 'error' => 'Bu token ile hiçbir Facebook sayfasına erişilemedi: ' . ($r[1]['error']['message'] ?? 'HTTP ' . $r[0])]);
    $pg = $pages[0];
    foreach ($pages as $p) if (stripos((string) $p['name'], 'telos') !== false) { $pg = $p; break; }
    $d = ['page_id' => (string) $pg['id'], 'page_name' => (string) $pg['name'], 'page_token' => (string) $pg['access_token'],
          'ig_user_id' => (string) ($pg['instagram_business_account']['id'] ?? ''), 'ig_username' => (string) ($pg['instagram_business_account']['username'] ?? ''),
          'graph_ver' => $ver];
    $php = "<?php\n// Meta (Facebook/Instagram) sayfa token'ı — repoya girmez, URL'den okunamaz.\nreturn " . var_export($d, true) . ";\n";
    if (@file_put_contents(as_meta_file(), $php) === false) $out(['ok' => false, 'error' => 'meta.secret.php yazılamadı (izin).']);
    @chmod(as_meta_file(), 0640);
    $out(['ok' => true, 'page' => $d['page_name'], 'ig' => $d['ig_username'] ?: ($d['ig_user_id'] ?: 'Instagram bağlı DEĞİL')]);
}

if ($a === 'set') {
    $c = as_cfg();
    if (isset($_POST['mode']) && in_array($_POST['mode'], ['draft', 'live'], true)) {
        if ($_POST['mode'] === 'draft' && $c['mode'] !== 'draft') $c['draft_since'] = current_time('mysql');
        if ($_POST['mode'] === 'live' && $c['mode'] !== 'live') $c['live_since'] = current_time('mysql');
        $c['mode'] = $_POST['mode'];
    }
    if (isset($_POST['enabled'])) $c['enabled'] = (int) !empty($_POST['enabled']);
    foreach (['x', 'facebook', 'instagram'] as $pf) if (isset($_POST['pf_' . $pf])) $c['platforms'][$pf] = (int) !empty($_POST['pf_' . $pf]);
    if (empty($c['draft_since'])) $c['draft_since'] = current_time('mysql');
    as_cfg_save($c);
    $out(['ok' => true, 'cfg' => $c]);
}

if ($a === 'sample') {
    $pf = (string) ($_POST['platform'] ?? 'x');
    if (!isset(AS_SLOTS[$pf])) $out(['ok' => false, 'error' => 'platform?']);
    $e = as_run_slot($pf, 'örnek ' . wp_date('Y-m-d H:i', null, new DateTimeZone(AS_TZ)), true);
    $out(['ok' => ($e['status'] ?? '') === 'draft', 'entry' => $e, 'error' => $e['error'] ?? '']);
}

if ($a === 'post_now') {   // panelden "Şimdi paylaş": modu beklemeden GERÇEKTEN paylaşır (deneme için)
    $pf = (string) ($_POST['platform'] ?? '');
    if (!isset(AS_SLOTS[$pf])) $out(['ok' => false, 'error' => 'platform?']);
    $e = as_run_slot($pf, 'elle ' . wp_date('Y-m-d H:i', null, new DateTimeZone(AS_TZ)), false, true);
    $out(['ok' => ($e['status'] ?? '') === 'posted', 'entry' => $e, 'error' => $e['error'] ?? '']);
}

$out(['ok' => false, 'error' => 'bilinmeyen işlem']);
