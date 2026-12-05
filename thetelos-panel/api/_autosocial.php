<?php
/**
 * _autosocial.php — thetelos.org içeriklerini X / Instagram / Facebook'ta OTOMATİK paylaşma.
 * Tek başına endpoint değildir. WordPress (wp-load) + config.php yüklü olmalı.
 *
 * AKIŞ (her slot için; slotlar Türkiye saatine göre):
 *   1) İçerik seç: son 14 günde yayınlanan yazılar öncelikli, sonra eski yazılar sırayla.
 *      Aynı yazı aynı platformda 30 gün içinde tekrar paylaşılmaz (kayıt: tls_autosocial_log).
 *      X'in akşam slotunda ve Facebook'ta: bugün doğan bir yazarın sitede özeti varsa "Born on this day".
 *   2) Metin: platforma özel (X kısa, IG açıklamalı + hashtag, FB orta) — DeepSeek, YALNIZ yazının
 *      kendi özetinden; uydurma yok, clickbait yok. "Born on this day" metni şablondur (Wikidata tarihi).
 *   3) Görsel kart: marka renkleri + DM Serif Display / DM Sans + logo (GD ile PNG), uploads/tls-social/.
 *   4) TASLAK modunda yalnız kaydedilir (panelde görünür); CANLI modda gönderilir.
 *   5) Hata → o slot atlanır, kayda yazılır; sistem durmaz.
 *
 * Anahtarlar repoda DEĞİL: X → twitter.secret.php (mevcut), Meta → meta.secret.php (panelden girilir).
 */

const AS_TZ          = 'Europe/Istanbul';
const AS_NODUP_DAYS  = 30;
const AS_NEW_DAYS    = 14;
const AS_MIN_WORDS   = 1500;
const AS_LOG_MAX     = 800;
// Slotlar (TR saati). DeepSeek yoğun saatleri (hafta içi TR 09–13) dışında; platformların yoğun saatleri.
const AS_SLOTS = [
    'x'         => ['08:45', '21:15'],
    'facebook'  => ['13:30'],
    'instagram' => ['20:00'],
];

function as_panel_dir() { return dirname(__DIR__); }
function as_meta_file() { return as_panel_dir() . '/meta.secret.php'; }
function as_x_file()    { return as_panel_dir() . '/twitter.secret.php'; }

/* ───────────── Ayar / kayıt ───────────── */
function as_cfg() {
    $c = get_option('tls_autosocial_cfg', []);
    if (!is_array($c)) $c = [];
    return $c + ['mode' => 'draft', 'enabled' => 1, 'draft_since' => '', 'platforms' => ['x' => 1, 'facebook' => 1, 'instagram' => 1]];
}
function as_cfg_save(array $c) { update_option('tls_autosocial_cfg', $c, false); }

function as_log_all() { $l = get_option('tls_autosocial_log', []); return is_array($l) ? $l : []; }
function as_log_add(array $e) {
    $l = as_log_all();
    $l[] = $e + ['t' => time()];
    if (count($l) > AS_LOG_MAX) $l = array_slice($l, -AS_LOG_MAX);
    update_option('tls_autosocial_log', $l, false);
}
function as_slot_done($key) { $d = get_option('tls_autosocial_slots', []); return is_array($d) && isset($d[$key]); }
function as_slot_mark($key) {
    $d = get_option('tls_autosocial_slots', []); if (!is_array($d)) $d = [];
    $d[$key] = time();
    if (count($d) > 300) $d = array_slice($d, -300, null, true);
    update_option('tls_autosocial_slots', $d, false);
}

/* Bu yazı bu platformda son 30 günde paylaşıldı / taslağa alındı mı? */
function as_recent_ids($platform, $kind = null) {
    $cut = time() - AS_NODUP_DAYS * DAY_IN_SECONDS; $ids = [];
    // Taslak modunda taslaklar da sayılır (aynı yazı tekrar önerilmesin); canlıda yalnız GERÇEK paylaşımlar.
    $sts = as_cfg()['mode'] === 'live' ? ['posted'] : ['draft', 'posted'];
    foreach (as_log_all() as $e) {
        if (($e['platform'] ?? '') !== $platform || (int) ($e['t'] ?? 0) < $cut) continue;
        if (!in_array($e['status'] ?? '', $sts, true)) continue;
        if ($kind && ($e['kind'] ?? '') !== $kind) continue;
        $ids[(int) ($e['pid'] ?? 0)] = 1;
    }
    return $ids;
}

