<?php
/**
 * batch-worker.php — Sunucu tarafı "drain" worker.
 *
 * Tarayıcı bu isteği ATEŞLER ve BEKLEMEZ (fire-and-forget). Bu betik,
 * ignore_user_abort sayesinde Cloudflare bağlantıyı ~100sn'de kesse bile
 * arka planda çalışmaya devam eder ve kuyruktaki TÜM bekleyen kitapları
 * sırayla işler. Tarayıcı yalnızca batch-status.php ile durumu sorgular.
 *
 * Eskiden tek istek hem kitabı alıp hem üretiyordu; fastcgi_finish_request()
 * yalnız PHP-FPM'de bulunduğundan mod_php/CGI sunucularda bağlantı kapanmıyor,
 * istek uzun sürüyor ve Cloudflare "bağlantı hatası" veriyordu. Drain modeli
 * bu sorunu tüm sunucu tiplerinde çözer.
 */
session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/_content-format.php';   // bw_clean_content / bw_md2html

/* Yetki: ya panel session'ı ya da worker'ın kendini zincirlerken kullandığı
   dahili token. Self-spawn isteklerinde tarayıcı çerezi/session bulunmadığından
   config tabanlı bir token ile doğrularız. */
$internal_token = hash('sha256', WP_APP_PASS . '|tls-batch-worker');
$is_internal    = isset($_POST['_itok']) && hash_equals($internal_token, (string)$_POST['_itok']);
if (empty($_SESSION['tls_auth']) && !$is_internal) { http_response_code(401); exit; }
session_write_close();   // KRİTİK: session kilidini hemen bırak — yoksa uzun süren
                         // drain döngüsü boyunca batch-status.php gibi istekler bloke olur.

ignore_user_abort(true);
@ini_set('max_execution_time', '0');
set_time_limit(0);
header('Content-Type: application/json');

$batch_id = preg_replace('/[^a-z0-9_.]/', '', trim($_POST['batch_id'] ?? ''));
if (!$batch_id) { echo json_encode(['status'=>'error','error'=>'batch_id gerekli']); exit; }

$jobs_dir   = dirname(__DIR__) . '/jobs';
$batch_file = "$jobs_dir/{$batch_id}.json";
if (!file_exists($batch_file)) { echo json_encode(['status'=>'no_more']); exit; }
// DeepSeek seçili batch → bu istekte Claude HİÇ çağrılamaz (temizleme, üretim,
// denetim, meta dahil). İstek başında tanımlanır ki hiçbir yol önce davranmasın.
$_bw_head = json_decode((string) @file_get_contents($batch_file), true);
if (is_array($_bw_head) && !in_array(($_bw_head['api_provider'] ?? 'deepseek'), ['anthropic', 'anthropic_batch'], true)) {
    $GLOBALS['tls_no_claude'] = true;
}
unset($_bw_head);

// Per-worker alive dosyası: batch JSON'un yanına .wk.{id} oluştur.
// server-status.php bu dosyaları sayarak canlı worker sayısını öğrenir.
// Zincirleme sırasında eski worker'ın dosyası hâlâ taze olduğundan
// proc sayısı düşmez ve gereksiz worker açılmaz.
$_wk_id  = uniqid('', true);
$g_worker_hb = preg_replace('/\.json$/', '', $batch_file) . ".wk.$_wk_id";
@touch($g_worker_hb);

$auth   = 'Basic ' . base64_encode(WP_USER . ':' . WP_APP_PASS);
$wp_api = rtrim(WP_URL, '/') . '/wp-json/wp/v2';

/* ── UCUZ HEARTBEAT ────────────────────────────────────────────────
 * İki katmanlı canlılık sistemi:
 *
 * 1) PER-WORKER dosyası (.wk.{id}): worker başladığında oluşturulur,
 *    her chunk'ta yenilenir, zincirlenince silinmez (180 sn sonra
 *    kendiliğinden bayatlar). server-status.php bu dosyaları sayarak kaç
 *    worker'ın canlı olduğunu öğrenir. Zincirleme sırasında (eski worker
 *    çıkıyor, yeni worker başlıyor) ÖRTÜŞME olduğu için proc sayısı
 *    düşmez → checkActiveJobs gereksiz worker açmaz.
 *
 * 2) PER-KITAP dosyası (.hb.{idx}): hangi kitabın işlendiğini ve o
 *    kitabın worker'ının ölü olup olmadığını izler. bw_claim_next
 *    kurtarma ve UI zamanlayıcısı için kullanılır.
 *
 * Eşik: 180 sn — üretim streaming olduğu için heartbeat sürekli tazelenir. */

function bw_hb_path($batch_file, $idx) {
    return preg_replace('/\.json$/', '', $batch_file) . ".hb.$idx";
}
function bw_touch_hb($batch_file, $idx) {
    global $g_worker_hb;
    @touch(bw_hb_path($batch_file, $idx));
    if ($g_worker_hb) @touch($g_worker_hb);   // worker'ı da canlı tut
}
function bw_stage_path($batch_file, $idx) {
    return preg_replace('/\.json$/', '', $batch_file) . ".stage.$idx";
}
function bw_set_stage($batch_file, $idx, $msg) {
    @file_put_contents(bw_stage_path($batch_file, $idx), (string) $msg);
}
function bw_clear_hb($batch_file, $idx) {
    @unlink(bw_hb_path($batch_file, $idx));
    @unlink(bw_stage_path($batch_file, $idx));
}
/* Bir "processing" kitabın worker'ı ölmüş mü? hb dosyası yoksa ya da
   mtime'ı eşikten eskiyse ölü say. Eşik: 180sn. Üretim artık streaming
   olduğundan worker her birkaç saniyede heartbeat'i tazeler; bu yüzden eşik
   güvenle düşürülebilir → takılan kitap ~3 dk yerine ~180sn'de kurtarılır. */
function bw_hb_dead($batch_file, $idx, $thr = 180) {
    $p = bw_hb_path($batch_file, $idx);
    if (!file_exists($p)) return true;
    return (time() - filemtime($p)) > $thr;
}

/* ── Sıradaki bekleyen kitabı atomik klaym et ─────────────────────
 * Dönüş: [idx, batch]  | [-1,null]=bitti  [-2,null]=kilitli(tekrar dene)
 *        [-3,null]=iptal  [-4,null]=duraklatıldı
 *
 * STALE RECOVERY: Kilit içinde çalışır — ölen worker'ların "processing" bıraktığı
 * kitapları (hb dosyası bayatlamış) otomatik "pending"e döndürür.
 */
/* ATOMİK YAZ: geçici dosyaya yaz + rename. Yarıda kesilse bile canlı dosya
 * ASLA 0 byte/bozuk kalmaz (eski ftruncate+fwrite deseni tam bunu yapabiliyordu
 * ve kuyruk dosyasını bir kez böyle kaybettik). Kilit ayrı .lock dosyasında
 * tutulur (rename ile inode değiştiği için kilidi ana dosyada tutmak yanlış). */
function bw_write_atomic($batch_file, $batch) {
    $json = json_encode($batch, JSON_UNESCAPED_UNICODE);
    if ($json === false || $json === '') return false;
    $tmp = $batch_file . '.tmp.' . getmypid() . '.' . mt_rand();
    // SİLİNEN BATCH GERİ GELMESİN: kullanıcı sildiyse (mezar taşı .deleted) çalışan worker yazamaz.
    if (file_exists($batch_file . '.deleted')) return false;
    if (@file_put_contents($tmp, $json) !== strlen($json)) { @unlink($tmp); return false; }
    if (file_exists($batch_file . '.deleted')) { @unlink($tmp); return false; }
    return @rename($tmp, $batch_file);
}
function bw_lock($batch_file) {
    $lk = @fopen($batch_file . '.lock', 'c');
    if (!$lk) return null;
    if (!flock($lk, LOCK_EX)) { fclose($lk); return null; }
    return $lk;
}
function bw_unlock($lk) { if ($lk) { flock($lk, LOCK_UN); fclose($lk); } }

function bw_claim_next($batch_file) {
    $lk = bw_lock($batch_file);
    if (!$lk) return [-2, null];

    $batch = json_decode((string)@file_get_contents($batch_file), true);
    if (!$batch) { bw_unlock($lk); return [-1, null]; }

    $st = $batch['status'] ?? '';
    if ($st === 'cancelled') { bw_unlock($lk); return [-3, null]; }
    if ($st === 'paused')    { bw_unlock($lk); return [-4, null]; }

    // Bayat (ölü worker'dan kalan) processing kitapları kurtar.
    // Canlılık ucuz heartbeat dosyasından okunur (hb mtime). Worker canlıysa
    // her parçadan önce dosyaya dokunur; ölmüşse dosya bayatlar → kitap pending'e
    // döner. 180 sn eşik streaming heartbeat ile her parça sayısı için doğru çalışır.
    $changed = false;
    foreach ($batch['books'] as $i => $b) {
        if (($b['status'] ?? '') !== 'processing') continue;
        if (!empty($b['post_id'])) {
            // WP post oluşturulmuş ama status güncellenmemiş → done say
            $batch['books'][$i]['status'] = 'done';
            bw_clear_hb($batch_file, $i);
            $changed = true;
        } elseif (bw_hb_dead($batch_file, $i)) {
            // ÖLÜM DÖNGÜSÜ KORUMASI (19.11.2026: "The logic of life" 13 saat aynı kitapta
            // kaldı): bir kitap işlenirken süreç 3 kez ölürse sonsuza dek yeniden deneme —
            // hata olarak işaretle, sıradaki kitaba geç. ("Hataları tekrar dene" ile denenebilir.)
            $deaths = (int) ($b['deaths'] ?? 0) + 1;
            $batch['books'][$i]['deaths'] = $deaths;
            if ($deaths >= 3) {
                $batch['books'][$i]['status'] = 'error';
                $batch['books'][$i]['error']  = 'işlenirken 3 kez yarıda kaldı (sunucu süreci kesildi) → atlandı, sıradakine geçildi';
            } else {
                $batch['books'][$i]['status'] = 'pending';
            }
            bw_clear_hb($batch_file, $i);
            $changed = true;
        }
    }
    // TEK SEFERLİK: çift kayıt denetiminin eski (gevşek) DeepSeek kararıyla atlanan kitaplar
    // yeni sıkı denetimle yeniden sıraya girer (Mayr olayı, 19.11.2026).
    if (empty($batch['dg_requeue_v2'])) {
        foreach ($batch['books'] as $i => $b) {
            if (($b['status'] ?? '') === 'skipped' && !empty($b['duplicate'])
                && strpos((string) ($b['error'] ?? ''), '(DeepSeek:') !== false) {
                $batch['books'][$i]['status'] = 'pending';
                unset($batch['books'][$i]['duplicate'], $batch['books'][$i]['post_id'],
                      $batch['books'][$i]['post_url'], $batch['books'][$i]['edit_url']);
                $batch['books'][$i]['error'] = '';
            }
        }
        $batch['dg_requeue_v2'] = 1;
        $changed = true;
    }
    // TEK SEFERLİK (19.11.2026): eski sert istemle "bilmiyor" diye atlanan kitaplar yeni
    // (düşünerek, dengeli) istemle bir kez daha Claude'a sorulur.
    if (empty($batch['cl_requeue_v3'])) {
        foreach ($batch['books'] as $i => $b) {
            if (($b['status'] ?? '') === 'skipped' && empty($b['duplicate']) && !empty($b['claude_unknown'])) {
                $batch['books'][$i]['status'] = 'pending';
                unset($batch['books'][$i]['claude_unknown'], $batch['books'][$i]['claude_tried'],
                      $batch['books'][$i]['claude_bid'], $batch['books'][$i]['claude_cid']);
                $batch['books'][$i]['error'] = '';
            }
        }
        $batch['cl_requeue_v3'] = 1;
        $changed = true;
    }

    // CLAUDE GÖNDERİM SINIRI (19.11.2026, kullanıcı isteği): cevabı gelmemiş en fazla 40 kitap
    // Claude'da beklesin. Sınır doluysa yalnız Claude cevabı GELMİŞ (yayına hazır) kitaplar
    // işlenir; yenileri gönderilmez → liste "sorgusuz" toptan Claude'a akmaz.
    // YALNIZ CLAUDE modunda TEK TEK (kullanıcı kuralı 19.11.2026): bir kitap Claude'a gider,
    // cevabı gelir, yazılır/atlanır — ANCAK ondan sonra sıradakine geçilir. Aynı anda tek kitap.
    require_once __DIR__ . '/_verify.php';
    $one_by_one = !empty(tv_settings()['claude_only']);
    $in_flight = 0; $busy = false;
    foreach ($batch['books'] as $b) {
        $bs = $b['status'] ?? '';
        if ($bs === 'claude_wait') $in_flight++;
        if ($bs === 'processing')  $busy = true;
    }
    if ($one_by_one && $busy) {   // başka worker bir kitabı işliyor → bekle (paralel işlem yok)
        if ($changed) bw_write_atomic($batch_file, $batch);
        bw_unlock($lk);
        return [-5, null];
    }
    $cap_full = ($in_flight >= ($one_by_one ? 1 : 40));

    $idx = -1;
    foreach ($batch['books'] as $i => $b) {
        if (($b['status'] ?? '') !== 'pending') continue;
        if ($cap_full && trim((string) ($b['claude_md'] ?? '')) === '') continue;
        $idx = $i; break;
    }
    if ($idx === -1 && $cap_full) {   // bekleyen var ama sınır dolu → Claude cevaplarını bekle
        if ($changed) bw_write_atomic($batch_file, $batch);
        bw_unlock($lk);
        return [-5, null];
    }
    if ($idx === -1) {
        // Hâlâ "processing" olan kitap varsa done yazma — başka worker çalışıyor olabilir
        $has_processing = false; $has_wait = false;
        foreach ($batch['books'] as $b) {
            if (($b['status'] ?? '') === 'processing') { $has_processing = true; }
            if (($b['status'] ?? '') === 'claude_wait') { $has_wait = true; }
        }
        if ($has_wait) {   // Claude cevabı bekleniyor → batch bitmedi
            if ($changed) bw_write_atomic($batch_file, $batch);
            bw_unlock($lk);
            return [-5, null];
        }
        if (!$has_processing && $st !== 'done') {
            $batch['status'] = 'done';
            $changed = true;
        }
        if ($changed) bw_write_atomic($batch_file, $batch);
        bw_unlock($lk);
        return [-1, null];
    }

    $batch['books'][$idx]['status'] = 'processing';
    $batch['books'][$idx]['processing_since'] = time();
    bw_write_atomic($batch_file, $batch);
    bw_unlock($lk);
    bw_touch_hb($batch_file, $idx);   // canlılık damgası — anında "ölü" sanılmasın
    return [$idx, $batch];
}

/* ── Halef worker ateşle (fire-and-forget) ─────────────────────────
 * Bu süreç ölmeden önce kendi yerine yeni bir worker başlatır; böylece
 * sunucu uzun süren süreçleri öldürse bile batch sunucu tarafında
 * kendiliğinden devam eder. Tarayıcı açık olmasa bile çalışır. */
/* Kendi alan adını bu sunucunun IP'sine çöz (Cloudflare'siz yerel istek). */
function bw_self_resolve($host) {
    $ip = (string) ($_SERVER['SERVER_ADDR'] ?? '');
    if ($ip === '' || $ip === '::1') $ip = '127.0.0.1';
    if (strpos($ip, ':') !== false) $ip = '[' . $ip . ']';
    $h = preg_replace('/:\d+$/', '', (string) $host);
    return ["$h:443:$ip", "$h:80:$ip"];
}

function bw_spawn_successor($batch_id) {
    $token  = hash('sha256', WP_APP_PASS . '|tls-batch-worker');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path   = strtok($_SERVER['REQUEST_URI'] ?? '/thetelos-panel/api/batch-worker.php', '?');
    $url    = $scheme . '://' . $host . $path;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST            => true,
        CURLOPT_POSTFIELDS      => http_build_query(['batch_id' => $batch_id, '_itok' => $token]),
        CURLOPT_RETURNTRANSFER  => true,
        CURLOPT_CONNECTTIMEOUT  => 5,
        CURLOPT_TIMEOUT         => 5,    // sadece isteği gönder; yeni worker arka planda sürer
        CURLOPT_NOSIGNAL        => 1,
        CURLOPT_SSL_VERIFYPEER  => false,
        CURLOPT_SSL_VERIFYHOST  => 0,
        // Cloudflare'i ATLA: istek doğrudan bu sunucuya gider. Cloudflare 522 /
        // Under Attack / bot koruması kendi kendine isteği kesince batch donuyordu.
        CURLOPT_RESOLVE         => bw_self_resolve($host),
    ]);
    curl_exec($ch);
    // Yerel bağlantı hiç kurulamadıysa eski yoldan (Cloudflare üzerinden) dene.
    $no_conn = in_array(curl_errno($ch), [6, 7, 35], true)
        || (curl_errno($ch) === 28 && (float) curl_getinfo($ch, CURLINFO_CONNECT_TIME) == 0.0);
    curl_close($ch);
    if ($no_conn) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['batch_id' => $batch_id, '_itok' => $token]),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 5,
            CURLOPT_NOSIGNAL => 1, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        curl_exec($ch);
        curl_close($ch);
    }
}

// ── WP REST yardımcısı ────────────────────────────────────────────
/* WP REST çağrısı. Bağlantı kopması (HTTP 0 = yanıt hiç gelmedi) ya da
   geçici sunucu hatası (502/503/504) GEÇİCİdir → 3 kez denenir, aralarda
   kısa bekleme. Toplu üretimdeki "WP HTTP 0" hatalarının başlıca sebebi
   buydu: kitap üretiliyor ama yayınlanırken bağlantı düşünce boşa gidiyordu. */
function bw_wp($url, $method, $body, $auth, $timeout = 30) {
    $r = null; $c = 0;
    for ($try = 1; $try <= 3; $try++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: ' . $auth],
        ]);
        if ($method !== 'GET') curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        $r = curl_exec($ch);
        $c = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        // Başarılı ya da kalıcı hata (4xx) → tekrar deneme, olduğu gibi dön.
        if ($c !== 0 && !in_array($c, [502, 503, 504], true)) break;
        if ($try < 3) sleep(2);
    }
    return [json_decode($r, true), $c];
}

function bw_update_book($batch_file, $idx, $updates) {
    $lk = bw_lock($batch_file);
    if (!$lk) return;
    $batch = json_decode((string)@file_get_contents($batch_file), true);
    if ($batch) {
        foreach ($updates as $k => $v) $batch['books'][$idx][$k] = $v;
        // Terminal duruma (done/error) geçişte bayrakları NORMALİZE et: güncelleme
        // açıkça 'kept'/'placeholder' vermiyorsa eski turdan kalanı SIFIRLA. Yoksa
        // önce kapıdan geçemeyip 'kept' işaretlenen bir kitap, sonra gerçekten
        // yeniden yazılıp yeşile döndüğünde bayat 'kept=1' üstünde kalıp panelde
        // yanlış (amber) görünüyordu. Böylece renk HER ZAMAN son gerçeği yansıtır.
        if (isset($updates['status']) && in_array($updates['status'], ['done', 'error'], true)) {
            if (!array_key_exists('placeholder', $updates)) $batch['books'][$idx]['placeholder'] = 0;
            if (!array_key_exists('kept', $updates))        $batch['books'][$idx]['kept'] = 0;
        }
        // Yer tutucu KONDUYSA (içerik değişti) arşiv kaydını güncelle → eski
        // (Wikisource) kayıt "şüpheli" listesinde bayat kalmasın. Merkezi nokta:
        // tüm yer-tutucu yolları buradan geçer.
        if (!empty($updates['placeholder']) && !empty($batch['books'][$idx]['post_id'])) {
            bw_source_mark((int) $batch['books'][$idx]['post_id'],
                (string) ($batch['books'][$idx]['book_title'] ?? ''),
                (string) ($batch['books'][$idx]['author_name'] ?? ''), 'yer-tutucu');
        }
        bw_recount_counters($batch);
        $done = $batch['done'];
        $batch['last_activity'] = time();   // görünürlük: "en son ne zaman ilerledi"
        if ($done >= $batch['total'] && ($batch['status'] ?? '') !== 'cancelled') $batch['status'] = 'done';
        bw_write_atomic($batch_file, $batch);
    }
    bw_unlock($lk);
    // Kitap tamamlandıysa/hata aldıysa heartbeat dosyasını temizle.
    if (isset($updates['status']) && in_array($updates['status'], ['done','error'], true)) {
        bw_clear_hb($batch_file, $idx);
    }
}

/* ── SORUNLU ESER GÜNLÜĞÜ ───────────────────────────────────────────────
   Yazılamayan / hata alan / yayından kaldırılan / kapıdan geçemeyen her eseri
   KALICI bir loga yazar. Amaç: kullanıcı bu listeyi sonradan indirip (aynı CSV
   formatında) FARKLI bir modelle yeniden yazdırabilsin. Dosya jobs/ altında
   olduğundan FTP deploy'u ASLA üzerine yazmaz (deploy jobs/** hariç tutar) →
   sürümler arası kaybolmaz. JSONL: her satır bir olay; okuma tarafı
   normalize-anahtarla tekilleştirir (aynı eserin son durumu geçerli sayılır). */
