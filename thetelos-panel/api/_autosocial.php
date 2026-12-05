<?php
/**
 * _autosocial.php — thetelos.org içeriklerini X / Instagram / Facebook'ta OTOMATİK paylaşma.
 * Tek başına endpoint değildir. WordPress (wp-load) + config.php yüklü olmalı.
 *
 * AKIŞ (her slot için; slotlar Türkiye saatine göre):
 *   1) İçerik seç: son 14 günde yayınlanan yazılar öncelikli, sonra eski yazılar sırayla.
 *      Aynı yazı aynı platformda 30 gün içinde tekrar paylaşılmaz (kayıt: tls_autosocial_log).
 *      X'in akşam slotunda ve Facebook'ta: bugün doğan bir yazarın sitede özeti varsa "Born on this day".
 *   2) Metin + alıntı: Sosyal sayfasının (İçerik → Sosyal) AYNI kuralları (_social-lib.php: sg_pick_quote,
 *      sg_hashtags; caption/tweet biçimi aynı). Yapay zekâ yok → uydurma yok, maliyet yok.
 *   3) Görsel kart: Sosyal sayfasındaki tasarımın (drawCard, "Kitap kapağı") GD karşılığı — EB Garamond,
 *      kapak rengine göre tema, çerçeveli kapak, altın yazar adı, tırnak ikonu. JPEG, uploads/tls-social/.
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
const AS_SLOTS = [   // kullanıcı isteği (5.12): her gün sabah 09:00 (TR); aynı saatteki slotlar ardışık tiklerde işlenir
    'x'         => ['09:00'],
    'instagram' => ['09:00'],
    'facebook'  => ['09:00'],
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

function as_pick_article($platform, array $skip = []) {
    $used = as_recent_ids($platform);
    foreach ($skip as $sp) $used[(int) $sp] = 1;
    if ($platform === 'x') {   // Sosyal sayfasından elle X'e atılanlar da 30 gün tekrar edilmez
        $sh = get_option('tls_social_shared', []);
        foreach ((is_array($sh) ? $sh : []) as $sp => $v) if ((int) ($v['t'] ?? 0) > time() - AS_NODUP_DAYS * DAY_IN_SECONDS) $used[(int) $sp] = 1;
    }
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

/* ───────────── İçerik (Sosyal sayfasıyla AYNI kurallar: _social-lib.php) ─────────────
   Alıntı: yazıdaki gerçek <blockquote> ya da özetin kendi cümlesi (sg_pick_quote) — yapay zekâ yok.
   Caption / tweet / hashtag biçimi Sosyal sayfasındakinin aynısı. */
function as_item($pid) {
    require_once __DIR__ . '/_social-lib.php';
    $post = get_post($pid);
    if (!$post) return null;
    $title  = html_entity_decode(get_the_title($pid), ENT_QUOTES, 'UTF-8');
    $terms  = get_the_terms($pid, 'authors');
    $author = (!empty($terms) && !is_wp_error($terms)) ? $terms[0]->name : (as_title_parts($pid)[1] ?? '');
    $cats   = get_the_category($pid);
    $catname= !empty($cats) ? $cats[0]->name : '';
    $url    = get_permalink($pid);
    $q      = sg_pick_quote($post->post_content);
    if (($q['text'] ?? '') === '') return null;
    // Başlık zaten "Kitap – Yazar" → atıfta yazar iki kez yazılmasın
    $bk = $author !== '' ? trim(preg_replace('/\s*[–—-]\s*' . preg_quote($author, '/') . '\s*$/iu', '', $title)) : $title;
    $attrib = ($q['kind'] === 'quote' && $author !== '') ? '— ' . $author . ($bk ? ', ' . $bk : '')
            : ($author !== '' ? $bk . ' — ' . $author : $bk);
    $hashtags = sg_hashtags($author, $catname);
    $caption = '“' . $q['text'] . '”' . "\n\n" . $attrib . "\n\n" . 'Full summary → ' . $url . "\n\n" . $hashtags;
    $tw_tags = '#books #thetelos';
    $budget = 280 - (mb_strlen($attrib) + mb_strlen($tw_tags) + 23 + 8);
    $tq = $q['text']; if (mb_strlen($tq) > $budget) $tq = mb_substr($tq, 0, max(20, $budget - 1)) . '…';
    $tweet = '“' . $tq . '”' . "\n\n" . $attrib . "\n\n" . $url . ' ' . $tw_tags;
    $thumb = get_post_thumbnail_id($pid);
    return ['pid' => $pid, 'title' => $title, 'book' => $title, 'author' => $author, 'url' => $url,
            'quote' => $q['text'], 'quote_kind' => $q['kind'], 'caption' => $caption, 'tweet' => $tweet,
            'cover_file' => $thumb ? (string) get_attached_file($thumb) : ''];
}