/* ───────────── İçerik seçimi ───────────── */
function as_post_ok($pid) {
    if (function_exists('tls_digest_post_ok')) { if (!tls_digest_post_ok($pid)) return false; }
    elseif (get_post_status($pid) !== 'publish') return false;
    if (get_post_meta($pid, '_tls_seo_pruned', true)) return false;   // noindex yapılmış zayıf yazı
    $w = function_exists('tls_digest_words') ? tls_digest_words($pid)
       : str_word_count(wp_strip_all_tags((string) get_post_field('post_content', $pid)));
    return $w >= AS_MIN_WORDS;
}

function as_pick_article($platform) {
    $used = as_recent_ids($platform);
    // 1) Yeni yazılar (son 14 gün) — en yeniden eskiye
    $q = get_posts(['post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 60, 'fields' => 'ids',
                    'orderby' => 'date', 'order' => 'DESC',
                    'date_query' => [['after' => AS_NEW_DAYS . ' days ago']]]);
    foreach ($q as $pid) if (!isset($used[$pid]) && as_post_ok($pid)) return (int) $pid;
    // 2) Eskiler: rastgele aday havuzundan ilk uygun olan (her seferinde farklı yazı döner)
    for ($try = 0; $try < 4; $try++) {
        $q = get_posts(['post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 80, 'fields' => 'ids',
                        'orderby' => 'rand', 'post__not_in' => array_keys($used)]);
        foreach ($q as $pid) if (!isset($used[$pid]) && as_post_ok($pid)) return (int) $pid;
    }
    return 0;
}

function as_title_parts($pid) {
    $t = trim(html_entity_decode(get_the_title($pid), ENT_QUOTES, 'UTF-8'));
    if (preg_match('/^(.*)\s[–—-]\s([^–—]+)$/u', $t, $m)) return [trim($m[1]), trim($m[2])];
    return [$t, ''];
}

/* ── "Born on this day": sitede özeti olan yazarların doğum günü (Wikidata, P569).
   Yazarlar her tikte birkaç tane, yavaş yavaş öğrenilir (tls_autosocial_births: ad → "MM-DD|YYYY" ya da ""). */