function bw_flag_problem($book, $author, $cover, $year, $reason, $detail = '', $pid = 0, $mode = 'rewrite') {
    $file = dirname(__DIR__) . '/jobs/rewrite-problems.jsonl';
    $rec  = [
        't'      => time(),
        'book'   => (string) $book,
        'author' => (string) $author,
        'cover'  => (string) $cover,
        'year'   => (string) $year,
        'reason' => (string) $reason,          // kod: not_found / unpublished / gate_draft / wp_error / gen_error / refused
        'detail' => mb_substr((string) $detail, 0, 200),
        'pid'    => (int) $pid,
        'mode'   => (string) $mode,            // rewrite | create
    ];
    @file_put_contents($file, json_encode($rec, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    // Yeni kitap (create) yazılamadıysa: boş sayfa açılmaz; eser katalogda bu yazarla
    // doğrulanıyorsa yazar sayfasındaki "Other Works" listesine eklenir.
    if ($mode === 'create' && in_array($reason, ['unknown', 'referee', 'wrong_subject', 'refused', 'gate_placeholder'], true)) {
        require_once __DIR__ . '/_other-works.php';
        @tls_add_other_work($book, $author);
    }
}

/* ── KAYNAK ARŞİVİ ───────────────────────────────────────────────────────
   Kaynak-temelli özet YAZILDIĞINDA, kitabın (thetelos postu) hangi kaynaktan/
   hangi LİNKTEN yazıldığını kalıcı kaydeder. İki yere:
   (1) POST META (_tls_source_url / _tls_source_name) → ileride tema "Download
       source" butonunu OTOMATİK ekleyebilsin (veri postta durur);
   (2) merkezi indeks (jobs/source-index.jsonl) → panelde liste + CSV/JSON.
   URL'siz (manuel yapıştırılan) metinlerde ham metin jobs/sources/{pid}.txt'e
   kaydedilir, url alanı 'local:sources/{pid}.txt' olur (kaybolmasın). */
function bw_source_archive($post_id, $book, $author, $name, $url, $chars, $wp_api, $ep, $auth, $manual_text = '') {
    $post_id = (int) $post_id;
    // URL'siz manuel metin → server'da sakla (kalıcı; deploy jobs/'u silmez).
    if ($url === '' && $manual_text !== '' && $post_id > 0) {
        $dir = dirname(__DIR__) . '/jobs/sources';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        @file_put_contents("$dir/{$post_id}.txt", $manual_text);
        $url = 'local:sources/' . $post_id . '.txt';
    }
    if ($url === '') return;   // kaydedilecek link yok
    // (1) Post meta — tema ileride doğrudan okur.
    if ($post_id > 0) {
        @bw_wp("$wp_api/$ep/$post_id", 'POST', ['meta' => ['_tls_source_url' => $url, '_tls_source_name' => (string) $name]], $auth, 30);
    }
    // (2) Merkezi indeks (kitap ↔ post ↔ kaynak).
    $rec = ['t' => time(), 'pid' => $post_id, 'book' => (string) $book, 'author' => (string) $author,
            'source' => (string) $name, 'url' => (string) $url, 'chars' => (int) $chars];
    @file_put_contents(dirname(__DIR__) . '/jobs/source-index.jsonl', json_encode($rec, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

/* ── KAYNAK KAYDINI GÜNCELLE (link'siz sonuçlar) ────────────────────────────
   Bir yazı Wikisource kaydıyla arşivdeyken YENİDEN yazılıp içeriği DEĞİŞTİYSE
   (bilgi metni / Claude / yer tutucu) ama yeni gerçek kaynak linki yoksa,
   arşivdeki ESKİ (Wikisource) kayıt bayat kalıyor ve "şüpheli" listesinde
   yanlış görünüyordu. Bu, post başına SON kaydı non-Wikisource yapar → düzelen
   yazı şüpheli listesinden düşer. (İçerik DEĞİŞMEYEN 'eski korundu'da çağrılmaz:
   orada eski Wikisource içeriği hâlâ yayında → haklı olarak şüpheli kalır.) */
function bw_source_mark($post_id, $book, $author, $source) {
    $post_id = (int) $post_id;
    if ($post_id <= 0) return;
    $rec = ['t' => time(), 'pid' => $post_id, 'book' => (string) $book, 'author' => (string) $author,
            'source' => (string) $source, 'url' => '', 'chars' => 0];
    @file_put_contents(dirname(__DIR__) . '/jobs/source-index.jsonl', json_encode($rec, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

/* ── YER-TUTUCU GÖVDE ────────────────────────────────────────────────────
   Model eseri güvenilir tanımıyorsa yazıyı YAYINDAN ALMAYIZ (link ölmesin,
   trafik/Google keşfi sürsün). Bunun yerine gövdeye nazik, dürüst bir
   yer-tutucu koyar, yayında bırakırız. Eski (muhtemelen uydurma) gövde de
   böylece temizlenmiş olur; eser sorunlu listeye düşer → sonra başka modelle
   gerçek içerik yazılır. */
function bw_placeholder_html($book, $author) {
    // KULLANICI İSTEĞİ: boş yer tutucu YOK. Yer tutucu koyan HER yol buradan geçer;
    // önce Claude/Haiku ile kısa, DÜRÜST yazar-bağlam notu denenir (ucuz). Ancak o da
    // olmazsa (anahtar yok / model boş) sabit metne düşülür. Böylece "biliyorsa yazsın,
    // bilmiyorsa gerçeği söylesin" kuralı TEK yerden tüm yollara uygulanır.
    // OpenRouter aktifse önce Qwen ile dürüst not (Claude parası yakma); değilse Claude/Haiku.
    require_once dirname(__DIR__) . '/or-config.php';
    // KULLANICI KURALI (2026-11-10): yer tutucu sayfada yazar hakkında kısa not OLABİLİR,
    // ama altına HER ZAMAN "hazırlanıyor" cümlesi eklenir → sayfa yer tutucu sayılır,
    // Google'dan gizlenir (noindex) ve site haritasına girmez.
    $note = '';
    if (function_exists('tls_or_active') && tls_or_active()) {
        $note = bw_or_author_note($book, $author, null);
    }
    if (trim($note) === '') $note = bw_ds_author_note($book, $author);   // EN UCUZ: DeepSeek (DeepSeek modunda Claude kapalı)
    if (trim($note) === '' && function_exists('bw_claude_author_note') && function_exists('tls_anthropic_ready') && tls_anthropic_ready()) {
        $note = bw_claude_author_note($book, $author, null);
    }
    $b = htmlspecialchars(trim((string) $book),   ENT_QUOTES, 'UTF-8');
    $a = htmlspecialchars(trim((string) $author), ENT_QUOTES, 'UTF-8');
    // Kısa, profesyonel, itirafsız. (Site İngilizce.) BU CÜMLE noindex işaretidir — değiştirme.
    $ph = "<p>A detailed overview of <strong>" . $b . "</strong>"
         . ($a !== '' ? " by " . $a : "")
         . " is being prepared and will be published here soon.</p>";
    if (trim($note) === '') return $ph;
    // Not varsa: biçimli HTML + işaret cümlesi GÖRÜNMEZ (HTML yorumu) → okuyucu model dili
    // görmez, ama yer tutucu tespiti (noindex, site haritası, PDF butonu) aynen çalışır.
    $html = function_exists('bw_md2html') ? bw_md2html(trim($note)) : trim($note);
    return $html . "\n<!-- tls-placeholder: " . strip_tags($ph) . " -->";
}


/* Yer tutucu sayfa için kısa YAZAR/ALAN yazısı — DeepSeek (ucuz, düşünmesiz).
   Kitabın içeriği uydurulmaz; yalnız yazar ve emin olunan bağlam. Model dili yok. */
function bw_ds_author_note($book, $author) {
    if (trim((string) $author) === '') return '';
    require_once __DIR__ . '/_proto.php';
    if (!function_exists('proto_ds') || !function_exists('proto_deepseek_reachable') || !proto_deepseek_reachable()) return '';
    $p = "You are a knowledgeable literary editor writing a short, FACTUAL piece in English for a book page.\n"
       . "Book: " . trim((string) $book) . "\nAuthor: " . trim((string) $author) . "\n\n"
       . "Write 2-3 natural paragraphs: who the author is and what their work is about, and ONLY if you are genuinely "
       . "confident, what this particular work deals with and where it sits in the author's output. Do NOT invent plot, "
       . "arguments, characters, quotations, chapter lists or dates. If you know nothing specific about this work, write "
       . "only about the author and their field.\n"
       . "NEVER write about sources, verification, identification, editions, or that more content is coming — no phrases "
       . "like 'could not be verified', 'appears to', 'is being prepared', 'not described here'. Plain, flowing prose like "
       . "a human editor; at most ONE short, specific heading (never 'About the Author', 'Context', 'Overview'). English "
       . "only. Never mention AI or yourself. If you do not know who this author is, reply exactly UNKNOWN.";
    $prev = $GLOBALS['ds_think'] ?? null; $GLOBALS['ds_think'] = false;
    $dg = '';
    $t = trim((string) proto_ds($p, 1500, null, 120, $dg, 'deepseek'));
    $GLOBALS['ds_think'] = $prev;
    if ($t === '' || stripos(substr($t, 0, 20), 'UNKNOWN') !== false) return '';
    if (function_exists('tls_strip_search_preamble')) $t = tls_strip_search_preamble($t);
    if (str_word_count(strip_tags($t)) < 60) return '';
    return $t;
}

/* ── DÜRÜST YEDEK: Claude eseri kesin tanıyamadığında boş yer tutucu yerine
   yazar/bağlam hakkında OLGUSAL bir not yazar (uydurma YOK). Kullanıcı isteği:
   "yer tutucu yerine açıklama yapsın, gerçeği söylesin." Spesifik eser teyit
   edilemedi → o eserin olay/argüman/tarih ayrıntısı UYDURULMAZ; yalnız yazarın
   bilinen kimliği, eserinin karakteri ve (çözülebiliyorsa) bu başlığın hangi
   esere karşılık geldiği dürüstçe yazılır. Başarısızsa '' (o zaman yer tutucu). */
function bw_claude_author_note($book, $author, $hb = null) {
    require_once __DIR__ . '/_anthropic.php';
    if (!tls_anthropic_ready()) return '';
    $who = trim((string) $book) . (trim((string) $author) !== '' ? ' by ' . trim((string) $author) : '');
    $sys = 'You are a knowledgeable literary editor writing a short, FACTUAL piece in English for a book page. '
         . 'Write 2-3 natural paragraphs: who the author is and what their work is about, and — ONLY if you are '
         . 'genuinely confident — what this particular work deals with and where it sits in the author\'s output. '
         . 'Do NOT invent plot, arguments, characters, quotations, chapter lists or dates. If you know nothing '
         . 'specific about this work, write only about the author and their field. '
         . 'NEVER write about sources, verification, editions you could not confirm, identification, or that more '
         . 'content is coming — no phrases like "could not be verified", "appears to", "is being prepared", '
         . '"not described here". Write like a human editor: plain, flowing prose; at most ONE short heading that '
         . 'is specific (never "About the Author", "Context", "Identification", "Overview"). English only. Never '
         . 'mention AI, yourself, or the word "I".';
    $usr = "Title: " . trim((string) $book) . "\nAuthor: " . trim((string) $author) . "\n\n"
         . "Write the factual note about $who as instructed — real, confident context only, no invented specifics.";
    // MALİYET: bu yalnız kısa, dürüst bir yazar/bağlam notu (spesifik kitap teyit
    // edilemedi) → ucuz model (Haiku) yeter. Böylece "yer tutucu yerine açıklama"
    // neredeyse bedava olur. (Ana içerik zaten Sonnet→Opus'ta yazıldı; buraya
    // yalnız hiç tanınamayan az sayıda kitap düşer.)
    $r = tls_claude($sys, $usr, [
        'model'       => tls_claude_fast_model(),
        'max_tokens'  => 900,
        'temperature' => 0.2,
        'timeout'     => 120,
        'on_beat'     => is_callable($hb) ? $hb : null,
    ]);
    if (empty($r['ok'])) return '';
    $md = trim((string) ($r['text'] ?? ''));
    if ($md === '' || strncmp($md, 'UNKNOWN', 7) === 0) return '';
    return bw_clean_content($md);
}

/* ── SON ÇARE: Claude'un kendi bilgisinden tanıtım metni ────────────────────
   Ne tam metin ne Wikipedia bulunduğunda, yer tutucu koymadan ÖNCE çağrılır.
   Claude eseri GÜVENİLİR biliyorsa olgusal bir tanıtım döner; bilmiyorsa ''.
   UYDURMA YOK: model emin değilse UNKNOWN der, biz de boş döneriz.
   MODEL: KALİTELİ (Sonnet) — Haiku obscure eserleri "bilmiyorum" (UNKNOWN)
   diyordu, oysa Sonnet çoğunu biliyor; son çare az sayıda kitapta çalıştığı
   için maliyet sınırlı, kazanç büyük. config'de ANTHROPIC_QUALITY_MODEL ile
   değiştirilebilir.
   $why (by-ref): neden boş döndüğünü GÖRÜNÜR yapar (anahtar yok / UNKNOWN / hata)
   @return string  HTML içerik (bulundu) ya da '' (bilmiyor/kapalı/hata). */
/* Çıktı İngilizce mi? İngilizceye ÇOK özgü stopword oranına bakar (bu kelimeler
   İspanyolca/Fransızca/Almanca vb.'de yok/çok az). Düşük oran → yabancı dil. */
function bw_looks_english($text) {
    $raw   = strip_tags((string) $text);
    $chars = mb_strlen($raw, 'UTF-8');
    if ($chars < 200) return true;             // çok kısa (placeholder vb.) → karışma
    $t   = ' ' . mb_strtolower($raw, 'UTF-8') . ' ';
    $tot = str_word_count($t);
    // Boşluksuz betik (Çince/Japonca/Arapça…): uzun metinde kelime sayısı çok
    // düşükse İngilizce değildir (İngilizce ~kelime/6 karakter).
    if ($tot < $chars / 30) return false;
    $en = 0;
    foreach (['the','and','of','to','is','was','that','this','with','for','which','their','would','there','been','have','are','from','were','its','into','than','such','about','these','those','through','while'] as $w) {
        $en += preg_match_all('/\b' . $w . '\b/u', $t);
    }
    return ($en / max(1, $tot)) >= 0.045;
}

/* Yabancı dildeki Markdown özeti sadık biçimde İngilizce'ye çevir (yapı korunur).
   Nadir bir güvenlik ağı → ucuz (Haiku) model yeter. Başarısızsa '' döner. */
function bw_translate_to_english($md, $hb = null) {
    require_once __DIR__ . '/_anthropic.php';
    if (!tls_anthropic_ready()) return '';
    $sys = 'You are a professional translator. Translate the user\'s Markdown document into natural, fluent English. Preserve ALL Markdown structure exactly (## / ### headings, lists, emphasis, blockquotes) and translate every heading and sentence. Do NOT summarize, add, remove, or comment. Any part already in English stays as is. Output ONLY the translated Markdown, nothing else.';
    $r = tls_claude($sys, (string) $md, [
        'model'       => tls_claude_fast_model(),
        'max_tokens'  => min(16000, max(2000, (int) round(str_word_count(strip_tags((string) $md)) * 2.2))),
        'temperature' => 0.1,
        'timeout'     => 240,
        'cache'       => true,
        'on_beat'     => is_callable($hb) ? $hb : null,
    ]);
    return !empty($r['ok']) ? trim((string) $r['text']) : '';
}

function bw_claude_last_resort($book, $author, $batch_file, $idx, &$why = '', $target_words = 0, $use_batch = false, $lean = false) {
    $GLOBALS['bw_model_engine'] = 'claude';   // sonuç ekranında 'kim yazdı' için
    require_once __DIR__ . '/_anthropic.php';
    if (!tls_anthropic_ready()) { $why = 'Claude anahtarı config.php\'de yok'; return ''; }
    $hb = function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); };

    /* Claude bilgi-denetimi: saf hafıza içeriğinde KAYNAK YOK → trust_source=false.
       Claude eseri güvenle doğrulayamaz/yanlış bulursa content'i BLOK'lar ('' döner →
       çağıran yer tutucuya düşer). Düzeltirse düzeltilmiş hali döner. Denetim kapalıysa
       ya da API yoksa içerik olduğu gibi geçer (daha kötü yapma). */
    $acc_fix = function ($md) use ($book, $author, $hb, &$why, $lean) {
        $md = (string) $md;
        if (trim($md) === '') return $md;
        if ($lean || empty(tv_settings()['claude_accuracy'])) return $md;   // lean: Claude kendi metnini tekrar denetlemez
        $acc = tls_claude_accuracy($book, $author, $md, ['trust_source' => false, 'on_beat' => $hb]
            + (!empty($GLOBALS['bw_claude_lean']) ? ['model' => tls_claude_fast_model()] : []));   // Haiku seçiliyse denetim de Haiku
        $hb();
        if (empty($acc['ok'])) return $md;                       // denetim yapılamadı → koru
        if (($acc['action'] ?? '') === 'block') { $why = 'Claude bilgi-denetimi: eser güvenle doğrulanamadı → yer tutucu'; return ''; }
        if (($acc['action'] ?? '') === 'fixed' && trim((string) $acc['text']) !== '') return $acc['text'];
        return $md;
    };

    // İDEAL UZUNLUK: Claude içerikleri fazla kısa çıkıyordu. Kaynaksız yazıda
    // hedefi makul bir banda çek — eseri iyi biliyorsa DOLU bir ansiklopedi
    // girdisi (~alt-sınır 0.7×hedef) yazsın, ama TAVANI da abartma. Batch'in
    // kaynak-özet hedefi çok küçük/çok büyük olabilir; burada 1000–1600'e sıkıştır.
    // (Uydurma YOK: az biliyorsa yine kısa/UNKNOWN kalır — bu yalnız TAVAN/taban.)
    // Claude içeriği artık batch'te SEÇİLEN kelime hedefine kadar uzayabilir:
    // eseri İYİ biliyorsa (ör. tanınmış romanlar) dolu bir özet yazsın. Prompt
    // "yalnız gerçekten bildiğin kadar" dediği için az bilinen eser yine kısa/
    // UNKNOWN kalır — yani bu yalnız TAVANI açar, uydurmayı değil.
    $ideal = ((int) $target_words > 0) ? max(1200, min(6000, (int) $target_words)) : 1500;

    /* ── ÖNCE WEB ARAMASI (grounded) ─────────────────────────────────────
       Yerel kaynak yetmedi; HAFIZADAN yazmadan ÖNCE Claude'u web_search
       aracıyla çağır → canlı kaynaktan doğru içerik (chat'teki doğru sonucun
       sebebi buydu). Aynı-isimli yazar/eser karışmasını da arama çözer. Bulursa
       accuracy denetiminden (web-grounded → trust_source=true) geçirip döndür.
       Bulamazsa (UNKNOWN) ve accuracy-first açıksa hafızadan ungrounded YAZMA →
       doğrudan yer tutucuya düş. */
    if (!$lean && empty($GLOBALS['bw_claude_lean']) && !empty(tv_settings()['claude_websearch'])) {   // lean/Haiku: web araması YOK (senkron, tam fiyat + arama ücreti)
        $rw = tls_claude_web_overview($book, $author, ['target_words' => $ideal, 'timeout' => 300, 'on_beat' => $hb]);
        $hb();
        if (!empty($rw['ok']) && trim((string) ($rw['md'] ?? '')) !== '') {
            $why = '';
            $c = bw_clean_content($rw['md']);
            if (!$lean && !empty(tv_settings()['claude_accuracy'])) {
                $acc = tls_claude_accuracy($book, $author, $c, ['trust_source' => true, 'on_beat' => $hb]);
                if (!empty($acc['ok']) && ($acc['action'] ?? '') === 'block') { $why = 'web içeriği farklı kişi/eser (yanlış) → yer tutucu'; return ''; }
                if (!empty($acc['ok']) && ($acc['action'] ?? '') === 'fixed' && trim((string) $acc['text']) !== '') $c = $acc['text'];
            }
            return $c;
        }
        if (!empty(tv_settings()['accuracy_first'])) {
            $why = 'web araması dahil kaynak bulunamadı (accuracy-first: hafızadan yazma kapalı)';
            return '';
        }
    }

    // MALİYET: Eskiden Opus + ADAPTIF DÜŞÜNME kullanılıyordu. Düşünme, GÖRÜNMEZ
    // ama FATURAYA yansıyan büyük "reasoning" token'ı yakıyor → çıktı kısa olsa
    // bile pahalı (kullanıcının "kısa ama 26$" şikâyetinin sebebi buydu). Üstelik
    // Claude-önce sıralamasıyla kaynağı olmayan HER kitapta çalışıyordu. Artık
    // SONNET + DÜŞÜNMESİZ tek çağrı: ~kat kat ucuz, kalite büyük ölçüde korunur.
    // (Opus'un bildiği bazı nadir eserleri Sonnet bilmezse UNKNOWN → bilgi/yer
    // tutucuya düşer; istenirse ANTHROPIC_BEST_MODEL ile Opus geri açılabilir.)
    $model = defined('ANTHROPIC_LASTRESORT_MODEL') ? ANTHROPIC_LASTRESORT_MODEL : tls_claude_quality_model();
    if ($lean || !empty($GLOBALS['bw_claude_lean'])) $model = tls_claude_fast_model();   // Haiku seçimi son çarede de geçerli   // DeepSeek modundaki devir: Haiku (~3 kat ucuz)
    $r = tls_claude_overview($book, $author, [
        'model'        => $model,
        'target_words' => $ideal,
        'timeout'      => 240,
        'on_beat'      => $hb,
        // KULLANICI SEÇİMİNE UY: "Anthropic Batch" seçtiyse batch API (yavaş, −%50);
        // düz "Anthropic" seçtiyse GERÇEK-ZAMANLI (hızlı, tam fiyat). Eskiden hep
        // batch'ti → düz Anthropic'te bile her kitap dakikalarca batch API'de
        // bekliyordu. Artık seçime saygı: hız isteyen düz Anthropic seçer.
        'batch'        => $use_batch,
    ]);
    if (!empty($r['ok']) && trim((string) ($r['md'] ?? '')) !== '') { $why = ''; return $acc_fix(bw_clean_content($r['md'])); }

    // Sonnet "UNKNOWN" derse eseri gerçekten kimse bilmiyor demek DEĞİL — Opus
    // gibi daha güçlü bir model niş eserleri bilebiliyor. Bu yüzden UNKNOWN'da
    // O KİTAP İÇİN bir kez Opus'a YÜKSELT (yine batch −%50, düşünmesiz → ucuz;
    // yalnız Sonnet'in bilmediği azınlıkta çalışır). Böylece "Claude biliyor ama
    // yer tutucu koydu" durumu ortadan kalkar.
    if (!empty($r['unknown'])) {
        $best = !empty($GLOBALS['bw_claude_lean']) ? '' : (defined('ANTHROPIC_BEST_MODEL') ? ANTHROPIC_BEST_MODEL : 'claude-opus-4-8');   // Haiku seçiliyse Opus'a yükselme YOK (maliyet)
        if ($best && $best !== $model) {
            $hb();
            $r2 = tls_claude_overview($book, $author, [
                'model' => $best, 'target_words' => $ideal, 'timeout' => 300, 'on_beat' => $hb, 'batch' => $use_batch,
            ]);
            if (!empty($r2['ok']) && empty($r2['unknown']) && trim((string) ($r2['md'] ?? '')) !== '') {
                $why = ''; return $acc_fix(bw_clean_content($r2['md']));
            }
        }
        // Sonnet + Opus da eseri tanıyamadı → BOŞ yer tutucu yerine DÜRÜST yazar/
        // bağlam notu yaz (kullanıcı isteği). Uydurma yok; sadece bilinen bağlam.
        $note = '';   // yazar/bağlam notu kapalı (kullanıcı kuralı) → çağıran Bilgi Metni / yer tutucuya düşer
        if ($note !== '') { $why = 'Eser kesin tanınamadı → yazar/bağlam notu yazıldı (yer tutucu yerine)'; return $note; }
        $why = 'Claude bu eseri kesin bilmediğini bildirdi (UNKNOWN)'; return '';
    }

    $why = 'Claude hata/boş: ' . mb_substr((string) ($r['error'] ?? 'bilinmiyor'), 0, 80);
    return '';
}

/* ── OpenRouter (Qwen) SON ÇARE: kendi bilgisinden uzun özet ─────────────────
   OpenRouter aktifse Claude yerine BU kullanılır → yedekte de Claude parası
   yakılmaz. Model eseri bilmiyorsa "UNKNOWN" der, biz boş döneriz (uydurma yok). */
/* ── KATALOG GERÇEKLERİ (grounding) ─────────────────────────────────────────
   Open Library'den DOĞRULANMIŞ künye çeker: gerçek başlık, YAZAR LİSTESİ, yıl,
   konular. Model ezberden "emin ama yanlış" yazmasın diye kaynaksız üretime
   bu gerçekler dayatılır. Antoloji/derleme ve yanlış-atıf (verilen yazar katalog
   yazarları arasında yoksa) işaretlenir → model künyeyi düzeltir. */
function bw_catalog_facts($book, $author) {
    $q = function ($bk, $au) {
        $url = 'https://openlibrary.org/search.json?limit=3&fields=title,author_name,first_publish_year,subject'
             . '&title=' . rawurlencode((string) $bk) . ($au ? '&author=' . rawurlencode((string) $au) : '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: thetelos.org/1.0 (verify)']]);
        $r = curl_exec($ch); $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($c !== 200 || !$r) return null;
        $j = json_decode($r, true); return $j['docs'][0] ?? false;
    };
    $d = $q($book, $author);
    $mismatch = false;
    if ($d === false && $author) { $d = $q($book, ''); if ($d) $mismatch = true; }  // yazarla bulunamadı → yanlış atıf olabilir
    if (!$d) return ['ok' => false];
    $authors  = array_slice(array_values(array_filter((array) ($d['author_name'] ?? []))), 0, 6);
    $subjects = array_slice(array_values(array_filter((array) ($d['subject'] ?? []))), 0, 12);
    $year     = isset($d['first_publish_year']) ? (int) $d['first_publish_year'] : null;
    $title    = (string) ($d['title'] ?? '');
    $blob     = mb_strtolower($title . ' ' . implode(' ', $subjects));
    $anthology = (bool) preg_match('/antholog|collection\b|collected|reader\b|essays|readings|selected works|omnibus|various authors/i', $blob);
    // Anı/otobiyografi/günlük/mektup: model bunlarda kitabın kapsadığı dönemi bırakıp
    // yazarın SONRAKİ hayatını (Wikipedia biyografisi) dolduruyor. Ayrı işaretle.
    $memoir = (bool) preg_match('/autobiograph|memoir|diary|diaries|journal|letters|correspondence|reminiscence/i', $blob);
    if ($author && $authors && !$mismatch) {
        $hit = false;
        foreach ($authors as $a) { if (mb_stripos($a, $author) !== false || mb_stripos($author, $a) !== false) { $hit = true; break; } }
        $mismatch = !$hit;
    }
    $facts = "Verified catalog title: {$title}\n"
        . 'Catalogued author(s)/editor(s): ' . (implode('; ', $authors) ?: '—') . "\n"
        . ($year ? "First published: {$year}\n" : '')
        . ($subjects ? 'Subjects: ' . implode(', ', $subjects) . "\n" : '');
    return ['ok' => true, 'facts' => $facts, 'authors' => $authors, 'subjects' => $subjects,
            'year' => $year, 'title' => $title, 'anthology' => $anthology, 'memoir' => $memoir, 'mismatch' => $mismatch];
}

function bw_or_overview($book, $author, $target_words = 0, $beat = null, &$why = '') {
    require_once dirname(__DIR__) . '/or-config.php';
    $GLOBALS['bw_model_engine'] = tls_or_active() ? 'qwen' : 'deepseek';   // sonuç ekranında 'kim yazdı' için
    require_once __DIR__ . '/_proto.php';   // proto_openrouter() / proto_ds() burada
    // MOTOR SEÇİMİ: OpenRouter (Qwen) aktifse onu; değilse DOĞRUDAN DeepSeek kullan.
    // Böylece "model KENDİ bilgisinden yazar; bilmiyorsa UNKNOWN" adımı DeepSeek ile
    // de çalışır → DeepSeek'in bildiği kitapları UCUZA yazar, Claude parasını korur.
    // Her iki motorda da aynı korumalar: doğrulanmış katalog künyesi (grounding),
    // UNKNOWN öz-reddi, biyografi-taşması engeli, uydurma yasağı.
    $use_or = tls_or_active();
    $eng    = $use_or ? 'Qwen' : 'DeepSeek';
    if (!$use_or && !proto_deepseek_reachable()) { $why = 'DeepSeek erişilemez'; return ''; }
    $gen = function ($p, $mx, &$dg) use ($use_or, $beat) {
        return $use_or ? proto_openrouter($p, $mx, $dg) : proto_ds($p, $mx, $beat, 280, $dg, 'deepseek');
    };
    $ideal = ((int) $target_words > 0) ? max(1200, min(6000, (int) $target_words)) : 1500;
    $who   = trim((string) $book) . (trim((string) $author) !== '' ? ' by ' . trim((string) $author) : '');

    // CANLI WEB ARAMASI (:online): modele "birçok güvenilir kaynağa git, oradan yaz" talimatı.
    $web = '';
    if (tls_or_is_online()) {
        $web = "\n\nYou have LIVE WEB ACCESS. Before writing, SEARCH the web and gather what RELIABLE sources actually say "
            . "about THIS SPECIFIC book — the publisher's page, Wikipedia, reputable encyclopedias, academic/library "
            . "catalogs and serious reviews. If you cannot find the book's real full text, still collect solid general "
            . "information ABOUT the book from these trustworthy sources and write from THAT. Do NOT rely on memory alone, "
            . "and do NOT fill gaps with guesses. If, even after searching, you cannot verify what THIS book contains, reply UNKNOWN.";
    }

    // WEB KAYNAKLARI (DeepSeek Search): adı + yazarı birebir eşleşen sayfalar.
    // Varsa model hafızasından değil ÖNCE bunlardan yazar.
    require_once __DIR__ . '/_dsweb.php';
    $wsrc = tls_ds_web_sources($book, $author);
    if (!empty($wsrc['count'])) {
        $web .= "\n\n=== WEB SOURCES (each verified to name this exact title and author) ===\n"
            . "Base the overview on these sources first; add from your own knowledge only what you are certain of. "
            . "If a source turns out to be about a different work, ignore it.\n\n" . $wsrc['text']
            . "\n=== END WEB SOURCES ===";
    }

    // GROUNDING: doğrulanmış katalog künyesini çek ve prompt'a DAYAT.
    $cf = bw_catalog_facts($book, $author);
    if (is_callable($beat)) $beat();

    // ANI/OTOBİYOGRAFİ/GÜNLÜK/MEKTUP: serbest overview'da model kaçınılmaz olarak
    // yazarın ünlü hayat hikâyesini (Wikipedia biyografisi) dolduruyor — prompt
    // kuralları bunu durduramadı. Bu türleri REDDET → çağıran taraf DİSİPLİNLİ
    // Bilgi Metni yoluna (tls_info_generate: "yazar değil kitap, biyografi yazma")
    // düşer. Böylece biyografi taşması yapısal olarak engellenir.
    if (!empty($cf['ok']) && !empty($cf['memoir'])) {
        $why = 'anı/otobiyografi → disiplinli Bilgi Metni yoluna yönlendirildi (biyografi taşmasını önlemek için)';
        return '';
    }

    $ground = ''; $warn = '';
    if (!empty($cf['ok'])) {
        $ground = "\n\n=== VERIFIED CATALOG FACTS (from Open Library) ===\n" . $cf['facts']
            . "You MUST respect these facts. If the author I gave you is NOT among the catalogued "
            . "author(s)/editor(s), the attribution is likely wrong — trust the catalog, not my label.\n"
            . "=== END CATALOG FACTS ===";
        if (!empty($cf['memoir'])) {
            $warn = "\nIMPORTANT: This is a MEMOIR / autobiography / diary / letters. Describe ONLY the life period and "
                . "events the BOOK ITSELF narrates, and STOP where the book stops. Do NOT continue into the author's later "
                . "life, death, or posthumous fame just because you know it — if the book ends at a certain year, your "
                . "summary ends there too. Do NOT copy the author's encyclopedia biography.";
        } elseif (!empty($cf['anthology'])) {
            $warn = "\nIMPORTANT: This is an ANTHOLOGY / edited collection / multi-author volume. Do NOT present it "
                . "as a single-author work. Describe it as a collection: its editor/publisher and that it gathers "
                . "texts by MANY authors. Do not invent a single-author argument or plot.";
        } elseif (!empty($cf['mismatch'])) {
            $warn = "\nIMPORTANT: The author label I gave may be WRONG for this title (it does not match the catalogue). "
                . "Write about the ACTUAL work as catalogued; if you cannot reconcile the title with a work you truly "
                . "know, reply UNKNOWN rather than guessing.";
        }
    }

    $prompt = "You are a knowledgeable literary scholar writing a FACTUAL overview of a SPECIFIC BOOK in English.\n\n"
        . "CRITICAL RULES (follow exactly):\n"
        . "1. Summarize the ACTUAL CONTENTS OF THIS BOOK — what this specific work itself says and covers. Do NOT "
        . "write the author's life story. NEVER substitute the author's general biography for the book's contents.\n"
        . "2. Cover ONLY what the book itself contains, within its OWN time span. Do NOT write the author's later life, "
        . "death, legacy, canonization/beatification, adaptations, films, memorials, schools named after them, reception, "
        . "or publishing history. If the book ends at a certain point in the author's life, your summary ends there too — "
        . "never continue with famous later events just because you know them (that is the #1 mistake to avoid).\n"
        . "3. Do NOT invent a subtitle, chapter/section names, a structure, or the book's time span. If you don't know "
        . "the real structure, write flowing prose WITHOUT fabricated headings.\n"
        . "4. Do NOT state publication dates or publishing history in the body (e.g. 'first published in ...') — these are "
        . "often ambiguous (original vs. translation) and are stored separately. Do NOT state any other historical date "
        . "unless you are certain and it does not contradict the VERIFIED CATALOG FACTS below.\n"
        . "5. NEVER fabricate plot, characters, quotations, or specifics.\n"
        . "6. If you are not genuinely sure what THIS book actually contains (its real scope and content) — as opposed "
        . "to who the author is — reply with exactly the single word: UNKNOWN. A short honest note is far better than a "
        . "confident but wrong summary.\n"
        . "7. QUOTATIONS: use them very sparingly. At most ONE short quote, one or two sentences (max ~40 words), and only "
        . "if you are certain it is accurate. NEVER paste long block excerpts — no full letters, poems, speeches, or "
        . "multi-paragraph passages. Summarize in your own words instead.\n\n"
        . "If you DO know the book: write a Markdown article (## / ### headings only where you know real structure) that "
        . "is as thorough as your GENUINE knowledge of THIS BOOK supports, up to about {$ideal} words. Do NOT pad with "
        . "biography or invention to reach a length. English only. Never mention AI, yourself, or the word \"I\".\n"
        . proto_heading_rules() . "\n" . str_replace('grounded in the notes', 'grounded in what you truly know', proto_voice_rules())
        . $warn . $web . $ground . "\n\n"
        . "Work: " . trim((string) $book) . "\nAuthor (may be wrong): " . trim((string) $author) . "\n\n"
        . "Write the overview of the BOOK {$who} now, or reply UNKNOWN if you are not sure what the book itself contains.";
    $diag = '';
    $txt = $gen($prompt, min(8000, (int) round($ideal * 2.2)), $diag);
    if (is_callable($beat)) $beat();
    $txt = trim((string) $txt);
    if ($txt === '')                       { $why = $eng . ' boş: ' . $diag; return ''; }
    if (strncmp($txt, 'UNKNOWN', 7) === 0) { $why = $eng . ' bu eseri kesin bilmiyor (UNKNOWN)'; return ''; }

    // UZUNLUK: model kısa kestiyse (hedefin yarısından az) BİR kez devam ettir —
    // yalnız eseri bildiği için (UNKNOWN değil) uydurma riski düşük. Yeni bilgi
    // uydurmadan, mevcut metni sürdürüp derinleştirmesi istenir.
    $wc = str_word_count(strip_tags(bw_md2html($txt)));
    if ($wc < (int) ($ideal * 0.5)) {
        $cont_prompt = "Continue the following English Markdown overview of the BOOK {$who}. Add more depth ONLY on what "
            . "THIS BOOK actually contains (its themes, ideas, significance). Do NOT add the author's biography or events "
            . "outside the book's own scope. Do NOT invent structure, dates, quotations, or specifics. Do NOT repeat what "
            . "is already written. If you have nothing further you genuinely know, output nothing. Output ONLY the "
            . "continuation Markdown." . $ground . "\n\n=== TEXT SO FAR ===\n" . mb_substr($txt, -3000);
        $d2 = '';
        $more = trim((string) $gen($cont_prompt, min(8000, (int) round($ideal * 1.6)), $d2));
        if (is_callable($beat)) $beat();
        if ($more !== '' && strncmp($more, 'UNKNOWN', 7) !== 0) $txt .= "\n\n" . $more;
    }
    return bw_clean_content($txt);
}

/* OpenRouter (Qwen) ile kısa, dürüst yazar/bağlam notu (Claude Haiku muadili). */
function bw_or_author_note($book, $author, $beat = null) {
    require_once dirname(__DIR__) . '/or-config.php';
    require_once __DIR__ . '/_proto.php';   // proto_openrouter() burada tanımlı
    if (!tls_or_active()) return '';
    $who = trim((string) $book) . (trim((string) $author) !== '' ? ' by ' . trim((string) $author) : '');
    $prompt = "You are a literary editor writing a short, FACTUAL note in English. The exact edition/title given "
        . "could NOT be verified against a source. Do NOT fabricate the specific book's plot, argument, characters, "
        . "quotations, chapter list, or dates. Instead write 2-3 short paragraphs of context you are genuinely "
        . "confident about: who the author is, the themes and character of their work, and if you can reasonably "
        . "tell which of the author's works this corresponds to, state it carefully. Be honest and useful; never "
        . "invent specifics. Use Markdown with 1-2 short ## headings. English only. Never mention AI, yourself, or "
        . "the word \"I\".\n\nTitle: " . trim((string) $book) . "\nAuthor: " . trim((string) $author) . "\n\n"
        . "Write the factual note about {$who} — real, confident context only, no invented specifics.";
    $diag = '';
    $txt = trim((string) proto_openrouter($prompt, 1400, $diag));
    if (is_callable($beat)) $beat();
    if ($txt === '' || strncmp($txt, 'UNKNOWN', 7) === 0) return '';
    return bw_clean_content($txt);
}

/* SON ÇARE (uzun özet) DAĞITICI: kullanıcı Claude seçtiyse Claude; aksi halde
   OpenRouter aktifse Qwen — ve Qwen bilmezse Claude'a DÜŞMEZ (maliyet). */
function bw_overview_lastresort($book, $author, $batch_file, $idx, &$why = '', $target_words = 0, $use_batch = false, $api_provider = 'deepseek', $is_single = false) {
    require_once dirname(__DIR__) . '/or-config.php';
    require_once __DIR__ . '/_verify.php';
    // DOĞRULUK ÖNCE: hafızadan uzun özet YOK. AMA model CANLI WEB ARAMALI (:online)
    // ise yazım ezberden değil, canlı kaynak taramasına dayanır → buna izin ver
    // (grounded). Web aramalı değilse boş dön → kaynak-temelli Bilgi Metni'ne düşülür.
    // Claude WEB ARAMASI açıksa (grounded) accuracy-first erken-çıkışı yapma —
    // Claude son-çaresine ulaşsın, orada canlı kaynaktan yazsın.
    $cws_on = tls_anthropic_ready() && empty($GLOBALS['bw_claude_lean']) && !empty(tv_settings()['claude_websearch']);
    $hb = function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); };

    // 1) UCUZ MOTOR KENDİ bilgisinden yazar — OpenRouter/Qwen aktifse o, DEĞİLSE
    //    DOĞRUDAN DeepSeek. Kullanıcı Claude seçmediyse. Model eseri KESİN biliyorsa
    //    yazar (katalog-grounded, biyografi-taşması engelli); bilmiyorsa UNKNOWN → ''.
    //    Bu adım Claude'dan ÖNCE: DeepSeek'in bildiği kitapları UCUZA yazar, Claude
    //    yalnız DeepSeek de bilmediğinde devreye girer → maliyet düşer.
    if ($api_provider !== 'anthropic') {
        $t = bw_or_overview($book, $author, $target_words, $hb, $why);
        if ($t !== '') return $t;
        // model UNKNOWN/boş → TEKLİ üretimde Claude'a DEVRETME (kullanıcı kuralı).
        if ($is_single) { $why = $why ?: 'tekli: model bilmiyor, Claude devri kapalı'; return ''; }
        // Toplu: aşağıda Bilgi Metni / son çare Claude'a düşülür.
    }

    // 2) DOĞRULUK ÖNCE: web aramasız EK ezber özeti yok. Grounded Claude (web arama)
    //    açıksa erken çıkma — Claude son çaresine ulaşsın.
    if (!empty(tv_settings()['accuracy_first']) && !tls_or_is_online() && !$cws_on) {
        $why = $why ?: 'doğruluk-önce: web aramasız hafıza özeti kapalı → kaynak-temelli yola düş';
        return '';
    }

    // 3) TEKLİ + kullanıcı Claude seçmemiş → Claude'a hiç gitme.
    if ($is_single && $api_provider !== 'anthropic') { $why = $why ?: 'tekli: Claude devri kapalı'; return ''; }

    // 4) Son çare: Claude.
    return tls_anthropic_ready()
        ? bw_claude_last_resort($book, $author, $batch_file, $idx, $why, $target_words, $use_batch)
        : (($why = $why ?: 'Claude anahtarı yok') ? '' : '');
}

/* KISA NOT DAĞITICI: OpenRouter aktifse Qwen; değilse Claude (Haiku).
   TEKLİ + Claude seçilmemişse → Claude'a devretme (kullanıcı kuralı). */
function bw_author_note_any($book, $author, $beat = null, $api_provider = 'deepseek', $is_single = false) {
    return '';   // KULLANICI KURALI (2026-11-10): bilinmeyen kitap için yazar/bağlam notu YAYINLANMAZ → Bilgi Metni, o da yoksa yer tutucu (noindex)
    require_once dirname(__DIR__) . '/or-config.php';
    if ($api_provider !== 'anthropic' && tls_or_active()) {
        $n = bw_or_author_note($book, $author, $beat);
        if ($n !== '') return $n;
        if ($is_single) return '';
    }
    if ($is_single && $api_provider !== 'anthropic') return '';
    return bw_claude_author_note($book, $author, $beat);
}

/* ── BEKLEMELİ CLAUDE DEVRİ (Anthropic Batch API, asenkron) ─────────────────
   DeepSeek hiçbir yoldan yazamadığında: Haiku, aramasız, kendi bilgisinden.
   İstek Batch API'ye gönderilir (−%50), worker BEKLEMEZ. */
function bw_claude_queue($batch_file, $idx, $book, $author, $target_words, &$why = '') {
    require_once __DIR__ . '/_verify.php';   // tv_settings (kesin bilgi modu)
    require_once __DIR__ . '/_anthropic.php';
    $GLOBALS['tls_no_claude'] = false;
    $ok = false;
    if (tls_anthropic_ready()) {
        $ideal = ((int) $target_words > 0) ? max(1200, min(6000, (int) $target_words)) : 1500;
        // YALNIZ CLAUDE: kullanıcı kuralı — hep UZUN (~30 dk okuma). Paneldeki kelime ayarı
        // (varsayılan 3.500 → yalnız 2 parça) ne olursa olsun hedef 6.000 = 4 parça.
        if (!empty(tv_settings()['claude_only'])) $ideal = 6000;
        // ÇOK PARÇALI (eski parça sistemi): Claude tek cevapta ~1.800 kelimede durur → hedef
        // ~1.800'lük parçalara bölünür (en fazla 4). Parça 1 kitabın BAŞINI yazar; sonrakiler sırayla devam.
        $nparts = max(1, min(4, (int) ceil($ideal / 1800)));
        $pw     = (int) ceil($ideal / $nparts);
        $p = tls_claude_overview($book, $author, ['prompt_only' => true, 'target_words' => $pw,
                                                  'strict' => !empty(tv_settings()['strict_mode'])]);   // kesin bilgi modu
        if (!empty($p['prompt_only']) && $nparts >= 2) {
            $p['user'] .= "\n\n=== PART 1 of $nparts ===\nThis is PART 1 of $nparts of ONE continuous summary that follows "
                . "the book's OWN ORDER from beginning to end. Open with 2–4 sentences introducing the book, then cover "
                . "ONLY roughly the first 1/$nparts of the work in its own order (~$pw words). Do NOT write any conclusion "
                . "— the next parts continue from where you stop. End at a section boundary.";
            $p['max_tokens'] = min(16000, (int) round($pw * 2) + 1500);
        }
        // KİMLİK SATIRI (27.11.2026, Sextus/Pinker/Burckhardt olayı): listeler aynı eserin çeviri
        // baskılarını ("Kuskuculuk", "Esquisses pyrrhoniennes"), külliyat ciltlerini ("Opera",
        // "Oeuvres", "Briefe") ve BAŞKA yazarların kitaplarını ("Sidereus nuncius" → Galileo)
        // içeriyor. Claude yazmadan önce eserin gerçek kimliğini söyler; kod buna göre eler,
        // başlığı standart İngilizce ada çevirir ve çift kaydı bu adla yakalar.
        if (!empty($p['prompt_only'])) {
            $p['user'] .= "\n\n=== IDENTIFY THE WORK FIRST ===\nThe listing above may be a translated edition, a "
                . "catalogue entry, a volume of collected works, or even a book by someone else. If you know the book, "
                . "the VERY FIRST line of your reply must be exactly:\n"
                . "WORK: <the standard English title of the single original work this listing is> | TYPE: <single|collection|other_author>\n"
                . "TYPE rules: 'single' = one distinct work by $author (a translation or edition of ONE work is still "
                . "'single' — give that work's standard English title, e.g. a French or Turkish edition of the Outlines "
                . "of Pyrrhonism → WORK: Outlines of Pyrrhonism; a book of essays $author published as one book is also "
                . "'single'). 'collection' = complete/collected works, opera omnia, oeuvres, letters/correspondence "
                . "volumes, a numbered volume of an edition, or a selection/anthology of excerpts from several of "
                . "$author's works. 'other_author' = the main text was written by someone else ($author only edited, "
                . "translated, prefaced or annotated it, it is a study ABOUT $author, or it is by a different person with "
                . "a similar name). For 'collection' or 'other_author' write NOTHING after that line. For 'single' "
                . "continue on the next line with the summary. If you do not know the book, reply exactly UNKNOWN.";
        }
        if (!empty($p['prompt_only'])) {
            $cid = 'bk' . (int) $idx . '_' . substr(md5($book . microtime()), 0, 10);
            $sub = tls_claude_batch_submit([[
                'custom_id' => $cid, 'system' => $p['system'], 'user' => $p['user'],
                'model' => tls_claude_fast_model(),
                // DÜŞÜNEREK (adaptive): küçük model aceleyle "UNKNOWN" demesin, bildiğini hatırlasın.
                // Düşünme token'ı max_tokens'tan yer → +4000 pay. (Haiku 5.5: kuruş farkı.)
                'max_tokens' => (int) $p['max_tokens'] + 4000, 'thinking' => ['type' => 'adaptive'],
                'cache' => true,
            ]]);
            if (!empty($sub['ok']) && !empty($sub['id'])) {
                bw_update_book($batch_file, $idx, [
                    'status' => 'claude_wait', 'claude_bid' => $sub['id'], 'claude_cid' => $cid,
                    'claude_at' => time(), 'claude_tried' => 1, 'error' => 'Claude (beklemeli) yazıyor…',
                    'claude_target' => $ideal, 'claude_parts' => $nparts, 'claude_pw' => $pw, 'claude_part' => 1,
                    'claude_acc' => '',
                ]);
                bw_clear_hb($batch_file, $idx);
                $ok = true;
            } else {
                $why = 'Claude batch gönderilemedi: ' . ($sub['error'] ?? '?');
            }
        }
    } else {
        $why = 'Claude anahtarı yok';
    }
    $GLOBALS['tls_no_claude'] = true;
    return $ok;
}

/* ÇOK PARÇALI YAZIMIN SIRADAKİ PARÇASI (eski "2-3-4 parça" sistemi): Claude kitabın bir
   sonraki bölümünü KİTABIN KENDİ SIRASIYLA, önceki metnin kesintisiz devamı olarak yazar.
   Biten bölüm başlıkları ve metnin son kısmı verilir → tekrar ve kronoloji kayması olmaz.
   Kitap claude_wait'te kalır (tek tek kuralı). Gönderilemezse false → eldeki metin yayınlanır. */
function bw_claude_next_part($batch_file, $i, $bk, $acc, $k) {
    $n   = max(2, (int) ($bk['claude_parts'] ?? 2));
    $pw  = max(800, (int) ($bk['claude_pw'] ?? 1500));
    $book = (string) ($bk['book_title'] ?? ''); $author = (string) ($bk['author_name'] ?? '');
    preg_match_all('/^#{2,3}\s+(.+)$/m', $acc, $mh);
    $covered = ''; foreach (($mh[1] ?? []) as $h) $covered .= "  - " . trim($h) . "\n";
    $tail = mb_substr($acc, -900);
    $p = tls_claude_overview($book, $author, ['prompt_only' => true, 'target_words' => $pw, 'strict' => true]);
    $sys = (string) ($p['system'] ?? '');
    $final = ($k >= $n);
    $usr = "You are writing PART $k of $n of ONE continuous summary of the book \"$book\" by $author. The summary "
         . "follows the book's OWN ORDER from beginning to end; earlier parts already covered the opening of the book.\n"
         . "These sections are ALREADY WRITTEN — do NOT repeat, revisit or re-summarise them:\n" . ($covered ?: "  (opening sections)\n")
         . "RULES:\n"
         . "1. Continue SEAMLESSLY from where the text ends, with the NEXT part of the book in its own order"
         . ($final ? " and cover ALL of the remaining parts of the book through to its end." : " — roughly the next 1/$n of the work.") . "\n"
         . "2. About $pw words for this part. Do NOT write a new title or introduction.\n"
         . "3. Use a few natural, book-specific ## headings for the new sections (never 'Part N', 'Chapter N', 'Overview', "
         . "'Key Ideas', 'Conclusion', 'Legacy').\n"
         . ($final ? "4. End with the book's final substantive point — no summary paragraph, no closing moral.\n"
                   : "4. Do NOT write any conclusion — more parts follow.\n")
         . "5. Go into real DEPTH: the actual arguments, how they are built, concepts, examples, cases, evidence, "
         . "turning points. Write the full ~$pw words with real content you know about this part of the book — do not "
         . "stop short out of caution. Everything must be TRUE; never invent names, quotations, dates or details you "
         . "are unsure of. You have already established that you know this book: write this part in full.\n"
         . "6. Output ONLY the new continuation text.\n\n"
         . "The text so far ENDS here (continue right after it, do not repeat it):\n..." . $tail;
    $cid = 'bp' . (int) $i . 'k' . (int) $k . '_' . substr(md5($book . microtime()), 0, 10);
    $sub = tls_claude_batch_submit([[
        'custom_id' => $cid, 'system' => $sys, 'user' => $usr, 'model' => tls_claude_fast_model(),
        'max_tokens' => min(16000, (int) round($pw * 2) + 4000), 'thinking' => ['type' => 'adaptive'], 'cache' => true,
    ]]);
    if (empty($sub['ok']) || empty($sub['id'])) return false;
    bw_update_book($batch_file, $i, ['status' => 'claude_wait', 'claude_bid' => $sub['id'], 'claude_cid' => $cid,
        'claude_at' => time(), 'claude_part' => (int) $k, 'claude_acc' => $acc,
        'error' => "Claude yazıyor — parça $k/$n (şu ana kadar " . str_word_count($acc) . " kelime)…"]);
    return true;
}

/* Bekleyen Claude cevaplarını yokla (en fazla 2 dk'da bir). Biten: metinle
   'pending'e döner (bir sonraki turda yayınlanır). UNKNOWN/hata/26 saat: hata +
   yazarın Other Works listesi (bw_flag_problem create modunda ekler). */
function bw_claude_poll($batch_file) {
    require_once __DIR__ . '/_verify.php';   // tv_settings (kesin bilgi modu)
    $b = json_decode((string) @file_get_contents($batch_file), true);
    if (!is_array($b)) return;
    $wait = [];
    foreach ($b['books'] as $i => $bk) if (($bk['status'] ?? '') === 'claude_wait') $wait[$i] = $bk;
    if (!$wait) return;
    if (time() - (int) ($b['claude_poll_at'] ?? 0) < 120) return;
    $lk = bw_lock($batch_file); if (!$lk) return;
    $b = json_decode((string) @file_get_contents($batch_file), true);
    if (is_array($b)) { $b['claude_poll_at'] = time(); bw_write_atomic($batch_file, $b); }
    bw_unlock($lk);

    require_once __DIR__ . '/_anthropic.php';
    $GLOBALS['tls_no_claude'] = false;
    $by_bid = [];
    foreach ($wait as $i => $bk) $by_bid[(string) ($bk['claude_bid'] ?? '')][] = $i;
    foreach ($by_bid as $bid => $idxs) {
        $res = $bid !== '' ? tls_claude_batch_results($bid) : ['ok' => false, 'error' => 'batch id yok'];
        if (empty($res['ok']) && !empty($res['pending'])) {
            foreach ($idxs as $i) {
                if (time() - (int) ($wait[$i]['claude_at'] ?? time()) > 26 * 3600) bw_claude_fail($batch_file, $i, $wait[$i], 'Claude 26 saatte cevap vermedi');
            }
            continue;
        }
        foreach ($idxs as $i) {
            $one = $res['results'][(string) ($wait[$i]['claude_cid'] ?? '')] ?? null;
            $txt = trim((string) ($one['text'] ?? ''));
            // ÇOK PARÇALI YAZIM (eski parça sistemi, kronoloji korunur): kitap baştan sona
            // N parçada SIRAYLA yazılır; her parça bir öncekinin devamıdır. Parça 1 normal akıştan
            // geçer (UNKNOWN/kısa kontrolü aşağıda); sonraki parçalar biriktirilir.
            $nparts = (int) ($wait[$i]['claude_parts'] ?? 1);
            $kpart  = (int) ($wait[$i]['claude_part'] ?? 1);
            $acc    = trim((string) ($wait[$i]['claude_acc'] ?? ''));
            $okres  = !empty($res['ok']) && $one && !empty($one['ok']);
            if ($kpart >= 2) {
                // Bilip bilmediğine parça 1'de karar verildi → sonraki parçalarda "durma" yok:
                // her parça yazılır, N'e kadar devam edilir. (Yalnız teknik hata olursa eldeki metin yayınlanır.)
                $got = $okres && $txt !== '' && stripos($txt, 'NOTHING') !== 0 && strncmp($txt, 'UNKNOWN', 7) !== 0;
                if ($got) $acc .= "\n\n" . $txt;
                if ($kpart < $nparts && bw_claude_next_part($batch_file, $i, $wait[$i], $acc, $kpart + 1)) continue;
                bw_update_book($batch_file, $i, ['status' => 'pending', 'claude_md' => $acc, 'claude_acc' => '', 'error' => '']);
                continue;
            }
            // PARÇA 1 KİMLİK SATIRI: "WORK: … | TYPE: …" → külliyat/başka yazar elenir; çeviri
            // baskısı standart İngilizce ada çevrilir ve aynı listede o eser zaten varsa atlanır.
            if ($okres && $txt !== '') {
                $idr = bw_claude_identity($batch_file, $i, $wait[$i], $txt);
                if ($idr === null) continue;          // elendi (status skipped yazıldı)
                $txt = $idr;
                if (strncmp($txt, 'UNKNOWN', 7) === 0) $txt = 'UNKNOWN';
            }
            if ($okres && $nparts >= 2 && $txt !== '' && strncmp($txt, 'UNKNOWN', 7) !== 0 && str_word_count($txt) >= 150
                && bw_claude_next_part($batch_file, $i, $wait[$i], $txt, 2)) continue;
            if (empty($res['ok']) || !$one || empty($one['ok'])) {
                bw_claude_fail($batch_file, $i, $wait[$i], 'Claude batch hatası: ' . ($one['error'] ?? $res['error'] ?? '?'));
            } elseif ($txt === '' || strncmp($txt, 'UNKNOWN', 7) === 0) {
                bw_claude_fail($batch_file, $i, $wait[$i], 'Claude bu kitabı bilmiyor (UNKNOWN dedi)');
            } elseif (str_word_count($txt) < 150) {   // çok kısa → zayıf sayfa açılmaz
                bw_claude_fail($batch_file, $i, $wait[$i], 'Claude çok kısa yazdı (' . str_word_count($txt) . ' kelime) → zayıf sayfa açılmadı');
            } else {
                bw_update_book($batch_file, $i, ['status' => 'pending', 'claude_md' => $txt, 'error' => '']);
            }
        }
    }
    $GLOBALS['tls_no_claude'] = true;
}

/* Parça 1 cevabının başındaki kimlik satırını işler ("WORK: <İngilizce ad> | TYPE: single|collection|other_author").
   Dönüş: kimlik satırı çıkarılmış metin | null (kitap elendi, status 'skipped' yazıldı).
   single ise kitabın adı standart İngilizce ada çevrilir (sayfa bu adla açılır; yayın öncesi çift
   denetimi de bu adla yapılır) ve aynı listede aynı eser zaten işlenmişse hemen atlanır. */
function bw_claude_identity($batch_file, $i, array &$bk, $txt) {
    require_once __DIR__ . '/_dup-guard.php';
    $lines = preg_split('/\R/u', ltrim((string) $txt), 2);
    $first = trim(str_replace(['*', '`'], '', (string) ($lines[0] ?? '')));
    if (!preg_match('/^WORK:\s*(.+?)\s*\|\s*TYPE:\s*([a-z_\-]+)/i', $first, $m)) return $txt;   // satır yoksa eski davranış
    $rest = trim((string) ($lines[1] ?? ''));
    $work = trim(preg_replace('/^["“”\'‘’]+|["“”\'‘’.]+$/u', '', trim($m[1])));
    $type = strtolower(str_replace('-', '_', $m[2]));
    $orig = (string) ($bk['book_title'] ?? '');
    if ($type === 'collection') {
        bw_update_book($batch_file, $i, ['status' => 'skipped', 'claude_work' => $work, 'error' => 'Atlandı: külliyat / cilt / mektuplar / seçki — ayrı kitap değil (Claude: ' . mb_substr($work, 0, 80) . ')']);
        return null;
    }
    if ($type === 'other_author') {
        bw_update_book($batch_file, $i, ['status' => 'skipped', 'claude_work' => $work, 'error' => 'Atlandı: bu yazarın eseri değil (başkasının kitabı / hakkında yazılmış / editörlük) — Claude: ' . mb_substr($work, 0, 80)]);
        return null;
    }
    if ($work === '' || mb_strlen($work) > 200) return $rest;
    // Aynı listede bu eser zaten işlendi mi? (çeviri baskıları burada yakalanır)
    $b = json_decode((string) @file_get_contents($batch_file), true);
    $kw = dg_key($work);
    foreach ((is_array($b) ? ($b['books'] ?? []) : []) as $bi => $bb) {
        if ($bi === $i || !empty($bb['duplicate'])) continue;
        $bst = $bb['status'] ?? '';
        $live = in_array($bst, ['claude_wait', 'processing', 'done'], true) || ($bst === 'pending' && trim((string) ($bb['claude_md'] ?? '')) !== '');
        if (!$live) continue;
        foreach (array_filter([(string) ($bb['claude_work'] ?? ''), (string) ($bb['book_title'] ?? '')]) as $ot) {
            if (dg_key($ot) === $kw || dg_same_by_rules($work, $ot)) {
                bw_update_book($batch_file, $i, ['status' => 'skipped', 'duplicate' => 1, 'claude_work' => $work,
                    'error' => 'Atlandı: listede aynı eser zaten var → ' . ($bi + 1) . '. satır “' . mb_substr($ot, 0, 100) . '” (Claude: bu “' . mb_substr($work, 0, 80) . '”)']);
                return null;
            }
        }
    }
    $upd = ['claude_work' => $work];
    if ($kw !== dg_key($orig)) { $upd['book_title'] = $work; $upd['orig_title'] = $orig; $bk['book_title'] = $work; }
    bw_update_book($batch_file, $i, $upd);
    return $rest;
}

function bw_claude_fail($batch_file, $i, $bk, $reason) {
    require_once __DIR__ . '/_verify.php';   // tv_settings (kesin bilgi modu)
    $book = (string) ($bk['book_title'] ?? ''); $author = (string) ($bk['author_name'] ?? '');
    $b = json_decode((string) @file_get_contents($batch_file), true);
    $rw = is_array($b) && !empty($b['rewrite']) && $b['rewrite'] !== '0';
    // create: Other Works listesine eklenir; rewrite: mevcut yazıya dokunulmaz.
    bw_flag_problem($book, $author, '', '', 'unknown', $reason, 0, $rw ? 'rewrite' : 'create');
    // KESİN BİLGİ MODU: Claude kesin bilmiyorsa kitap ATLANIR — Bilgi Metni / yer tutucu yok.
    if (!empty(tv_settings()['strict_mode'])) {
        bw_update_book($batch_file, $i, ['status' => 'skipped', 'claude_unknown' => 1, 'error' => $reason . ' → atlandı (kesin bilgi modu: sayfa açılmadı)']);
        return;
    }
    // KULLANICI SIRASI (2026-11-10): Claude da yazamadı → kitap yeniden sıraya girer ve bu kez
    // tam metin / DeepSeek hafıza adımları ATLANIR; DeepSeek internet araması ile kısa Bilgi
    // Metni denenir, o da olmazsa yer tutucu (noindex) açılır.
    bw_update_book($batch_file, $i, ['status' => 'pending', 'claude_unknown' => 1, 'error' => $reason . ' → internetten kısa bilgi deneniyor']);
}

/* Hafızadan yazılan özetin yöntem etiketi: kim yazdı? (claude / model-deepseek / model-qwen) */
function bw_model_method() {
    $e = (string) ($GLOBALS['bw_model_engine'] ?? '');
    return $e === 'claude' ? 'claude' : ('model-' . ($e !== '' ? $e : 'deepseek'));
}

/* Aktif ucuz motorun adı (kullanıcıya doğru mesaj için: "Qwen" / "Claude"). */
function bw_engine_name($api_provider = 'deepseek') {
    require_once dirname(__DIR__) . '/or-config.php';
    if ($api_provider === 'anthropic') return 'Claude';
    return tls_or_active() ? 'OpenRouter (Qwen)' : 'Claude';
}

/* ── MEKANİK KUSUR TARAMASI (BEDAVA) ────────────────────────────────────────
   Bir HTML gövdede yayına ASLA çıkmaması gereken makine-artığı kusurları arar:
   üretim reddi, prompt/şablon dökümü, parça işareti, DÜZENEK ETİKETİ (LOCATE/
   PRESENT/CLARIFY — kullanıcının bulduğu tam bu), bölüm tekrarı, meta-konuşma,
   kesik cümle, öksüz başlık. Hem YENİ hem ESKİ gövdeye uygulanır.
   NEDEN KRİTİK: "eski korundu" kararı eskiden ESKİ gövdeyi HİÇ denetlemeden
   yayında tutuyordu — oysa eski gövde çoğu zaman tam da temizlemeye çalıştığımız
   uydurma/scaffold'lu eski nesil içerikti. Artık eski gövde de bu kapıdan geçmek
   zorunda; geçemezse korunmaz, yer tutucu konur.
   @return array kusur açıklamaları (boşsa mekanik olarak temiz). */
function bw_mech_flaws($html) {
    require_once __DIR__ . '/_checks.php';
    $html = (string) $html;
    if (trim($html) === '') return [];
    $r = [];
    if (ca_check_refusal($html))       $r[] = 'üretim reddi';
    if (ca_check_prompt_dump($html))   $r[] = 'prompt şablonu';
    if (($s = ca_check_part_markers($html)) !== '')  $r[] = 'parça işareti (' . mb_substr($s, 0, 30) . ')';
    if (function_exists('ca_check_prompt_leak')   && ca_check_prompt_leak($html))   $r[] = 'prompt talimatı';
    if (function_exists('ca_check_scaffold_leak') && ($s = ca_check_scaffold_leak($html)) !== '') $r[] = 'düzenek etiketi (LOCATE/PRESENT/CLARIFY: ' . mb_substr($s, 0, 40) . ')';
    if (function_exists('ca_check_dup_chapters')  && ($s = ca_check_dup_chapters($html)) !== '')  $r[] = 'bölüm tekrarı (' . $s . ')';
    if (ca_check_meta_talk($html))     $r[] = 'meta-konuşma';
    if (ca_check_truncated($html))     $r[] = 'cümle ortasında kesik';
    if (ca_check_orphan_heading($html))$r[] = 'öksüz başlık';
    return $r;
}

/* ── Başlık kök eşleştirme (JS titleTokens/titlesSame ile aynı mantık) ── */
function bw_title_tokens($s) {
    static $stop = null;
    if ($stop === null) {
        $stop = array_flip(explode(' ',
            'against those attack book books gospel epistle epistles letter letters saint part parts four '
          . 'commentary commentaries exposition expositions expositio commentaria commentarium '
          . 'compendium treatise office feast officium rule introduction '
          . 'sentencia sententia sentencie super libri liber librum libros '
          . 'quaestiones quaestio questiones questio disputatae disputata disputatio quaestione '
          . 'questions question disputed disputation '
          . 'litteram litera evangelium evangelii evangelio epistola epistolas epistolam festo '
          . 'aristotle aristotles aristotelis'));
    }
    $s = mb_strtolower($s, 'UTF-8');
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    if ($t !== false && $t !== '') $s = $t;
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
    $out = [];
    foreach (explode(' ', $s) as $w) {
        if (strlen($w) >= 4 && !isset($stop[$w])) $out[] = $w;
    }
    return $out;
}
function bw_tok_match($a, $b) {
    if ($a === $b) return true;
    $n = min(strlen($a), strlen($b));
    if ($n < 5) return false;
    $k = 0; while ($k < $n && $a[$k] === $b[$k]) $k++;
    return $k >= 5;
}
function bw_titles_same($ta, $tb) {
    if (!$ta || !$tb) return false;
    $small = count($ta) <= count($tb) ? $ta : $tb;
    $big   = count($ta) <= count($tb) ? $tb : $ta;
    $m = 0;
    foreach ($small as $x) { foreach ($big as $y) { if (bw_tok_match($x, $y)) { $m++; break; } } }
    $min = count($small);
    return $m >= 2 || ($m >= 1 && $m === $min);
}

/**
 * Metni $max karakter sınırı içinde TAM cümlede bitir.
 * 155 altındaki son cümle sonu (. ! ?) noktasında keser — cümle ortasında kesmez.
 * Hiç cümle sonu yoksa son kelime sınırında keser (… eklemeden).
 */
function bw_trim_sentence($text, $max = 155) {
    $text = trim($text);
    if (mb_strlen($text) <= $max) return $text;
    $slice = mb_substr($text, 0, $max);
    // Sınır içindeki son cümle bitişini bul
    if (preg_match('/^.*[.!?](?=\s|$)/su', $slice, $m)) {
        return trim($m[0]);
    }
    // Cümle sonu yoksa son tam kelimede kes
    $sp = mb_strrpos($slice, ' ');
    return trim($sp !== false ? mb_substr($slice, 0, $sp) : $slice);
}

/**
 * bw_norm_sentence — Bir excerpt/meta metnini TAM CÜMLE + sınır içinde garantiler.
 *   1) Fazla boşlukları sadeleştirir.
 *   2) $max'ı aşıyorsa sınır içinde son cümle bitişine (yoksa son tam kelimeye) kırpar.
 *   3) Sonda nokta/!/? yoksa: önceki tam cümleye geri döner; o da yoksa nokta ekler.
 * Böylece sonuç asla "Çok Uzun" ya da "Kesilmiş" olmaz.
 */
function bw_norm_sentence($text, $max = 155, $source = '') {
    $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
    // TAM CÜMLE Mİ? Noktayla bitmeli ve "of/the/and…" gibi yarım kalmış bir kelimeyle bitmemeli.
    $complete = function ($t) {
        return (bool) preg_match('/[.!?]["”’)\']?$/u', $t)
            && !preg_match('/\b(the|a|an|of|and|or|but|to|with|for|in|on|at|by|its|their|his|her|as|that|which|from|into|than|this|these|whose|between|about)[.!?]["”’)\']?$/iu', $t);
    };
    // 1) Model metni zaten tam ve sınır içindeyse olduğu gibi.
    if ($text !== '' && mb_strlen($text) <= $max && $complete($text)) return $text;
    // 2) Uzunsa: sınır içindeki son TAM cümleye kırp (asla cümle ortasından değil).
    if ($text !== '' && preg_match('/^.*[.!?](?=\s|$)/su', mb_substr($text, 0, $max), $m)) {
        $t = trim($m[0]);
        if (mb_strlen($t) >= 40 && $complete($t)) return $t;
    }
    // 3) Yazının kendi metninden sınıra sığan ilk tam cümle (gerçek metin → hep tam).
    if ($source !== '') {
        $plain = trim(preg_replace('/\s+/u', ' ', strip_tags(preg_replace('/^#+\s.*$/m', '', (string) $source))));
        $plain = str_replace(['**', '__', '*'], '', $plain);
        foreach (preg_split('/(?<=[.!?])\s+(?=[A-Z“"])/u', $plain) as $sen) {
            $sen = trim($sen);
            if (mb_strlen($sen) >= 50 && mb_strlen($sen) <= $max && $complete($sen)) return $sen;
        }
    }
    // 4) Kurtarılamadı: yarım cümle YAYINLAMA (eskiden sona nokta ekleniyordu →
    //    "…the theory of double-voiced." gibi kesik açıklamalar çıkıyordu).
    return '';
}




/* ════════════════ Bir kitabı baştan sona işle ════════════════ */
/* ── YETİŞKİN İÇERİK ENGELİ ────────────────────────────────────────
 * Site bu tür içerik yayınlamaz. Kitap adı/yazar bu listeyle eşleşirse
 * ÜRETİM HİÇ BAŞLAMAZ (API çağrısı yapılmaz → maliyet de doğmaz) ve kitap
 * 'blocked_adult' işaretiyle atlanır. Panelde neden görünür. */
function bw_adult_terms() {
    // YALNIZ pornografik/erotik-özgü terimler. "sex", "sexual", "sexuality",
    // "nude", "naked", "lust" gibi ÇIPLAK kelimeler bilerek YOK — akademik/bilim
    // eserlerinde masum geçiyor (Darwin "…in Relation to Sex", Foucault "History
    // of Sexuality", sanat tarihinde "The Nude") ve boşuna blokluyordu.
    return ['erotica','erotic','erotique','pornography','pornographic','porn',
            'kama sutra','kamasutra','sexology','fetish','bdsm','sadomasochism',
            'aphrodisiac','obscene','obscenity','brothel','courtesan',
            'perfumed garden','ananga ranga','fanny hill','venus in furs',
            '120 days of sodom','delta of venus','lady chatterley'];
}
function bw_is_adult($text) {
    $t = ' ' . mb_strtolower((string)$text, 'UTF-8') . ' ';
    $t = preg_replace('/[^a-z0-9 ]+/u', ' ', $t);
    $t = preg_replace('/\s+/', ' ', $t);
    foreach (bw_adult_terms() as $kw) {
        // TAM KELİME/İFADE eşleşmesi (kelime-parçası değil): boşlukla çevrele.
        if (strpos($t, ' ' . trim($kw) . ' ') !== false) return true;
    }
    return false;
}


/* ── YAYIN HIZI: Google toplu üretim görmesin diye yeni yazılar güne yayılır. ──
   Ayar: cache/pub-rate.json {"per_day":30,"max_ahead_days":7}
   Yeni yazı hemen yayınlanmaz; sıradaki boş saate ZAMANLANIR (WordPress 'future').
   Zamanlanmış yazılar max_ahead_days'i aşarsa worker yazmayı bekletir. */
function bw_pub_rate() {
    $f = __DIR__ . '/cache/pub-rate.json';
    $c = is_file($f) ? (array) json_decode((string) file_get_contents($f), true) : [];
    return ['per_day' => max(1, (int) ($c['per_day'] ?? 30)), 'max_ahead_days' => max(1, (int) ($c['max_ahead_days'] ?? 7))];
}
function bw_pub_last() {
    $f = __DIR__ . '/cache/pub-slots.json';
    return is_file($f) ? (int) (json_decode((string) file_get_contents($f), true)['last'] ?? 0) : 0;
}
function bw_pub_slot() {
    $r = bw_pub_rate(); $gap = (int) floor(86400 / $r['per_day']);
    $f = __DIR__ . '/cache/pub-slots.json';
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
    $h = fopen($f, 'c+'); if (!$h) return time();
    flock($h, LOCK_EX);
    $d = json_decode((string) stream_get_contents($h), true);
    $last = (int) ($d['last'] ?? 0);
    $slot = max(time(), $last + $gap);
    $slot += random_int(0, (int) min(1800, $gap / 4));          // saatler makine gibi düzenli olmasın
    ftruncate($h, 0); rewind($h); fwrite($h, json_encode(['last' => $slot]));
    flock($h, LOCK_UN); fclose($h);
    return $slot;
}
function bw_pub_backlog_full() {
    $r = bw_pub_rate();
    return bw_pub_last() > time() + $r['max_ahead_days'] * 86400;
}

function bw_process_book($batch_file, $idx, $batch, $auth, $wp_api) {
    $book         = $batch['books'][$idx]['book_title'];
    $author       = $batch['books'][$idx]['author_name'];

    // Yetişkin içerik → üretme, yayınlama; hiç API çağrısı yapma.
    if (bw_is_adult($book . ' ' . $author)) {
        bw_update_book($batch_file, $idx, ['status'=>'error','error'=>'blocked_adult (yetişkin içerik — üretilmedi)']);
        return;
    }
    // Başlıkta model notu var ("… — misattribution", "(by X)") → bu yazarın eseri
    // değil ya da kuşkulu; yanlış atıflı sayfa açma.
    require_once __DIR__ . '/_title-guard.php';
    if (tls_title_has_attribution_note($book)) {
        bw_update_book($batch_file, $idx, ['status'=>'error','error'=>'blocked_misattribution (başlıkta yanlış-atıf notu — üretilmedi)']);
        return;
    }
    // İngilizce karşılığı olmayan yabancı başlık = büyük ihtimalle bir eserin ÇEVİRİ
    // baskısı (orijinali sitede ayrıca var olabilir). Yeni sayfa açma. (Yeniden-yazımda
    // mevcut yazıya dokunulur, engellenmez.)
    // 11.12.2026: Yalnız Claude modunda bu engel YOK — kural yabancı dilde yazılmış gerçek eserleri de
    // (La Mettrie, Alfieri…) durduruyordu. Çeviri kopyasını kimlik satırı (WORK/TYPE + listede/sitede aynı eser) yakalar.
    if (empty($batch['rewrite']) && empty(tv_settings()['claude_only']) && tls_title_untranslated_foreign($book)) {
        bw_update_book($batch_file, $idx, ['status'=>'error','error'=>'blocked_translation (başlık yabancı dilde ve İngilizce adı yok — muhtemelen çeviri baskısı; Liste Temizle ile İngilizce adına çözün)']);
        return;
    }
    // CİLT / BASKI / KATALOG SATIRI → ayrı kitap değil, hiç yazılmaz (22.11.2026, Bolzano listesi:
    // "Gesamtausgabe / Reihe II / Band 17", "[microform]", başlık = yazar adı). Toplu eserin tek
    // cildi ayrı sayfa olursa onlarca zayıf, birbirine benzer sayfa çıkar (Google cezası sebebi).
    if (empty($batch['rewrite'])) {
        $tnorm = mb_strtolower($book, 'UTF-8');
        $is_vol = preg_match('/\b(gesamtausgabe|gesammelte\s+(werke|schriften)|s[äa]mtliche\s+werke|werke|nachlass|briefwechsel|collected\s+works|complete\s+works|[œo]euvres\s+compl[èe]tes|opere\s+complete|obras\s+completas|sobranie\s+sochinenii)\b.*\b(band|bd\.?|reihe|vol\.?|volume|tome|tomo|teil)\s*[\divxlc]/iu', $tnorm)
               || preg_match('/\[\s*microform\s*\]/i', $book)
               || ($author !== '' && trim(preg_replace('/[^a-z]/', '', mb_strtolower($book))) === trim(preg_replace('/[^a-z]/', '', mb_strtolower($author))))
               // başlık = yazar adı (yazım hatalı da olsa: "Sextus Empericus") ya da "Yazar Complete"
               || ($author !== '' && (function ($a, $b) { similar_text($a, $b, $pc); return $pc >= 85; })(preg_replace('/[^a-z]/', '', mb_strtolower(preg_replace('/\b(complete|works|opera|oeuvres|werke)\b/i', '', $book))), preg_replace('/[^a-z]/', '', mb_strtolower($author))))
               || preg_match('/^\s*(opera(\s+omnia)?|[œo]euvres(\s+compl[èe]tes)?|werke|briefe|correspondan[cz]e|vortr(ä|a|ae)ge|schriften)\s*([,;:.(\[…]|$)/iu', $book);
        if ($is_vol) {
            bw_update_book($batch_file, $idx, ['status' => 'skipped', 'error' => 'cilt/baskı/katalog satırı — ayrı kitap değil, yazılmadı']);
            return;
        }
    }
    $pre_cover    = trim($batch['books'][$idx]['cover_url'] ?? '');
    $pre_year     = trim((string)($batch['books'][$idx]['pub_year'] ?? '')); // listeden gelen yayın yılı
    // Dış aramalar (Google Books / OpenLibrary / dedup) için başlığın
    // sonundaki "(Orijinal Ad)" parantezini at — yoksa eşleşme bulunamıyor.
    $search_book  = trim(preg_replace('/\s*\([^()]*\)\s*$/', '', $book));
    if ($search_book === '') $search_book = $book;
    $type         = $batch['type'];
    $target_words = max(500, min(8000, (int)$batch['max_tokens']));
    // CLAUDE SON-ÇARE için hedef kelime (TAVAN): batch'te seçilen kritere göre.
    // source: kaydırıcı (source_words) > uzunluk ön-ayarı (kisa/standart/kapsamli).
    // diğer tipler: max_tokens (kelime hedefi). Claude iyi biliyorsa bu civarı
    // yazar ama geçmez; az biliyorsa daha kısa.
    $cl_target_words = (int) ($batch['source_words'] ?? 0);
    if ($cl_target_words <= 0) {
        if ($type === 'source') {
            $len_pre = in_array($batch['length'] ?? 'standart', ['kisa','standart','kapsamli'], true) ? $batch['length'] : 'standart';
            $cl_target_words = ['kisa'=>1500, 'standart'=>3000, 'kapsamli'=>5200][$len_pre];
        } else {
            $cl_target_words = $target_words;
        }
    }
    $post_status  = $batch['post_status'];
    $api_provider = $batch['api_provider'] ?? 'deepseek';
    // TEKLİ üretim: kaynak yok + model bilmiyorsa Claude'a otomatik DEVRETME
    // (kullanıcı kuralı). Kullanıcı açıkça "Anthropic" seçtiyse o ayrı — o zaman
    // Claude zaten kullanıcının tercihidir. Yalnız otomatik devir tekli'de kapalı.
    $is_single    = (($batch['single'] ?? '') === '1');
    // "Anthropic Batch" (yavaş/ucuz, −%50): tüm mevcut Anthropic dalları AYNEN
    // çalışsın diye sağlayıcıyı 'anthropic'e indirger; yalnız $use_batch bayrağı
    // Claude çağrılarına geçer → tls_claude batch (submit+bekle) yoluna girer.
    $use_batch    = ($api_provider === 'anthropic_batch');
    if ($use_batch) $api_provider = 'anthropic';
    // YALNIZ CLAUDE işaretliyse üstteki API seçimi (DeepSeek / Anthropic / Anthropic Batch)
    // ne olursa olsun AYNI yol: kitap Claude Haiku beklemeli Batch ile yazılır (bw_claude_queue),
    // yan işler (meta/kategori) ucuz DeepSeek'te kalır. Eski pahalı Anthropic yoluna girilmez.
    require_once __DIR__ . '/_verify.php';
    if (!empty(tv_settings()['claude_only']) && !$is_single) { $api_provider = 'deepseek'; $use_batch = false; }
    // DEEPSEEK MODU: kaynak → DeepSeek bilgisi → DeepSeek bilgi metni; bu adımlarda
    // Claude ne yazar ne denetler. Yalnız hepsi başarısız olursa (2c) Claude devralır.
    if ($api_provider !== 'anthropic') $GLOBALS['tls_no_claude'] = true;
    // Claude seçiliyse ANA İÇERİK modeli: kalite için varsayılan Sonnet, ucuz
    // isteyene Haiku. (Yoklama + meta yine DeepSeek — maliyet bölünür.)
    $claude_model = (($batch['claude_model'] ?? 'haiku') === 'sonnet') ? 'sonnet' : 'haiku';
    $GLOBALS['bw_claude_lean'] = ($claude_model === 'haiku');   // Haiku seçildi → son çarede de Haiku, Sonnet/Opus'a çıkma
    // KESİN BİLGİ MODU: toplu yazdırmada özet/bilgi tipleri de aynı katı yoldan geçer
    // (tam metin → yoksa Claude kesin bilgi → yoksa atla). Analiz kendi yolunda kalır.
    require_once __DIR__ . '/_verify.php';
    if (!empty(tv_settings()['strict_mode']) && $api_provider !== 'anthropic' && !$is_single
        && in_array($type, ['summary', 'info'], true)) {
        $type = 'source';
    }
    $parts        = bw_effective_parts($batch);
    $ep           = $type === 'analysis' ? 'analysis' : 'posts';

    /* ── YENİDEN YAZ MODU ────────────────────────────────────────────
       Bu modda amaç yeni post OLUŞTURMAK değil, sitedeki MEVCUT yazıyı yeni
       (dürüstlük kurallı) içerikle GÜNCELLEMEK. Mevcut yazıyı ŞİMDİ (üretimden
       ÖNCE) buluyoruz: yoksa satır atlanır ve boşuna üretim yapılmaz. */
    $rewrite    = !empty($batch['rewrite']);
    $update_pid = 0;
    $ep = 'posts';
    // ── DOĞRUDAN HEDEF (target_pid) ─────────────────────────────────────────
    // Yeniden yazma listesi POST ID taşıyorsa (Kaynak Arşivi / sonuç / denetim
    // CSV'si), bulanık başlık aramasına HİÇ girme: o yazıyı doğrudan güncelle.
    // "bulunamadı" hatasının en büyük kaynağı buydu — artık id ile birebir.
    $target_pid = (int) ($batch['books'][$idx]['target_pid'] ?? 0);
    if ($rewrite && $target_pid > 0) {
        foreach (['posts', 'analysis'] as $try_ep) {
            [$tp, $tc] = bw_wp("$wp_api/$try_ep/$target_pid?_fields=id", 'GET', [], $auth, 15);
            if ($tc === 200 && !empty($tp['id'])) { $update_pid = (int) $tp['id']; $ep = $try_ep; break; }
        }
        if (!$update_pid) {
            // Verilen id sitede yok (silinmiş/yanlış) → dürüstçe bildir, uydurma yapma.
            bw_flag_problem($book, $author, $pre_cover, $pre_year, 'not_found', 'hedef post id sitede yok: ' . $target_pid);
            bw_update_book($batch_file, $idx, ['status' => 'error', 'error' => 'yeniden yaz: verilen post id (' . $target_pid . ') sitede bulunamadı']);
            return;
        }
    }
    if ($rewrite && !$update_pid) {
        $rt_title = $author ? "$book - $author" : $book;
        // Normalize: küçük harf, diakritik→ascii, parantez içi at, noktalama→boşluk.
        $nrm = function ($s) {
            // WP REST 'title.rendered' HTML-ENTITY kodlu döner: kıvrık apostrof →
            // "&#8217;", en-dash → "&#8211;", "&" → "&amp;". Bunları çözMEZsek
            // normalize "&#8217;" → "8217" rakamına dönüp eşleşmeyi bozuyordu
            // ("masnavi i ma 8217 navi..."). ÖNCE entity'leri gerçek karaktere çevir.
            $s = html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $s = mb_strtolower(trim($s), 'UTF-8');
            // KESME İŞARETLERİNİ (düz ' ve kıvrık ' dahil) TAMAMEN SİL — boşluğa
            // ÇEVİRME. Yoksa "Ma'navi" → "ma navi" (bölünür) olurken sitedeki kıvrık
            // apostrof farklı işlenip "manavi" oluyor ve karşılaştırma tutmuyordu.
            // ÖNCE iconv translit'ten (aksan→ascii) önce yapılmalı ki her iki
            // apostrof türü de aynı şekilde ('' olarak) elensin.
            $s = preg_replace('/[\x{2018}\x{2019}\x{02BC}\x{0027}\x{0060}]/u', '', $s);
            $x = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($x !== false && $x !== '') $s = $x;
            $s = preg_replace('/\([^()]*\)/', ' ', $s);
            $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
            return trim(preg_replace('/\s+/', ' ', $s));
        };
        $tgt     = $nrm($rt_title);
        $tgt_b   = $nrm($book);

        /* WordPress slug'ını OLUŞTURMA YOLUYLA BİREBİR kur: küçük harf →
           diakritik translit → [^a-z0-9]+ '-'. ÖNEMLİ: parantez içi ATILMAZ
           (post oluşturulurken de atılmamıştı). Örn:
           "Relativity ... (Über die ...) - Albert Einstein" →
           "relativity-...-uber-die-...-albert-einstein" — sitedeki slug bu.
           Eski eşleştirici parantezi attığı için ("...-albert-einstein") hiç
           tutmuyordu; "bulunamadı"nın sebebi buydu. */
        $mkslug = function ($s) {
            $s = mb_strtolower(trim((string) $s), 'UTF-8');
            // ÖNEMLİ: kesme işaretlerini ASCII translit'ten ÖNCE at (WP böyle yapıyor).
            // "l'homme" → WP slug'ı "lhomme"; oysa eski akış önce translit edip sonra
            // [^a-z0-9]→'-' yaptığı için "l-homme" üretiyor, sitedeki "lhomme" ile
            // tutmuyordu. Tüm Fransızca/İtalyanca/… (aksan+kesme) başlıklar bu yüzden
            // "bulunamadı" düşüyordu (The Rebel, The Stranger, Suicide, …).
            $s = preg_replace('/[\x{2018}\x{2019}\x{02BC}\x{0027}\x{0060}]/u', '', $s);
            $x = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($x !== false && $x !== '') $s = $x;
            $s = preg_replace('/[^a-z0-9]+/', '-', $s);
            return trim($s, '-');
        };
        // WP, LATİN-DIŞI harfleri (Çince/Kiril/Arapça…) slug'da KORUR:
        // "...-art-在延安文艺座谈会上的讲话-mao-zedong". ASCII translit bunları atıyordu →
        // "bulunamadı". Bu aday Unicode harfleri korur (apostrof WP gibi silinir).
        $mkslug_u = function ($s) {
            $s = mb_strtolower(trim((string) $s), 'UTF-8');
            $s = preg_replace('/[\x{2018}\x{2019}\x{02BC}\x{0027}]/u', '', $s);   // apostrof at (WP)
            $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s);                       // harf/rakam dışı → '-'
            return trim($s, '-');
        };
        // Çok sayıda slug adayı: parantezli/parantezsiz, yazarlı/yazarsız, ASCII+Unicode.
        $slug_cands = array_values(array_filter(array_unique([
            $mkslug($rt_title),                                  // book(paren) - author  ← oluşturma yolu (ASCII)
            $mkslug($book),                                      // book(paren) only (ASCII)
            $mkslug_u($rt_title),                                // book(paren) - author  ← Unicode korur (CJK/Kiril…)
            $mkslug_u($book),                                    // book(paren) only (Unicode)
            $mkslug($search_book . ($author ? " - $author" : '')), // paren-stripped + author
            $mkslug($search_book),                               // paren-stripped only
            trim(preg_replace('/\s+/', '-', $tgt), '-'),         // normalize(book-author) paren-stripped
            trim(preg_replace('/\s+/', '-', $tgt_b), '-'),       // normalize(book) paren-stripped
        ])));

        /* HER İKİ TİPTE DE ARA: özet (posts) VE analiz (analysis). */
        $atoks = $author ? array_values(array_filter(explode(' ', $nrm($author)))) : [];
        $alast = $atoks ? end($atoks) : '';
        preg_match_all('/\b\d{4}\b/', $tgt_b, $ym); $years = $ym[0];
        $dbg_slug_http = []; $dbg_search_n = []; // TEŞHİS: neden bulunamadığını görünür kıl
        foreach (['posts', 'analysis'] as $try_ep) {
            // 1) Slug adaylarını sırayla dene (en güvenilir yol)
            foreach ($slug_cands as $cand_slug) {
                if ($cand_slug === '') continue;
                [$sp, $sc] = bw_wp("$wp_api/$try_ep?slug=" . rawurlencode($cand_slug) . '&status=any&per_page=1', 'GET', [], $auth, 15);
                $dbg_slug_http[$try_ep] = $sc;
                if ($sc === 200 && !empty($sp[0]['id'])) { $update_pid = (int) $sp[0]['id']; $ep = $try_ep; break 2; }
            }
            // 2) Başlık araması (yedek). ÖNCE tam parantezsiz terim; 0 sonuç dönerse
            //    ilk 4 anlamlı kelimeyle tekrar dene (uzun/yabancı başlıklarda WP
            //    araması boş dönebiliyor). per_page=100.
            $do_search = function ($q) use ($wp_api, $try_ep, $auth) {
                // ÖNEMLİ: WP araması KESME İŞARETLİ terimleri bulamıyor ("Ma'navi" → 0
                // sonuç; "Manavi" → bulur). Sorgudan tüm kesme işaretlerini AT.
                $q = preg_replace('/[\x{2018}\x{2019}\x{02BC}\x{0027}\x{0060}]/u', '', (string) $q);
                [$r, $c] = bw_wp("$wp_api/$try_ep?search=" . rawurlencode($q) . '&status=any&per_page=100&_fields=id,title', 'GET', [], $auth, 20);
                return [$c, (is_array($r) ? $r : [])];
            };
            [$scc, $srch] = $do_search($search_book);
            if ($scc === 200 && !$srch) {
                $words4 = implode(' ', array_slice(array_filter(explode(' ', $nrm($search_book))), 0, 4));
                if ($words4 !== '' && $words4 !== $nrm($search_book)) [$scc, $srch] = $do_search($words4);
            }
            $dbg_search_n[$try_ep] = ($scc === 200) ? count($srch) : "http$scc";
            if ($scc === 200 && is_array($srch)) {
                foreach ($srch as $cand) {
                    $ct = $nrm($cand['title']['rendered'] ?? ($cand['title'] ?? ''));
                    if ($ct !== '' && ($ct === $tgt || $ct === $tgt_b)) { $update_pid = (int) $cand['id']; $ep = $try_ep; break 2; }
                }
                // 3) GÜVENLİ BULANIK EŞLEŞME: birebir tutmayan ama AYNI eser olan
                //    format farklarını (başlık/parantez/çeviri sapması) yakala.
                //    Yanlış yazının üstüne yazma riskine karşı SIKI korumalar:
                //    (a) yazar verildiyse aday başlıkta yazar SOYADI geçmeli,
                //    (b) hedefteki 4-hane yıl(lar) adayda AYNEN bulunmalı,
                //    (c) benzerlik (similar_text) ≥ %86.
                foreach ($srch as $cand) {
                    $ct = $nrm($cand['title']['rendered'] ?? ($cand['title'] ?? ''));
                    if ($ct === '') continue;
                    if ($alast !== '' && strpos(' ' . $ct . ' ', ' ' . $alast . ' ') === false) continue;
                    $ok_years = true;
                    foreach ($years as $y) if (strpos($ct, $y) === false) { $ok_years = false; break; }
                    if (!$ok_years) continue;
                    similar_text($tgt,   $ct, $p1);
                    similar_text($tgt_b, $ct, $p2);
                    if (max($p1, $p2) >= 86) { $update_pid = (int) $cand['id']; $ep = $try_ep; break 2; }
                }
            }
            // 4) YAZARLA ARA (EN SAĞLAM): yazar adı ASCII (ör. "Mahatma Gandhi"),
            //    yabancı/non-Latin başlık slug'ından tamamen bağımsız. Yazarın tüm
            //    yazıları (az sayıda) gelir; normalize başlıkla eşleştiririz. Devanagari/
            //    Çince/Arapça başlıklı eserler bu yüzden "bulunamıyordu".
            if ($author) {
                [$acc, $asr] = $do_search($author);
                $dbg_search_n[$try_ep . '/yazar'] = ($acc === 200) ? count($asr) : "http$acc";
                if ($acc === 200 && is_array($asr)) {
                    foreach ($asr as $cand) {
                        $ct = $nrm($cand['title']['rendered'] ?? ($cand['title'] ?? ''));
                        if ($ct === '') continue;
                        // Tam (normalize) eşleşme: başlık+yazar VEYA sadece başlık.
                        if ($ct === $tgt || $ct === $tgt_b) { $update_pid = (int) $cand['id']; $ep = $try_ep; break 2; }
                        // Güvenli bulanık: yıl(lar) tutmalı + benzerlik ≥ %88 (yazar zaten kesin).
                        $ok_years = true; foreach ($years ?? [] as $y) if (strpos($ct, $y) === false) { $ok_years = false; break; }
                        if ($ok_years) {
                            similar_text($tgt, $ct, $q1); similar_text($tgt_b, $ct, $q2);
                            if (max($q1, $q2) >= 88) { $update_pid = (int) $cand['id']; $ep = $try_ep; break 2; }
                        }
                    }
                }
            }
        }
        if (!$update_pid) {
            // Kitap sitede YOK (yeni kitap — ör. PDF'ten yeni okunmuş). "Yeniden yaz"
            // işaretli olsa bile HATA VERME: üzerine yazılacak mevcut yazı yoksa
            // amaç yeni yazı OLUŞTURMAKTIR. (Eskiden "bulunamadı" hatası verip hiç
            // içerik üretmeden dönüyordu — kullanıcı tek kitap PDF yazdırırken bu
            // takılıyordu.) rewrite'ı kapat → akış normal OLUŞTURMA yoluna düşer.
            $c0 = $slug_cands[0] ?? '';
            $diag = 'slug[' . mb_substr($c0, 0, 60) . '] http=' . json_encode($dbg_slug_http)
                  . ' · arama=' . json_encode($dbg_search_n, JSON_UNESCAPED_UNICODE);
            @file_put_contents(dirname(__DIR__) . '/jobs/gen-debug.log',
                date('H:i:s') . " BW rewrite→create (mevcut yok) · {$diag}\n", FILE_APPEND);
            $rewrite = false;   // mevcut yazı yok → YENİ yazı oluştur
        }
        // Bulunan tipe göre prompt tipini düzelt: mevcut yazı özetse özet, analizse analiz.
        // AMA 'info' ve 'source' tiplerini KORU — bunlar prompts.json kullanmaz, kendi
        // motorlarıyla üretir (info → _info.php, source → proto_generate). Aksi halde
        // rewrite'ta 'source' 'summary'ye dönüşüp "Prompt boş" hatası veriyordu.
        if ($update_pid && $type !== 'info' && $type !== 'source') $type = ($ep === 'analysis') ? 'analysis' : 'summary';
    }

    /* ── ÜRETİMDEN ÖNCE ÇİFT (DUPLICATE) KONTROLÜ ──────────────────────────
       Create modunda (yeniden yaz İŞARETSİZ) aynı başlıkta yazı zaten varsa,
       eskiden önce içeriği ÜRETİP (token harcayıp) sonra atıyorduk → kullanıcı
       "bir şey yaptı ama yazı aynı kaldı" diyordu. Artık üretimden ÖNCE bakıyoruz:
       varsa hiç üretmeden dürüst bir mesajla dönüyoruz (token harcanmaz) ve
       kullanıcıya "güncellemek için yeniden yaz'ı işaretle" diyoruz. */
    if (!$rewrite) {
        $dup_title = $author ? "$book - $author" : $book;
        $dup_slug  = mb_strtolower($dup_title, 'UTF-8');
        $dup_slug  = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $dup_slug) ?: $dup_slug;
        $dup_slug  = trim(preg_replace('/[^a-z0-9]+/', '-', $dup_slug), '-');
        [$dup_posts, $dup_code] = bw_wp("$wp_api/$ep?slug=" . urlencode($dup_slug) . '&status=any&per_page=1', 'GET', [], $auth, 15);
        if ($dup_code === 200 && !empty($dup_posts[0]['id'])) {
            $dpid = (int) $dup_posts[0]['id'];
            bw_update_book($batch_file, $idx, [
                'status'    => 'skipped',   // yazılmadı → "taze içerik" sayılmasın, ✓ görünmesin
                'duplicate' => 1,
                'post_id'   => $dpid,
                'post_url'  => $dup_posts[0]['link'] ?? '',
                'edit_url'  => rtrim(WP_URL,'/') . '/wp-admin/post.php?post=' . $dpid . '&action=edit',
                'error'     => 'Bu kitap sitede zaten var (#'.$dpid.'). Yeni içerik YAZILMADI (token harcanmadı). Mevcut yazıyı verdiğin kaynakla güncellemek için “mevcut yazıyı yeniden yaz” kutusunu işaretleyip tekrar başlat.',
            ]);
            return;
        }
        // GÜÇLÜ ÇİFT DENETİMİ: aynı kitabın çevirisi / farklı adı / baskısı / aynı derlemesi
        // sitede varsa yeni sayfa AÇILMAZ (kullanıcı kuralı: bir kitap sitede iki kez olamaz).
        require_once __DIR__ . '/_dup-guard.php';
        bw_set_stage($batch_file, $idx, 'sitede aynı kitap (çeviri/farklı ad) var mı bakılıyor…');
        $dg_diag = '';
        // Aynı listede ÖNCEDEN işleme alınmış kitaplar (Claude'da bekleyen, işlenen, yazılan)
        $dg_extra = [];
        $bnow = json_decode((string) @file_get_contents($batch_file), true);
        foreach ((is_array($bnow) ? ($bnow['books'] ?? []) : []) as $bi => $bb) {
            if ($bi === $idx) continue;
            $bst = $bb['status'] ?? '';
            $live = in_array($bst, ['claude_wait', 'processing', 'done'], true)
                 || ($bst === 'pending' && trim((string) ($bb['claude_md'] ?? '')) !== '');
            if ($live && empty($bb['duplicate'])) $dg_extra[$bi] = ['book' => (string) ($bb['book_title'] ?? ''), 'author' => (string) ($bb['author_name'] ?? '')];
        }
        $dg = dg_find_duplicate($book, $author, function ($q) use ($wp_api, $auth) {
            return bw_wp("$wp_api/$q", 'GET', [], $auth, 20);
        }, $ep, $dg_diag, $dg_extra);
        bw_touch_hb($batch_file, $idx);
        if ($dg && empty($dg['id']) && isset($dg['bidx'])) {
            bw_update_book($batch_file, $idx, [
                'status'    => 'skipped',
                'duplicate' => 1,
                'error'     => 'Atlandı: listede aynı kitap zaten var → ' . ((int) $dg['bidx'] + 1) . '. satır “' . mb_substr($dg['title'], 0, 120) . '” (' . $dg['why'] . ')',
            ]);
            return;
        }
        if ($dg) {
            bw_update_book($batch_file, $idx, [
                'status'    => 'skipped',
                'duplicate' => 1,
                'post_id'   => (int) $dg['id'],
                'post_url'  => $dg['link'],
                'edit_url'  => rtrim(WP_URL,'/') . '/wp-admin/post.php?post=' . (int) $dg['id'] . '&action=edit',
                'error'     => 'Atlandı: sitede aynı kitap var → #' . (int) $dg['id'] . ' “' . mb_substr($dg['title'], 0, 120) . '” (' . $dg['why'] . ')',
            ]);
            return;
        }
    }

    // ── Prompt ────────────────────────────────────────────────────
    // Bilgi metni (info) tipi prompts.json kullanmaz — kendi motoru var (_info.php).
    $prompts  = file_exists(PROMPTS_FILE) ? json_decode(file_get_contents(PROMPTS_FILE), true) : [];
    $template = trim($prompts[$type] ?? '');
    if (!$template && $type !== 'info' && $type !== 'source') {   // info/source kendi motoru; prompt gerekmez
        bw_update_book($batch_file, $idx, ['status'=>'error','error'=>'Prompt boş']);
        return;
    }

    /* ── ÜRETİM ÖNCESİ BİLGİ YOKLAMASI ────────────────────────────
       Uydurmanın en ucuz durduğu yer burasıdır: metin hiç yazılmaz.
       Model'e üretim baskısı OLMADAN "bu eseri biliyor musun" sorulur ve
       yanıtı Open Library kaydıyla çapraz kontrol edilir. Tutmazsa kitap
       hata olarak işaretlenir — API'ye 4 parça yazdırıp sonra atmaktan
       hem çok daha ucuz hem de tek güvenilir koruma budur. */
    require_once __DIR__ . '/_verify.php';
    /* ── ÜRETİM ÖNCESİ YOKLAMA (artık KATALOG öncelikli + GROUNDING kaynağı) ──
       Yoklama yeniden yazıldı: kararın belkemiği modelin belleği değil, dış
       katalog (Google Books + Open Library). Gerçek/bulunabilir bir kitap,
       model "bilmiyorum" dese bile GEÇER — ve kataloğun açıklaması aşağıda
       üretime KAYNAK olarak verilir (grounding: model ezberden değil, gerçek
       tanıtımdan yazar). Artık hem sıfırdan üretimde hem yeniden yaz modunda
       çalışır; yeniden yaz modunda "bilinmiyor" sonucu YAYINDAN ALMAZ, gövdeye
       yer tutucu koyar (yazı yayında kalır). */
    $src = null;                       // grounding kaynağı (varsa)
    $skip_generation = false;          // SON ÇARE (Claude) içeriği ürettiyse üretimi atla
    // KAYNAK-TEMELLİ tipte probe'u ATLA: asıl kapı "tam metin bulunuyor mu"dur.
    // Probe (model eseri tanıyor mu) obscure ama GERÇEK/metni-olan eserleri —
    // ve kullanıcının MANUEL verdiği kaynağı — kaynak dalına hiç varmadan yer-tutucuya
    // düşürüyordu. Kaynak tipinde uydurma riski yok (özet gerçek metne bağlı), o yüzden
    // gereksiz. Manuel kaynak verildiyse her koşulda atla.
    // MANUEL KAYNAK — batch geneli VEYA kitaba özel (toplu metin yükleme).
    // Kitaba özel varsa o kullanılır (her kitabın kendi metni/linki).
    $bk_src_text = (string) ($batch['books'][$idx]['source_text'] ?? '');
    $bk_src_url  = (string) ($batch['books'][$idx]['source_url']  ?? '');
    $eff_src_text = $bk_src_text !== '' ? $bk_src_text : (string) ($batch['source_text'] ?? '');
    $eff_src_url  = $bk_src_url  !== '' ? $bk_src_url  : (string) ($batch['source_url'] ?? '');
    $has_manual_source = (trim($eff_src_url) !== '' || trim($eff_src_text) !== '');

    /* ── ANALİZ = KAYNAK MERKEZLİ ───────────────────────────────────────────
       Özet/kaynak ile aynı yol: ÖNCE kitabın GERÇEK tam metnini bul (Gutenberg/
       Standard Ebooks/Archive · yazar teyitli) ve ondan sadık bir özet çıkar;
       analiz bu doğrulanmış özete DAYANARAK yazılır (uydurma değil). Metin
       bulunmazsa aşağıdaki probe→Claude→yer tutucu yolu devreye girer. */
    $analysis_digest = ''; $adg_source = ''; $adg_url = '';
    if ($type === 'analysis') {
        require_once __DIR__ . '/_proto.php';
        require_once __DIR__ . '/_info.php';
        bw_touch_hb($batch_file, $idx);
        bw_set_stage($batch_file, $idx, 'analiz için kaynak metni aranıyor…');
        $adg = proto_generate($search_book, $author, [
            'words'    => 1500,                 // sadık özet (analizin dayanağı) — hız için
                                                // hafif okuma (8 parça); grounding yeterli

            'url'      => $eff_src_url,
            'text'     => $eff_src_text,
            'provider' => 'auto',
            'on_beat'  => function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); },
            'on_stage' => function ($m) use ($batch_file, $idx) { bw_set_stage($batch_file, $idx, $m); bw_touch_hb($batch_file, $idx); },
        ]);
        if (!empty($adg['found']) && empty($adg['insufficient']) && trim((string) ($adg['md'] ?? '')) !== '') {
            $analysis_digest = bw_clean_content((string) $adg['md']);
            $adg_source = (string) ($adg['source'] ?? '');
            $adg_url    = (string) ($adg['url'] ?? '');
        }
    }

    // Kaynak metin bulunduysa (analysis_digest) probe/Claude gerekmez — kaynağa
    // dayalı gideceğiz. Bulunmadıysa probe→Claude→yer tutucu yolu çalışır.
    if (tv_settings()['probe'] && ($post_status === 'publish' || $rewrite) && $type !== 'source' && !$has_manual_source && $analysis_digest === '') {
        bw_touch_hb($batch_file, $idx);
        $pr = tv_probe($search_book, $author);
        if (!empty($pr['ok'])) {
            $src = $pr['src'] ?? null;
            if (empty($pr['known'])) {
                // SON ÇARE 1: probe doğrulayamadı — ama Claude eseri GÜVENİLİR
                // biliyorsa (bilmiyorsa kendi kaçışıyla UNKNOWN) UZUN özet yazsın.
                // Sağlayıcı ne olursa olsun dene (anthropic dahil).
                $cl_why0 = '';
                $cl = bw_overview_lastresort($book, $author, $batch_file, $idx, $cl_why0, $cl_target_words, $use_batch, $api_provider, $is_single);
                if ($cl !== '') {
                    $content = $cl;
                    $gen_method = bw_model_method();   // modelin kendi bilgisinden UZUN özet
                    $skip_generation = true;   // içerik hazır → normal üretimi atla, yayına geç
                    bw_flag_problem($book, $author, $pre_cover, $pre_year, 'claude', 'probe bilmiyor → ' . bw_engine_name($api_provider) . ' kendi bilgisinden özet', $update_pid, $rewrite ? 'rewrite' : 'create');
                }
                // SON ÇARE 2: Claude tam özet yazamasa bile DÜRÜST kısa bilgi/bağlam
                // notu yaz (uydurma yok). Boş "hata" YOK — az da olsa içerik olsun.
                if (empty($skip_generation)) {
                    $note = bw_author_note_any($book, $author, function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); }, $api_provider, $is_single);
                    if ($note !== '') {
                        $content = $note;
                        $gen_method = 'bilgi-notu';
                        $skip_generation = true;
                        bw_flag_problem($book, $author, $pre_cover, $pre_year, 'shortnote', 'tam doğrulanamadı → kısa bilgi/bağlam notu (uydurma yok)', $update_pid, $rewrite ? 'rewrite' : 'create');
                    }
                }
                if (empty($skip_generation) && $rewrite && $update_pid) {
                    // Yeniden yaz + bilinmiyor: YAYINDAN ALMA — yer tutucu koy, yayında kalsın.
                    $ph = bw_placeholder_html($book, $author);
                    [$rp] = bw_wp("$wp_api/$ep/$update_pid", 'POST', ['content' => $ph, 'status' => 'publish'], $auth, 60);
                    bw_flag_problem($book, $author, $pre_cover, $pre_year, 'placeholder', (string) $pr['reason'], $update_pid, 'rewrite');
                    bw_update_book($batch_file, $idx, [
                        'status'   => 'done',
                        'post_id'  => $update_pid,
                        'post_url' => $rp['link'] ?? '',
                        'edit_url' => rtrim(WP_URL, '/') . '/wp-admin/post.php?post=' . $update_pid . '&action=edit',
                        'error'    => 'model tanımadı → yer tutucu kondu (yayında)',
                        'placeholder' => 1, 'method' => 'yer-tutucu',
                    ]);
                    return;
                }
                if (empty($skip_generation)) {
                // Sıfırdan üretim + bilinmiyor: YER TUTUCU sayfa aç (noindex) — yazarın
                // hangi kitapları olduğu sitede görünsün (kullanıcı kuralı 2026-11-10).
                bw_flag_problem($book, $author, $pre_cover, $pre_year, 'unknown', (string) $pr['reason'], 0, 'create');
                $content = bw_placeholder_html($book, $author);
                $gen_method = 'yer-tutucu';
                $skip_generation = true;
                }
            }
        }
    }
    // Yoklama kapalıysa da grounding kaynağını yine de dene (ucuz, uydurmayı azaltır).
    if ($src === null) {
        $src = tv_book_source($search_book, $author);
    }

    // ── İçerik üretimi ────────────────────────────────────────────
    // SON ÇARE (Claude) probe aşamasında içeriği ürettiyse üretimi tümden atla.
    if (empty($skip_generation)) {
    $content   = '';
    $gen_error = '';
    $part_warn = '';      // parça eksik kaldıysa uyarı (yayınlanır ama işaretlenir)
    // YÖNTEM damgası: her kitabın nasıl yazıldığı (bitiş CSV'sinde görünür).
    // kaynak-temelli = gerçek tam metinden · bilgi-metni = Wikipedia/katalog ·
    // kaynaksız = prompt'tan (summary/analysis). Yer-tutucu/eski-korundu ayrı işaretlenir.
    $gen_method = ($type === 'source' || $type === 'info') ? 'bilgi-metni' : 'kaynaksız';
    $gen_source = '';     // bulunan kaynağın adı (Gutenberg/Archive) — kaynak-temelliyse
    $gen_source_url = ''; // bulunan kaynağın linki (kaynak arşivi + post meta)
    $gen_book_words = 0;  // kaynak metnin kelime sayısı (indeks için)

    /* ── KAYNAK-TEMELLİ ÖZET TİPİ (source) ───────────────────────────────
       Kitabın GERÇEK TAM METNİNİ bul (Project Gutenberg / Internet Archive),
       parçala, her parçayı yalnız o metinden özetle, kapsamlı özete birleştir.
       AKILLI KADEME (uydurma YOK, kapsamı en üst düzeyde tut):
         1) tam metin var  → kapsamlı, bölüm-bölüm özet
         2) tam metin yok  → Wikipedia-temelli Bilgi Metni'ne düş (tls_info_generate)
         3) o da yok        → yer tutucu (rewrite) / atla (create). */
    $claude_md = trim((string) ($batch['books'][$idx]['claude_md'] ?? ''));
    if ($type === 'source' && $claude_md !== '') {
        // Beklemeli Claude devrinden dönen metin: üretimi atla, doğrudan yayına.
        $content = bw_clean_content($claude_md);
        $gen_method = 'claude';
        bw_flag_problem($book, $author, $pre_cover, $pre_year, 'claude', 'DeepSeek yazamadı → Claude (beklemeli, Haiku)', $update_pid, $rewrite ? 'rewrite' : 'create');
    } elseif ($type === 'source' && !empty(tv_settings()['claude_only']) && $api_provider !== 'anthropic' && !$is_single && !$has_manual_source) {
        // YALNIZ CLAUDE: tam metin ARANMAZ, DeepSeek yazmaz → doğrudan Claude Haiku (beklemeli
        // Batch API, katı "kesin bilgi" istemi). Bilmiyorsa bw_claude_fail kitabı atlar.
        if (empty($batch['books'][$idx]['claude_tried'])) {
            $q_why = '';
            if (bw_claude_queue($batch_file, $idx, $book, $author, $cl_target_words, $q_why)) return;
            bw_update_book($batch_file, $idx, ['status' => 'error', 'error' => 'Claude\'a gönderilemedi: ' . $q_why]);
            return;
        }
        bw_update_book($batch_file, $idx, ['status' => 'skipped', 'error' => 'Claude metni yok → atlandı (yalnız Claude modu)']);
        return;
    } elseif ($type === 'source') {
        require_once __DIR__ . '/_proto.php';
        require_once __DIR__ . '/_info.php';
        bw_touch_hb($batch_file, $idx);
        $claude_unknown = !empty($batch['books'][$idx]['claude_unknown']);   // Claude da bilmedi → yalnız internet bilgi metni / yer tutucu
        $sr = $claude_unknown ? ['found' => false, 'trace' => 'Claude da bilmiyor'] : proto_generate($search_book, $author, [
            'length'  => in_array($batch['length'] ?? 'standart', ['kisa','standart','kapsamli'], true) ? $batch['length'] : 'standart',
            'words'   => (int) ($batch['source_words'] ?? 0),   // serbest hedef kelime (kaydırıcı); 0 → 'length' ön-ayarı
            'url'     => $eff_src_url,    // MANUEL kaynak: URL (kitaba özel > batch geneli)
            'text'    => $eff_src_text,   // MANUEL kaynak: yapıştırılan/yüklenen metin (kitaba özel > batch geneli)
            // SENTEZ SAĞLAYICI: Anthropic seçiliyse ASIL özeti Claude yazar (notları
            // yine ucuz DeepSeek çıkarır — Claude'a ham tam metin okutulmaz). Batch açık.
            'provider'=> 'auto',   // tam metinden özeti DAİMA DeepSeek yazar; Claude tam metin işine girmez (token maliyeti — kullanıcı kuralı)
            'batch'   => $use_batch,
            'claude_model' => $claude_model,
            'on_beat' => function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); },
            'on_stage'=> function ($m) use ($batch_file, $idx) { bw_set_stage($batch_file, $idx, $m); bw_touch_hb($batch_file, $idx); },
        ]);
        $sr_trace = (string) ($sr['trace'] ?? '');
        if (!empty($sr['found']) && empty($sr['insufficient']) && trim((string)($sr['md'] ?? '')) !== '') {
            $content = bw_clean_content($sr['md']);   // tam metinden kapsamlı özet
            $gen_method = 'kaynak-temelli';           // GERÇEK tam metinden yazıldı
            $gen_source = (string) ($sr['source'] ?? '');
            $gen_source_url = (string) ($sr['url'] ?? '');   // KAYNAK ARŞİVİ: kitap↔kaynak linki
            $gen_book_words = (int) ($sr['book_words'] ?? 0);
        } elseif (!empty(tv_settings()['strict_mode']) && $api_provider !== 'anthropic' && !$is_single) {
            // KESİN BİLGİ MODU: tam metin yok → DeepSeek hafızadan YAZMAZ; doğrudan Claude'a
            // devredilir (Haiku, beklemeli, aramasız, katı istem). Claude kesin bilmiyorsa
            // kitap atlanır (bw_claude_fail). Bilgi Metni / kısa not / yer tutucu AÇILMAZ.
            if (empty($batch['books'][$idx]['claude_tried'])) {
                $q_why = '';
                if (bw_claude_queue($batch_file, $idx, $book, $author, $cl_target_words, $q_why)) return;
                // Claude'a gönderilemedi (anahtar/bağlantı) → teknik hata; sonra yeniden denenebilir.
                bw_update_book($batch_file, $idx, ['status' => 'error', 'error' => 'kaynak yok · ' . $q_why . ' (kesin bilgi modu: sayfa açılmadı)']);
                return;
            }
            bw_update_book($batch_file, $idx, ['status' => 'skipped', 'error' => 'kaynak yok, Claude metni yok → atlandı (kesin bilgi modu)']);
            return;
        } else {
            // Tam metin YOK — DeepSeek kaynağı bulup kaynak-temelli yazamadı.
            // SIRA (kullanıcı tercihi). ÖNEMLİ: Claude tam metni ASLA aramaz/okumaz;
            // kocaman kitabı okuyup üstüne kısa yazma israfı YOK — yalnız KENDİ
            // bilgisinden yazar. Kitabın tam metnini bulup okumak DeepSeek'in işi.
            //  1) Claude KENDİ bilgisinden UZUN özet — eseri GÜVENİLİR biliyorsa
            //     (bilmiyorsa kendi kaçışıyla UNKNOWN → '' döner). → 'claude'
            //  2) Claude da bilmiyorsa → Bilgi Metni:
            //       a) DeepSeek YALNIZ ÇEKİLEN KAYNAKTAN yazar (hafızadan doldurma
            //          KAPALI) + CLAUDE DENETLER (hakem anthropic) — DeepSeek sallarsa
            //          yayına çıkmasın. → 'bilgi-metni'
            //       b) DeepSeek yetersiz/uydurma → Claude aynı kaynaklardan. → 'claude-bilgi'
            //  3) Hiçbiri → yer tutucu (UYDURMA YOK).
            require_once __DIR__ . '/_anthropic.php';
            $ref_on = (($batch['referee'] ?? '1') !== '0');
            $info_hb = function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); };

            // 1) Model KENDİ bilgisinden uzun özet (arama/okuma YOK, yalnız hafıza).
            //    OpenRouter aktifse Qwen; Claude yalnız kullanıcı Anthropic seçtiyse.
            $cl_why = '';
            if ($api_provider !== 'anthropic') {
                // DEEPSEEK MODU (Claude yalnız kritik noktada): DeepSeek kitabı KESİN
                // biliyorsa kendi bilgisinden yazar; bilmiyorsa UNKNOWN → Bilgi Metni.
                // Burada Claude'a (web aramalı pahalı uzun özet) DÜŞÜLMEZ.
                $GLOBALS['ds_think'] = true;    // düşünerek yaz: yavaş ama daha az uydurma
                $cl = $claude_unknown ? '' : bw_or_overview($book, $author, $cl_target_words, $info_hb, $cl_why);
                $GLOBALS['ds_think'] = false;
                // KULLANICI SIRASI: DeepSeek kitabı kesin bilmiyorsa → Bilgi Metninden ÖNCE Claude'a devret
                // (Haiku, beklemeli Batch −%50, aramasız; biliyorsa geniş, kısmen biliyorsa bildiği kadar özet).
                if ($cl === '' && !$claude_unknown && !$is_single && empty($batch['books'][$idx]['claude_tried'])) {
                    $q_why = '';
                    if (bw_claude_queue($batch_file, $idx, $book, $author, $cl_target_words, $q_why)) return;
                    $cl_why = $cl_why ? ($cl_why . ' · ' . $q_why) : $q_why;
                }
                // KRİTİK NOKTA: kaynaksız (hafızadan) yazıldı → ucuz Claude (Haiku) denetler;
                // doğrulayamazsa yayınlanmaz, kaynaklı Bilgi Metni'ne geçilir.
                if ($cl !== '' && tls_anthropic_ready()) {
                    $acc0 = tls_claude_accuracy($book, $author, $cl, [
                        'trust_source' => false, 'model' => tls_claude_fast_model(), 'on_beat' => $info_hb,
                    ]);
                    if (!empty($acc0['ok']) && ($acc0['action'] ?? '') === 'block') {
                        $cl = ''; $cl_why = 'Claude denetimi: DeepSeek hafıza özeti doğrulanamadı';
                    } elseif (!empty($acc0['ok']) && ($acc0['action'] ?? '') === 'fixed' && trim((string) $acc0['text']) !== '') {
                        $cl = $acc0['text'];
                    }
                }
            } else {
                $cl = bw_overview_lastresort($book, $author, $batch_file, $idx, $cl_why, $cl_target_words, $use_batch, $api_provider, $is_single);
            }
            if ($cl === '') {
                bw_flag_problem($book, $author, $pre_cover, $pre_year, 'source_fallback', ($sr_trace ?: 'tam metin yok') . ' → doğrulanmış kaynaktan Bilgi Metni', $update_pid, $rewrite ? 'rewrite' : 'create');
            }
            if ($cl !== '') {
                $content = $cl;
                $gen_method = bw_model_method();   // modelin KENDİ bilgisinden UZUN özet
                bw_flag_problem($book, $author, $pre_cover, $pre_year, 'claude', 'tam metin yok → ' . bw_engine_name($api_provider) . ' kendi bilgisinden uzun özet', $update_pid, $rewrite ? 'rewrite' : 'create');
            } else {
                // 2) Hafızadan yazım kapalı/boş → DOĞRULANMIŞ kaynaktan Bilgi Metni.
                $info_prov = proto_deepseek_reachable() ? 'deepseek' : 'gemini';
                // 2a) DeepSeek YALNIZ çekilen kaynaktan + CLAUDE denetler (hakem).
                // Denetim: hakem (kısa karar) yeter; ayrıca Claude'a tüm metni yeniden
                // yazdırma (claude_accuracy) DeepSeek modunda kapalı — maliyet.
                $GLOBALS['ds_think'] = ($info_prov === 'deepseek');   // bilgi metni de düşünerek
                $ir = tls_info_generate($search_book, $author, [
                    'provider' => $info_prov, 'referee' => $ref_on, 'on_beat' => $info_hb,
                    'claude_accuracy' => ($api_provider === 'anthropic'),
                ]);
                $GLOBALS['ds_think'] = false;
                // 2b) DeepSeek yetersiz/uydurma bulundu → Claude aynı kaynaklardan yazsın.
                //     OpenRouter aktifken (kullanıcı Claude seçmediyse) Claude'a düşme (maliyet).
                if (!empty($ir['insufficient']) && tls_anthropic_ready() && !($api_provider !== 'anthropic' && tls_or_active()) && !($is_single && $api_provider !== 'anthropic')) {
                    bw_touch_hb($batch_file, $idx);
                    $ir2 = tls_info_generate($search_book, $author, [
                        'provider' => 'anthropic', 'model' => tls_claude_quality_model(), 'referee' => $ref_on, 'on_beat' => $info_hb,
                        'claude_accuracy' => false,   // Claude'un kendi metnini Claude'a tekrar denetletme
                    ]);
                    if (empty($ir2['insufficient']) && !empty($ir2['ok']) && trim((string) $ir2['md']) !== '') {
                        $ir = $ir2;
                        $gen_method = 'claude-bilgi';   // Claude, KAYNAKLARDAN bilgi metni yazdı
                        bw_flag_problem($book, $author, $pre_cover, $pre_year, 'claude-bilgi', 'DeepSeek yetersiz → bilgi metni Claude ile (kaynak-temelli)', $update_pid, $rewrite ? 'rewrite' : 'create');
                    }
                }
                // 2c) DEVİR: DeepSeek ne kaynaktan ne hafızadan yazabildi, kaynaklı Claude
                //     Bilgi Metni de olmadı → Claude son çare (yalnız toplu üretimde).
                // Claude devri ARAMASIZ (lean): yalnız kendi bilgisinden, bilmiyorsa UNKNOWN.
                // Web aramalı hali kitap başına ~20-25 sent tutuyordu (kullanıcı kararı).
                // BEKLEMELİ (Batch API, %50 ucuz) ve ASENKRON: istek gönderilir, kitap
                // 'claude_wait' olur, worker sıradaki kitaba geçer. Cevap gelince
                // bw_claude_poll kitabı Claude metniyle yeniden kuyruğa koyar.
                if ((!empty($ir['insufficient']) || empty($ir['ok']) || trim((string) $ir['md']) === '')
                    && $api_provider !== 'anthropic' && !$is_single
                    && empty($batch['books'][$idx]['claude_tried'])) {
                    $q_why = '';
                    if (bw_claude_queue($batch_file, $idx, $book, $author, $cl_target_words, $q_why)) return;
                    $cl_why = $cl_why ? ($cl_why . ' · ' . $q_why) : $q_why;
                }
                if (!empty($ir['insufficient']) || empty($ir['ok']) || trim((string) $ir['md']) === '') {
                    // 3) Kaynak yetersiz. DOĞRULUK ÖNCE: uydurma UZUN özet YOK. Ama boş
                    //    hata da verme — doğrulanmış katalog künyesine dayalı KISA, dürüst
                    //    bir not yaz (varsa) ve 'sorunlu' işaretle. Yoksa yer tutucu/atla.
                    $note3 = bw_author_note_any($book, $author, $info_hb, $api_provider, $is_single);
                    if ($note3 !== '') {
                        // Kısa dürüst not bulundu → normal yayın akışına düş (return yok).
                        $content = bw_clean_content($note3);
                        $gen_method = 'bilgi-notu';
                        bw_flag_problem($book, $author, $pre_cover, $pre_year, 'shortnote', 'kaynak yetersiz → kısa dürüst not (doğruluk-önce; uydurma yok)', $update_pid, $rewrite ? 'rewrite' : 'create');
                    } else {
                        $ph_reason = 'kaynak yok · ' . ($cl_why ?: ($ir['error'] ?? $sr_trace));
                        if ($rewrite && $update_pid) {
                            $ph = bw_placeholder_html($book, $author);
                            [$rp] = bw_wp("$wp_api/$ep/$update_pid", 'POST', ['content' => $ph, 'status' => 'publish'], $auth, 60);
                            bw_flag_problem($book, $author, $pre_cover, $pre_year, 'placeholder', $ph_reason, $update_pid, 'rewrite');
                            bw_update_book($batch_file, $idx, ['status'=>'done','post_id'=>$update_pid,'post_url'=>$rp['link']??'','edit_url'=>rtrim(WP_URL,'/').'/wp-admin/post.php?post='.$update_pid.'&action=edit','error'=>'kaynak yok → yer tutucu · '.($cl_why?:'—'),'placeholder'=>1,'method'=>'yer-tutucu']);
                            return;
                        }
                        bw_flag_problem($book, $author, $pre_cover, $pre_year, 'unknown', $ph_reason, 0, 'create');
                        $content = bw_placeholder_html($book, $author);   // yer tutucu SAYFA (noindex)
                        $gen_method = 'yer-tutucu';
                    }
                } else {
                    $content = bw_clean_content($ir['md']);
                    if (!empty($ir['shortnote'])) bw_flag_problem($book, $author, $pre_cover, $pre_year, 'shortnote', 'kaynaksız kısa not (tam metin yok, Wikipedia zayıf)', $update_pid, $rewrite ? 'rewrite' : 'create');
                }
            }
        }
    } elseif ($type === 'info') {
        require_once __DIR__ . '/_info.php';
        require_once __DIR__ . '/_anthropic.php';   // model id yardımcıları
        bw_touch_hb($batch_file, $idx);
        // Anthropic seçiliyse ana makaleyi yazacak Claude modeli (haiku/sonnet).
        $info_cmodel = ($api_provider === 'anthropic')
            ? (($claude_model === 'haiku') ? tls_claude_fast_model() : tls_claude_quality_model())
            : '';
        $ir = tls_info_generate($search_book, $author, [
            'provider' => in_array($api_provider, ['anthropic', 'gemini'], true) ? $api_provider : 'deepseek',
            'model'    => $info_cmodel,
            'referee'  => (($batch['referee'] ?? '1') !== '0'),   // kademeli hakem (Gemini→Claude)
            'claude_accuracy' => false,   // hakem yeter; tüm metni Claude'a yeniden yazdırma (maliyet)
            'on_beat'  => function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); },
        ]);
        if (!empty($ir['insufficient'])) {
            // İki neden olabilir: (a) güvenilir kaynak yok, (b) HAKEM metni
            // uydurma bulup reddetti. İkisinde de UYDURMA yayına çıkmaz.
            $ref_fab = (($ir['referee']['verdict'] ?? '') === 'fabricated');
            $pr_probs = $ref_fab ? implode(' | ', array_slice($ir['referee']['problems'] ?? [], 0, 3)) : '';
            $pr_reason = $ref_fab
                ? ('hakem uydurma buldu (' . ($ir['referee']['judge'] ?? '?') . ')' . ($pr_probs ? ': ' . $pr_probs : ''))
                : 'kaynak yetersiz (bilgi metni)';
            // SON ÇARE 1: Model eseri güvenilir biliyorsa uzun özet yazsın.
            //             OpenRouter aktifse Qwen; Claude yalnız Anthropic seçiliyse.
            $cl_why2 = '';
            $cl = bw_overview_lastresort($book, $author, $batch_file, $idx, $cl_why2, $cl_target_words, $use_batch, $api_provider, $is_single);
            // SON ÇARE 2: Uzun özet yazamasa bile DÜRÜST kısa bilgi/bağlam notu
            // yaz (uydurma yok). Boş "hata" YOK — az da olsa içerik.
            if ($cl === '') {
                $note2 = bw_author_note_any($book, $author, function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); }, $api_provider, $is_single);
                if ($note2 !== '') { $content = $note2; $gen_method = 'bilgi-notu';
                    bw_flag_problem($book, $author, $pre_cover, $pre_year, 'shortnote', 'kaynak yetersiz → kısa bilgi/bağlam notu (uydurma yok)', $update_pid, $rewrite ? 'rewrite' : 'create'); }
            }
            if ($cl !== '') {
                $content = $cl;
                $gen_method = bw_model_method();   // modelin KENDİ bilgisinden UZUN özet
                bw_flag_problem($book, $author, $pre_cover, $pre_year, 'claude', 'kaynak yok → ' . bw_engine_name($api_provider) . ' kendi bilgisinden uzun özet', $update_pid, $rewrite ? 'rewrite' : 'create');
            } elseif (trim((string) ($content ?? '')) !== '') {
                // bilgi-notu yazıldı → aşağıda normal yayınlanır (hata yok).
            } else {
                // Rewrite'ta yer tutucu (yayında kalsın), create'te atla.
                if ($rewrite && $update_pid) {
                    $ph = bw_placeholder_html($book, $author);
                    [$rp] = bw_wp("$wp_api/$ep/$update_pid", 'POST', ['content' => $ph, 'status' => 'publish'], $auth, 60);
                    bw_flag_problem($book, $author, $pre_cover, $pre_year, ($ref_fab ? 'referee' : 'placeholder'), $pr_reason, $update_pid, 'rewrite');
                    bw_update_book($batch_file, $idx, [
                        'status' => 'done', 'post_id' => $update_pid, 'post_url' => $rp['link'] ?? '',
                        'edit_url' => rtrim(WP_URL, '/') . '/wp-admin/post.php?post=' . $update_pid . '&action=edit',
                        'error' => ($ref_fab ? 'hakem uydurma buldu → yer tutucu (yayında)' : 'kaynak yetersiz → yer tutucu (yayında)'),
                        'placeholder' => 1, 'method' => 'yer-tutucu',
                    ]);
                    return;
                }
                bw_flag_problem($book, $author, $pre_cover, $pre_year, ($ref_fab ? 'referee' : 'unknown'), $pr_reason, 0, 'create');
                bw_update_book($batch_file, $idx, ['status' => 'error', 'error' => ($ref_fab ? ('hakem uydurma buldu: ' . $pr_probs) : 'kaynak yetersiz: güvenilir bilgi bulunamadı (bilgi metni)')]);
                return;
            }
        } else
        if (empty($ir['ok']) || trim((string) $ir['md']) === '') {
            $gen_error = 'bilgi metni üretilemedi: ' . ($ir['error'] ?? 'boş');
        } else {
            $content = bw_clean_content($ir['md']);
            // Kaynaksız KISA NOT (modelin bilgisinden) → yayınlanır ama sorunlu
            // listeye 'shortnote' olarak düşer: sonra daha iyi kaynak/modelle
            // zenginleştirmek istersen elinde liste olur.
            if (!empty($ir['shortnote'])) {
                bw_flag_problem($book, $author, $pre_cover, $pre_year, 'shortnote', 'kaynaksız kısa not (modelin bilgisi)', $update_pid, $rewrite ? 'rewrite' : 'create');
            }
        }
    } else {

    $accumulated = '';
    $part_words  = (int)ceil($target_words / max(1, $parts));

    /* ── GROUNDING: gerçek katalog açıklamasını üretime KAYNAK ver ───────────
       Model ezberden değil, dış kaynağın DOĞRULANMIŞ tanıtımından yazsın →
       uydurma büyük ölçüde kesilir. Kaynak yoksa blok boş kalır (model eski
       davranışına döner, dürüstlük prompt'u yine geçerli). */
    $ground = '';
    // ANALİZ (kaynak merkezli): gerçek metinden çıkarılmış SADIK ÖZET varsa,
    // analiz doğrudan ona dayanır — en güçlü grounding (uydurma değil, gerçek metin).
    if ($analysis_digest !== '') {
        $ground = "\n\n=== VERIFIED SOURCE-BASED SUMMARY OF THE ACTUAL BOOK ==="
            . " (faithfully derived from the real text of the work)\n"
            . "Base your ANALYSIS on THIS material — the book's actual content as "
            . "summarized from its real text. Analyse and interpret what is genuinely "
            . "here; do NOT introduce plot points, characters, or claims not supported "
            . "by it.\n\n" . mb_substr($analysis_digest, 0, 9000)
            . "\n=== END SOURCE MATERIAL ===";
        $gen_method = 'kaynak-temelli analiz';   // gerçek metne dayalı — CSV'de ayrı görünür
        $gen_source = $adg_source;
        $gen_source_url = $adg_url;
    } elseif (is_array($src)) {
        $sd = trim((string) ($src['desc'] ?? ''));
        $sy = $src['year'] ?? null;
        $ssub = implode(', ', array_slice((array) ($src['subjects'] ?? []), 0, 6));
        if ($sd !== '') {
            $ground = "\n\n=== VERIFIED SOURCE MATERIAL (from a book catalog) ===\n"
                . "Use ONLY this verified description plus well-established facts as your basis. "
                . "Do NOT invent characters, plot points, chapters, or arguments that are not supported by this material or by widely-known facts about the work. "
                . "If the material is thin, write a shorter, factual overview rather than filling gaps with invention.\n"
                . ($sy ? "First published: {$sy}\n" : '')
                . ($ssub !== '' ? "Subjects: {$ssub}\n" : '')
                . "Description:\n" . mb_substr($sd, 0, 2000) . "\n=== END SOURCE MATERIAL ===";
        } elseif (!empty($src['real'])) {
            // Açıklama yok ama kitap gerçek: en azından yıl/konu bağla + uydurma yasağı.
            $ground = "\n\nNOTE: This is a real, catalogued work"
                . ($sy ? " (first published {$sy})" : '')
                . ($ssub !== '' ? ", subjects: {$ssub}" : '')
                . ". If you do not reliably know its actual contents, write a SHORT factual overview based on what is genuinely established — do NOT invent characters, plot, or chapter details.";
        }
    }

    for ($k = 1; $k <= $parts; $k++) {
        bw_touch_hb($batch_file, $idx);   // ucuz canlılık damgası (her parçadan önce)
        $headings = [];
        if ($accumulated !== '') {
            preg_match_all('/^### (.+)$/m', $accumulated, $mh);
            $headings = $mh[1] ?? [];
        }
        $tail = $accumulated !== '' ? mb_substr($accumulated, -700) : '';

        // ZORUNLU ANTI-META (kısa): AI hitabı/itirafı asla. Uzun tutmaya gerek yok
        // — çıktı filtresi (bw_clean_content) zaten yedek. Az token, net kural.
        $anti_meta = "\n\nWrite ENTIRELY IN ENGLISH — even if the book or source is in "
          . "another language, write in English; never output in the original language. "
          . "Write only about the work, as a human reference author. "
          . "Never mention yourself, an AI, or your knowledge/limits, and never "
          . "address the reader (no 'As an AI', 'I cannot', 'A note on the limits…'). "
          . "Omit what you don't know silently. NEVER invent, translate, paraphrase, "
          . "or reconstruct a quotation from the work — do NOT include any direct "
          . "quote or blockquote unless it is copied word-for-word from source text "
          . "you were actually given; you were not given the work's text here, so use "
          . "NO quotations at all.";

        $pr = $template
            . "\n\nBook: {$book}\nAuthor: {$author}"
            . $ground
            . $anti_meta
            . bw_part_instruction($k, $parts, $headings, $tail, $part_words);

        // Streaming üretim: yanıt parça parça gelirken HER chunk'ta heartbeat'i
        // tazele. Böylece worker, 280sn'ye varan uzun üretim sırasında "ölü"
        // sanılmaz; canlılık eşiği düşük tutulabilir → takılan batch hızla
        // kurtarılır. (Eskiden bloklu istek heartbeat'i tazeleyemediğinden eşik
        // 7 dk olmak zorundaydı ve takılma penceresi bu yüzden çok uzundu.)
        $piece    = '';
        $sbuf     = '';
        $raw_tail = '';
        $stream_cb = function($c, $chunk) use (&$piece, &$sbuf, &$raw_tail, $batch_file, $idx) {
            $raw_tail = substr($raw_tail . $chunk, -2000);   // hata teşhisi için son gövde
            $sbuf .= $chunk;
            while (($p = strpos($sbuf, "\n")) !== false) {
                $line = trim(substr($sbuf, 0, $p));
                $sbuf = substr($sbuf, $p + 1);
                if (strpos($line, 'data:') !== 0) continue;
                $j = trim(substr($line, 5));
                if ($j === '' || $j === '[DONE]') continue;
                $ev = json_decode($j, true);
                if (isset($ev['choices'][0]['delta']['content'])) {
                    $piece .= $ev['choices'][0]['delta']['content'];
                }
            }
            bw_touch_hb($batch_file, $idx);   // her chunk = canlılık damgası
            return strlen($chunk);
        };
        // Hem bağlantı hatası (timeout/SSL) hem BOŞ YANIT geçicidir → 3 kez dene.
        // ÖNEMLİ: Eskiden yalnız bağlantı hatası tekrarlanıyordu; bir ara parça
        // boş dönerse döngü SESSİZCE kırılıp yalnız önceki parçalar yayınlanıyordu
        // → istenen 8000 kelime yerine ~3000 kelimelik "başarılı" yazı çıkıyordu.
        // Parça TAM mı geldi? Akış ortada koparsa gövde dolu ama cümle yarım
        // kalıyordu ve bu "başarılı" sayılıp yayınlanıyordu. Ara parçalarda
        // prompt son satır olarak %%PART_END%% istiyor — yoksa yanıt kesilmiş
        // demektir. Son parçada böyle bir işaret yok, orada cümlenin düzgün
        // bitip bitmediğine bakılır.
        $piece_complete = function($raw) use ($k, $parts) {
            if (trim($raw) === '') return false;
            if ($k < $parts) return strpos($raw, '%%PART_END%%') !== false;
            $t = rtrim(preg_replace('/[*_\s]+$/u', '', $raw));
            return $t !== '' && mb_strpos('.!?"\'»)”’…', mb_substr($t, -1, 1, 'UTF-8'), 0, 'UTF-8') !== false;
        };

        $cerr = ''; $piece_ok = false; $piece_partial = '';
        for ($try = 1; $try <= 3; $try++) {
            $piece = ''; $sbuf = ''; $raw_tail = '';   // her denemede buffer sıfırla
            if ($api_provider === 'anthropic') {
                /* ── CLAUDE ile ÜRETİM (kaliteli içerik) ──────────────────
                   DeepSeek'in kalitesi yetmediğinde ana metni Claude yazar.
                   Bloklu çağrı; canlılık için önce/sonra + on_beat ile heartbeat
                   tazelenir. Yoklama ve meta yine DeepSeek (maliyet böl). */
                require_once __DIR__ . '/_anthropic.php';
                bw_touch_hb($batch_file, $idx);
                $cm = ($claude_model === 'haiku') ? tls_claude_fast_model() : tls_claude_quality_model();
                $cres = tls_claude('', $pr, [
                    'model'       => $cm,
                    'max_tokens'  => 8000,
                    'temperature' => 0.4,
                    'timeout'     => 240,
                    'retries'     => 1,            // dış döngü zaten 3 kez deniyor
                    'on_beat'     => function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); },
                    'batch'       => $use_batch,   // "Anthropic Batch" seçiliyse −%50 async yol
                ]);
                bw_touch_hb($batch_file, $idx);
                if (!empty($cres['ok'])) { $piece = (string) $cres['text']; $cerr = ''; }
                else { $cerr = 'Claude: ' . ($cres['error'] ?? 'boş yanıt'); $raw_tail = $cerr; }
            } elseif ($api_provider === 'gemini') {
                /* ── GEMINI ile ÜRETİM (ucuz + hızlı alternatif) ───────────
                   Bloklu çağrı; canlılık için on_beat ile heartbeat tazelenir.
                   2.5-flash düşünen model → istemci varsayılan thinkingBudget=0
                   ile düşünmeyi kapatır (maliyet). Yoklama/meta yine DeepSeek. */
                require_once __DIR__ . '/_gemini.php';
                bw_touch_hb($batch_file, $idx);
                $gres = tls_gemini('', $pr, [
                    'max_tokens'  => 16000,
                    'temperature' => 0.4,
                    'timeout'     => 240,
                    'retries'     => 1,            // dış döngü zaten 3 kez deniyor
                    'on_beat'     => function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); },
                ]);
                bw_touch_hb($batch_file, $idx);
                if (!empty($gres['ok'])) { $piece = (string) $gres['text']; $cerr = ''; }
                else { $cerr = 'Gemini: ' . ($gres['error'] ?? 'boş yanıt'); $raw_tail = $cerr; }
            } else {
            /* ── UCUZ MOTOR (akışlı) ──────────────────────────────────────
               OpenRouter (Qwen vb.) panelden açıksa ana metni ONA yazdır —
               sunucu DeepSeek'e doğrudan bağlanamadığı için asıl yol budur.
               Aksi halde doğrudan DeepSeek (engel kalkınca otomatik). Her iki
               uç da OpenAI-uyumlu akış (choices[].delta.content) döndürür. */
            require_once dirname(__DIR__) . '/or-config.php';
            if (tls_or_active()) {
                $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true, CURLOPT_TIMEOUT => 280, CURLOPT_CONNECTTIMEOUT => 20,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json','Authorization: Bearer '.tls_or_key(),
                        'HTTP-Referer: https://thetelos.org','X-Title: The Telos'],
                    CURLOPT_POSTFIELDS => json_encode(['model'=>tls_or_model(),'max_tokens'=>16000,'stream'=>true,'messages'=>[['role'=>'user','content'=>$pr]]], JSON_UNESCAPED_UNICODE),
                    CURLOPT_WRITEFUNCTION => $stream_cb,
                ]);
            } else {
                $ch = curl_init(DEEPSEEK_API_URL);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true, CURLOPT_TIMEOUT => 280,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json','Authorization: Bearer '.DEEPSEEK_KEY],
                    CURLOPT_POSTFIELDS => json_encode(['model'=>(in_array(DEEPSEEK_MODEL,['deepseek-chat','deepseek-reasoner'],true)?'deepseek-v4-flash':DEEPSEEK_MODEL),'max_tokens'=>16000,'stream'=>true,'messages'=>[['role'=>'user','content'=>$pr]]]),
                    CURLOPT_WRITEFUNCTION => $stream_cb,
                ]);
            }
            curl_exec($ch); $cerr = curl_error($ch); curl_close($ch);
            }

            if (!$cerr) {
                if ($piece_complete($piece)) {
                    $piece = trim(str_replace('%%PART_END%%', '', $piece));
                    $piece_ok = true;
                    break;                                  // parça eksiksiz geldi
                }
                // Gövde var ama yarım (akış koptu / model kesildi): en dolusunu
                // sakla, son çare olarak onu kullanacağız.
                $cand = trim(str_replace('%%PART_END%%', '', $piece));
                if (mb_strlen($cand, 'UTF-8') > mb_strlen($piece_partial, 'UTF-8')) $piece_partial = $cand;
            }
            if ($try < 3) { bw_touch_hb($batch_file, $idx); sleep(3); }
        }

        if (!$piece_ok) {
            if ($piece_partial !== '') {
                // 3 denemede de tam gelmedi ama elimizde gövde var: metni
                // çöpe atmak yerine yarım cümleyi kırpıp yayınla ve İŞARETLE.
                $piece_partial = preg_replace('/(?<=[.!?"\'”’)])[^.!?]*$/u', '', $piece_partial);
                $piece_partial = rtrim($piece_partial);
                if ($piece_partial !== '') {
                    $piece      = $piece_partial;
                    $piece_ok   = true;
                    $part_warn  = "eksik: Part {$k}/{$parts} yarım geldi (3 deneme) — yarım cümle kırpıldı";
                }
            }
        }

        if (!$piece_ok) {
            if ($k === 1) {
                // İlk parça hiç gelmedi → kitap üretilemedi. Sağlayıcı adını
                // DOĞRU yaz (Claude seçiliyken "DeepSeek" demek yanıltıyordu).
                $prov = ($api_provider === 'anthropic') ? 'Claude' : (($api_provider === 'gemini') ? 'Gemini' : 'DeepSeek');
                $errj = json_decode($raw_tail, true);
                $gen_error = $cerr
                    ? "$prov Part {$k} bağlantı hatası (3 deneme): {$cerr}"
                    : "$prov Part {$k} (3 deneme): " . ($errj['error']['message'] ?? 'boş yanıt');
            } else {
                // Ara/son parça gelmedi → elimizdeki kısmı yayınla AMA işaretle,
                // yoksa kısa içerik "tam" sanılıp fark edilmiyor.
                $part_warn = "eksik: Part {$k}/{$parts} boş döndü (3 deneme) — içerik hedeflenenden kısa";
            }
            break;
        }

        if ($k > 1) {
            $piece = preg_replace('/^# [^\n]+\n+/m',  '', $piece, 1);
            $piece = preg_replace('/^## [^\n]+\n+/m', '', $piece, 1);
            $piece = ltrim($piece);
        }
        $accumulated = $accumulated === '' ? $piece : ($accumulated . "\n\n" . $piece);
    }

    if ($accumulated !== '') $content = bw_clean_content($accumulated);

    /* ── HAKEM (özet + ANALİZ): kaynağa-sadakat uydurma denetimi ─────────────
       AYNI DİSİPLİN: source/info tipinde hakem tls_info_generate içinde vardı;
       artık özet/analiz de aynı denetimden geçer. Üretilen metni, elimizdeki
       DOĞRULANMIŞ katalog malzemesiyle (dossier) kıyaslar; hakem "uydurma özgül
       iddia" bulursa YAYINLAMAYIZ → rewrite'ta dürüst yer tutucu, create'te atla.
       Kaynak (dossier) yoksa hakem 'skip' → engellemez (dürüstlük prompt'u +
       mekanik kapı yine geçerli). Batch 'referee' kapalıysa çalışmaz. */
    $ref_dossier = '';
    if ($analysis_digest !== '') {
        // Kaynak-temelli analiz: hakem, analizi GERÇEK metin özetiyle kıyaslar.
        $ref_dossier = mb_substr($analysis_digest, 0, 9000);
    } elseif (is_array($src)) {
        $rsd = trim((string) ($src['desc'] ?? ''));
        $rsy = $src['year'] ?? null;
        $rsub = implode(', ', array_slice((array) ($src['subjects'] ?? []), 0, 8));
        if ($rsd !== '' || $rsub !== '' || $rsy) {
            $ref_dossier = trim(
                ($rsy ? "First published: {$rsy}\n" : '') .
                ($rsub !== '' ? "Subjects: {$rsub}\n" : '') .
                ($rsd !== '' ? "Description:\n" . mb_substr($rsd, 0, 4000) : '')
            );
        }
    }
    if (($batch['referee'] ?? '1') !== '0' && $ref_dossier !== '' && trim((string) $content) !== '') {
        require_once __DIR__ . '/_referee.php';
        bw_touch_hb($batch_file, $idx);
        $rf = tls_referee($content, $ref_dossier, $book, $author, ['primary' => 'gemini', 'escalate' => 'anthropic']);
        bw_touch_hb($batch_file, $idx);
        if (($rf['verdict'] ?? '') === 'fabricated') {
            $rf_probs = implode(' | ', array_slice($rf['problems'] ?? [], 0, 3));
            if ($rewrite && $update_pid) {
                $ph = bw_placeholder_html($book, $author);
                [$rp] = bw_wp("$wp_api/$ep/$update_pid", 'POST', ['content' => $ph, 'status' => 'publish'], $auth, 60);
                bw_flag_problem($book, $author, $pre_cover, $pre_year, 'referee', 'hakem uydurma buldu (' . ($rf['judge'] ?? '?') . ')' . ($rf_probs ? ': ' . $rf_probs : ''), $update_pid, 'rewrite');
                bw_update_book($batch_file, $idx, [
                    'status' => 'done', 'post_id' => $update_pid, 'post_url' => $rp['link'] ?? '',
                    'edit_url' => rtrim(WP_URL, '/') . '/wp-admin/post.php?post=' . $update_pid . '&action=edit',
                    'error' => 'hakem uydurma buldu → yer tutucu (yayında)', 'placeholder' => 1, 'method' => 'yer-tutucu',
                ]);
                return;
            }
            bw_flag_problem($book, $author, $pre_cover, $pre_year, 'referee', 'hakem uydurma buldu: ' . $rf_probs, 0, 'create');
            bw_update_book($batch_file, $idx, ['status' => 'error', 'error' => 'hakem uydurma buldu: ' . $rf_probs]);
            return;
        }
    }

    /* ── CLAUDE BİLGİ-DENETİMİ (özet/analiz) ──────────────────────────────
       Kaynağa-sadakat hakeminden sonra, eseri bilen Claude ince hataları
       (tür/tarih/akım-atfı/karıştırma/abartı) düzeltir. İçerik tamamen FARKLI
       kişi/eser hakkındaysa (wrongsubject → action 'block') yayınlanmaz:
       rewrite'ta yer tutucu (yayında), create'te atla. Aksi halde yalnız düzeltir. */
    if (!empty(tv_settings()['claude_accuracy']) && trim((string) $content) !== '') {
        require_once __DIR__ . '/_anthropic.php';
        if (tls_anthropic_ready()) {
            bw_touch_hb($batch_file, $idx);
            $acc = tls_claude_accuracy($book, $author, $content, [
                'trust_source' => true, 'dossier' => $ref_dossier,
                'on_beat' => function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); },
            ]);
            bw_touch_hb($batch_file, $idx);
            if (!empty($acc['ok']) && ($acc['action'] ?? '') === 'block') {
                if ($rewrite && $update_pid) {
                    $ph = bw_placeholder_html($book, $author);
                    [$rp] = bw_wp("$wp_api/$ep/$update_pid", 'POST', ['content' => $ph, 'status' => 'publish'], $auth, 60);
                    bw_flag_problem($book, $author, $pre_cover, $pre_year, 'wrong_subject', ($acc['error'] ?: 'farklı kişi/eser (yanlış kaynak)'), $update_pid, 'rewrite');
                    bw_update_book($batch_file, $idx, [
                        'status' => 'done', 'post_id' => $update_pid, 'post_url' => $rp['link'] ?? '',
                        'edit_url' => rtrim(WP_URL, '/') . '/wp-admin/post.php?post=' . $update_pid . '&action=edit',
                        'error' => 'yanlış kişi/eser → yer tutucu (yayında)', 'placeholder' => 1, 'method' => 'yer-tutucu',
                    ]);
                    return;
                }
                bw_flag_problem($book, $author, $pre_cover, $pre_year, 'wrong_subject', ($acc['error'] ?: 'farklı kişi/eser (yanlış kaynak)'), 0, 'create');
                bw_update_book($batch_file, $idx, ['status' => 'error', 'error' => 'yanlış kişi/eser (yanlış kaynak) → atlandı']);
                return;
            }
            if (!empty($acc['ok']) && ($acc['action'] ?? '') === 'fixed' && trim((string) $acc['text']) !== '') {
                $content = $acc['text'];
            }
        }
    }
    }   // ── /walkthrough (type !== 'info') ──
    }   // ── /if (empty($skip_generation)) — Claude son-çare içeriği hazırsa üretim atlandı ──

    if ($gen_error || !$content) {
        bw_flag_problem($book, $author, $pre_cover, $pre_year, 'gen_error', $gen_error ?: 'Boş içerik', $update_pid, $rewrite ? 'rewrite' : 'create');
        bw_update_book($batch_file, $idx, ['status'=>'error','error'=>$gen_error ?: 'Boş içerik']);
        return;
    }

    /* ── ÜRETİM REDDİ → KİTABI ATLA (post OLUŞTURMA) ──────────────────
       Model üretim baskısı altında bile eseri güvenilir tanımadığını
       bildirebiliyor: tek satır "CANNOT VERIFY: …" ya da "I cannot produce
       this…". Bu bir İÇERİK DEĞİL, reddin kendisidir.

       Eskiden bu tek satır boş sayılmıyor (yukarıdaki !$content tutmuyor),
       meta/kapak için boşa API harcanıyor ve yayın kapısı onu TASLAK yapıyordu
       — yani WP'de "CANNOT VERIFY…" gövdeli çöp bir taslak birikiyordu.
       Kullanıcının istediği açık: bilgi yoksa kitabı SİTEYE HİÇ EKLEME, atla.
       Reddi burada, meta/kapak/yayından ÖNCE yakalayıp kitabı 'error'
       (atlandı) işaretliyoruz; hiçbir post oluşmuyor, API da boşa gitmiyor. */
    require_once __DIR__ . '/_checks.php';
    if (($refusal = ca_check_refusal($content)) !== '') {
        if ($rewrite && $update_pid) {
            // Yeniden yaz modu: model eseri tanımıyor. YAYINDAN ALMA — yazı
            // yayında kalsın (link/trafik ölmesin). Gövdeye yer-tutucu koy
            // (eski uydurma içerik de temizlenir), sorunlu listeye ekle.
            $ph = bw_placeholder_html($book, $author);
            [$rp, $rc] = bw_wp("$wp_api/$ep/$update_pid", 'POST', ['content' => $ph, 'status' => 'publish'], $auth, 60);
            bw_flag_problem($book, $author, $pre_cover, $pre_year, 'placeholder', $refusal, $update_pid, 'rewrite');
            bw_update_book($batch_file, $idx, [
                'status'   => 'done',
                'post_id'  => $update_pid,
                'post_url' => $rp['link'] ?? '',
                'edit_url' => rtrim(WP_URL, '/') . '/wp-admin/post.php?post=' . $update_pid . '&action=edit',
                'error'    => 'model tanımadı → yer tutucu kondu (yayında)',
                'placeholder' => 1, 'method' => 'yer-tutucu',
            ]);
            return;
        }
        bw_flag_problem($book, $author, $pre_cover, $pre_year, 'refused', $refusal, 0, 'create');
        bw_update_book($batch_file, $idx, [
            'status' => 'error',
            'error'  => 'DOĞRULANAMADI: model eseri güvenilir tanımadı, atlandı — ' .
                        mb_substr($refusal, 0, 160),
        ]);
        return;
    }

    /* ── YENİDEN YAZ: YALNIZ GÖVDEYİ GÜNCELLE ────────────────────────────────
       Kullanıcı isteği: başlık (H1), kapak, açıklama (excerpt/meta), kategori,
       yazar AYNEN kalsın — hem hız hem gereksiz API yok. Sadece `content`
       güncellenir. Bu blok döndüğü için aşağıdaki meta/kapak/yazar/oluşturma
       kodunun hiçbiri rewrite modunda ÇALIŞMAZ. */
    if ($rewrite && $update_pid) {
        // İçerikteki H1'i at (tema post başlığını zaten H1 gösterir — orijinalde de böyle).
        $rw = preg_replace('/^# \*\*[^\n]+\*\*\n*/m', '', $content, 1);
        $rw = preg_replace('/^# [^\n]+\n*/m', '', $rw, 1);
        $rw_html = bw_md2html(ltrim($rw));

        // Mekanik kapı (BEDAVA, hızlı): yarım/kesik/prompt-dökümü yeni içeriği
        // yayına salma. Olgu denetimi (API) burada YOK — hız için; dürüstlük
        // prompt'u + ret kontrolü uyduruğu zaten büyük ölçüde eliyor.
        require_once __DIR__ . '/_verify.php';
        // Mekanik kapı (BEDAVA): içerik yarım/kesik/prompt-dökümü mü? ARTIK
        // TASLAĞA ÇEKMİYORUZ (hiçbir yazı yayından alınmaz). Kusurlu geldiyse
        // MEVCUT yazının üstüne YAZMA — eski (iyi olabilecek) gövdeyi koru,
        // sorunlu listeye ekle, sonra yeniden denenir. Böylece ne link ölür
        // ne de yerine bozuk metin geçer.
        if (tv_settings()['gate']) {
            $g = tv_gate($book, $author, $rw_html, ['min_words' => ($type === 'info' ? 120 : 300), 'skip_factcheck' => true]);
            if (!$g['pass']) {
                $why = implode(' | ', $g['reasons'] ?? []);   // HANGİ kontrol tetiklendi → görünür yap
                /* ── ESKİ GÖVDEYİ DE DENETLE (kritik düzeltme) ──────────────────
                   "Koru" kararı eskiden ESKİ gövdeyi hiç denetlemeden yayında
                   tutuyordu. Ama eski gövde çoğu zaman tam da temizlemeye
                   çalıştığımız eski-nesil içerik: scaffold etiketleri (LOCATE/
                   PRESENT/CLARIFY), uydurma, parça işaretleri. Onu yayında tutmak
                   yer tutucudan BETERDİR (okuyucu uydurmayı gerçek sanır).
                   Kural: eski gövde bu bedava mekanik kapıdan da geçemiyorsa
                   KORUMA — dürüst yer tutucu koy. Geçiyorsa (mekanik temizse)
                   koru; yine de sorunlu listede kalır, sonra yeniden denenir. */
                $og = bw_wp("$wp_api/$ep/$update_pid?_fields=content&context=view", 'GET', [], $auth, 30);
                $old_html  = is_array($og[0]) ? (string) ($og[0]['content']['rendered'] ?? '') : '';
                $old_flaws = bw_mech_flaws($old_html);
                if ($old_flaws) {
                    // Eski gövde de kusurlu → koruma, yer tutucu koy (dürüst).
                    $ph = bw_placeholder_html($book, $author);
                    [$rp] = bw_wp("$wp_api/$ep/$update_pid", 'POST', ['content' => $ph, 'status' => 'publish'], $auth, 60);
                    bw_flag_problem($book, $author, $pre_cover, $pre_year, 'placeholder', 'yeni kusurlu + ESKİ de kusurlu (' . implode(', ', array_slice($old_flaws, 0, 3)) . ') → yer tutucu', $update_pid, 'rewrite');
                    bw_update_book($batch_file, $idx, [
                        'status'   => 'done',
                        'post_id'  => $update_pid,
                        'post_url' => $rp['link'] ?? '',
                        'edit_url' => rtrim(WP_URL, '/') . '/wp-admin/post.php?post=' . $update_pid . '&action=edit',
                        'error'    => 'yeni kusurlu, eski gövde de kusurlu (' . implode(', ', array_slice($old_flaws, 0, 2)) . ') → yer tutucu (yayında)',
                        'placeholder' => 1, 'method' => 'yer-tutucu',
                    ]);
                    return;
                }
                /* ── ŞÜPHELİ REDO: ESKİYİ KORUMA (no_keep) ───────────────────────
                   Kullanıcı ŞÜPHELİ (yanlış-kaynak) yazıları REPLACE etmek için
                   yeniden yazdırıyorsa, eski gövde GÜVENİLMEZDİR — mekanik temiz
                   olsa bile (yanlış kaynaktan yazılmış olabilir). Onu "koru"
                   demek redo'nun amacını çöpe atar. Bu modda: yeni içerik
                   olmadıysa eskiyi tutma, DÜRÜST yer tutucu koy. */
                if (!empty($batch['no_keep'])) {
                    $ph = bw_placeholder_html($book, $author);
                    [$rp] = bw_wp("$wp_api/$ep/$update_pid", 'POST', ['content' => $ph, 'status' => 'publish'], $auth, 60);
                    bw_flag_problem($book, $author, $pre_cover, $pre_year, 'placeholder', 'şüpheli redo · yeni kusurlu (' . $why . ') → eski korunmadı, yer tutucu', $update_pid, 'rewrite');
                    bw_update_book($batch_file, $idx, [
                        'status'   => 'done', 'post_id' => $update_pid, 'post_url' => $rp['link'] ?? '',
                        'edit_url' => rtrim(WP_URL, '/') . '/wp-admin/post.php?post=' . $update_pid . '&action=edit',
                        'error'    => 'şüpheli redo: yeni içerik üretilemedi → yer tutucu (eski güvenilmez, korunmadı)',
                        'placeholder' => 1, 'method' => 'yer-tutucu',
                    ]);
                    return;
                }
                bw_flag_problem($book, $author, $pre_cover, $pre_year, 'gen_error', 'içerik kusurlu (kapı): ' . $why, $update_pid, 'rewrite');
                bw_update_book($batch_file, $idx, [
                    'status'   => 'done',
                    'post_id'  => $update_pid,
                    'edit_url' => rtrim(WP_URL, '/') . '/wp-admin/post.php?post=' . $update_pid . '&action=edit',
                    'error'    => 'içerik kusurlu → mevcut korundu (eski gövde mekanik temiz): ' . ($why ?: 'bilinmiyor') . ' (yeniden dene)',
                    'kept'     => 1, 'method' => 'eski-korundu',   // yeni içerik yazılMADI, eski gövde korundu → yeşil "başarılı" sayma
                ]);
                return;
            }
        }
        // Temiz: SADECE gövde + status=publish. status=publish KENDİNİ ONARIR —
        // eser daha önce (eski sürümde) yanlışlıkla taslağa çekildiyse yayına
        // döner. Başlık/kapak/kategori/yazar/meta'ya DOKUNULMAZ.
        [$rw_post, $rw_pc] = bw_wp("$wp_api/$ep/$update_pid", 'POST', ['content' => $rw_html, 'status' => 'publish'], $auth, 60);
        if ($rw_pc < 200 || $rw_pc >= 300) {
            bw_flag_problem($book, $author, $pre_cover, $pre_year, 'wp_error', 'WP ' . $rw_pc, $update_pid, 'rewrite');
            bw_update_book($batch_file, $idx, ['status' => 'error', 'error' => 'güncellenemedi: WP ' . $rw_pc]);
            return;
        }

        /* ── META TAZELE (rewrite) ───────────────────────────────────────────
           Eski meta description bazen gövdeyle uyumsuz/yanıltıcıydı (rewrite
           eskiden meta'ya hiç dokunmuyordu). Yeni gövde zaten DOĞRU ve kaynağa
           dayalı olduğundan, excerpt + meta description'ı ONDAN türetiriz:
           yanıltıcı değil, UYDURMA DEĞİL (yalnız yayınlanan metni özetler).
           Başlık/H1, kapak, kategori, yazar YİNE değişmez. Kısa çıktı → ucuz.
           ($batch['rewrite_meta']='0' ile kapatılır.) */
        if (($batch['rewrite_meta'] ?? '1') !== '0') {
            bw_touch_hb($batch_file, $idx);
            $body_snip = mb_substr(trim(strip_tags($rw_html)), 0, 1400);
            if ($body_snip !== '') {
                $mprov = in_array($api_provider, ['anthropic', 'gemini'], true) ? $api_provider : 'deepseek';
                $mprompt = "Based ONLY on the article text below (about the book \"{$book}\" by {$author}), return a JSON object:\n"
                    . "{\"excerpt\":\"...\",\"meta_description\":\"...\"}\n"
                    . "RULES: Each value is ONE complete sentence, factual and FAITHFUL to the article text, ending with a period, at most 150 characters. Do NOT introduce any fact, claim, or angle not present in the text. The excerpt and meta_description must differ from each other. Return ONLY the JSON, no extra text.\n\n"
                    . "=== ARTICLE TEXT ===\n{$body_snip}\n=== END ARTICLE TEXT ===";
                $mr = tv_ask($mprompt, 400, 90, $mprov);
                if (!empty($mr['ok']) && preg_match('/\{.*\}/s', (string) $mr['text'], $mm)) {
                    $mj = json_decode($mm[0], true);
                    if (is_array($mj)) {
                        require_once __DIR__ . '/_meta-rules.php';
                        $new_ex = trim((string) ($mj['excerpt'] ?? ''));
                        if (!tls_meta_valid($new_ex)) $new_ex = tls_meta_generate($book, $author, $rw_html, 'excerpt');
                        $new_md = trim((string) ($mj['meta_description'] ?? ''));
                        if (!tls_meta_valid($new_md) || $new_md === $new_ex) $new_md = tls_meta_generate($book, $author, $rw_html, 'meta', $new_ex);
                        if ($new_ex !== '') bw_wp("$wp_api/$ep/$update_pid", 'POST', ['excerpt' => $new_ex], $auth, 30);
                        if ($new_md !== '') bw_wp("$wp_api/$ep/$update_pid", 'POST', ['meta' => ['_yoast_wpseo_metadesc' => $new_md]], $auth, 30);
                    }
                }
            }
        }

        // Temiz yayınlandı: varsa önceki 'sorunlu' kaydını GEÇERSİZ kıl (liste kendini onarır).
        bw_flag_problem($book, $author, $pre_cover, $pre_year, 'ok', 'yeniden yazıldı (' . $gen_method . ($gen_source ? " · $gen_source" : '') . ')', $update_pid, 'rewrite');
        bw_update_book($batch_file, $idx, [
            'status'   => 'done',
            'post_id'  => $update_pid,
            'post_url' => $rw_post['link'] ?? '',
            'edit_url' => rtrim(WP_URL, '/') . '/wp-admin/post.php?post=' . $update_pid . '&action=edit',
            'error'    => '',
            'method'   => $gen_method,
            'source'   => $gen_source,
            'words'    => str_word_count(strip_tags($rw_html)),   // yazılan özetin kelime sayısı (okuma süresi)
        ]);
        // KAYNAK ARŞİVİ: kaynak-temelli yazıldıysa kitap↔kaynak linkini kalıcı kaydet.
        if ($gen_method === 'kaynak-temelli') {
            bw_source_archive($update_pid, $book, $author, $gen_source, $gen_source_url, $gen_book_words, $wp_api, $ep, $auth, $eff_src_text);
        } else {
            // Kaynak-temelli DEĞİL ama içerik DEĞİŞTİ (bilgi/Claude/kaynaksız): arşivdeki
            // eski (ör. Wikisource) kaydı GÜNCELLE ki "şüpheli" listesinde bayat kalmasın.
            bw_source_mark($update_pid, $book, $author, $gen_method);
        }
        return;
    }

    bw_touch_hb($batch_file, $idx);   // yayın aşaması başlıyor — canlılığı tazele

    // ── Meta (excerpt, meta_desc, kategoriler, alıntılar) ──────────
    // Kategori paleti = sitedeki kategorilerin ÇEKİRDEK LİSTEYLE KESİŞİMİ.
    // Üretici yeni kategori OLUŞTURMAZ ve çekirdek dışına da çıkamaz; böylece
    // zamanla "Veterinary/Construction" gibi tekil kategoriler birikip kategori
    // enflasyonu yaratmaz (temizlik sonrası liste sabit kalır).
    // Bir worker çalışmasında bir kez çekilir, sonraki kitaplarda tekrar kullanılır.
    static $tls_all_cat_slugs = null;
    if ($tls_all_cat_slugs === null) {
        $tls_all_cat_slugs = [];
        for ($pg = 1; $pg <= 6; $pg++) {
            [$cc, $ccode] = bw_wp("$wp_api/categories?per_page=100&page=$pg&_fields=slug", 'GET', [], $auth, 15);
            if ($ccode !== 200 || empty($cc) || !is_array($cc)) break;
            foreach ($cc as $c) { if (!empty($c['slug'])) $tls_all_cat_slugs[] = $c['slug']; }
            if (count($cc) < 100) break;
        }
    }
    // REST başarısız olursa güvenli temel liste (base ~100).
    $cats_fallback = 'philosophy,philosophy_of_religion,philosophy_of_science,philosophy_of_mind,philosophy_of_language,history_of_science,critical_theory,cultural_studies,ethics,metaphysics,epistemology,logic,aesthetics,political_philosophy,history_of_philosophy,religion,theology,systematic_theology,christian_theology,islamic_theology,christianity,islam,judaism,buddhism,hinduism,atheism,agnosticism,history,world_history,ancient_history,medieval_history,modern_history,military_history,cultural_history,biography,autobiography,memoir,literature,classic_literature,world_literature,poetry,drama,novel,fiction,historical_fiction,science_fiction,dystopian_fiction,fantasy,horror,mystery,detective_fiction,romance,adventure,psychology,cognitive_psychology,social_psychology,psychoanalysis,sociology,anthropology,politics,political_science,economics,microeconomics,macroeconomics,education,law,international_law,science,physics,astronomy,chemistry,mathematics,statistics,biology,evolution,genetics,medicine,neuroscience,public_health,technology,computers,artificial_intelligence,programming,data_science,art,art_history,music,music_history,architecture,design,photography,film,theatre,geography,travel,culture,mythology,folklore,children,young_adult,self_help,personal_development,business,management,marketing,entrepreneurship';
    // Paleti çekirdekle sınırla: sitede olsa bile çekirdek dışı slug sunulmaz.
    // (Slug'lar WP'de tire, çekirdek listede alt çizgi olabilir → normalize et.)
    $core_norm = [];
    foreach (explode(',', $cats_fallback) as $cs) {
        $core_norm[str_replace('_', '-', trim($cs))] = trim($cs);
    }
    $palette = [];
    foreach ($tls_all_cat_slugs ?: [] as $s) {
        if (isset($core_norm[str_replace('_', '-', strtolower($s))])) $palette[] = $s;
    }
    $cats_list = $palette ? implode(',', $palette) : $cats_fallback;

    // ALINTI KUTUSU KALDIRILDI: ayrı "KEY PASSAGES / ÖNEMLİ BÖLÜMLER" kutusu artık
    // ÜRETİLMİYOR. Sebep: kaynaksızda gerçek metin yok → çıkarılan "alıntı" özetin
    // parafrazı oluyordu (uydurma) + ekstra maliyet. Kullanıcı kararı: model, EMİN
    // olduğunda alıntıyı zaten metnin İÇİNE (gövdeye) koyabilir; ayrı kutu YOK.
    $snippet = mb_substr(strip_tags($content), 0, 1500);
    $mp = "Return ONLY valid JSON (no extra text, no markdown fences):\n"
        . "{\"seo_title\":\"...\",\"excerpt\":\"...\",\"meta_description\":\"...\",\"categories\":[\"slug1\",\"slug2\"]}\n"
        . "seo_title: a SHORT, clear SEO title — the work's COMMON English name + author (e.g. 'The Wealth of Nations — Adam Smith'), MAX 55 characters. It is the <title> tag, DIFFERENT from the long on-page H1; do NOT copy the full long book title. No site name.\n"
        . "CRITICAL: excerpt and meta_description must each be ONE COMPLETE sentence, fully finished (ending with a period), and MUST NOT exceed 150 characters. Never cut off mid-sentence. If needed, write shorter.\n"
        . "Pick 2-5 category slugs from: {$cats_list}\n"
        . "Book: \"{$book}\" by {$author}\n\n{$snippet}";

    // Meta/kategori isteği. max_tokens dar tutulursa JSON yarıda kesilir →
    // json_decode boş döner → kategori bulunamaz → her kitap "General"e düşer.
    // Bu yüzden bütçe geniş, JSON çıkarımı toleranslı ve 2 denemeli.
    $meta = [];
    for ($mtry = 1; $mtry <= 2; $mtry++) {
        $mch = curl_init(DEEPSEEK_API_URL);
        curl_setopt_array($mch, [
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_TIMEOUT=>60,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.DEEPSEEK_KEY],
            CURLOPT_POSTFIELDS=>json_encode([
                'model'           => (in_array(DEEPSEEK_MODEL,['deepseek-chat','deepseek-reasoner'],true)?'deepseek-v4-flash':DEEPSEEK_MODEL),
                'max_tokens'      => 3000,
                'response_format' => ['type' => 'json_object'],
                'thinking'        => ['type' => 'disabled'],   // meta = kısa JSON, düşünme gereksiz + yavaş
                'messages'        => [['role'=>'user','content'=>$mp]],
            ]),
        ]);
        $meta_raw = curl_exec($mch); $merr = curl_error($mch); curl_close($mch);

        $meta_text = json_decode((string)$meta_raw, true)['choices'][0]['message']['content'] ?? '';
        $meta_text = trim(preg_replace('/```json|```/', '', (string)$meta_text));
        $meta = json_decode($meta_text, true) ?: [];
        // Model JSON'un başına/sonuna laf eklediyse gövdedeki ilk {...} bloğunu çek
        if (!$meta && $meta_text !== '' && preg_match('/\{.*\}/s', $meta_text, $mm)) {
            $meta = json_decode($mm[0], true) ?: [];
        }
        if ($meta) break;                      // başarılı
        if ($mtry < 2) { bw_touch_hb($batch_file, $idx); sleep(2); }
    }
    if (!is_array($meta)) $meta = [];

    // excerpt & meta_description'ı DAİMA normalize et: 155 karaktere sığdır VE
    // mutlaka tam bir cümle (nokta/!/? ile biten) olsun. AI kısa ama yarıda
    // kesik bir cümle döndürse bile ("...the role of the") burada düzeltilir —
    // böylece panelde "Kesilmiş / Çok Uzun" olarak işaretlenmez.
    // TEK KURAL (_meta-rules.php): ≤150 karakter, tek ve tam cümle. Uymayan cevap
    // KULLANILMAZ; model aynı işi baştan yapar (5 deneme). Kırpma/nokta ekleme YOK.
    require_once __DIR__ . '/_meta-rules.php';
    foreach (['excerpt', 'meta_description'] as $mf) {
        $cur = trim(preg_replace('/\s+/u', ' ', (string) ($meta[$mf] ?? '')));
        $avoid = ($mf === 'meta_description') ? (string) ($meta['excerpt'] ?? '') : '';
        if (!tls_meta_valid($cur) || ($avoid !== '' && $cur === $avoid)) {
            $cur = tls_meta_generate($book, $author, (string) ($content ?? ''), $mf === 'excerpt' ? 'excerpt' : 'meta', $avoid);
        }
        if ($cur !== '') $meta[$mf] = $cur; else unset($meta[$mf]);   // kurala uyan yoksa hiç yazma
    }

    // ── Kapak bul (cURL) ───────────────────────────────────────────
    // Builder'da zaten bulunmuş/doğrulanmış kapak varsa onu kullan; yoksa ara.
    $cover_url = $pre_cover;
    $bw_http_get = function($url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (ThetelosBot)'],
        ]);
        $r = curl_exec($ch);
        $c = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($c >= 200 && $c < 300) ? $r : null;
    };

    // Kapak: queue-build'den gelen OpenLibrary kapağı yoksa OL'dan ara
    if (!$cover_url) {
        $ol = json_decode((string)$bw_http_get(
            'https://openlibrary.org/search.json?title=' . urlencode($search_book)
            . '&author=' . urlencode($author) . '&limit=5&fields=cover_i,title,author_name'
        ), true);
        // SIKI: yalnız adı birebir (tanımlık/alt başlık farkı hariç) ve yazarı eşleşen
        // kaydın kapağı. "İlk sonucun kapağı" benzer adlı başka kitabın kapağını alıyordu.
        require_once __DIR__ . '/_clean2.php';
        $want = cl2_key($search_book);
        $ap = preg_split('/\s+/', trim((string) $author)); $sur = mb_strtolower((string) end($ap), 'UTF-8');
        foreach ($ol['docs'] ?? [] as $doc) {
            if (empty($doc['cover_i'])) continue;
            if ($want === '' || cl2_key((string) ($doc['title'] ?? '')) !== $want) continue;
            if ($sur !== '' && mb_stripos(implode(' ', (array) ($doc['author_name'] ?? [])), $sur) === false) continue;
            $cover_url = 'https://covers.openlibrary.org/b/id/' . $doc['cover_i'] . '-L.jpg';
            break;
        }
    }

    // Kitabın yayın yılı: ÖNCE listeden gelen değer (zaten OpenLibrary kaynaklı),
    // yoksa OpenLibrary'den ara. Postta "Published <yıl>" göstermek için.
    $pub_year = preg_match('/^\d{3,4}$/', $pre_year) ? $pre_year : '';
    if ($pub_year === '') {
        $oly = json_decode((string)$bw_http_get(
            'https://openlibrary.org/search.json?title=' . urlencode($search_book)
            . '&author=' . urlencode($author) . '&limit=1&fields=first_publish_year'
        ), true);
        if (!empty($oly['docs'][0]['first_publish_year'])) {
            $pub_year = (string)(int)$oly['docs'][0]['first_publish_year'];
        }
    }

    // ── WordPress'e yayınla ────────────────────────────────────────
    bw_touch_hb($batch_file, $idx);   // meta+kapak bitti — yayın öncesi tazele
    // Onaylı kategori kümesi ($cats_list). YENİ KATEGORİ ASLA OLUŞTURULMAZ —
    // AI listede olmayan bir slug uydurursa (ör. "confucianism") atlanır.
    $allowed = array_fill_keys( array_map('trim', explode(',', $cats_list)), true );

    /* ── KAYNAK 1: OpenLibrary konuları (kütüphane sınıflandırması) ──────
       Kategoriyi AI'ın yorumuna bırakmak yerine önce kitabın OpenLibrary'deki
       KONU etiketlerine bakarız: bunlar kütüphaneciler tarafından atanmış
       gerçek sınıflandırma verisidir. Konular yalnızca ONAYLI listeye
       eşlenir; eşleşmeyen konu atılır, yeni kategori açılmaz.
       Yeterli eşleşme çıkarsa AI'ın önerisine hiç gerek kalmaz. */
    $ol_slugs = [];
    $ol_raw = json_decode((string) $bw_http_get(
        'https://openlibrary.org/search.json?title=' . urlencode($search_book)
        . ($author !== '' ? '&author=' . urlencode($author) : '')
        . '&limit=1&fields=subject'
    ), true);
    $subjects = $ol_raw['docs'][0]['subject'] ?? [];
    if (is_array($subjects) && $subjects) {
        // Konu metnini tek gövdede birleştir → onaylı slug'ları içinde ara
        $hay = ' ' . strtolower(preg_replace('/[^a-zA-Z0-9]+/', ' ', implode(' ', array_slice($subjects, 0, 60)))) . ' ';
        foreach (array_keys($allowed) as $cslug) {
            $words = trim(str_replace(['_', '-'], ' ', $cslug));
            if ($words === '' || strlen($words) < 4) continue;
            if (strpos($hay, ' ' . $words . ' ') !== false) $ol_slugs[] = $cslug;
        }
        $ol_slugs = array_slice(array_values(array_unique($ol_slugs)), 0, 5);
    }

    /* Kaynak sırası: OpenLibrary konuları → (yetersizse) AI önerisi. */
    $picked_slugs = count($ol_slugs) >= 2 ? $ol_slugs
                  : array_merge($ol_slugs, (array)($meta['categories'] ?? []));

    $cat_ids = [];
    foreach ($picked_slugs as $raw_slug) {
        $slug = strtolower(trim(preg_replace('/[\s_]+/', '-', $raw_slug)));
        $slug = preg_replace('/[^a-z0-9\-]/', '', $slug);
        if (!$slug) continue;
        $slug_u = str_replace('-', '_', $slug);
        // Onaylı listede değilse: atla, OLUŞTURMA.
        if (empty($allowed[$slug]) && empty($allowed[$slug_u])) continue;
        // Var olan kategoriyi bul ('-' ve '_' varyantı); yoksa oluşturmadan geç.
        [$cats] = bw_wp("$wp_api/categories?slug=" . urlencode($slug) . '&per_page=1', 'GET', [], $auth);
        if (!empty($cats[0]['id'])) { $cat_ids[] = $cats[0]['id']; continue; }
        [$cats2] = bw_wp("$wp_api/categories?slug=" . urlencode($slug_u) . '&per_page=1', 'GET', [], $auth);
        if (!empty($cats2[0]['id'])) { $cat_ids[] = $cats2[0]['id']; continue; }
    }
    $cat_ids = array_values(array_unique($cat_ids));

    // Son çare: hiç uygun kategori çıkmazsa "General" kovasına ata (nadir).
    // Bu tek sistem kategorisi yoksa bir kez oluşturulur; AI slug'ları YİNE
    // oluşturulmaz — "General" AI'a seçenek olarak sunulmaz, yalnız buraya düşer.
    if (!$cat_ids) {
        [$gen] = bw_wp("$wp_api/categories?slug=general&per_page=1", 'GET', [], $auth);
        if (!empty($gen[0]['id'])) {
            $cat_ids[] = (int) $gen[0]['id'];
        } else {
            [$ngen] = bw_wp("$wp_api/categories", 'POST', ['name' => 'General', 'slug' => 'general'], $auth);
            if (!empty($ngen['id'])) $cat_ids[] = (int) $ngen['id'];
        }
    }
    bw_touch_hb($batch_file, $idx);   // kategori çözümü bitti — canlılığı tazele

    // ── İNGİLİZCE GÜVENCESİ (yayın öncesi son kapı) ─────────────────────────
    // Site içeriği HER ZAMAN İngilizce olmalı. Üretim promptları İngilizce zorlasa
    // da yabancı kaynak okununca (özellikle çok-dilli Wikisource/İA) ara sıra özet
    // yabancı dilde sızabiliyor. Prompta güvenmek yerine ÇIKTIYI ölç: İngilizce
    // değilse Claude ile İngilizce'ye çevir (Markdown/başlıklar korunur). Çeviri
    // başarısızsa içeriği KAYBETME — olduğu gibi bırak.
    if (trim((string) $content) !== '' && !bw_looks_english($content)) {
        bw_touch_hb($batch_file, $idx);
        $en = bw_translate_to_english($content, function () use ($batch_file, $idx) { bw_touch_hb($batch_file, $idx); });
        if ($en !== '' && bw_looks_english($en)) {
            $content = $en;
            bw_flag_problem($book, $author, $pre_cover, $pre_year, 'lang-fix', 'özet yabancı dildeydi → İngilizce\'ye çevrildi', $update_pid, $rewrite ? 'rewrite' : 'create');
        }
    }

    $clean = $content;
    $clean = preg_replace('/^# \*\*[^\n]+\*\*\n*/m', '', $clean, 1);
    $clean = preg_replace('/^# [^\n]+\n*/m', '', $clean, 1);
    $clean = ltrim($clean);

    $post_title = $author ? "$book - $author" : $book;

    // Aynı başlıkla zaten yayınlanmış bir post varsa tekrar oluşturma.
    // Slug bazlı kontrol: title karşılaştırmasından daha güvenilir.
    $expected_slug = mb_strtolower($post_title, 'UTF-8');
    $expected_slug = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $expected_slug) ?: $expected_slug;
    $expected_slug = preg_replace('/[^a-z0-9]+/', '-', $expected_slug);
    $expected_slug = trim($expected_slug, '-');
    // YENİDEN YAZ modunda bu "zaten var → atla" bloğu ÇALIŞMAZ: mevcut yazıyı
    // zaten en başta bulduk ($update_pid) ve amaç onu GÜNCELLEMEK.
    [$slug_posts, $slug_code] = $rewrite ? [null, 0]
        : bw_wp("$wp_api/$ep?slug=" . urlencode($expected_slug) . '&status=any&per_page=1', 'GET', [], $auth, 15);
    if (!$rewrite && $slug_code === 200 && !empty($slug_posts[0]['id'])) {
        $pid = $slug_posts[0]['id'];
        // Mevcut post yazara bağlı değilse bağla — aksi halde yazar sayfasında görünmez.
        $existing_authors = $slug_posts[0]['authors'] ?? [];
        if ($author && (!is_array($existing_authors) || count($existing_authors) === 0)) {
            [$terms] = bw_wp("$wp_api/authors?search=" . urlencode($author) . '&per_page=10', 'GET', [], $auth);
            $tid = null;
            foreach ($terms ?? [] as $t) {
                if (strtolower($t['name']) === strtolower($author)) { $tid = $t['id']; break; }
            }
            if (!$tid) {
                [$nt] = bw_wp("$wp_api/authors", 'POST', ['name'=>$author], $auth);
                $tid = $nt['id'] ?? null;
            }
            if ($tid) bw_wp("$wp_api/$ep/$pid", 'POST', ['authors'=>[$tid]], $auth);
        }
        bw_update_book($batch_file, $idx, [
            'status'   => 'done',
            'duplicate'=> 1,
            'post_id'  => $pid,
            'post_url' => $slug_posts[0]['link'] ?? '',
            'edit_url' => rtrim(WP_URL,'/') . '/wp-admin/post.php?post=' . $pid . '&action=edit',
            'cover_set'=> false,
            'error'    => 'Bu kitap sitede zaten var (#'.$pid.'). Güncellemek için “mevcut yazıyı yeniden yaz”ı işaretle.',
        ]);
        return;
    }

    // Yer tutucu gövde zaten HTML (bw_placeholder_html) → ikinci kez çevirme (<p><p> iç içe olmasın).
    $body_html = (preg_match('/^\s*<(?:p|h[2-6]|div)\b/i', $clean) || strpos($clean, '<!-- tls-placeholder') !== false) ? $clean : bw_md2html($clean);

    /* ── YAYIN KAPISI ─────────────────────────────────────────────────────
       Hacmin tamamı buradan geçiyor; kapı asıl burada gerekli. Kusurlu ya da
       eseri yanlış anlatan metin YAYINA ÇIKMAZ, taslak olarak kaydedilir ve
       sebebi hem batch kaydına hem yazının meta'sına yazılır.

       Kapı yalnızca "publish" isteniyorsa çalışır: zaten taslak kaydedilecek
       bir metni doğrulamak için API harcamanın anlamı yok. */
    $gate_report = null;
    if ($post_status === 'publish' && strpos($body_html, 'is being prepared and will be published here soon') === false) {   // yer tutucu kapıdan geçmez (zaten noindex)
        require_once __DIR__ . '/_checks.php';
        require_once __DIR__ . '/_verify.php';
        if (tv_settings()['gate']) {
            bw_touch_hb($batch_file, $idx);   // doğrulama sürerken worker ölü sanılmasın
            $g = tv_gate($book, $author, $body_html, ['min_words' => ($type === 'info' ? 120 : 300)]);
            $gate_report = $g['report'];
            // İLKE: ASLA TASLAK. Kusurlu/şüpheli içeriği yayınlamak yerine temiz yer
            // tutucu yayınlanır (status 'publish' kalır). Kitap "sorunlu" işaretlenir ki
            // sonra düzeltilebilsin; ama ziyaretçi asla taslak/kusurlu sayfa görmez.
            if (!$g['pass']) {
                $body_html = bw_placeholder_html($book, $author);
                if (is_array($gate_report)) $gate_report['action'] = 'yer-tutucu (taslak yerine)';
                bw_flag_problem($book, $author, $pre_cover, $pre_year, 'gate_placeholder',
                    'kapı geçemedi → yer tutucu yayınlandı (noindex)' . ': ' . implode(' | ', array_slice($g['reasons'] ?? [], 0, 2)),
                    $update_pid, $rewrite ? 'rewrite' : 'create');
                // Yeni kitapta da yer tutucu SAYFA yayınlanır (noindex) — kullanıcı kuralı.
            }
        }
    }

    $pb = [
        'title'   => $post_title,
        'content' => $body_html,
        'excerpt' => $meta['excerpt'] ?? '',
        'status'  => $post_status,
    ];
    if ($ep !== 'analysis' && $cat_ids) $pb['categories'] = $cat_ids;
    // Yeni yazı → güne yayılmış bir saate zamanla (yeniden yazmalar hemen güncellenir).
    if (!($rewrite && $update_pid) && $post_status === 'publish' && $ep !== 'analysis'
        && strpos($body_html, 'is being prepared and will be published here soon') === false) {   // yer tutucu sıraya girmez
        $slot = bw_pub_slot();
        if ($slot > time() + 120) { $pb['status'] = 'future'; $pb['date_gmt'] = gmdate('Y-m-d\TH:i:s', $slot); }
    }

    // YENİDEN YAZ: mevcut yazının ÜSTÜNE yaz (POST /$ep/$id). Aksi halde yeni oluştur.
    if ($rewrite && $update_pid) {
        [$post, $pc] = bw_wp("$wp_api/$ep/$update_pid", 'POST', $pb, $auth, 60);
    } else {
        [$post, $pc] = bw_wp("$wp_api/$ep", 'POST', $pb, $auth, 60);
    }
    if ($pc < 200 || $pc >= 300) {
        $err = $post['message'] ?? "WP HTTP $pc";
        bw_update_book($batch_file, $idx, ['status'=>'error','error'=>$err]);
        return;
    }
    $pid = $post['id'] ?? ($update_pid ?: 0);
    // post_id'yi hemen kaydet — crash sonrası recovery bu kitabı tekrar işlemesin
    bw_update_book($batch_file, $idx, ['post_id' => $pid]);

    // Yazar
    if ($author) {
        [$terms] = bw_wp("$wp_api/authors?search=" . urlencode($author) . '&per_page=10', 'GET', [], $auth);
        $tid = null; $existing_desc = '';
        foreach ($terms ?? [] as $t) {
            if (strtolower($t['name']) === strtolower($author)) { $tid = $t['id']; $existing_desc = $t['description'] ?? ''; break; }
        }
        if (!$tid || !$existing_desc) {
            $bio_prompt = "Write a concise 2-3 sentence biography of \"{$author}\" for a philosophy/literature website. Focus on main works and intellectual contributions. English, factual and encyclopedic. Plain prose only — NO markdown, asterisks, or formatting. Finish every sentence; do not cut off mid-sentence.";
            $bch = curl_init(DEEPSEEK_API_URL);
            curl_setopt_array($bch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_TIMEOUT=>25,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.DEEPSEEK_KEY],
                CURLOPT_POSTFIELDS=>json_encode(['model'=>(in_array(DEEPSEEK_MODEL,['deepseek-chat','deepseek-reasoner'],true)?'deepseek-v4-flash':DEEPSEEK_MODEL),'max_tokens'=>420,'messages'=>[['role'=>'user','content'=>$bio_prompt]]]),
            ]);
            $bio_raw = curl_exec($bch); curl_close($bch);
            $bio = json_decode($bio_raw,true)['choices'][0]['message']['content'] ?? '';
            $bio = trim(preg_replace('/[*`#]+/u','',(string)$bio));   // markdown işaretlerini temizle
            if (!$tid) {
                [$nt] = bw_wp("$wp_api/authors", 'POST', ['name'=>$author,'description'=>$bio], $auth);
                $tid = $nt['id'] ?? null;
                // Race condition: another worker may have just created this term — retry GET
                if (!$tid) {
                    usleep(300000);
                    [$retry] = bw_wp("$wp_api/authors?search=" . urlencode($author) . '&per_page=10', 'GET', [], $auth);
                    foreach ($retry ?? [] as $t) {
                        if (strtolower($t['name']) === strtolower($author)) { $tid = $t['id']; break; }
                    }
                }
            } elseif ($bio) {
                bw_wp("$wp_api/authors/$tid", 'POST', ['description'=>$bio], $auth);
            }
        }
        if ($tid) bw_wp("$wp_api/$ep/$pid", 'POST', ['authors'=>[$tid]], $auth);
    }

    if (!empty($meta['meta_description'])) {
        bw_wp("$wp_api/$ep/$pid", 'POST', ['meta'=>['_yoast_wpseo_metadesc'=>$meta['meta_description']]], $auth);
    }

    // SEO title (H1'den farklı, kısa <title>) — tema AIOSEO filtresi bunu kullanır.
    if (!empty($meta['seo_title'])) {
        $st = trim(preg_replace('/\s+/u', ' ', (string) $meta['seo_title']));
        if (mb_strlen($st) > 60) $st = rtrim(mb_substr($st, 0, 59)) . '…';
        if ($st !== '') bw_wp("$wp_api/$ep/$pid", 'POST', ['meta'=>['_tls_seo_title'=>$st]], $auth);
    }

    // Yoast odak anahtar kelimesi — SEO analiz skoru (kırmızı/yeşil) bunun
    // üzerinden hesaplanır; ayarlanmazsa Yoast otomatik "kırmızı" gösterir.
    // Temiz, parantezsiz kitap adını kullan.
    $focus_kw = trim($search_book !== '' ? $search_book : $book);
    if ($focus_kw !== '') {
        bw_wp("$wp_api/$ep/$pid", 'POST', ['meta'=>['_yoast_wpseo_focuskw'=>$focus_kw]], $auth);
    }

    // Yıl bulunduysa onu, bulunamadıysa "(–)" işareti olarak '-' kaydet.
    bw_wp("$wp_api/$ep/$pid", 'POST', ['meta'=>['_tls_pub_year'=>($pub_year !== '' ? $pub_year : '-')]], $auth);

    // AYRI ALINTI KUTUSU KAPATILDI: _tls_quotes her zaman BOŞ yazılır → tema
    // "KEY PASSAGES / ÖNEMLİ BÖLÜMLER" kutusunu hiç göstermez. (Yeniden yazımda
    // eski uydurma alıntılar da böylece temizlenir.) Emin olunan alıntı zaten
    // gövdenin içinde blockquote olarak yer alabilir.
    bw_wp("$wp_api/$ep/$pid", 'POST', ['meta'=>['_tls_disable_quotes'=>'1', '_tls_quotes'=>[]]], $auth);

    // Kapak yükle
    $cover_set = false;
    if ($cover_url) {
        $allowed = ['books.google.com','covers.openlibrary.org',
                    'lh3.googleusercontent.com','lh4.googleusercontent.com','lh5.googleusercontent.com','lh6.googleusercontent.com'];
        $host = parse_url($cover_url, PHP_URL_HOST);
        if (in_array($host, $allowed)) {
            $img = $bw_http_get($cover_url);
            if ($img && strlen($img) > 2000) {
                $fn = preg_replace('/[^a-z0-9]/', '-', strtolower($book)) . '.jpg';
                $cm = curl_init("$wp_api/media");
                curl_setopt_array($cm, [
                    CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true, CURLOPT_TIMEOUT=>30,
                    CURLOPT_HTTPHEADER=>['Authorization: '.$auth,"Content-Disposition: attachment; filename=\"$fn\"",'Content-Type: image/jpeg'],
                    CURLOPT_POSTFIELDS=>$img,
                ]);
                $mr  = curl_exec($cm); curl_close($cm);
                $mid = json_decode($mr, true)['id'] ?? null;
                if ($mid) {
                    bw_wp("$wp_api/$ep/$pid", 'POST', ['featured_media'=>$mid], $auth);
                    $cover_set = true;
                }
            }
        }
    }

    // Kapı raporu yazıya iliştirilir: neden taslakta kaldığı sonradan görünsün.
    if ($gate_report) {
        bw_wp("$wp_api/$ep/$pid", 'POST',
              ['meta' => ['_tls_gate' => json_encode($gate_report, JSON_UNESCAPED_UNICODE)]], $auth);
    }

    $gate_reasons = $gate_report['reasons'] ?? [];

    // KAYNAK ARŞİVİ (sıfırdan üretim yolu): kitap↔kaynak linkini kalıcı kaydet.
    if ($gen_method === 'kaynak-temelli') {
        bw_source_archive($pid, $book, $author, $gen_source, $gen_source_url, $gen_book_words, $wp_api, $ep, $auth, (string) ($batch['source_text'] ?? ''));
    }

    bw_update_book($batch_file, $idx, [
        'status'    => 'done',
        'post_id'   => $pid,
        'post_url'  => $post['link'] ?? '',
        'edit_url'  => rtrim(WP_URL,'/') . '/wp-admin/post.php?post=' . $pid . '&action=edit',
        'cover_set' => $cover_set,
        'ep'        => $ep,                                       // posts | analysis (manuel kapak için)
        'method'    => $gen_method,
        'source'    => $gen_source,
        'words'     => str_word_count(strip_tags($body_html)),   // yazılan özetin kelime sayısı
        // Üretilen excerpt + meta description: panelde gösterilir (ayrıca WP'ye de yazıldı).
        'excerpt'         => $meta['excerpt'] ?? '',
        'meta_description'=> $meta['meta_description'] ?? '',

        // Kapı blokladıysa bu kitap YAYINDA DEĞİL. Sessizce "done" yazmak
        // "yayınlandı" sanmaya yol açardı; sebep kuyrukta görünür.
        'gated'     => $gate_reasons ? 1 : 0,
        'gate'      => $gate_reasons,
        // Parça eksik kaldıysa kayda düş: panelde ⚠ ile görünür, hangi kitapların
        // kısa kaldığı fark edilir ve istenirse yeniden üretilir.
        'error'     => $gate_reasons
                     ? ('KAPI: ' . implode(' · ', array_slice($gate_reasons, 0, 2)))
                     : $part_warn,
    ]);
}