/* ───────────── Kart: Sosyal sayfasındaki tasarımın (drawCard, "Kitap kapağı") GD karşılığı ─────────────
   1080×1350; kapak varsa rengine göre koyu/açık tema, çerçeveli kapak + gölge; EB Garamond alıntı;
   yazar altın büyük harf, kitap adı; en altta thetelos tırnak ikonu. */
function as_f($w) { return as_panel_dir() . '/assets/fonts/' . ($w === 'sans' ? 'Inter.ttf' : 'EBGaramond-' . ($w === 600 ? 'SemiBold' : 'Medium') . '.ttf'); }
function as_pt($px) { return $px * 0.75; }   // canvas px → GD punto (96 dpi)
function as_tw($txt, $px, $w = 500) { $b = imagettfbbox(as_pt($px), 0, as_f($w), $txt); return $b[2] - $b[0]; }
function as_col($im, $rgb, $a = 1.0) { return imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], (int) round((1 - $a) * 127)); }
function as_mix($c, $t, $f) { return [(int) round($c[0] + ($t[0] - $c[0]) * $f), (int) round($c[1] + ($t[1] - $c[1]) * $f), (int) round($c[2] + ($t[2] - $c[2]) * $f)]; }
function as_text_c($im, $txt, $px, $w, $col, $cx, $y, $spacing = 0) {
    if ($spacing <= 0) { imagettftext($im, as_pt($px), 0, (int) round($cx - as_tw($txt, $px, $w) / 2), (int) round($y), $col, as_f($w), $txt); return; }
    $chars = preg_split('//u', $txt, -1, PREG_SPLIT_NO_EMPTY); $tot = 0; $ws = [];
    foreach ($chars as $ch) { $ws[] = as_tw($ch, $px, $w); }
    $tot = array_sum($ws) + $spacing * (count($chars) - 1);
    $x = $cx - $tot / 2;
    foreach ($chars as $i => $ch) { imagettftext($im, as_pt($px), 0, (int) round($x), (int) round($y), $col, as_f($w), $ch); $x += $ws[$i] + $spacing; }
}
function as_wrap($text, $px, $maxw, $w = 500) {
    $out = []; $ln = '';
    foreach (preg_split('/\s+/u', trim($text)) as $word) {
        $t = $ln === '' ? $word : "$ln $word";
        if (as_tw($t, $px, $w) > $maxw && $ln !== '') { $out[] = $ln; $ln = $word; } else $ln = $t;
    }
    if ($ln !== '') $out[] = $ln;
    return $out;
}
function as_load_img($f) {
    if (!$f || !is_file($f)) return null;
    $d = @file_get_contents($f); if (!$d) return null;
    $im = @imagecreatefromstring($d); return $im ?: null;
}