function as_births_learn($limit = 12) {
    $b = get_option('tls_autosocial_births', []); if (!is_array($b)) $b = [];
    $names = get_transient('tls_as_author_names');
    if (!is_array($names)) {
        $names = [];
        foreach (get_posts(['post_type' => 'post', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids']) as $pid) {
            [, $a] = as_title_parts($pid);
            if ($a !== '' && mb_strlen($a) < 60) $names[$a] = 1;
        }
        $names = array_keys($names);
        set_transient('tls_as_author_names', $names, DAY_IN_SECONDS);
    }
    $n = 0;
    foreach ($names as $a) {
        if (array_key_exists($a, $b)) continue;
        if ($n++ >= $limit) break;
        $b[$a] = as_wd_birth($a);
    }
    update_option('tls_autosocial_births', $b, false);
}

function as_wd_get($url) {
    $r = wp_remote_get($url, ['timeout' => 12, 'headers' => ['User-Agent' => 'TheTelosBot/1.0 (https://thetelos.org)']]);
    return is_wp_error($r) ? null : json_decode(wp_remote_retrieve_body($r), true);
}
function as_wd_birth($name) {
    $s = as_wd_get('https://www.wikidata.org/w/api.php?action=wbsearchentities&format=json&language=en&type=item&limit=1&search=' . rawurlencode($name));
    $hit = $s['search'][0] ?? null;
    if (!$hit) return '';
    // Yanlış kişiyi önle: açıklama düşünür/yazar türünden olmalı, etiket adla aynı olmalı.
    $desc = mb_strtolower((string) ($hit['description'] ?? ''));
    if (!preg_match('/philosoph|writer|author|economist|sociologist|historian|theolog|scientist|poet|novelist|mathematic|psycholog|critic|scholar|thinker|essayist|physicist|anthropolog|political|jurist|linguist|biologist|playwright|journalist/', $desc)) return '';
    if (mb_strtolower(trim((string) ($hit['label'] ?? ''))) !== mb_strtolower($name)) return '';
    $c = as_wd_get('https://www.wikidata.org/w/api.php?action=wbgetclaims&format=json&property=P569&entity=' . $hit['id']);
    $v = $c['claims']['P569'][0]['mainsnak']['datavalue']['value'] ?? null;
    if (!$v || (int) ($v['precision'] ?? 0) < 11) return '';   // gün hassasiyeti yoksa kullanılmaz
    if (!preg_match('/^([+-])(\d+)-(\d\d)-(\d\d)/', (string) $v['time'], $m)) return '';
    return $m[3] . '-' . $m[4] . '|' . ($m[1] === '-' ? '-' : '') . ltrim($m[2], '0');
}

function as_pick_birthday($platform) {
    $md = (new DateTime('now', new DateTimeZone(AS_TZ)))->format('m-d');
    $b = get_option('tls_autosocial_births', []); if (!is_array($b)) return null;
    $used = as_recent_ids($platform, 'born');
    foreach ($b as $name => $v) {
        if (!$v || strpos($v, $md . '|') !== 0) continue;
        // Bu yazarın sitede en uzun, uygun özeti
        $best = 0; $bw = 0;
        foreach (get_posts(['post_type' => 'post', 'post_status' => 'publish', 's' => $name, 'numberposts' => 30, 'fields' => 'ids']) as $pid) {
            [, $a] = as_title_parts($pid);
            if (mb_strtolower($a) !== mb_strtolower($name) || isset($used[$pid]) || !as_post_ok($pid)) continue;
            $w = function_exists('tls_digest_words') ? tls_digest_words($pid) : 0;
            if ($w > $bw) { $bw = $w; $best = (int) $pid; }
        }
        if ($best) return ['pid' => $best, 'name' => $name, 'year' => explode('|', $v)[1] ?? ''];
    }
    return null;
}

/* ───────────── Metin ───────────── */
function as_source_text($pid) {
    $ex = trim(wp_strip_all_tags((string) get_post_field('post_excerpt', $pid)));
    $body = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) get_post_field('post_content', $pid))));
    return [$ex, mb_substr($body, 0, 2200)];
}

function as_hashtags($pid) {
    $tags = ['#philosophy', '#books', '#booksummary', '#thetelos'];
    foreach (wp_get_post_categories($pid, ['fields' => 'names']) as $c) {
        $h = '#' . preg_replace('/[^a-z0-9]/i', '', ucwords(strtolower((string) $c)));
        if (strlen($h) > 3 && strlen($h) < 30) array_unshift($tags, $h);
    }
    return array_slice(array_values(array_unique($tags)), 0, 7);
}