/* ════════════════ DRAIN DÖNGÜSÜ ════════════════
 * Tüm bekleyen kitaplar bitene (ya da iptal/duraklat) kadar işle.
 */
/* DeepSeek yoğun saati mi? (UTC 01-04 ve 06-10 → 2× fiyat)
   Panelden kapatılabilir: jobs/.peak-skip = "0". Dosya yoksa koruma AÇIK.
   NOT: Bu kontrol cron-tick'te de var; ama worker kendini zincirlediği için
   (bw_spawn_successor) cron'u baypas ediyordu → koruma burada da şart. */
/**
 * Bir batch'in GERÇEK parça sayısı.
 *
 * Model, tek bir istekte ne istenirse istensin ~1800 kelimeden sonra kendini
 * toparlayıp bitiriyor. "8000 kelime / 2 parça" seçildiğinde her parçadan 4000
 * kelime isteniyor, gelen ~2000 oluyordu; yani kelime kaydırağı en üstteyken
 * bile yazılar hedefin yarısı uzunlukta çıkıyordu. Bu yüzden parça sayısı
 * hedefe göre otomatik yükseltilir — kullanıcının seçtiği değer taban sayılır,
 * parça başına istenen kelime hiçbir zaman ~1800'ü geçmez.
 */
function bw_effective_parts($batch) {
    // TAMAMEN OTOMATİK: parça sayısı yalnız hedef kelimeye göre. Model tek istekte
    // ~1800 kelime yazabildiği için her ~1800 kelimeye bir parça. Manuel sınır yok
    // (kullanıcı 'ne kadar gerekiyorsa o kadar' istedi). Üst sınır 6 (~10-11 bin kelime).
    $target = max(500, min(8000, (int)($batch['max_tokens'] ?? 3000)));
    return max(1, min(6, (int)ceil($target / 1800)));
}