/** Kart üretir → [dosya yolu, public URL] ya da null. $label: kart üstünde küçük not (ör. "Born on this day"). */
function as_card(array $it, $label = '') {
    if (!function_exists('imagecreatetruecolor')) return null;
    $W = 1080; $H = 1350;
    $GOLD = [0xc9, 0xa2, 0x4b]; $CREAM = [0xef, 0xe9, 0xdc];
    $cover = as_load_img($it['cover_file'] ?? '');
    $light = false; $bgTop = [0x1c, 0x17, 0x12]; $bgBot = [0x0d, 0x09, 0x06];
    $cText = [$CREAM, 1.0]; $cMuted = [[236, 231, 220], .72]; $cGold = [$GOLD, 1.0]; $cFrame = [$GOLD, .45];
    if ($cover) {
        $s = imagecreatetruecolor(36, 36); imagecopyresampled($s, $cover, 0, 0, 0, 0, 36, 36, imagesx($cover), imagesy($cover));
        $r = $g = $b = 0; for ($y = 0; $y < 36; $y++) for ($x = 0; $x < 36; $x++) { $c = imagecolorat($s, $x, $y); $r += ($c >> 16) & 255; $g += ($c >> 8) & 255; $b += $c & 255; }
        imagedestroy($s); $col = [$r / 1296, $g / 1296, $b / 1296];
        $l = 0.299 * $col[0] + 0.587 * $col[1] + 0.114 * $col[2];
        $light = $l >= 145;
        if ($light) { $bgTop = as_mix($col, [255, 255, 255], .78); $bgBot = as_mix($col, [255, 255, 255], .55);
            $cText = [[0x24, 0x1b, 0x10], 1.0]; $cMuted = [[36, 27, 16], .66]; $cGold = [[0x8a, 0x6a, 0x1e], 1.0]; $cFrame = [[90, 70, 30], .35]; }
        else { $bgTop = as_mix($col, [14, 10, 6], .55); $bgBot = as_mix($col, [8, 5, 3], .82); }
    }
    $im = imagecreatetruecolor($W, $H); imagealphablending($im, true);
    for ($y = 0; $y < $H; $y++) { $c = as_mix($bgTop, $bgBot, $y / ($H - 1)); imageline($im, 0, $y, $W, $y, imagecolorallocate($im, $c[0], $c[1], $c[2])); }
    // vinyet (küçük katmanda hesapla, büyüt)
    $vw = 270; $vh = 338; $v = imagecreatetruecolor($vw, $vh); imagealphablending($v, false); imagesavealpha($v, true);
    $va = $light ? .10 : .5; $r0 = $vh * .3; $r1 = $vh * .8;
    for ($y = 0; $y < $vh; $y++) for ($x = 0; $x < $vw; $x++) {
        $d = sqrt(($x - $vw / 2) ** 2 + ($y - $vh / 2) ** 2); $f = max(0, min(1, ($d - $r0) / ($r1 - $r0)));
        imagesetpixel($v, $x, $y, imagecolorallocatealpha($v, 0, 0, 0, (int) round(127 - $f * $va * 127)));
    }
    imagecopyresampled($im, $v, 0, 0, 0, 0, $W, $H, $vw, $vh); imagedestroy($v);
    imagesetthickness($im, 2); imagerectangle($im, 46, 46, $W - 46, $H - 46, as_col($im, $cFrame[0], $cFrame[1])); imagesetthickness($im, 1);

    $topMargin = 132; $quoteTop = $topMargin + 20;
    if ($cover) {
        $sc = min($W * .46 / imagesx($cover), $H * .40 / imagesy($cover));
        $cw = (int) round(imagesx($cover) * $sc); $ch = (int) round(imagesy($cover) * $sc);
        $cx = (int) round(($W - $cw) / 2); $cy = $topMargin;
        // yumuşak gölge (canvas: rgba(0,0,0,.5), blur 42, y+20): bölgeyi küçült → bulanıklaştır → büyüt
        $pad = 90; $rx = max(0, $cx - $pad); $ry = max(0, $cy - $pad + 20); $rw = min($W - $rx, $cw + 2 * $pad); $rh = min($H - $ry, $ch + 2 * $pad);
        $sh = imagecreatetruecolor($rw, $rh); imagecopy($sh, $im, 0, 0, $rx, $ry, $rw, $rh); imagealphablending($sh, true);
        imagefilledrectangle($sh, $cx - $rx, $cy + 20 - $ry, $cx - $rx + $cw, $cy + 20 - $ry + $ch, imagecolorallocatealpha($sh, 0, 0, 0, 64));
        $sw = (int) ($rw / 6); $shh = (int) ($rh / 6); $small = imagecreatetruecolor($sw, $shh);
        imagecopyresampled($small, $sh, 0, 0, 0, 0, $sw, $shh, $rw, $rh);
        for ($k = 0; $k < 8; $k++) imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR);
        imagecopyresampled($sh, $small, 0, 0, 0, 0, $rw, $rh, $sw, $shh); imagedestroy($small);
        imagecopy($im, $sh, $rx, $ry, 0, 0, $rw, $rh); imagedestroy($sh);
        $cv = imagecreatetruecolor($cw, $ch); imagealphablending($cv, false); imagesavealpha($cv, true);
        imagecopyresampled($cv, $cover, 0, 0, 0, 0, $cw, $ch, imagesx($cover), imagesy($cover));
        $rad = 10; $tr = imagecolorallocatealpha($cv, 0, 0, 0, 127);
        foreach ([[0, 0], [$cw - $rad, 0], [0, $ch - $rad], [$cw - $rad, $ch - $rad]] as [$ox, $oy])
            for ($y = 0; $y < $rad; $y++) for ($x = 0; $x < $rad; $x++) {
                $dx = ($ox === 0 ? $rad - $x : $x + 1) ; $dy = ($oy === 0 ? $rad - $y : $y + 1);
                if ($dx * $dx + $dy * $dy > $rad * $rad) imagesetpixel($cv, $ox + $x, $oy + $y, $tr);
            }
        imagealphablending($im, true); imagecopy($im, $cv, $cx, $cy, 0, 0, $cw, $ch); imagedestroy($cv);
        imagerectangle($im, $cx, $cy, $cx + $cw - 1, $cy + $ch - 1, $light ? imagecolorallocatealpha($im, 0, 0, 0, 109) : imagecolorallocatealpha($im, 255, 255, 255, 109));
        $quoteTop = $cy + $ch + 52;
        imagedestroy($cover);
    }
    $book = trim(preg_replace('/\s*[–—-]\s*' . preg_quote((string) $it['author'], '/') . '\s*$/iu', '', (string) $it['book']));
    $attr = $it['author'] !== '' ? mb_strtoupper($it['author']) : '';
    $yBook = $H - 198; $yAuthor = $book !== '' ? $H - 244 : $H - 204;
    $attrTop = $attr !== '' ? $yAuthor : ($book !== '' ? $yBook : $H - 190);
    $quote = '“' . $it['quote'] . '”'; $maxW = $W - 210;
    $maxBlockH = max(200, ($attrTop - 46) - $quoteTop);
    $fs = $cover ? 58 : 74; $lines = [];
    while ($fs > 28) { $lines = as_wrap($quote, $fs, $maxW); if (count($lines) * ($fs * 1.34) <= $maxBlockH) break; $fs -= 3; }
    $lh = $fs * 1.34; $y = $quoteTop + ($maxBlockH - count($lines) * $lh) / 2 + $fs * .74;
    $tc = as_col($im, $cText[0], $cText[1]);
    foreach ($lines as $ln) { as_text_c($im, $ln, $fs, 500, $tc, $W / 2, $y); $y += $lh; }
    if ($attr !== '') as_text_c($im, $attr, 32, 600, as_col($im, $cGold[0], $cGold[1]), $W / 2, $yAuthor, 4);
    if ($book !== '') {
        $b = $book; if (as_tw($b, 30) > $maxW) { while (as_tw($b . '…', 30) > $maxW && mb_strlen($b) > 4) $b = mb_substr($b, 0, -1); $b .= '…'; }
        as_text_c($im, $b, 30, 500, as_col($im, $cMuted[0], $cMuted[1]), $W / 2, $yBook);
    }
    if ($label !== '') as_text_c($im, mb_strtoupper($label), 22, 600, as_col($im, $cGold[0], $cGold[1]), $W / 2, 98, 4);
    $icon = @imagecreatefrompng(as_panel_dir() . '/assets/social/img-social-icon-' . ($light ? 'goldlight' : 'gold') . '.png');
    if ($icon) { imagecopyresampled($im, $icon, (int) (($W - 50) / 2), $H - 152, 0, 0, 50, 50, imagesx($icon), imagesy($icon)); imagedestroy($icon); }

    $up = wp_upload_dir();
    $dir = trailingslashit($up['basedir']) . 'tls-social/' . gmdate('Y/m');
    if (!wp_mkdir_p($dir)) { imagedestroy($im); return null; }
    $name = 'thetelos-' . (int) $it['pid'] . '-' . substr(md5($quote . microtime()), 0, 6) . '.jpg';
    $ok = imagejpeg($im, "$dir/$name", 92); imagedestroy($im);
    return $ok ? ["$dir/$name", trailingslashit($up['baseurl']) . 'tls-social/' . gmdate('Y/m') . '/' . $name] : null;
}

