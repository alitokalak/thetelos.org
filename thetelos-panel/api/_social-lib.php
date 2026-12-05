<?php
/**
 * _social-lib.php — Sosyal içerik paylaşılan yardımcıları (yazar portresi).
 * Tek başına endpoint DEĞİLDİR; yalnızca fonksiyon tanımlar.
 * Gereksinim: tls_wd_http (_wikidata-authors.php) + get_option (wp-load).
 */
if (!function_exists('sg_commons_thumb')) {
    /* Commons dosya adı → görsel URL. Special:FilePath doğru thumb'a yönlendirir. */
    function sg_commons_thumb($file, $w = 800) {
        $fn = str_replace(' ', '_', (string) $file);
        if (preg_match('/\.(pdf|tif|tiff)$/i', $fn)) return '';
        return 'https://commons.wikimedia.org/wiki/Special:FilePath/' . rawurlencode($fn) . '?width=' . (int) $w;
    }

    /* Yazarın Wikidata portresi (P18). $debug=true → [url,qid,file] döndürür. */
    function sg_author_image($name, $debug = false) {
        $name = trim((string) $name);
        $blank = $debug ? ['url' => '', 'qid' => '', 'file' => ''] : '';
        if ($name === '' || !function_exists('tls_wd_http')) return $blank;

        $cache = function_exists('get_option') ? get_option('tls_author_img2', []) : [];
        if (!is_array($cache)) $cache = [];
        $key = mb_strtolower($name);
        if (!$debug && array_key_exists($key, $cache)) return $cache[$key];

        $qid = ''; $file = ''; $img = '';
        $s = json_decode(tls_wd_http('https://www.wikidata.org/w/api.php?action=wbsearchentities&format=json&language=en&type=item&limit=1&search=' . rawurlencode($name)), true);
        $qid = $s['search'][0]['id'] ?? '';
        if ($qid) {
            $c = json_decode(tls_wd_http('https://www.wikidata.org/w/api.php?action=wbgetclaims&format=json&property=P18&entity=' . $qid), true);
            $file = $c['claims']['P18'][0]['mainsnak']['datavalue']['value'] ?? '';
            if ($file) $img = sg_commons_thumb($file, 800);
        }
        if (function_exists('update_option')) { $cache[$key] = $img; update_option('tls_author_img2', $cache, false); }
        return $debug ? ['url' => $img, 'qid' => $qid, 'file' => $file] : $img;
    }
}

/* ── Sosyal sayfası ve otomatik paylaşımın ORTAK içerik kuralları (social-generate.php'den taşındı) ── */
if (!function_exists('sg_tag')) {
/* Adı/konu adını hashtag'e çevir: aksan sadeleş, yalnız harf/rakam, küçük harf. */
function sg_tag($s) {
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $s); if ($t !== false && $t !== '') $s = $t;
    $s = preg_replace('/[^a-z0-9]/', '', strtolower($s));
    return $s !== '' ? '#' . $s : '';
}
}

if (!function_exists('sg_hashtags')) {
/* İLGİLİ etiketler, TAM 5 adet: yazar + konu(kategori) + güçlü jenerikler + #thetelos.
   (Platform 5'ten fazlasına izin vermiyor; alakasız sabit etiket yığını yerine
   posta özgü, ilgili etiketler.) */
function sg_hashtags($author, $catname) {
    $tags = [];
    $a = sg_tag($author);  if (strlen($a) > 3) $tags[] = $a;              // #yazaradi
    $c = sg_tag($catname); if ($c !== '' && !in_array($c, $tags, true)) $tags[] = $c;  // #konu
    foreach (['#books', '#booksummary', '#literature', '#reading', '#philosophy'] as $g) {
        if (count($tags) >= 4) break;                                     // 4 + marka = 5
        if (!in_array($g, $tags, true)) $tags[] = $g;
    }
    $tags = array_slice($tags, 0, 4);
    $tags[] = '#thetelos';                                                // marka her zaman
    return implode(' ', $tags);
}
}

if (!function_exists('sg_pick_quote')) {
/* ── Yazıdan paylaşılabilir bir ALINTI çıkar ──────────────────────────────
   Öncelik: gövdedeki <blockquote> (proto'nun eklediği GERÇEK birebir alıntı).
   Yoksa: özetten güçlü, kendi başına duran bir cümle (40–200 karakter). */
function sg_pick_quote($html) {
    $html = (string) $html;
    // 1) Gerçek pull-quote (blockquote)
    if (preg_match('#<blockquote[^>]*>(.*?)</blockquote>#is', $html, $m)) {
        $q = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $q = trim($q, " \t\n\r\0\x0B\"“”‘’");
        if (mb_strlen($q) >= 30 && mb_strlen($q) <= 240) return ['text' => $q, 'kind' => 'quote'];
    }
    // 2) Özetten iyi bir cümle
    $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $text = preg_replace('/\s+/u', ' ', $text);
    $sentences = preg_split('/(?<=[.!?])\s+/u', $text);
    $best = '';
    foreach ((array) $sentences as $s) {
        $s = trim($s);
        $len = mb_strlen($s);
        if ($len < 50 || $len > 200) continue;
        if (preg_match('/^(##|the following|this summary|in this|here )/i', $s)) continue;
        if (strpos($s, 'http') !== false) continue;
        $best = $s; break;   // ilk uygun cümle yeterince iyi
    }
    if ($best === '') return ['text' => '', 'kind' => 'none'];
    return ['text' => $best, 'kind' => 'insight'];   // özet cümlesi (yazara ATFEDİLMEZ)
}
}