function bw_peak_now() {
    if (defined('TLS_DEEPSEEK_SKIP_PEAK') && !TLS_DEEPSEEK_SKIP_PEAK) return false;
    $flag = dirname(__DIR__) . '/jobs/.peak-skip';
    if (file_exists($flag) && trim((string)@file_get_contents($flag)) === '0') return false;
    require_once __DIR__ . '/_verify.php';
    if (!empty(tv_settings()['claude_only'])) return false;   // yalnız Claude: DeepSeek yoğun saati önemsiz
    // 23.08.2026'dan beri HAFTA SONU (Cmt/Paz, Pekin/UTC+8) TÜM GÜN off-peak → duraklatma yok.
    $bj_dow = (int) gmdate('N', time() + 8 * 3600);   // 6=Cmt, 7=Paz (Pekin)
    if ($bj_dow >= 6) return false;
    $h = (int) gmdate('G');
    return ($h >= 1 && $h < 4) || ($h >= 6 && $h < 10);
}

/* Sayaçları (done/ok/failed/placeholder/kept/skipped) tek yerden hesapla.
   'skipped' (temizlikte elenen/birleştirilen) TAMAMLANMIŞ sayılır → ilerleme
   çubuğu total'a ulaşır, %70'te asılı kalmaz. */
function bw_recount_counters(array &$b) {
    $done = $ok = $failed = $ph = $kept = $skip = 0;
    foreach ($b['books'] as $x) {
        $s = $x['status'] ?? '';
        if (in_array($s, ['done', 'error', 'skipped'], true)) $done++;
        if ($s === 'skipped') { $skip++; continue; }
        if ($s === 'done' && !empty($x['placeholder'])) $ph++;
        elseif ($s === 'done' && !empty($x['kept'])) $kept++;
        elseif ($s === 'done') $ok++;
        if ($s === 'error') $failed++;
    }
    $b['done'] = $done; $b['ok'] = $ok; $b['placeholder'] = $ph;
    $b['kept'] = $kept; $b['failed'] = $failed; $b['skipped'] = $skip;
}