/* ───────────── KAROSEL (Sosyal sayfasındaki drawSlide/makeCarouselCard'ın GD karşılığı) ─────────────
   Slaytlar: kapak (çerçeveli kapak + alıntı + atıf) → fikir slaytları (DeepSeek, Sosyal sayfasıyla aynı istem
   ve aynı önbellek tls_carousel_slides_v4; olmazsa özetin kendi cümleleri) → kapanış ("READ THE FULL SUMMARY").
   Karar: özetin ≥3 bölüm başlığı ve ≥2.500 kelimesi varsa karosel (yalnız Instagram/Facebook), yoksa tek kart. */
function as_wants_carousel($pid) {
    $html = (string) get_post_field('post_content', $pid);
    $h = (int) preg_match_all('/<h[23][\s>]/i', $html);
    $w = function_exists('tls_digest_words') ? tls_digest_words($pid) : str_word_count(wp_strip_all_tags($html));
    return $h >= 3 && $w >= 2500;
}
function as_slide_points(array $it) {
    require_once __DIR__ . '/_social-lib.php';
    $pid = (string) $it['pid'];
    $sc = get_option('tls_carousel_slides_v4', []); if (!is_array($sc)) $sc = [];
    if (isset($sc[$pid]) && is_array($sc[$pid]) && count($sc[$pid]) >= 3) return $sc[$pid];
    $body = (string) get_post_field('post_content', $it['pid']);
    $n = sg_target_slides($body); $sl = [];
    @require_once __DIR__ . '/_proto.php';
    if (function_exists('proto_ds')) {
        $txt = (string) proto_ds(sg_slide_prompt($it['book'], $it['author'], $body, $n), 380);
        $sl = sg_parse_slides($txt, $n);
    }
    if (count($sl) >= 3) { $sc[$pid] = $sl; update_option('tls_carousel_slides_v4', $sc, false); return $sl; }
    return sg_pick_points($body, $it['quote'], 4);   // yapay zekâ olmazsa: özetin kendi cümleleri
}
function as_theme($cover) {
    $GOLD = [0xc9, 0xa2, 0x4b];
    $t = ['light' => false, 'top' => [0x1c, 0x17, 0x12], 'bot' => [0x0d, 0x09, 0x06], 'text' => [[0xef, 0xe9, 0xdc], 1.0],
          'muted' => [[0xb7, 0xad, 0x9c], 1.0], 'gold' => [$GOLD, 1.0], 'frame' => [$GOLD, .45]];
    if ($cover) {
        $s = imagecreatetruecolor(36, 36); imagecopyresampled($s, $cover, 0, 0, 0, 0, 36, 36, imagesx($cover), imagesy($cover));
        $r = $g = $b = 0; for ($y = 0; $y < 36; $y++) for ($x = 0; $x < 36; $x++) { $c = imagecolorat($s, $x, $y); $r += ($c >> 16) & 255; $g += ($c >> 8) & 255; $b += $c & 255; }
        imagedestroy($s); $col = [$r / 1296, $g / 1296, $b / 1296];
        $t['light'] = (0.299 * $col[0] + 0.587 * $col[1] + 0.114 * $col[2]) >= 145;
        if ($t['light']) { $t['top'] = as_mix($col, [255, 255, 255], .80); $t['bot'] = as_mix($col, [255, 255, 255], .60);
            $t['text'] = [[0x24, 0x1b, 0x10], 1.0]; $t['muted'] = [[36, 27, 16], .66]; $t['gold'] = [[0x8a, 0x6a, 0x1e], 1.0]; $t['frame'] = [[90, 70, 30], .35]; }
        else { $t['top'] = as_mix($col, [14, 10, 6], .55); $t['bot'] = as_mix($col, [8, 5, 3], .82); $t['muted'] = [[236, 231, 220], .72]; }
    }
    return $t;
}
function as_slide_bg($t) {
    $W = 1080; $H = 1350;
    $im = imagecreatetruecolor($W, $H); imagealphablending($im, true);
    for ($y = 0; $y < $H; $y++) { $c = as_mix($t['top'], $t['bot'], $y / ($H - 1)); imageline($im, 0, $y, $W, $y, imagecolorallocate($im, $c[0], $c[1], $c[2])); }
    $vw = 270; $vh = 338; $v = imagecreatetruecolor($vw, $vh); imagealphablending($v, false); imagesavealpha($v, true);
    $va = $t['light'] ? .10 : .5; $r0 = $vh * .3; $r1 = $vh * .8;
    for ($y = 0; $y < $vh; $y++) for ($x = 0; $x < $vw; $x++) {
        $d = sqrt(($x - $vw / 2) ** 2 + ($y - $vh / 2) ** 2); $f = max(0, min(1, ($d - $r0) / ($r1 - $r0)));
        imagesetpixel($v, $x, $y, imagecolorallocatealpha($v, 0, 0, 0, (int) round(127 - $f * $va * 127)));
    }
    imagecopyresampled($im, $v, 0, 0, 0, 0, $W, $H, $vw, $vh); imagedestroy($v);
    imagesetthickness($im, 2); imagerectangle($im, 46, 46, $W - 46, $H - 46, as_col($im, $t['frame'][0], $t['frame'][1])); imagesetthickness($im, 1);
    return $im;
}
function as_trunc($s, $px, $w, $maxw) { if (as_tw($s, $px, $w) <= $maxw) return $s; while (as_tw($s . '…', $px, $w) > $maxw && mb_strlen($s) > 4) $s = mb_substr($s, 0, -1); return $s . '…'; }
function as_save_jpg($im, $pid, $tag) {
    $up = wp_upload_dir(); $dir = trailingslashit($up['basedir']) . 'tls-social/' . gmdate('Y/m');
    if (!wp_mkdir_p($dir)) { imagedestroy($im); return null; }
    $name = 'thetelos-' . (int) $pid . '-' . $tag . '-' . substr(md5(microtime() . $tag), 0, 6) . '.jpg';
    $ok = imagejpeg($im, "$dir/$name", 92); imagedestroy($im);
    return $ok ? ["$dir/$name", trailingslashit($up['baseurl']) . 'tls-social/' . gmdate('Y/m') . '/' . $name] : null;
}
/** Karosel üretir → [[yol, url], …] ya da null. */
function as_carousel(array $it, array $points, $label = '') {
    if (!function_exists('imagecreatetruecolor') || count($points) < 2) return null;
    $W = 1080; $H = 1350;
    $cover = as_load_img($it['cover_file'] ?? ''); $t = as_theme($cover);
    $book = trim(preg_replace('/\s*[–—-]\s*' . preg_quote((string) $it['author'], '/') . '\s*$/iu', '', (string) $it['book']));
    $defs = array_merge([['k' => 'cover']], array_map(fn($p) => ['k' => 'point', 'text' => $p], $points), [['k' => 'cta']]);
    $total = count($defs); $out = [];
    foreach ($defs as $n => $d) {
        $im = as_slide_bg($t);
        $tc = as_col($im, $t['text'][0], $t['text'][1]); $mc = as_col($im, $t['muted'][0], $t['muted'][1]); $gc = as_col($im, $t['gold'][0], $t['gold'][1]);
        $num = ($n + 1) . ' / ' . $total;   // sağ üst sayfa numarası
        $nw = as_tw($num, 22, 'sans') + 2 * (mb_strlen($num) - 1);
        as_text_c($im, $num, 22, 'sans', $mc, $W - 70 - $nw / 2, 98, 2);
        if ($n === 0 && $label !== '') as_text_c($im, mb_strtoupper($label), 22, 600, $gc, $W / 2, 98, 4);
        if ($d['k'] === 'cover' && $cover) {
            $sc = min($W * .46 / imagesx($cover), $H * .34 / imagesy($cover));
            $cw = (int) round(imagesx($cover) * $sc); $ch = (int) round(imagesy($cover) * $sc); $cx = (int) round(($W - $cw) / 2); $cy = 140;
            $pad = 90; $rx = max(0, $cx - $pad); $ry = max(0, $cy - $pad + 20); $rw = min($W - $rx, $cw + 2 * $pad); $rh = min($H - $ry, $ch + 2 * $pad);
            $sh = imagecreatetruecolor($rw, $rh); imagecopy($sh, $im, 0, 0, $rx, $ry, $rw, $rh); imagealphablending($sh, true);
            imagefilledrectangle($sh, $cx - $rx, $cy + 20 - $ry, $cx - $rx + $cw, $cy + 20 - $ry + $ch, imagecolorallocatealpha($sh, 0, 0, 0, 64));
            $sw = (int) ($rw / 6); $shh = (int) ($rh / 6); $small = imagecreatetruecolor($sw, $shh);
            imagecopyresampled($small, $sh, 0, 0, 0, 0, $sw, $shh, $rw, $rh); for ($k = 0; $k < 8; $k++) imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR);
            imagecopyresampled($sh, $small, 0, 0, 0, 0, $rw, $rh, $sw, $shh); imagedestroy($small); imagecopy($im, $sh, $rx, $ry, 0, 0, $rw, $rh); imagedestroy($sh);
            imagecopyresampled($im, $cover, $cx, $cy, 0, 0, $cw, $ch, imagesx($cover), imagesy($cover));
            imagerectangle($im, $cx, $cy, $cx + $cw - 1, $cy + $ch - 1, $t['light'] ? imagecolorallocatealpha($im, 0, 0, 0, 109) : imagecolorallocatealpha($im, 255, 255, 255, 109));
            $quote = '“' . $it['quote'] . '”'; $maxW = $W - 200;
            $yBook = $H - 210; $yAuthor = $it['author'] !== '' ? $H - 256 : $H - 216; $attrTop = $it['author'] !== '' ? $yAuthor : $yBook;
            $qt = $cy + $ch + 48; $mb = max(160, ($attrTop - 40) - $qt);
            $fs = 52; do { $lines = as_wrap($quote, $fs, $maxW); if (count($lines) * $fs * 1.32 <= $mb) break; $fs -= 3; } while ($fs > 28);
            $lh = $fs * 1.32; $y = $qt + ($mb - count($lines) * $lh) / 2 + $fs * .72;
            foreach ($lines as $ln) { as_text_c($im, $ln, $fs, 500, $tc, $W / 2, $y); $y += $lh; }
            if ($it['author'] !== '') as_text_c($im, mb_strtoupper($it['author']), 30, 600, $gc, $W / 2, $yAuthor, 4);
            if ($book !== '') as_text_c($im, as_trunc($book, 28, 500, $maxW), 28, 500, $mc, $W / 2, $yBook);
        } elseif ($d['k'] === 'cover') {
            $quote = '“' . $it['quote'] . '”'; $maxW = $W - 200;
            $fs = 76; do { $lines = as_wrap($quote, $fs, $maxW); if (count($lines) * $fs * 1.32 <= 760) break; $fs -= 3; } while ($fs > 34);
            $lh = $fs * 1.32; $y = $H / 2 - (count($lines) * $lh) / 2 + $fs * .7 - 24;
            foreach ($lines as $ln) { as_text_c($im, $ln, $fs, 500, $tc, $W / 2, $y); $y += $lh; }
            $y += 30;
            if ($it['author'] !== '') { as_text_c($im, mb_strtoupper($it['author']), 30, 600, $gc, $W / 2, $y, 4); $y += 44; }
            if ($book !== '') as_text_c($im, as_trunc($book, 28, 500, $maxW), 28, 500, $mc, $W / 2, $y);
        } elseif ($d['k'] === 'point') {
            $maxW = $W - 220; $fs = 58;
            do { $lines = as_wrap($d['text'], $fs, $maxW); if (count($lines) * $fs * 1.4 <= 800) break; $fs -= 3; } while ($fs > 30);
            $lh = $fs * 1.4; $y = ($H - count($lines) * $lh) / 2 + $fs * .72;
            foreach ($lines as $ln) { as_text_c($im, $ln, $fs, 500, $tc, $W / 2, $y); $y += $lh; }
            $f = $book . ($it['author'] !== '' ? ' · ' . $it['author'] : ''); $fw = $W - 260;
            $fl = as_wrap($f, 25, $fw); $two = array_slice($fl, 0, 2); if (count($fl) > 2) { $l = $two[1]; while (as_tw($l . '…', 25) > $fw && mb_strlen($l) > 4) $l = mb_substr($l, 0, -1); $two[1] = $l . '…'; }
            $fy = ($H - 186) - (count($two) - 1) * 34;
            foreach ($two as $ln) { as_text_c($im, $ln, 25, 500, $mc, $W / 2, $fy); $fy += 34; }
        } else {
            $cy = $H * .37;
            as_text_c($im, 'READ THE FULL SUMMARY', 26, 'sans', $gc, $W / 2, $cy, 5); $cy += 96;
            as_text_c($im, 'thetelos.org', 66, 600, $tc, $W / 2, $cy); $cy += 76;
            if ($book !== '') as_text_c($im, as_trunc($book, 30, 500, $W - 240), 30, 500, $mc, $W / 2, $cy); $cy += 56;
            as_text_c($im, '@thetelos', 24, 'sans', $mc, $W / 2, $cy, 1);
        }
        $icon = @imagecreatefrompng(as_panel_dir() . '/assets/social/img-social-icon-' . ($t['light'] ? 'goldlight' : 'gold') . '.png');
        if ($icon) { imagecopyresampled($im, $icon, (int) (($W - 60) / 2), $H - 132, 0, 0, 60, 60, imagesx($icon), imagesy($icon)); imagedestroy($icon); }
        $f = as_save_jpg($im, $it['pid'], 's' . ($n + 1));
        if (!$f) { if ($cover) imagedestroy($cover); return null; }
        $out[] = $f;
    }
    if ($cover) imagedestroy($cover);
    return $out;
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
            $f = ['media' => new CURLFile($img_path, 'image/jpeg', 'card.jpg')];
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
    return $d + ['graph_ver' => 'v27.0', 'page_id' => '', 'ig_user_id' => ''];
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