/** Üç platformun metnini üretir. Dönüş: ['x'=>..,'instagram'=>..,'facebook'=>..] ya da hata için null. */
function as_texts_article($pid, &$err = '') {
    [$book, $author] = as_title_parts($pid);
    [$ex, $body] = as_source_text($pid);
    $url = get_permalink($pid);
    $prompt = "You write social media posts for The Telos (thetelos.org), a serious website of long book summaries.\n"
        . "BOOK: \"$book\"" . ($author ? " by $author" : '') . "\n"
        . "SUMMARY EXCERPT (the ONLY source you may use):\n$ex\n\n$body\n\n"
        . "Write three posts in ENGLISH about this summary. Tone: serious, intellectual, precise. NO clickbait, NO hype words "
        . "(\"mind-blowing\", \"you won't believe\", \"must-read\"), NO emojis, NO questions to the reader as hooks. "
        . "Use ONLY facts found in the source above; never invent quotes, dates or claims. Do not include any URL or hashtag.\n"
        . "- x: one or two sentences, max 220 characters, stating the book's central idea.\n"
        . "- instagram: 70–120 words in 2 short paragraphs: what the book argues and why it matters intellectually. End with: Read the full summary on thetelos.org.\n"
        . "- facebook: 45–80 words, one paragraph, then a final short sentence inviting to read the full summary.\n"
        . "Return JSON only: {\"x\":\"...\",\"instagram\":\"...\",\"facebook\":\"...\"}";
    $prev = $GLOBALS['ds_think'] ?? null; $GLOBALS['ds_think'] = false;
    $a = function_exists('tv_ask') ? tv_ask($prompt, 900, 90, 'deepseek') : ['ok' => false, 'error' => 'tv_ask yok'];
    $GLOBALS['ds_think'] = $prev;
    $j = !empty($a['ok']) ? tv_json($a['text'] ?? '') : null;
    if (!is_array($j) || empty($j['x']) || empty($j['instagram']) || empty($j['facebook'])) {
        $err = 'metin üretilemedi: ' . ($a['error'] ?? 'geçersiz JSON'); return null;
    }
    $clean = fn($s) => trim(preg_replace('/https?:\/\/\S+|#\w+/u', '', (string) $s));
    $x = $clean($j['x']); if (mb_strlen($x) > 250) $x = rtrim(mb_substr($x, 0, 247)) . '…';
    $tags = as_hashtags($pid);
    return [
        'x'         => $x . "\n\n" . $url,
        'instagram' => $clean($j['instagram']) . "\n\n" . implode(' ', $tags),
        'facebook'  => $clean($j['facebook']) . "\n\n" . $url,
    ];
}

function as_texts_born($pid, $name, $year) {
    [$book] = as_title_parts($pid);
    [$ex] = as_source_text($pid);
    $url = get_permalink($pid);
    $y = $year !== '' ? ' (' . (strpos($year, '-') === 0 ? substr($year, 1) . ' BC' : $year) . ')' : '';
    $base = "Born on this day: $name$y.";
    $read = "On The Telos: a long summary of “{$book}”.";
    return [
        'x'         => "$base $read\n\n$url",
        'instagram' => "$base\n\n$read" . ($ex ? "\n\n$ex" : '') . "\n\nRead the full summary on thetelos.org.\n\n" . implode(' ', as_hashtags($pid)),
        'facebook'  => "$base\n\n$read" . ($ex ? " $ex" : '') . "\n\n$url",
    ];
}

/* ───────────── Görsel kart (GD) ───────────── */
function as_font($w) { return as_panel_dir() . '/assets/fonts/' . ($w === 'serif' ? 'DMSerifDisplay-Regular.ttf' : 'DMSans.ttf'); }

function as_wrap($text, $font, $size, $maxw) {
    $words = preg_split('/\s+/u', trim($text)); $lines = []; $cur = '';
    foreach ($words as $w) {
        $try = $cur === '' ? $w : "$cur $w";
        $bb = imagettfbbox($size, 0, $font, $try);
        if (($bb[2] - $bb[0]) > $maxw && $cur !== '') { $lines[] = $cur; $cur = $w; } else $cur = $try;
    }
    if ($cur !== '') $lines[] = $cur;
    return $lines;
}