/* Bir yazarı "temizlendi" işaretle (temizlemeye gerek olmayan tekil/yazarsız
   gruplar için — AI çağrısı yapmadan). */
function bw_clean_mark_author_done($batch_file, $author_key) {
    $lk = bw_lock($batch_file); if (!$lk) return;
    $b = json_decode(@file_get_contents($batch_file), true);
    if (is_array($b)) {
        $da = $b['clean_done_authors'] ?? [];
        if (!in_array($author_key, $da, true)) { $da[] = $author_key; $b['clean_done_authors'] = $da; }
        bw_write_atomic($batch_file, $b);
    }
    bw_unlock($lk);
}

/* Bir yazar için temizleme deneme sayacını (çağrıdan ÖNCE) artır → döndür.
   Worker çağrı sırasında ölse bile sayaç kalıcı olur; belli sayıdan sonra
   o yazardan vazgeçilip üretime geçilir (sonsuz ölüm döngüsü kırılır). */
function bw_clean_bump_attempt($batch_file, $key) {
    $lk = bw_lock($batch_file); if (!$lk) return 99;
    $n = 0;
    $b = json_decode(@file_get_contents($batch_file), true);
    if (is_array($b)) {
        $m = $b['clean_attempts'] ?? [];
        $n = (int) ($m[$key] ?? 0) + 1;
        $m[$key] = $n; $b['clean_attempts'] = $m;
        bw_write_atomic($batch_file, $b);
    }
    bw_unlock($lk);
    return $n;
}