/* Karosel gönderimi: Instagram (CAROUSEL kapsayıcı) ve Facebook (çoklu fotoğraf). */
function as_ig_wait($id, $m) {
    for ($i = 0; $i < 12; $i++) {
        $r = as_http('https://graph.facebook.com/' . $m['graph_ver'] . "/$id?fields=status_code&access_token=" . rawurlencode($m['page_token']));
        $st = $r[1]['status_code'] ?? '';
        if ($st === 'FINISHED') return true;
        if ($st === 'ERROR') return false;
        sleep(3);
    }
    return true;
}
function as_post_instagram_carousel($text, array $urls) {
    $m = as_meta(); if (!$m || !$m['ig_user_id']) return ['ok' => false, 'error' => 'Instagram hesabı bağlanmamış'];
    $kids = [];
    foreach (array_slice($urls, 0, 10) as $u) {
        [$c, $j, $raw] = as_graph($m['ig_user_id'] . '/media', ['image_url' => $u, 'is_carousel_item' => 'true'], $m);
        if (empty($j['id'])) return ['ok' => false, 'error' => 'Instagram slayt HTTP ' . $c . ': ' . mb_substr($j['error']['message'] ?? $raw, 0, 200)];
        $kids[] = $j['id'];
    }
    foreach ($kids as $k) if (!as_ig_wait($k, $m)) return ['ok' => false, 'error' => 'Instagram slayt görselini işleyemedi'];
    [$c, $j, $raw] = as_graph($m['ig_user_id'] . '/media', ['media_type' => 'CAROUSEL', 'children' => implode(',', $kids), 'caption' => $text], $m);
    if (empty($j['id'])) return ['ok' => false, 'error' => 'Instagram karosel HTTP ' . $c . ': ' . mb_substr($j['error']['message'] ?? $raw, 0, 200)];
    as_ig_wait($j['id'], $m);
    [$c, $j2, $raw] = as_graph($m['ig_user_id'] . '/media_publish', ['creation_id' => $j['id']], $m);
    if (!empty($j2['id'])) return ['ok' => true, 'remote' => 'instagram:' . $j2['id']];
    return ['ok' => false, 'error' => 'Instagram (yayın) HTTP ' . $c . ': ' . mb_substr($j2['error']['message'] ?? $raw, 0, 200)];
}
function as_post_facebook_carousel($text, array $urls) {
    $m = as_meta(); if (!$m || !$m['page_id']) return ['ok' => false, 'error' => 'Facebook sayfa anahtarı girilmemiş'];
    $p = ['message' => $text];
    foreach (array_values(array_slice($urls, 0, 10)) as $i => $u) {
        [$c, $j, $raw] = as_graph($m['page_id'] . '/photos', ['url' => $u, 'published' => 'false'], $m);
        if (empty($j['id'])) return ['ok' => false, 'error' => 'Facebook fotoğraf HTTP ' . $c . ': ' . mb_substr($j['error']['message'] ?? $raw, 0, 200)];
        $p["attached_media[$i]"] = json_encode(['media_fbid' => $j['id']]);
    }
    [$c, $j, $raw] = as_graph($m['page_id'] . '/feed', $p, $m);
    if (!empty($j['id'])) return ['ok' => true, 'remote' => 'https://www.facebook.com/' . $j['id']];
    return ['ok' => false, 'error' => 'Facebook HTTP ' . $c . ': ' . mb_substr($j['error']['message'] ?? $raw, 0, 200)];
}