/** Kart üretir; dönüş [dosya yolu, public URL] ya da null. $wide=true → 1200×675 (X), değilse 1080×1350 (IG/FB). */
function as_card($pid, $label, $title, $sub, $wide = false) {
    if (!function_exists('imagecreatetruecolor')) return null;
    [$W, $H] = $wide ? [1200, 675] : [1080, 1350];
    $im = imagecreatetruecolor($W, $H);
    imagealphablending($im, true); imagesavealpha($im, true);
    $bg = imagecolorallocate($im, 0xF5, 0xF3, 0xEE);
    $ink = imagecolorallocate($im, 0x1A, 0x18, 0x14);
    $gold = imagecolorallocate($im, 0xB8, 0x92, 0x2A);
    $muted = imagecolorallocate($im, 0x6B, 0x65, 0x60);
    imagefilledrectangle($im, 0, 0, $W, $H, $bg);
    $pad = $wide ? 80 : 96;
    imagefilledrectangle($im, $pad, $pad, $pad + 70, $pad + 5, $gold);          // altın çizgi
    imagettftext($im, $wide ? 18 : 22, 0, $pad, $pad + ($wide ? 50 : 62), $gold, as_font('sans'), mb_strtoupper($label));

    // Başlık: sığana kadar küçült (en çok 5 satır)
    $serif = as_font('serif'); $size = $wide ? 60 : 84; $maxw = $W - 2 * $pad;
    do { $lines = as_wrap($title, $serif, $size, $maxw); $size -= 4; } while (count($lines) > ($wide ? 3 : 5) && $size > 30);
    $size += 4; $lh = (int) round($size * 1.25);
    $y = $wide ? $pad + 140 : (int) ($H * 0.36);
    foreach ($lines as $ln) { imagettftext($im, $size, 0, $pad, $y, $ink, $serif, $ln); $y += $lh; }
    if ($sub !== '') imagettftext($im, $wide ? 26 : 34, 0, $pad, $y + ($wide ? 14 : 24), $muted, as_font('sans'), $sub);

    // Logo (sağ alt değil: sol alt) + site adresi sağ alt
    $logo = dirname(as_panel_dir()) . '/assets/img/thetelos_wordmark_email.png';
    if (!is_file($logo)) $logo = ABSPATH . 'wp-content/themes/' . get_template() . '/assets/img/thetelos_wordmark_email.png';
    if (is_file($logo) && ($lg = @imagecreatefrompng($logo))) {
        $lw = $wide ? 220 : 280; $lhh = (int) round(imagesy($lg) * $lw / imagesx($lg));
        imagecopyresampled($im, $lg, $pad, $H - $pad - $lhh, 0, 0, $lw, $lhh, imagesx($lg), imagesy($lg));
        imagedestroy($lg);
    }
    $site = 'thetelos.org'; $fs = $wide ? 20 : 24;
    $bb = imagettfbbox($fs, 0, as_font('sans'), $site);
    imagettftext($im, $fs, 0, $W - $pad - ($bb[2] - $bb[0]), $H - $pad - 8, $muted, as_font('sans'), $site);

    $up = wp_upload_dir();
    $dir = trailingslashit($up['basedir']) . 'tls-social/' . gmdate('Y/m');
    if (!wp_mkdir_p($dir)) { imagedestroy($im); return null; }
    $name = 'thetelos-' . $pid . '-' . ($wide ? 'wide' : 'tall') . '-' . substr(md5($title . microtime()), 0, 6) . '.png';
    $ok = imagepng($im, "$dir/$name", 6); imagedestroy($im);
    return $ok ? ["$dir/$name", trailingslashit($up['baseurl']) . 'tls-social/' . gmdate('Y/m') . '/' . $name] : null;
}

/* ───────────── Gönderim ───────────── */
function as_http($url, $post = null, $headers = [], $timeout = 40) {
    $ch = curl_init($url);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_HTTPHEADER => $headers];
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = $post; }
    curl_setopt_array($ch, $o);
    $raw = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    return [$code, json_decode((string) $raw, true), (string) $raw, $err];
}