/* Bir yazarın temizleme sonucunu kuyruğa uygula:
   - not_by_author → status 'skipped' (elendi),
   - her grup için İLK üye = kanonik (başlık İngilizce ada güncellenir),
   - grubun diğer üyeleri → status 'skipped' (birleştirildi).
   $idx_map: 0-tabanlı üye no → gerçek kitap index'i. */
function bw_clean_apply($batch_file, $author_key, array $idx_map, array $res, $author_disp = '') {
    $lk = bw_lock($batch_file); if (!$lk) return;
    $b = json_decode(@file_get_contents($batch_file), true);
    if (!is_array($b)) { bw_unlock($lk); return; }

    $n_removed = 0; $n_merged = 0;
    if (!empty($res['ok'])) {
        foreach ($res['not_by_author'] as $f) {
            $m = (int) ($f['n'] ?? -1);
            if (!isset($idx_map[$m])) continue;
            $bi = $idx_map[$m];
            if (($b['books'][$bi]['status'] ?? '') === 'pending') {
                $b['books'][$bi]['status']      = 'skipped';
                $b['books'][$bi]['skip_reason'] = 'temizlik: yazara ait değil — ' . mb_substr((string) ($f['reason'] ?? ''), 0, 140);
                $b['books'][$bi]['clean_removed'] = 1;
                $n_removed++;
            }
        }
        foreach ($res['groups'] as $g) {
            $members = array_values(array_filter((array) $g['members'], fn($m) => isset($idx_map[$m])));
            if (empty($members)) continue;
            $canon = $idx_map[$members[0]];
            // Kanonik kitabın kapağı yoksa AYNI ESERE bağlanmış diğer baskılardan al.
            if (trim((string) ($b['books'][$canon]['cover_url'] ?? '')) === '') {
                foreach ($members as $m) {
                    $cv = trim((string) ($b['books'][$idx_map[$m]]['cover_url'] ?? ''));
                    if ($cv !== '') { $b['books'][$canon]['cover_url'] = $cv; break; }
                }
            }
            if (($b['books'][$canon]['status'] ?? '') === 'pending') {
                if (trim((string) ($g['display'] ?? '')) !== '') $b['books'][$canon]['book_title'] = (string) $g['display'];
                if (preg_match('/^\d{3,4}$/', (string) ($g['year'] ?? ''))) $b['books'][$canon]['pub_year'] = (string) $g['year'];
                $b['books'][$canon]['clean_canonical'] = 1;
            }
            for ($k = 1; $k < count($members); $k++) {
                $bi = $idx_map[$members[$k]];
                if (($b['books'][$bi]['status'] ?? '') === 'pending') {
                    $b['books'][$bi]['status']      = 'skipped';
                    $b['books'][$bi]['skip_reason'] = 'temizlik: aynı eserin kopyası/çevirisi → "' . mb_substr((string) ($g['display'] ?? ''), 0, 120) . '" ile birleştirildi';
                    $b['books'][$bi]['clean_merged'] = 1;
                    $n_merged++;
                }
            }
        }
    }

    // ── GÖRÜNÜRLÜK: bu yazarın denetim özeti (log) + "kontrol ediliyor" bitti ──
    $kept = max(0, count($idx_map) - $n_removed - $n_merged);   // yazılacak gerçek eser
    $log  = $b['clean_log'] ?? [];
    $log[] = [
        'author'  => $author_disp !== '' ? $author_disp : $author_key,
        'total'   => count($idx_map),
        'removed' => $n_removed,
        'merged'  => $n_merged,
        'kept'    => $kept,
        'ok'      => !empty($res['ok']) ? 1 : 0,
        'at'      => time(),
    ];
    if (count($log) > 60) $log = array_slice($log, -60);   // son 60 yazar
    $b['clean_log'] = $log;
    $b['clean_now'] = '';   // bu yazarın denetimi bitti
    // GLOBAL sayaçlar (log 60 ile sınırlı → doğrudan artır, kaybolmasın).
    $b['clean_removed'] = (int) ($b['clean_removed'] ?? 0) + $n_removed;
    $b['clean_merged']  = (int) ($b['clean_merged'] ?? 0) + $n_merged;

    $da = $b['clean_done_authors'] ?? [];
    if (!in_array($author_key, $da, true)) { $da[] = $author_key; $b['clean_done_authors'] = $da; }
    bw_recount_counters($b);
    bw_write_atomic($batch_file, $b);
    bw_unlock($lk);
}