/* ───────────── Tek slotu çalıştır ───────────── */
/** $force_draft=true: panelden "örnek üret" — her zaman taslak. Dönüş: log kaydı. */
function as_run_slot($platform, $slot_key = '', $force_draft = false, $force_live = false) {
    $cfg = as_cfg();
    $live = $force_live || (!$force_draft && $cfg['mode'] === 'live');
    $e = ['platform' => $platform, 'slot' => $slot_key, 'pid' => 0, 'kind' => 'article', 'status' => 'error'];
    try {
        $born = in_array($platform, ['facebook', 'x'], true) ? as_pick_birthday($platform) : null;
        $it = $born ? as_item($born['pid']) : null;
        $label = '';
        if ($it) {
            $e['kind'] = 'born';
            $y = $born['year'] !== '' ? ' (' . (strpos($born['year'], '-') === 0 ? substr($born['year'], 1) . ' BC' : $born['year']) . ')' : '';
            $pre = 'Born on this day: ' . $born['name'] . $y . ".\n\n";
            $it['caption'] = $pre . $it['caption'];
            $it['tweet'] = mb_strlen($pre . $it['tweet']) <= 280 ? $pre . $it['tweet'] : $it['tweet'];
            $label = 'Born on this day';
        } else {
            for ($i = 0; $i < 6 && !$it; $i++) {          // alıntı çıkmayan yazıyı atla, sıradakini dene
                $pid = as_pick_article($platform, $e['skip'] ?? []);
                if (!$pid) break;
                $it = as_item($pid);
                if (!$it) $e['skip'][] = $pid;
            }
            unset($e['skip']);
            if (!$it) { $e['status'] = 'skipped'; $e['error'] = 'uygun yazı yok (hepsi son 30 günde paylaşılmış ya da alıntı çıkmadı)'; as_log_add($e); return $e; }
        }
        $e['pid'] = $it['pid']; $e['url'] = $it['url'];
        $e['text'] = $platform === 'x' ? $it['tweet'] : $it['caption'];
        // Biçim: içeriğe göre KAROSEL ya da TEK KART (X her zaman tek kart — X en çok 4 görsel alır)
        $slides = null;
        if ($platform !== 'x' && as_wants_carousel($it['pid'])) {
            $pts = as_slide_points($it);
            if (count($pts) >= 3) $slides = as_carousel($it, $pts, $label);
        }
        if ($slides) {
            $e['format'] = 'carousel'; $e['img'] = $slides[0][1]; $e['imgs'] = array_map(fn($f) => $f[1], $slides);
        } else {
            $card = as_card($it, $label);
            if (!$card) { $e['error'] = 'görsel üretilemedi'; as_log_add($e); return $e; }
            $e['format'] = 'single'; $e['img'] = $card[1];
        }
        if (!$live) { $e['status'] = 'draft'; as_log_add($e); return $e; }
        if ($slides) $r = $platform === 'facebook' ? as_post_facebook_carousel($e['text'], $e['imgs']) : as_post_instagram_carousel($e['text'], $e['imgs']);
        else $r = $platform === 'x' ? as_post_x($e['text'], $card[0])
           : ($platform === 'facebook' ? as_post_facebook($e['text'], $card[1]) : as_post_instagram($e['text'], $card[1]));
        if (!empty($r['ok'])) {
            $e['status'] = 'posted'; $e['remote'] = $r['remote'] ?? '';
            if ($platform === 'x') {   // Sosyal sayfası da "paylaşıldı" görsün
                $sh = get_option('tls_social_shared', []); if (!is_array($sh)) $sh = [];
                $sh[(string) $it['pid']] = ['tweet_id' => basename((string) $e['remote']), 't' => time()];
                update_option('tls_social_shared', $sh, false);
            }
        } else $e['error'] = $r['error'] ?? 'bilinmeyen hata';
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