function as_x_tok() {
    if (!is_file(as_x_file())) return null;
    $d = @include as_x_file();
    return (is_array($d) && !empty($d['ck']) && !empty($d['cs']) && !empty($d['at']) && !empty($d['ats'])) ? $d : null;
}
function as_x_auth($method, $url, $tok) {
    $o = ['oauth_consumer_key' => $tok['ck'], 'oauth_nonce' => bin2hex(random_bytes(16)), 'oauth_signature_method' => 'HMAC-SHA1',
          'oauth_timestamp' => (string) time(), 'oauth_token' => $tok['at'], 'oauth_version' => '1.0'];
    ksort($o); $p = [];
    foreach ($o as $k => $v) $p[] = rawurlencode($k) . '=' . rawurlencode($v);
    $base = strtoupper($method) . '&' . rawurlencode($url) . '&' . rawurlencode(implode('&', $p));
    $o['oauth_signature'] = base64_encode(hash_hmac('sha1', $base, rawurlencode($tok['cs']) . '&' . rawurlencode($tok['ats']), true));
    ksort($o); $h = [];
    foreach ($o as $k => $v) $h[] = rawurlencode($k) . '="' . rawurlencode($v) . '"';
    return 'Authorization: OAuth ' . implode(', ', $h);
}
function as_post_x($text, $img_path) {
    $tok = as_x_tok(); if (!$tok) return ['ok' => false, 'error' => 'X anahtarları girilmemiş'];
    $media = '';
    if ($img_path) {
        // Önce v2 medya yükleme, olmazsa eski v1.1 uç noktası
        foreach (['https://api.x.com/2/media/upload', 'https://upload.twitter.com/1.1/media/upload.json'] as $up) {
            $f = ['media' => new CURLFile($img_path, 'image/png', 'card.png')];
            if (strpos($up, '/2/') !== false) $f['media_category'] = 'tweet_image';
            [$c, $j] = as_http($up, $f, [as_x_auth('POST', $up, $tok)], 60);
            $media = (string) ($j['data']['id'] ?? $j['media_id_string'] ?? '');
            if ($media !== '') break;
        }
        if ($media === '') return ['ok' => false, 'error' => 'X görsel yükleme başarısız (HTTP ' . ($c ?? '?') . ')'];
    }
    $u = 'https://api.x.com/2/tweets';
    $pl = ['text' => $text]; if ($media) $pl['media'] = ['media_ids' => [$media]];
    [$c, $j, $raw, $e] = as_http($u, json_encode($pl, JSON_UNESCAPED_UNICODE), [as_x_auth('POST', $u, $tok), 'Content-Type: application/json']);
    if (!empty($j['data']['id'])) return ['ok' => true, 'remote' => 'https://x.com/i/web/status/' . $j['data']['id']];
    return ['ok' => false, 'error' => 'X HTTP ' . $c . ': ' . mb_substr($j['detail'] ?? ($j['title'] ?? ($e ?: $raw)), 0, 200)];
}

function as_meta() {
    if (!is_file(as_meta_file())) return null;
    $d = @include as_meta_file();
    if (!is_array($d) || empty($d['page_token'])) return null;
    return $d + ['graph_ver' => 'v23.0', 'page_id' => '', 'ig_user_id' => ''];
}
function as_graph($path, $params, $m) {
    $params['access_token'] = $m['page_token'];
    return as_http('https://graph.facebook.com/' . $m['graph_ver'] . '/' . ltrim($path, '/'), $params, [], 60);
}
function as_post_facebook($text, $img_url) {
    $m = as_meta(); if (!$m || !$m['page_id']) return ['ok' => false, 'error' => 'Facebook sayfa anahtarı girilmemiş'];
    [$c, $j, $raw] = as_graph($m['page_id'] . '/photos', ['url' => $img_url, 'caption' => $text], $m);
    $id = $j['post_id'] ?? ($j['id'] ?? '');
    if ($id) return ['ok' => true, 'remote' => 'https://www.facebook.com/' . $id];
    return ['ok' => false, 'error' => 'Facebook HTTP ' . $c . ': ' . mb_substr($j['error']['message'] ?? $raw, 0, 200)];
}
function as_post_instagram($text, $img_url) {
    $m = as_meta(); if (!$m || !$m['ig_user_id']) return ['ok' => false, 'error' => 'Instagram hesabı bağlanmamış'];
    [$c, $j, $raw] = as_graph($m['ig_user_id'] . '/media', ['image_url' => $img_url, 'caption' => $text], $m);
    $cid = $j['id'] ?? '';
    if (!$cid) return ['ok' => false, 'error' => 'Instagram (hazırlık) HTTP ' . $c . ': ' . mb_substr($j['error']['message'] ?? $raw, 0, 200)];
    for ($i = 0; $i < 10; $i++) {   // görsel işlenene kadar bekle (en çok ~30 sn)
        $r = as_http('https://graph.facebook.com/' . $m['graph_ver'] . "/$cid?fields=status_code&access_token=" . rawurlencode($m['page_token']));
        $st = $r[1]['status_code'] ?? '';
        if ($st === 'FINISHED') break;
        if ($st === 'ERROR') return ['ok' => false, 'error' => 'Instagram görseli işleyemedi'];
        sleep(3);
    }
    [$c, $j, $raw] = as_graph($m['ig_user_id'] . '/media_publish', ['creation_id' => $cid], $m);
    if (!empty($j['id'])) return ['ok' => true, 'remote' => 'instagram:' . $j['id']];
    return ['ok' => false, 'error' => 'Instagram (yayın) HTTP ' . $c . ': ' . mb_substr($j['error']['message'] ?? $raw, 0, 200)];
}