/* "Şu an X yazarı kontrol ediliyor" durumunu ayarla (görünürlük). */
function bw_clean_set_now($batch_file, $text) {
    $lk = bw_lock($batch_file); if (!$lk) return;
    $b = json_decode(@file_get_contents($batch_file), true);
    if (is_array($b)) { $b['clean_now'] = (string) $text; bw_write_atomic($batch_file, $b); }
    bw_unlock($lk);
}

/* ── İÇ İÇE (LAZY) ÖN-TEMİZLEME ────────────────────────────────────────────
   İLK bekleyen kitabın yazarı henüz temizlenmediyse, o yazarın TÜM bekleyen
   kitaplarını döndürür (o kitaplar yazılmadan ÖNCE denetlensin diye). Yazar
   zaten temizlendiyse ya da pre_clean kapalıysa null → üretim doğrudan sürer.
   Böylece akış: yazar1 temizle → yazar1'i yaz → yazar2 temizle → yazar2'yi yaz…
   @return ['key','author','idx'=>int[],'titles'=>string[]] | null */
function bw_next_uncleaned_author($batch_file) {
    $b = json_decode(@file_get_contents($batch_file), true);
    if (!is_array($b) || ($b['pre_clean'] ?? '') !== '1') return null;
    if (in_array(($b['status'] ?? ''), ['cancelled', 'paused'], true)) return null;

    $done_set = array_flip($b['clean_done_authors'] ?? []);

    // İLK bekleyen kitabı bul → yazarı temizlenmişse null (üretime devam).
    $target_key = null; $target_author = '';
    foreach ($b['books'] as $bk) {
        if (($bk['status'] ?? '') !== 'pending') continue;
        $an  = trim((string) ($bk['author_name'] ?? ''));
        $key = cll_norm($an); if ($key === '') $key = '__noauthor__';
        if (isset($done_set[$key])) return null;   // sıradaki yazar zaten temiz → yaz
        $target_key = $key; $target_author = $an; break;
    }
    if ($target_key === null) return null;   // bekleyen yok

    // Bu yazarın TÜM bekleyen kitap index'leri + başlıkları
    $idx = []; $titles = [];
    foreach ($b['books'] as $i => $bk) {
        if (($bk['status'] ?? '') !== 'pending') continue;
        $an = trim((string) ($bk['author_name'] ?? '')); $k = cll_norm($an); if ($k === '') $k = '__noauthor__';
        if ($k === $target_key) { $idx[] = $i; $titles[] = (string) ($bk['book_title'] ?? ''); }
    }
    return ['key' => $target_key, 'author' => $target_author, 'idx' => $idx, 'titles' => $titles];
}