/* ───────────── Tek slotu çalıştır ───────────── */
/** $force_draft=true: panelden "örnek üret" — her zaman taslak. Dönüş: log kaydı. */
function as_run_slot($platform, $slot_key = '', $force_draft = false) {
    $cfg = as_cfg();
    $live = !$force_draft && $cfg['mode'] === 'live';
    $e = ['platform' => $platform, 'slot' => $slot_key, 'pid' => 0, 'kind' => 'article', 'status' => 'error'];
    try {
        $born = in_array($platform, ['facebook'], true) || ($platform === 'x' && substr($slot_key, -5) === AS_SLOTS['x'][1])
              ? as_pick_birthday($platform) : null;
        if ($born) {
            $pid = $born['pid']; $e['kind'] = 'born';
            $texts = as_texts_born($pid, $born['name'], $born['year']);
            [$book] = as_title_parts($pid);
            $label = 'Born on this day'; $title = $born['name']; $sub = $book;
        } else {
            $pid = as_pick_article($platform);
            if (!$pid) { $e['status'] = 'skipped'; $e['error'] = 'uygun yazı yok (hepsi son 30 günde paylaşılmış)'; as_log_add($e); return $e; }
            $err = '';
            $texts = as_texts_article($pid, $err);
            if (!$texts) { $e['pid'] = $pid; $e['error'] = $err; as_log_add($e); return $e; }
            [$title, $sub] = as_title_parts($pid);
            $label = 'Book summary';
        }
        $e['pid'] = $pid; $e['url'] = get_permalink($pid); $e['text'] = $texts[$platform];
        $card = as_card($pid, $label, $title, $sub, $platform === 'x');
        if (!$card) { $e['error'] = 'görsel üretilemedi'; as_log_add($e); return $e; }
        $e['img'] = $card[1];
        if (!$live) { $e['status'] = 'draft'; as_log_add($e); return $e; }
        $r = $platform === 'x' ? as_post_x($e['text'], $card[0])
           : ($platform === 'facebook' ? as_post_facebook($e['text'], $card[1]) : as_post_instagram($e['text'], $card[1]));
        if (!empty($r['ok'])) { $e['status'] = 'posted'; $e['remote'] = $r['remote'] ?? ''; }
        else $e['error'] = $r['error'] ?? 'bilinmeyen hata';
    } catch (Throwable $t) {
        $e['error'] = 'istisna: ' . mb_substr($t->getMessage(), 0, 200);
    }
    as_log_add($e);
    return $e;
}

/** Zamanı gelen (ve 3 saatten eski olmayan) bir slotu işler. Dönüş: işlenen slot sayısı. */
function as_tick() {
    $cfg = as_cfg();
    if (empty($cfg['enabled'])) return 0;
    $now = new DateTime('now', new DateTimeZone(AS_TZ));
    $day = $now->format('Y-m-d');
    $done = 0;
    foreach (AS_SLOTS as $pf => $times) {
        if (empty($cfg['platforms'][$pf])) continue;
        foreach ($times as $hm) {
            $key = "$day|$pf|$hm";
            if (as_slot_done($key)) continue;
            $at = new DateTime("$day $hm", new DateTimeZone(AS_TZ));
            $diff = $now->getTimestamp() - $at->getTimestamp();
            if ($diff < 0 || $diff > 3 * 3600) continue;
            as_slot_mark($key);             // önce işaretle: hata olsa da tekrar denenmez (sistem durmaz)
            as_run_slot($pf, $key);
            if (++$done >= 1) return $done; // bir tikte bir gönderi (zaman aşımı olmasın)
        }
    }
    as_births_learn(10);                    // boş tiklerde doğum günlerini yavaş yavaş öğren
    return $done;
}