$processed = 0;
$start     = time();
$budget    = 70;          // saniye — sunucu uzun süreçleri öldürmeden önce kendini yenile
$reason    = 'no_more';

$g_beat = function () use ($g_worker_hb) { if ($g_worker_hb) @touch($g_worker_hb); };

// KRİTİK: cll_norm() gibi temizleme yardımcıları döngünün ilk adımında
// (bw_next_uncleaned_author) çağrılıyor → kütüphane döngüden ÖNCE yüklenmeli,
// yoksa "tanımsız fonksiyon" fatal'ı worker'ı anında öldürür (batch 0'da asılı kalır).
require_once __DIR__ . '/_clean-lib.php';

while (true) {
    // Yoğun saat başladıysa üretimi burada bırak: zincirleme yapılmaz, wk dosyası
    // temizlenir; saat normale dönünce cron-tick kaldığı yerden devam ettirir.
    if (bw_peak_now()) { $reason = 'peak'; break; }

    /* ── İÇ İÇE ÖN-TEMİZLEME (anthropic + yeni üretim) ──
       Sıradaki (ilk bekleyen) kitabın yazarı henüz denetlenmediyse, o kitabı
       YAZMADAN ÖNCE o yazarın tüm kitaplarını Claude'a denetlet: elenecekler
       'skipped' olur, çeviri/kopyalar tek kanonik esere iner. Sonra döngü
       başa döner, artık o yazarın temiz kitapları normal biçimde yazılır.
       Prompt SYSTEM'de cache'li → yazar başına yalnız değişen kısım gönderilir. */
    $nc = bw_next_uncleaned_author($batch_file);
    if ($nc !== null) {
        require_once __DIR__ . '/_clean-lib.php';
        if ($nc['author'] === '' || $nc['key'] === '__noauthor__') {
            // Yazarsız → yazar bağlamı olmadan ne temizlenir ne İngilizce ad çözülür.
            bw_clean_mark_author_done($batch_file, $nc['key']);
        } else {
            // ÖLÜM DÖNGÜSÜ KORUMASI: denemeyi ÇAĞRIDAN ÖNCE say. Worker temizleme
            // çağrısında ölürse (host süreci öldürür / fatal), successor aynı yazarı
            // tekrar dener; 3 denemeden sonra vazgeç → yazarı temiz say, kitapları
            // ham adla yazılsın. Böylece batch 0'da sonsuza dek asılı kalmaz.
            $att = bw_clean_bump_attempt($batch_file, $nc['key']);
            if ($att > 3) {
                bw_clean_mark_author_done($batch_file, $nc['key']);
                bw_flag_problem($nc['author'], $nc['author'], '', '', 'clean_skip',
                    'ön-temizleme 3 kez yarıda kaldı → denetimsiz yazıldı');
            } else {
                set_time_limit(900);   // yeni temizleme motoru düşünerek çalışır
                // GÖRÜNÜRLÜK: "X yazarı kontrol ediliyor" durumunu yaz (panel gösterir).
                bw_clean_set_now($batch_file, $nc['author'] . ' — ' . count($nc['idx']) . ' kitap kontrol ediliyor…');
                // Gerçek-zamanlı (batch değil), kısa timeout. Herhangi bir Throwable
                // worker'ı öldürmesin → yakala, yazarı temiz say, üretime devam et.
                try {
                    $res = cll_clean_author_ai($nc['author'], $nc['titles'], ['batch' => false, 'on_beat' => $g_beat]);
                    bw_clean_apply($batch_file, $nc['key'], $nc['idx'], $res, $nc['author']);
                } catch (\Throwable $e) {
                    bw_clean_set_now($batch_file, '');
                    bw_clean_mark_author_done($batch_file, $nc['key']);
                }
            }
        }
        $g_beat();
        if (time() - $start >= $budget) { $reason = 'budget'; break; }   // süre doldu → zincirle
        continue;   // başa dön: bu yazar artık temiz, kitapları yazılabilir
    }

    bw_claude_poll($batch_file);   // beklemeli Claude cevapları geldiyse kuyruğa al
    if (bw_pub_backlog_full()) {   // yeterince zamanlanmış yazı var → yazmayı beklet (Google'a toplu üretim görünmesin)
        if (time() - $start >= $budget) { $reason = 'budget'; break; }
        $g_beat(); sleep(60); continue;
    }
    [$idx, $batch] = bw_claim_next($batch_file);
    if ($idx === -1) { $reason = 'done';      break; }      // bekleyen yok
    if ($idx === -5) {                                       // yalnız Claude cevabı bekleniyor
        if (time() - $start >= $budget) { $reason = 'budget'; break; }
        $g_beat(); sleep(10); continue;
    }
    if ($idx === -3) { $reason = 'cancelled'; break; }      // iptal
    if ($idx === -4) { $reason = 'paused';    break; }      // duraklat
    if ($idx === -2) { usleep(400000); continue; }          // başka worker kilitledi
    // Her kitap için süreyi sıfırla. Limit parça sayısına göre ölçeklenir:
    // her parça için DeepSeek timeout'u 280sn olabilir; 660sn sabiti 3-4 parçalı
    // kitaplarda yetmiyor ve PHP süreci kitabı ortada öldürüyordu → kitap
    // "processing"de asılı kalıyordu. parts*300 + 240sn (meta/bio/kapak/WP payı).
    $bk_parts = bw_effective_parts($batch);
    set_time_limit($bk_parts * 300 + 240 + 1200);   // +20 dk: düşünerek yazan DeepSeek adımları yavaş
    bw_process_book($batch_file, $idx, $batch, $auth, $wp_api);
    $processed++;
    if ($processed >= 5000)            { $reason = 'limit';  break; }   // güvenlik üst sınırı
    if (time() - $start >= $budget)    { $reason = 'budget'; break; }   // süre doldu → zincirle
    sleep(2);                                               // kitaplar arası kısa bekleme
}

/* Süre/limit nedeniyle çıktıysak ve hâlâ bekleyen iş varsa kendi yerimize
   yeni bir worker başlat; böylece sunucu bizi öldürse bile batch durmaz.
   Zincirlemede wk dosyasını SİLMİYORUZ: eski worker'ın dosyası 180 sn daha
   taze kalır, bu sürede halefi de kendi dosyasını oluşturur → proc sayısı
   düşmez → checkActiveJobs gereksiz worker açmaz. */
if ($reason === 'budget' || $reason === 'limit') {
    if ($g_worker_hb) @touch($g_worker_hb);   // zincirlemeden önce tazele
    bw_spawn_successor($batch_id);
} else {
    // Temiz çıkış (done / cancelled / paused): wk dosyasını temizle
    if ($g_worker_hb) @unlink($g_worker_hb);
}

echo json_encode(['status'=>'no_more','processed'=>$processed,'reason'=>$reason]);
