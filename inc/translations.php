<?php
/**
 * translations.php — Çoklu dil (9.12.2026).
 *
 * Adres: thetelos.org/{dil}/{yazı-adı}/  (tr, es, de, fr, pt). İngilizce asıl adres değişmez.
 * TALEP OLDUKÇA ÇEVİRİ: bir yazı bir dilde ilk kez açıldığında sayfa İngilizce metni + "çevriliyor" notunu
 * gösterir; tarayıcıdaki küçük betik çeviriyi başlatır (DeepSeek, doğal çeviri, HTML korunur, bölümler
 * paralel). Çeviri yazının meta'sına kaydedilir (_tls_tr_{dil}); sonraki okurlar anında görür, bir daha
 * ücret yok. Yazı değişirse (içerik özeti farklı) çeviri yenilenir.
 * KORUMALAR: botlar çeviri başlatamaz; günde en çok TLS_TR_DAILY_CAP yeni çeviri; aynı yazı-dil için kilit.
 * SEO: çeviri sayfaları şimdilik noindex (Google'ın "ölçekli içerik" cezası sürerken yeni AI sayfası açılmaz).
 * Tarayıcı dili: İngilizce yazıda okurun tarayıcı dili listedeyse (ve okur İngilizceyi seçmediyse) o dile gider.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

const TLS_LANGS = [
    'tr' => [ 'Türkçe',    'Turkish',    'Bu yazı Türkçeye çevriliyor…',     'Türkçe oku' ],
    'es' => [ 'Español',   'Spanish',    'Traduciendo este artículo…',      'Leer en español' ],
    'de' => [ 'Deutsch',   'German',     'Dieser Artikel wird übersetzt…',  'Auf Deutsch lesen' ],
    'fr' => [ 'Français',  'French',     'Traduction de cet article…',      'Lire en français' ],
    'pt' => [ 'Português', 'Portuguese', 'Traduzindo este artigo…',         'Ler em português' ],
    'zh' => [ '中文',      'Simplified Chinese', '正在翻译本文…',            '阅读中文版' ],
    'ru' => [ 'Русский',   'Russian',    'Статья переводится…',             'Читать на русском' ],
    'ja' => [ '日本語',    'Japanese',   'この記事を翻訳しています…',          '日本語で読む' ],
    'ar' => [ 'العربية',   'Arabic',     'جارٍ ترجمة هذه المقالة…',          'اقرأ بالعربية' ],
];
const TLS_TR_DAILY_CAP = 30; // 19.12: 120→30 (kullanıcı kararı, bot maliyeti)

/* 19.12.2026 YÜK KORUMASI: dil adresleri (her yazı × 9 dil) botlar için kapalı. Bot UA ile /{dil}/... gelirse
   sayfa hiç kurulmadan 403 döner (çeviri sayfaları zaten noindex; taramaları yalnız sunucuyu yoruyordu). */
if ( preg_match( '#^/(' . implode( '|', array_keys( TLS_LANGS ) ) . ')(/|$)#', (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) )
     && preg_match( '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|semrush|ahrefs|petal|bytespider|gptbot|claudebot|ccbot|amazonbot|applebot|yandex|baidu|dataforseo|mj12|dotbot|python|curl|wget|httpclient|headless/i', (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) ) {
    status_header( 403 ); header( 'X-Robots-Tag: noindex' ); header( 'Cache-Control: public, max-age=86400' ); exit( 'Forbidden' );
}
/* robots.txt (kökteki fiziksel dosya) → dil adresleri taranmasın. Bir kez eklenir. */
add_action( 'init', function () {
    if ( get_option( 'tls_robots_lang' ) === '1' ) return;
    $f = ABSPATH . 'robots.txt';
    if ( is_file( $f ) && is_writable( $f ) ) {
        $t = (string) file_get_contents( $f );
        if ( strpos( $t, 'Disallow: /tr/' ) === false ) {
            $add = ''; foreach ( array_keys( TLS_LANGS ) as $l ) $add .= "Disallow: /$l/\n";
            $t = preg_replace( '/(User-agent: \*\R)/', '$1' . $add, $t, 1 );
            file_put_contents( $f, $t );
        }
    }
    update_option( 'tls_robots_lang', '1', true );
} );   // günde en fazla yeni çeviri (maliyet emniyeti)

/* ── Adresler: /tr/yazi-adi/ ── */
add_action( 'init', function () {
    add_rewrite_rule( '^(' . implode( '|', array_keys( TLS_LANGS ) ) . ')/([^/]+)/?$', 'index.php?name=$matches[2]&tls_lang=$matches[1]', 'top' );
    // 17.12.2026: /es/ tek başına → o dilde ana sayfa (önceden WordPress "es" ile başlayan bir yazıya yönlendiriyordu)
    add_rewrite_rule( '^(' . implode( '|', array_keys( TLS_LANGS ) ) . ')/?$', 'index.php?tls_lang=$matches[1]', 'top' );
    if ( get_option( 'tls_lang_rw' ) !== 'v3' ) { flush_rewrite_rules( false ); update_option( 'tls_lang_rw', 'v3' ); }
} );
add_filter( 'query_vars', function ( $v ) { $v[] = 'tls_lang'; return $v; } );
add_filter( 'redirect_canonical', function ( $r ) { return get_query_var( 'tls_lang' ) ? false : $r; } );

function tls_cur_lang() {
    $l = (string) get_query_var( 'tls_lang' );
    return ( isset( TLS_LANGS[ $l ] ) && is_singular( 'post' ) ) ? $l : '';
}
/** /es/ gibi dil ana sayfası mı? (dil kodu ya da '') */
function tls_home_lang() {
    $l = (string) get_query_var( 'tls_lang' );
    return ( isset( TLS_LANGS[ $l ] ) && ! is_singular() ) ? $l : '';
}
/* Dil sayfasında (/es/ veya /es/yazi/) sayfadaki yazı linkleri de aynı dilde kalır. */
add_filter( 'post_link', function ( $url, $post ) {
    if ( ! empty( $GLOBALS['tls_no_lang_link'] ) || is_admin() || wp_doing_ajax() || ! did_action( 'wp' ) || ( $post->post_type ?? '' ) !== 'post' ) return $url;
    $l = tls_cur_lang() ?: tls_home_lang();
    return $l ? home_url( '/' . $l . '/' . $post->post_name . '/' ) : $url;
}, 20, 2 );
function tls_lang_url( $pid, $lang ) {
    if ( $lang === '' || $lang === 'en' ) { $GLOBALS['tls_no_lang_link'] = 1; $u = get_permalink( $pid ); unset( $GLOBALS['tls_no_lang_link'] ); return $u; }
    return home_url( '/' . $lang . '/' . get_post_field( 'post_name', $pid ) . '/' );
}
function tls_tr_src( $pid ) { return md5( (string) get_post_field( 'post_content', $pid ) . '|' . get_post_field( 'post_title', $pid ) ); }
function tls_tr_get( $pid, $lang ) {
    $t = get_post_meta( $pid, '_tls_tr_' . $lang, true );
    if ( ! is_array( $t ) || empty( $t['content'] ) || ( $t['src'] ?? '' ) !== tls_tr_src( $pid ) ) return null;
    // Kayıtlı eski çevirilerde de bozuk başlık/özet gösterilmez → özgün başlık (25.12.2026).
    $orig = html_entity_decode( (string) get_post_field( 'post_title', $pid ), ENT_QUOTES, 'UTF-8' );
    if ( tls_tr_is_note( (string) ( $t['title'] ?? '' ), $orig ) ) $t['title'] = $orig;
    if ( tls_tr_is_note( (string) ( $t['excerpt'] ?? '' ), (string) get_post_field( 'post_excerpt', $pid ), 400 ) ) $t['excerpt'] = '';
    return $t;
}
/** Çeviri yerine modelin kendi notu mu? ("The provided text is a book description…" başlık olmuştu, 25.12.2026) */
function tls_tr_is_note( $txt, $orig, $extra = 30 ) {
    $txt = trim( $txt );
    if ( $txt === '' ) return false;
    if ( mb_strlen( $txt ) > mb_strlen( $orig ) * 2.2 + $extra ) return true;
    $re = '/\b(translations?|translated?|provided text|here(?:\'s| is| are)|you(?:\'ve| have)? provided|your (?:format|request)|book description|line [12]|i (?:can(?:not|\'t)?|need|don\'t|notice)|i\'(?:m|ll|d))\b/iu';
    $txt = str_replace( '’', "'", $txt ); $orig = str_replace( '’', "'", $orig );
    return preg_match( $re, $txt ) && ! preg_match( $re, $orig );
}

/* ── Çeviri sayfasında: başlık, içerik, özet, dil, noindex ── */
add_filter( 'the_title', function ( $title, $id = 0 ) {
    $l = tls_cur_lang();
    if ( ! $l || (int) $id !== (int) get_queried_object_id() ) return $title;
    $t = tls_tr_get( $id, $l );
    return $t && ! empty( $t['title'] ) ? esc_html( $t['title'] ) : $title;
}, 10, 2 );
add_filter( 'document_title_parts', function ( $p ) {
    $l = tls_cur_lang(); if ( ! $l ) return $p;
    $t = tls_tr_get( get_queried_object_id(), $l );
    if ( $t && ! empty( $t['title'] ) ) $p['title'] = $t['title'];
    return $p;
} );
add_filter( 'the_content', function ( $c ) {
    $l = tls_cur_lang();
    if ( ! $l || ! in_the_loop() || get_the_ID() !== get_queried_object_id() ) return $c;
    $t = tls_tr_get( get_the_ID(), $l );
    if ( $t ) return $l === 'ar' ? '<div dir="rtl" lang="ar" style="text-align:right">' . $t['content'] . '</div>' : $t['content'];
    // Henüz çeviri yok → İngilizce metin + "çevriliyor" notu (betik çeviriyi başlatır).
    // 21.12.2026: ÖNBELLEĞE ALINIR (1 saat; nonce 12 sa geçerli). Önceden önbelleksizdi → tarayıcı kılıklı botlar
    // her yazı × 9 dil sayfasını PHP'ye render ettirip CPU'yu %97'ye çıkarıyordu. Çeviri bitince adres zaten temizleniyor.
    do_action( 'litespeed_control_set_ttl', 3600 );
    $note = '<div class="tls-tr-wait" data-pid="' . (int) get_the_ID() . '" data-lang="' . esc_attr( $l ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'tls_tr' ) ) . '" data-btn="' . esc_attr( TLS_LANGS[ $l ][3] ) . '">'
          . '<span class="tls-tr-spin"></span> ' . esc_html( TLS_LANGS[ $l ][2] ) . ' <small>(~1 min)</small></div>';
    return $note . $c;
}, 1 );
add_filter( 'get_the_excerpt', function ( $e, $post = null ) {
    $l = tls_cur_lang(); if ( ! $l || ! $post || (int) $post->ID !== (int) get_queried_object_id() ) return $e;
    $t = tls_tr_get( $post->ID, $l );
    return $t && ! empty( $t['excerpt'] ) ? $t['excerpt'] : $e;
}, 20, 2 );
add_filter( 'language_attributes', function ( $out ) {
    $l = tls_cur_lang(); return $l ? preg_replace( '/lang="[^"]*"/', 'lang="' . $l . '"', $out ) : $out;
} );
add_action( 'wp_head', function () {
    if ( tls_cur_lang() || tls_home_lang() ) echo '<meta name="robots" content="noindex, follow">' . "\n";
}, 1 );
add_filter( 'wpseo_robots', function ( $r ) { return ( tls_cur_lang() || tls_home_lang() ) ? 'noindex, follow' : $r; } );          // Yoast
add_filter( 'wpseo_canonical', function ( $c ) { return tls_cur_lang() ? false : $c; } );

/* ── Dil çubuğu (yazının başında) + tarayıcı diline göre yönlendirme ── */
add_filter( 'the_content', function ( $c ) {
    if ( ! is_singular( 'post' ) || ! in_the_loop() || get_the_ID() !== get_queried_object_id() ) return $c;
    $pid = get_the_ID(); $cur = tls_cur_lang() ?: 'en';
    $items = [ 'en' => 'English' ] + array_map( fn( $v ) => $v[0], TLS_LANGS );
    $links = [];
    foreach ( $items as $code => $name ) {
        $links[] = $code === $cur ? '<b>' . esc_html( $name ) . '</b>'
            : '<a href="' . esc_url( tls_lang_url( $pid, $code ) ) . '" rel="nofollow" data-tls-lang="' . $code . '">' . esc_html( $name ) . '</a>';
    }
    return '<div class="tls-lang-bar"><span aria-hidden="true">🌐</span> ' . implode( ' · ', $links ) . '</div>' . $c;
}, 2 );

add_action( 'wp_footer', function () {
    if ( ! is_singular( 'post' ) ) return;
    $pid = get_queried_object_id(); $cur = tls_cur_lang() ?: 'en';
    $urls = [ 'en' => tls_lang_url( $pid, 'en' ) ];
    foreach ( TLS_LANGS as $code => $v ) $urls[ $code ] = tls_lang_url( $pid, $code );
    ?>
<style>
.tls-lang-bar{font-family:var(--tls-sans);font-size:13px;color:#B4BCC8;margin:0 0 22px;padding:12px 18px;border:1px solid #E1E5EB;border-radius:12px;background:#fff;box-shadow:0 1px 3px rgba(16,34,64,.06)}
.tls-lang-bar a{color:#5B6675!important;text-decoration:none!important;border:0!important}.tls-lang-bar a:hover{color:#1B365D!important;text-decoration:underline!important;text-underline-offset:4px}.tls-lang-bar b{color:#1B365D}
.tls-tr-wait{font-family:var(--tls-sans);font-size:14px;margin:0 0 22px;padding:12px 16px;border-radius:8px;background:rgba(184,146,42,.1);color:#7a5f16}
.tls-tr-btn{font:inherit;font-weight:600;cursor:pointer;padding:6px 14px;border:1px solid #b8922a;border-radius:6px;background:#fff;color:#7a5f16}.tls-tr-btn:hover{background:#b8922a;color:#fff}
.tls-tr-spin{display:inline-block;width:12px;height:12px;border:2px solid #b8922a;border-right-color:transparent;border-radius:50%;animation:tlsspin .8s linear infinite;vertical-align:-1px}
@keyframes tlsspin{to{transform:rotate(360deg)}}
</style>
<script data-no-optimize="1" data-no-defer="1">
(function(){
  var cur=<?php echo wp_json_encode( $cur ); ?>, urls=<?php echo wp_json_encode( $urls ); ?>;
  // 19.12.2026 (kullanıcı kuralı): içerik dili ADRESLE aynı olmalı. Okur menüden bir dil seçtiyse tercih
  // saklanır; İngilizce adresle gelirse o dilin ADRESİNE yönlenir (/es/yazi/) — İngilizce adreste yabancı içerik gösterilmez.
  if (cur === 'en') {
    var pref = null; try{ pref = localStorage.getItem('tls_lang_pref'); }catch(e){}
    if (pref && pref !== 'en' && urls[pref] && !/bot|crawl|spider/i.test(navigator.userAgent)) { location.replace(urls[pref]); return; }
  }
  // Çeviri bekleniyor → başlat, bitince sayfayı yenile
  var w = document.querySelector('.tls-tr-wait');
  if (w) {
    var fd = new FormData(); fd.append('action','tls_translate'); fd.append('pid', w.dataset.pid); fd.append('lang', w.dataset.lang); fd.append('_n', w.dataset.nonce);
    var tries = 0, fail = function(){ w.innerHTML = 'Translation is not available right now. <a href="'+urls.en+'">Read in English</a>'; };
    // 16.12.2026: çeviri yalnız GERÇEK okur hareketinde başlar (kaydırma/dokunma/fare/tuş). JS çalıştıran
    // tarayıcı-kılıklı botlar sayfayı açıp günlük çeviri sınırını dolduruyordu.
    var go = function(){
      fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, {method:'POST', body:fd, credentials:'same-origin'})
        .then(function(r){ return r.json(); })
        .then(function(j){ if (j && j.success) { location.reload(); } else if (j && j.data === 'busy' && ++tries < 8) { setTimeout(go, 20000); } else { fail(); } })
        .catch(fail);
    };
    // 23.12.2026: yeni çeviri yalnız okur bu dili MENÜDEN seçmişse (tercih tarayıcıda saklı) kendiliğinden başlar.
    // Dil adresine doğrudan gelen (kayıtta hep bot: sahte Chrome sürümü, her seferinde başka IP) düğme görür;
    // basınca tercih saklanır ve çeviri başlar. Hazır çeviriler herkese eskisi gibi anında açılır.
    var pref = null; try{ pref = localStorage.getItem('tls_lang_pref'); }catch(e){}
    if (navigator.webdriver) { fail(); } else if (pref !== w.dataset.lang) {
      var wait = w.innerHTML;
      w.innerHTML = '<button type="button" class="tls-tr-btn">🌐 '+(w.dataset.btn||'Translate')+'</button> <small>(~1 min)</small> · <a href="'+urls.en+'">English</a>';
      w.querySelector('button').addEventListener('click', function(){
        try{ localStorage.setItem('tls_lang_pref', w.dataset.lang); }catch(e){}
        w.innerHTML = wait; go();
      });
    } else {
      var started = false, evs = ['scroll','touchstart','mousemove','keydown','click'];
      var kick = function(){ if (started) return; started = true; evs.forEach(function(e){ window.removeEventListener(e, kick, true); }); go(); };
      evs.forEach(function(e){ window.addEventListener(e, kick, {capture:true, passive:true}); });
    }
  }
})();
</script>
    <?php
}, 50 );

/* ── Çeviriyi üret (okurun tarayıcısından çağrılır) ── */
function tls_translate_ajax() {
    $pid = (int) ( $_POST['pid'] ?? 0 ); $lang = (string) ( $_POST['lang'] ?? '' );
    if ( ! isset( TLS_LANGS[ $lang ] ) || get_post_status( $pid ) !== 'publish' || get_post_type( $pid ) !== 'post' ) wp_send_json_error( 'bad' );
    if ( ! wp_verify_nonce( (string) ( $_POST['_n'] ?? '' ), 'tls_tr' ) ) wp_send_json_error( 'nonce' );
    $ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
    if ( $ua === '' || preg_match( '/bot|crawl|spider|slurp|headless|lighthouse|preview|facebookexternalhit|curl|wget|python|httpclient/i', $ua ) ) wp_send_json_error( 'bot' );
    if ( tls_tr_get( $pid, $lang ) ) wp_send_json_success( [ 'cached' => 1 ] );
    if ( function_exists( 'tls_is_placeholder_post' ) && tls_is_placeholder_post( $pid ) ) wp_send_json_error( 'placeholder' );

    $day = gmdate( 'Y-m-d' ); $cnt = get_option( 'tls_tr_daily', [] );
    if ( ! is_array( $cnt ) || ( $cnt['d'] ?? '' ) !== $day ) $cnt = [ 'd' => $day, 'n' => 0 ];
    if ( $cnt['n'] >= TLS_TR_DAILY_CAP ) wp_send_json_error( 'cap' );

    $lock = 'tls_tr_lock_' . $pid . '_' . $lang;
    // Sunucuyu kilitlememek için: bu yazı-dil zaten çevriliyorsa ya da aynı anda 2 çeviri sürüyorsa BEKLEMEDEN
    // "meşgul" dön (okurun tarayıcısı 20 sn sonra yeniden sorar). PHP işçisi uykuda tutulmaz.
    if ( get_transient( $lock ) ) wp_send_json_error( 'busy' );
    $act = get_option( 'tls_tr_active', [] ); if ( ! is_array( $act ) ) $act = [];
    $act = array_filter( $act, fn( $t ) => $t > time() - 300 );
    if ( count( $act ) >= 2 ) wp_send_json_error( 'busy' );
    $act[ $pid . '_' . $lang ] = time(); update_option( 'tls_tr_active', $act, false );
    set_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );
    @set_time_limit( 300 ); @ignore_user_abort( true );

    $ok = tls_translate_post( $pid, $lang, $err );
    delete_transient( $lock );
    $act = get_option( 'tls_tr_active', [] ); if ( is_array( $act ) ) { unset( $act[ $pid . '_' . $lang ] ); update_option( 'tls_tr_active', $act, false ); }
    if ( ! $ok ) { error_log( "tls_translate $pid/$lang: $err" ); wp_send_json_error( 'fail' ); }
    $cnt['n']++; update_option( 'tls_tr_daily', $cnt, false );
    $lg = get_option( 'tls_tr_log', [] ); if ( ! is_array( $lg ) ) $lg = [];
    $lg[] = [ 't' => time(), 'p' => $pid, 'l' => $lang, 'ua' => mb_substr( $ua, 0, 160 ), 'ip' => substr( md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ), 0, 8 ), 'ref' => mb_substr( (string) ( $_SERVER['HTTP_REFERER'] ?? '' ), 0, 160 ) ];
    update_option( 'tls_tr_log', array_slice( $lg, -500 ), false );
    do_action( 'litespeed_purge_url', tls_lang_url( $pid, $lang ) );
    wp_send_json_success( [ 'new' => 1 ] );
}
add_action( 'wp_ajax_tls_translate', 'tls_translate_ajax' );
add_action( 'wp_ajax_nopriv_tls_translate', 'tls_translate_ajax' );

/** Yazıyı çevirip kaydeder. Bölümler (h2) paralel çevrilir; HTML etiketleri korunur. */
function tls_translate_post( $pid, $lang, &$err = '' ) {
    $panel = ABSPATH . 'thetelos-panel/';
    if ( ! is_file( $panel . 'config.php' ) ) { $err = 'panel yok'; return false; }
    require_once $panel . 'config.php';
    require_once $panel . 'api/_proto.php';
    if ( ! function_exists( 'proto_deepseek_multi' ) ) { $err = 'deepseek yok'; return false; }
    $L = TLS_LANGS[ $lang ][1];

    $html = (string) get_post_field( 'post_content', $pid );
    // Bölümlere ayır (h2 sınırlarından), her parça ~9.000 karakteri geçmesin
    $parts = preg_split( '/(?=<h2[\s>])/i', $html );
    $chunks = []; $buf = '';
    foreach ( $parts as $p ) {
        if ( $buf !== '' && mb_strlen( $buf ) + mb_strlen( $p ) > 9000 ) { $chunks[] = $buf; $buf = ''; }
        $buf .= $p;
    }
    if ( trim( $buf ) !== '' ) $chunks[] = $buf;
    if ( ! $chunks ) { $err = 'boş içerik'; return false; }

    $rules = "Rules: keep every HTML tag, attribute and Gutenberg comment exactly as it is and translate only the visible text; "
           . "keep the meaning precise and the tone of a serious, readable book summary; keep personal names; for book titles use the "
           . "established $L title if one is widely known, otherwise keep the original title; do not add, omit, shorten or comment on anything; "
           . "output ONLY the translated content, no explanations, no code fences.";
    $prompts = [];
    foreach ( $chunks as $i => $c ) $prompts[ 'c' . $i ] = "Translate the following part of an English book summary into natural, fluent $L for an educated reader.\n$rules\n\n$c";
    [ $book, $author ] = array_pad( preg_split( '/\s[–—-]\s(?=[^–—-]+$)/u', html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ), 2 ), 2, '' );
    $excerpt = trim( wp_strip_all_tags( (string) get_post_field( 'post_excerpt', $pid ) ) );
    $prompts['meta'] = "Translate a book title" . ( $excerpt ? ' and its one-sentence description' : '' ) . " into natural $L. For the title use the established $L title if widely known, "
        . "otherwise keep it unchanged. The title may be short or a single word; that is normal. Never comment, explain or ask. "
        . "Answer only in this form: <t>title</t>" . ( $excerpt ? '<d>description</d>' : '' ) . "\n\nTitle: " . $book . ( $excerpt ? "\nDescription: " . $excerpt : '' );

    $res = tls_tr_multi( $prompts, 8000, 6 );
    $out = '';
    foreach ( $chunks as $i => $c ) {
        $t = trim( (string) ( $res[ 'c' . $i ] ?? '' ) );
        $t = preg_replace( '/^```(?:html)?\s*|\s*```$/i', '', $t );
        $src_len = mb_strlen( wp_strip_all_tags( $c ) );
        $min = in_array( $lang, [ 'zh', 'ja' ], true ) ? 0.15 : 0.5;   // Çince/Japonca karakter sayısı çok daha az
        if ( $t === '' || mb_strlen( wp_strip_all_tags( $t ) ) < $src_len * $min ) { $err = "parça $i eksik"; return false; }
        $out .= $t . "\n";
    }
    // Yalnız etiketlerin içi alınır; model not yazarsa özgün başlık kalır.
    $mt = (string) ( $res['meta'] ?? '' );
    $tbook = preg_match( '~<t>(.*?)</t>~su', $mt, $m ) ? trim( wp_strip_all_tags( $m[1] ) ) : '';
    if ( $tbook === '' || tls_tr_is_note( $tbook, $book ) ) $tbook = $book;
    $tex = $excerpt && preg_match( '~<d>(.*?)</d>~su', $mt, $m ) ? trim( wp_strip_all_tags( $m[1] ) ) : '';
    if ( tls_tr_is_note( $tex, $excerpt, 400 ) ) $tex = '';
    update_post_meta( $pid, '_tls_tr_' . $lang, [
        'title' => $author !== '' ? $tbook . ' – ' . $author : $tbook, 'content' => $out, 'excerpt' => $tex,
        'src' => tls_tr_src( $pid ), 't' => time(),
    ] );
    return true;
}

/* ── Sağ üstte dil menüsü (🌐 English ⌄) ─────────────────────────────────
   Yazı sayfasında: seçilen dilin adresine gider (/tr/yazi/). Diğer sayfalarda (ana sayfa, kategori…):
   tercihi kaydeder; okur bir yazıya tıkladığında yazı o dilde açılır. (Ana sayfa/kategori arayüz
   metinlerinin çevirisi sonraki adım.) */
function tls_lang_flag( $c ) {
    $s = [
        'en' => '<rect width="20" height="20" fill="#012169"/><path d="M0 0L20 20M20 0L0 20" stroke="#fff" stroke-width="4"/><path d="M0 0L20 20M20 0L0 20" stroke="#C8102E" stroke-width="1.5"/><path d="M10 0V20M0 10H20" stroke="#fff" stroke-width="6"/><path d="M10 0V20M0 10H20" stroke="#C8102E" stroke-width="3.5"/>',
        'tr' => '<rect width="20" height="20" fill="#E30A17"/><circle cx="8.5" cy="10" r="4.6" fill="#fff"/><circle cx="9.7" cy="10" r="3.7" fill="#E30A17"/><path d="M13.2 10l2.6-.85-1.6 2.2V8.65l1.6 2.2z" fill="#fff"/>',
        'es' => '<rect width="20" height="20" fill="#AA151B"/><rect y="5" width="20" height="10" fill="#F1BF00"/>',
        'de' => '<rect width="20" height="7" fill="#000"/><rect y="7" width="20" height="6" fill="#DD0000"/><rect y="13" width="20" height="7" fill="#FFCE00"/>',
        'fr' => '<rect width="7" height="20" fill="#0055A4"/><rect x="7" width="6" height="20" fill="#fff"/><rect x="13" width="7" height="20" fill="#EF4135"/>',
        'pt' => '<rect width="8" height="20" fill="#046A38"/><rect x="8" width="12" height="20" fill="#DA291C"/><circle cx="8" cy="10" r="3" fill="#FFE900"/>',
        'zh' => '<rect width="20" height="20" fill="#DE2910"/><path d="M5 4.2l.9 2.7h2.8l-2.3 1.7.9 2.7L5 9.6 2.7 11.3l.9-2.7-2.3-1.7h2.8z" fill="#FFDE00"/>',
        'ru' => '<rect width="20" height="7" fill="#fff"/><rect y="7" width="20" height="6" fill="#0039A6"/><rect y="13" width="20" height="7" fill="#D52B1E"/>',
        'ja' => '<rect width="20" height="20" fill="#fff"/><circle cx="10" cy="10" r="4.6" fill="#BC002D"/>',
        'ar' => '<rect width="20" height="20" fill="#006C35"/><rect x="4" y="11.5" width="12" height="1.2" rx=".6" fill="#fff"/><path d="M6 8.5h8" stroke="#fff" stroke-width="1.4" stroke-linecap="round" stroke-dasharray="1.2 1.1"/>',
    ];
    return '<svg class="tls-flag" viewBox="0 0 20 20" width="18" height="18" aria-hidden="true"><clipPath id="tlsfc' . $c . '"><circle cx="10" cy="10" r="10"/></clipPath><g clip-path="url(#tlsfc' . $c . ')">' . ( $s[ $c ] ?? '' ) . '</g></svg>';
}
function tls_lang_switcher() {
    $cur = tls_cur_lang() ?: ( tls_home_lang() ?: 'en' );
    $names = [ 'en' => 'English' ] + array_map( fn( $v ) => $v[0], TLS_LANGS );
    $pid = is_singular( 'post' ) ? get_queried_object_id() : 0;
    echo '<details class="tls-langsw"><summary aria-label="Language"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.7 3.8 5.7 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-5.7-3.8-9S9.5 5.7 12 3z"/></svg>'
       . '<span class="tls-langsw-cur" data-tls-cur>' . esc_html( $names[ $cur ] ) . '</span><svg class="tls-langsw-chev" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></summary><div class="tls-langsw-menu">';
    foreach ( $names as $code => $name ) {
        $href = $pid ? tls_lang_url( $pid, $code ) : ( $code === 'en' ? home_url( '/' ) : home_url( '/' . $code . '/' ) );
        echo '<a href="' . esc_url( $href ) . '" rel="nofollow" data-tls-pick="' . $code . '"' . ( $code === $cur ? ' class="is-cur"' : '' ) . '>' . tls_lang_flag( $code ) . '<span>' . esc_html( $name ) . '</span></a>';
    }
    echo '</div></details>';
}
add_action( 'wp_footer', function () { ?>
<style>
.tls-langsw{position:relative;margin-right:4px}
.tls-langsw summary{list-style:none;display:flex;align-items:center;gap:6px;cursor:pointer;padding:7px 10px;border-radius:20px;font-family:var(--tls-sans);font-size:14px;font-weight:500;color:var(--tls-bg-dark);user-select:none}
.tls-langsw summary::-webkit-details-marker{display:none}
.tls-langsw summary:hover{background:rgba(0,0,0,.04)}
.tls-langsw-chev{color:var(--tls-muted);transition:transform .2s}.tls-langsw[open] .tls-langsw-chev{transform:rotate(180deg)}
.tls-langsw-menu{position:absolute;right:0;top:calc(100% + 10px);min-width:190px;max-height:70vh;overflow:auto;background:#fff;border-radius:12px;box-shadow:0 12px 36px rgba(0,0,0,.14);padding:6px 0;z-index:1000}
.tls-langsw-menu:before{content:'';position:absolute;top:-6px;right:28px;width:12px;height:12px;background:#fff;transform:rotate(45deg);box-shadow:-2px -2px 4px rgba(0,0,0,.04)}
.tls-langsw-menu a{display:flex;align-items:center;gap:12px;padding:9px 18px;font-family:var(--tls-sans);font-size:14px;font-weight:500;color:#555;text-decoration:none;border-bottom:1px solid #eee}
.tls-langsw-menu a:last-child{border-bottom:0}
.tls-langsw-menu a:hover{background:#faf8f3;color:var(--tls-bg-dark)}
.tls-langsw-menu a.is-cur{color:var(--tls-gold);font-weight:600}
.tls-flag{border-radius:50%;flex:0 0 auto;box-shadow:0 0 0 1px rgba(0,0,0,.08)}
@media(max-width:768px){.tls-langsw-cur{display:none}.tls-langsw summary{padding:7px 6px}}
</style>
<script data-no-optimize="1" data-no-defer="1">
(function(){
  var names={en:'English',tr:'Türkçe',es:'Español',de:'Deutsch',fr:'Français',pt:'Português',zh:'中文',ru:'Русский',ja:'日本語',ar:'العربية'};
  var sw=document.querySelector('.tls-langsw'); if(!sw) return;
  sw.querySelectorAll('[data-tls-pick]').forEach(function(a){ a.addEventListener('click', function(){
    var l=a.getAttribute('data-tls-pick'); try{ if(l==='en') localStorage.removeItem('tls_lang_pref'); else localStorage.setItem('tls_lang_pref', l); }catch(e){}
  }); });
  document.querySelectorAll('[data-tls-lang]').forEach(function(a){ a.addEventListener('click', function(){
    var l=a.getAttribute('data-tls-lang'); try{ if(l==='en') localStorage.removeItem('tls_lang_pref'); else localStorage.setItem('tls_lang_pref', l); }catch(e){}
  }); });
  document.addEventListener('click', function(e){ if(!sw.contains(e.target)) sw.removeAttribute('open'); });
})();
</script>
<?php }, 60 );

/* ── Arayüz / ana sayfa / kategori çevirisi (9.12.2026) ─────────────────────────
   Dil adresten gelir (/es/ = İspanyolca ana sayfa); yazı DIŞINDAKİ her sayfada görünen metinler
   (menü, başlıklar, özet cümleleri, düğmeler) tarayıcıda toplanır → admin-ajax tls_ui_tr → önce
   veritabanındaki kayıtlı çeviri, eksikler DeepSeek ile çevrilip kaydedilir (bir kez). Okurun
   tarayıcısı da saklar (anında). Yazı içeriği (.tls-article-content) burada çevrilmez (kendi sistemi var).
   Korumalar: bot yalnız kayıtlıyı alır, günde en çok 4000 yeni metin, dil başına kilit, toplam en çok
   2 eşzamanlı çeviri (tls_tr_active ortak), PHP'de bekleme yok (meşgulse istemci 15 sn sonra sorar). */
define( 'TLS_UI_DAILY_CAP', 8000 );   // 21.12: 4000 doluyordu; ~8000 metin ≈ 0,15$
function tls_ui_table() {
    global $wpdb; $t = $wpdb->prefix . 'tls_ui_tr';
    if ( get_option( 'tls_ui_tr_db' ) !== '1' ) {
        $wpdb->query( "CREATE TABLE IF NOT EXISTS $t (lang VARCHAR(8) NOT NULL, h CHAR(32) NOT NULL, txt MEDIUMTEXT NOT NULL, t INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (lang,h)) " . $wpdb->get_charset_collate() );
        update_option( 'tls_ui_tr_db', '1', true );
    }
    return $t;
}
function tls_ui_tr_ajax() {
    global $wpdb;
    $lang = (string) ( $_POST['lang'] ?? '' );
    if ( ! isset( TLS_LANGS[ $lang ] ) ) wp_send_json_error( 'bad' );
    $in = json_decode( wp_unslash( (string) ( $_POST['s'] ?? '' ) ), true );
    if ( ! is_array( $in ) ) wp_send_json_error( 'bad' );
    $in = array_slice( array_values( $in ), 0, 150 );
    $map = []; // md5 => kaynak
    foreach ( $in as $s ) { $s = trim( mb_substr( (string) $s, 0, 600 ) ); if ( $s !== '' ) $map[ md5( $s ) ] = $s; }
    if ( ! $map ) wp_send_json_success( [ 't' => [], 'busy' => 0 ] );
    $tb = tls_ui_table();
    $hs = array_keys( $map );
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT h, txt FROM $tb WHERE lang=%s AND h IN (" . implode( ',', array_fill( 0, count( $hs ), '%s' ) ) . ')', array_merge( [ $lang ], $hs ) ) );
    $out = [];
    foreach ( (array) $rows as $r ) $out[ $map[ $r->h ] ] = $r->txt;
    $miss = array_diff_key( $map, array_flip( array_map( fn( $r ) => $r->h, (array) $rows ) ) );
    if ( ! $miss ) wp_send_json_success( [ 't' => $out, 'busy' => 0 ] );
    // 21.12.2026: yeni metin çevirisi yalnız GERÇEK okur hareketinden sonra (h=1); öncesinde yalnız kayıtlı çeviriler.
    if ( empty( $_POST['h'] ) ) wp_send_json_success( [ 't' => $out, 'busy' => 0, 'c' => 1 ] );

    $ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
    if ( $ua === '' || preg_match( '/bot|crawl|spider|slurp|headless|lighthouse|preview|facebookexternalhit|curl|wget|python|httpclient/i', $ua ) ) wp_send_json_success( [ 't' => $out, 'busy' => 0 ] );
    $day = gmdate( 'Y-m-d' ); $cnt = get_option( 'tls_ui_tr_daily', [] );
    if ( ! is_array( $cnt ) || ( $cnt['d'] ?? '' ) !== $day ) $cnt = [ 'd' => $day, 'n' => 0 ];
    if ( $cnt['n'] >= TLS_UI_DAILY_CAP ) wp_send_json_success( [ 't' => $out, 'busy' => 0 ] );

    $lock = 'tls_ui_lock_' . $lang;
    if ( get_transient( $lock ) ) wp_send_json_success( [ 't' => $out, 'busy' => 1 ] );
    $act = get_option( 'tls_tr_active', [] ); if ( ! is_array( $act ) ) $act = [];
    $act = array_filter( $act, fn( $t ) => $t > time() - 300 );
    if ( count( $act ) >= 2 ) wp_send_json_success( [ 't' => $out, 'busy' => 1 ] );
    $key = 'ui_' . $lang; $act[ $key ] = time(); update_option( 'tls_tr_active', $act, false );
    set_transient( $lock, 1, 3 * MINUTE_IN_SECONDS );
    @set_time_limit( 150 ); @ignore_user_abort( true );

    $err = ''; $new = tls_ui_translate( $miss, $lang, $err );
    if ( $err !== '' ) error_log( 'tls_ui_tr ' . $lang . ': ' . $err );
    foreach ( $new as $h => $txt ) {
        $wpdb->replace( $tb, [ 'lang' => $lang, 'h' => $h, 'txt' => $txt, 't' => time() ], [ '%s', '%s', '%s', '%d' ] );
        $out[ $miss[ $h ] ] = $txt;
    }
    delete_transient( $lock );
    $act = get_option( 'tls_tr_active', [] ); if ( is_array( $act ) ) { unset( $act[ $key ] ); update_option( 'tls_tr_active', $act, false ); }
    $cnt['n'] += count( $new ); update_option( 'tls_ui_tr_daily', $cnt, false );
    wp_send_json_success( [ 't' => $out, 'busy' => 0, 'e' => $new ? '' : mb_substr( $err, 0, 200 ) ] );
}
add_action( 'wp_ajax_tls_ui_tr', 'tls_ui_tr_ajax' );
add_action( 'wp_ajax_nopriv_tls_ui_tr', 'tls_ui_tr_ajax' );

/** md5 => kaynak metinleri DeepSeek ile çevirir; md5 => çeviri döner (gelmeyenler atlanır). */
function tls_ui_translate( array $miss, $lang, &$err = '' ) {
    $panel = ABSPATH . 'thetelos-panel/';
    if ( ! is_file( $panel . 'config.php' ) ) { $err = 'nopanel'; return []; }
    require_once $panel . 'config.php';
    require_once $panel . 'api/_proto.php';
    if ( ! function_exists( 'proto_deepseek_multi' ) ) { $err = 'nofn'; return []; }
    $L = TLS_LANGS[ $lang ][1];
    $groups = array_chunk( $miss, 40, true ); $prompts = []; $idx = [];
    foreach ( $groups as $g => $grp ) {
        $obj = []; $i = 0;
        foreach ( $grp as $h => $s ) { $obj[ 's' . $i ] = $s; $idx[ $g ][ $i ] = $h; $i++; }
        $prompts[ 'g' . $g ] = "Translate the following text strings from the website of TheTelos (a book-summary site) from English into natural, fluent $L. "
            . "They are menu items, headings, book titles with author names, short descriptions and buttons. Keep personal names; for book titles use the "
            . "established $L title if one is widely known, otherwise keep the original; keep the brand name TheTelos, numbers and punctuation style; "
            . "if a string is not English (or is only a name), return it unchanged. Return ONLY a JSON object with the same keys and the translated strings as values, nothing else.\n\n"
            . wp_json_encode( $obj, JSON_UNESCAPED_UNICODE );
    }
    $res = tls_tr_multi( $prompts, 6000, 4 );
    $out = [];
    if ( ! array_filter( array_map( 'trim', array_map( 'strval', $res ) ) ) ) $err .= tls_ds_probe() . ' ';
    foreach ( $groups as $g => $grp ) {
        $t = trim( (string) ( $res[ 'g' . $g ] ?? '' ) );
        if ( preg_match( '/\{.*\}/s', $t, $m ) ) $t = $m[0];
        $j = json_decode( $t, true );
        if ( ! is_array( $j ) ) { $err .= 'g' . $g . ':' . mb_substr( $t, 0, 120 ) . ' '; continue; }
        if ( ! $out ) $err .= 'raw:' . mb_substr( $t, 0, 120 ) . ' ';
        foreach ( $idx[ $g ] as $i => $h ) {
            $v = isset( $j[ 's' . $i ] ) && is_string( $j[ 's' . $i ] ) ? trim( $j[ 's' . $i ] ) : '';
            if ( $v !== '' && mb_strlen( $v ) < mb_strlen( $miss[ $h ] ) * 4 + 40 ) $out[ $h ] = $v;
        }
    }
    return $out;
}

add_action( 'wp_footer', function () {
    $cur = tls_cur_lang() ?: tls_home_lang();
    $wait = [];
    foreach ( TLS_LANGS as $c => $v ) $wait[ $c ] = $v[2];
    ?>
<style>.tls-ui-toast{position:fixed;left:50%;bottom:18px;transform:translateX(-50%);z-index:99999;background:#1c1a17;color:#f3ead6;font-family:var(--tls-sans);font-size:13px;padding:9px 16px;border-radius:20px;box-shadow:0 6px 20px rgba(0,0,0,.25);display:flex;gap:8px;align-items:center}</style>
<script data-no-optimize="1" data-no-defer="1">
(function(){
  var single=document.body.classList.contains('single-post'), cur=<?php echo wp_json_encode( $cur ); ?>, lang=cur;
  // Ana sayfa İngilizce adresle açıldı ama okur menüden dil seçmişti → o dilin ana sayfa adresine git
  if(<?php echo ( ( is_front_page() || is_home() ) && ! tls_home_lang() && ! is_paged() ) ? 'true' : 'false'; ?>){
    var pf=null; try{ pf=localStorage.getItem('tls_lang_pref'); }catch(e){}
    if(pf&&pf!=='en'&&/^[a-z]{2}$/.test(pf)&&!/bot|crawl|spider/i.test(navigator.userAgent)){ location.replace(<?php echo wp_json_encode( home_url( '/' ) ); ?>+pf+'/'); return; }
  }
  if(!lang||lang==='en'||/bot|crawl|spider/i.test(navigator.userAgent)) return;
  if(single&&!cur) return; // İngilizce yazı: dil çubuğu/yönlendirme hallediyor
  var waitTxt=<?php echo wp_json_encode( $wait, JSON_UNESCAPED_UNICODE ); ?>[lang]||'…', ajax=<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
  document.documentElement.lang=lang;
  var KEY='tls_uitr_'+lang, cache={};
  try{ cache=JSON.parse(localStorage.getItem(KEY)||'{}')||{}; }catch(e){ cache={}; }
  function save(){ try{ var s=JSON.stringify(cache); if(s.length>1500000){ cache={}; s='{}'; } localStorage.setItem(KEY,s); }catch(e){} }
  var SKIP='script,style,noscript,code,pre,textarea,svg,.tls-langsw,.tls-article-content,.tls-lang-bar,.tls-tr-wait,.tls-ui-toast,[data-notr]';
  var LETTER=/[A-Za-zÀ-ɏ]{2}/;
  function collect(root){
    var items=[], w=document.createTreeWalker(root,NodeFilter.SHOW_TEXT,{acceptNode:function(n){
      var p=n.parentElement; if(!p||p.closest(SKIP)) return NodeFilter.FILTER_REJECT;
      var t=n.nodeValue.trim(); if(t.length<2||t.length>600||!LETTER.test(t)||/^(https?:|www\.)\S+$/.test(t)||/^\S+@\S+$/.test(t)) return NodeFilter.FILTER_REJECT;
      if(n._tlsDone===t) return NodeFilter.FILTER_REJECT;
      return NodeFilter.FILTER_ACCEPT; }});
    var n; while((n=w.nextNode())) items.push({n:n,s:n.nodeValue.trim()});
    (root.querySelectorAll?root:document).querySelectorAll('input[placeholder],textarea[placeholder]').forEach(function(el){
      if(el.closest(SKIP.replace('textarea,',''))) return; var t=(el.getAttribute('placeholder')||'').trim();
      if(t&&LETTER.test(t)&&el._tlsDone!==t) items.push({el:el,s:t}); });
    return items;
  }
  function apply(items){
    var miss=[];
    items.forEach(function(it){
      var tr=cache[it.s];
      if(tr===undefined){ if(!asked[it.s]&&miss.indexOf(it.s)<0) miss.push(it.s); return; }
      if(it.n){ var v=it.n.nodeValue, a=v.match(/^\s*/)[0], b=v.match(/\s*$/)[0]; it.n.nodeValue=a+tr+b; it.n._tlsDone=tr; }
      else { it.el.setAttribute('placeholder',tr); it.el._tlsDone=tr; }
    });
    return miss;
  }
  var toast=null, running=false, asked={}, human=false;
  ['scroll','touchstart','mousemove','keydown','click'].forEach(function(e){ window.addEventListener(e,function h(){ if(human) return; human=true; run(document.body,0); },{capture:true,passive:true,once:true}); });
  function showToast(on){
    if(on&&!toast){ toast=document.createElement('div'); toast.className='tls-ui-toast'; toast.innerHTML='<span class="tls-tr-spin" style="display:inline-block;width:11px;height:11px;border:2px solid #b8922a;border-right-color:transparent;border-radius:50%;animation:tlsspin .8s linear infinite"></span>'; toast.appendChild(document.createTextNode(waitTxt)); document.body.appendChild(toast); }
    if(!on&&toast){ toast.remove(); toast=null; }
  }
  function run(root, tries){
    var items=collect(root), miss=apply(items);
    if(!miss.length){ showToast(false); return; }
    if(running) return; running=true; showToast(true);
    var batch=miss.slice(0,150), fd=new FormData();
    fd.append('action','tls_ui_tr'); fd.append('lang',lang); fd.append('s',JSON.stringify(batch)); if(human&&!navigator.webdriver) fd.append('h','1');
    fetch(ajax,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){
      running=false;
      var d=j&&j.success?j.data:null; if(!d){ showToast(false); return; }
      var got=0; Object.keys(d.t||{}).forEach(function(k){ cache[k]=d.t[k]; got++; }); save();
      if(d.c){ apply(collect(document.body)); showToast(false); if(human) run(document.body,0); return; }   // yalnız kayıtlılar geldi; okur hareket edince eksikler çevrilir
      if(!d.busy) batch.forEach(function(s){ asked[s]=1; });
      apply(collect(document.body));
      if(d.busy){ if((tries||0)<6) setTimeout(function(){ run(document.body,(tries||0)+1); },15000); else showToast(false); }
      else if(got>0&&miss.length>batch.length) run(document.body,tries||0);
      else showToast(false);
    }).catch(function(){ running=false; showToast(false); });
  }
  run(document.body,0);
  var tm=null; new MutationObserver(function(ms){
    if(ms.some(function(m){ return m.addedNodes.length&&!(toast&&m.target===document.body&&[].indexOf.call(m.addedNodes,toast)>=0); })){ clearTimeout(tm); tm=setTimeout(function(){ run(document.body,0); },700); }
  }).observe(document.body,{childList:true,subtree:true});
})();
</script>
<?php }, 70 );

// Yeni çeviri betiği önbellekteki eski sayfalarda yok → bir kez tüm önbelleği temizle.
add_action( 'init', function () {
    if ( get_option( 'tls_ui_purged' ) === 'v10' ) return;
    update_option( 'tls_ui_purged', 'v10', true );
    do_action( 'litespeed_purge_all' );
}, 99 );

/** Teşhis: DeepSeek'e küçük bir istek atıp HTTP kodu + hata metnini döner (anahtar gösterilmez). */
function tls_ds_probe() {
    if ( ! defined( 'DEEPSEEK_KEY' ) || ! DEEPSEEK_KEY ) return 'probe:anahtar yok';
    $or = function_exists( 'tls_or_active' ) && tls_or_active() ? 'OR açık; ' : '';
    $ch = curl_init( defined( 'DEEPSEEK_API_URL' ) ? DEEPSEEK_API_URL : 'https://api.deepseek.com/chat/completions' );
    curl_setopt_array( $ch, [ CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => [ 'Content-Type: application/json', 'Authorization: Bearer ' . DEEPSEEK_KEY ],
        CURLOPT_POSTFIELDS => wp_json_encode( [ 'model' => ( defined( 'DEEPSEEK_MODEL' ) ? DEEPSEEK_MODEL : 'deepseek-chat' ), 'max_tokens' => 5, 'messages' => [ [ 'role' => 'user', 'content' => 'hi' ] ] ] ) ] );
    $b = (string) curl_exec( $ch ); $c = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ); $e = curl_error( $ch ); curl_close( $ch );
    return 'probe:' . $or . 'http ' . $c . ' ' . $e . ' ' . mb_substr( preg_replace( '/sk-[A-Za-z0-9]+/', 'sk-***', $b ), 0, 160 );
}

/* ── Çeviri motoru (15.12.2026): Claude Haiku 5.5 (anlık, düşünme KAPALI, paralel) ──
   Kullanıcı kararı: çeviri Haiku ile ($0.10/$0.50 /1M → yazı başına ~0,5 sent, 1.000 çeviri ≈ 5$).
   Beklemeli Batch kullanılmaz (okur sayfada bekliyor). Claude anahtarı yoksa / cevap boşsa DeepSeek'e düşer. */
function tls_tr_multi( array $prompts, $max_tokens, $conc = 6 ) {
    $panel = ABSPATH . 'thetelos-panel/';
    @require_once $panel . 'api/_anthropic.php';
    $out = function_exists( 'tls_anthropic_key' ) && tls_anthropic_key() !== '' ? tls_claude_multi( $prompts, $max_tokens, $conc ) : [];
    $miss = array_filter( $prompts, fn( $k ) => trim( (string) ( $out[ $k ] ?? '' ) ) === '', ARRAY_FILTER_USE_KEY );
    if ( $miss && function_exists( 'proto_deepseek_multi' ) ) $out = proto_deepseek_multi( $miss, $max_tokens, null, $conc ) + $out;
    return $out;
}
function tls_claude_multi( array $prompts, $max_tokens, $conc = 6 ) {
    $key = tls_anthropic_key(); $out = [];
    $model = 'claude-haiku-5-5';
    $mk = function ( $prompt ) use ( $model, $max_tokens ) {
        return wp_json_encode( [ 'model' => $model, 'max_tokens' => (int) $max_tokens, 'thinking' => [ 'type' => 'disabled' ],
            'messages' => [ [ 'role' => 'user', 'content' => (string) $prompt ] ] ] );
    };
    $mh = curl_multi_init(); $map = []; $keys = array_keys( $prompts ); $pos = 0; $n = count( $keys );
    $add = function ( $k ) use ( $mh, &$map, $mk, $prompts, $key ) {
        $ch = curl_init( 'https://api.anthropic.com/v1/messages' );
        curl_setopt_array( $ch, [ CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 12, CURLOPT_TIMEOUT => 180,
            CURLOPT_HTTPHEADER => [ 'content-type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01' ],
            CURLOPT_POSTFIELDS => $mk( $prompts[ $k ] ) ] );
        curl_multi_add_handle( $mh, $ch ); $map[ spl_object_id( $ch ) ] = [ $k, $ch ];
    };
    while ( $pos < $n && count( $map ) < $conc ) $add( $keys[ $pos++ ] );
    $deadline = time() + 200;
    do {
        if ( time() > $deadline ) break;
        curl_multi_exec( $mh, $running );
        while ( $info = curl_multi_info_read( $mh ) ) {
            $ch = $info['handle']; [ $k ] = $map[ spl_object_id( $ch ) ];
            $j = json_decode( (string) curl_multi_getcontent( $ch ), true ); $txt = '';
            foreach ( (array) ( $j['content'] ?? [] ) as $b ) if ( ( $b['type'] ?? '' ) === 'text' ) $txt .= $b['text'];
            if ( $txt === '' && isset( $j['error'] ) ) error_log( 'tls_claude_multi: ' . mb_substr( (string) ( $j['error']['message'] ?? '' ), 0, 200 ) );
            $out[ $k ] = trim( $txt );
            curl_multi_remove_handle( $mh, $ch ); curl_close( $ch ); unset( $map[ spl_object_id( $ch ) ] );
            if ( $pos < $n ) $add( $keys[ $pos++ ] );
        }
        if ( $running && curl_multi_select( $mh, 1.0 ) === -1 ) usleep( 100000 );
    } while ( $running || $map || $pos < $n );
    curl_multi_close( $mh );
    return $out;
}

/* Çeviri kaydı (yalnız yönetici): /wp-admin/admin-ajax.php?action=tls_tr_log */
add_action( 'wp_ajax_tls_tr_log', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'yetki yok' );
    header( 'Content-Type: text/plain; charset=utf-8' );
    $c = get_option( 'tls_tr_daily', [] );
    echo 'Bugün (UTC ' . ( $c['d'] ?? '-' ) . '): ' . (int) ( $c['n'] ?? 0 ) . ' / ' . TLS_TR_DAILY_CAP . " çeviri\n\n";
    foreach ( array_reverse( (array) get_option( 'tls_tr_log', [] ) ) as $r ) {
        echo wp_date( 'd.m H:i', $r['t'] ) . "  {$r['l']}  #{$r['p']}  ip:{$r['ip']}  " . get_the_title( $r['p'] ) . "\n    UA: {$r['ua']}\n    ref: {$r['ref']}\n";
    }
    exit;
} );

/* ── 22.12.2026 CPU KORUMASI: dil sayfaları yalnız gerçek okura tam açılır ──────────────────────
   Kayıt (tls_ajax_stats): saatte ~1.500 dil sayfası isteği, ~930 sn CPU — Chrome kılıklı botlar her yazı × 9 dili
   tek tek açıyordu (her adres farklı olduğu için önbellek de kurtarmıyor). Artık: okur sitede herhangi bir
   hareket yapınca (kaydırma/dokunma/fare/tuş) tarayıcıya `tls_h` çerezi yazılır. Bu çerez yoksa dil sayfası
   yerine ufak bir "yükleniyor" sayfası döner (WordPress sayfayı hiç kurmaz); okur hareket edince çerez yazılır ve
   sayfa yenilenip tam açılır. Gerçek okur farkı neredeyse hissetmez; botlar CPU harcatamaz. */
add_action( 'wp_head', function () { ?>
<script data-no-optimize="1" data-no-defer="1">(function(){if(/(^|; )tls_h=1/.test(document.cookie))return;var ev=['scroll','touchstart','mousemove','keydown','click'],f=function(){document.cookie='tls_h=1; path=/; max-age=31536000; SameSite=Lax';ev.forEach(function(e){window.removeEventListener(e,f,true);});};ev.forEach(function(e){window.addEventListener(e,f,{capture:true,passive:true});});})();</script>
<?php }, 0 );

add_action( 'template_redirect', function () {
    $l = tls_cur_lang() ?: tls_home_lang();
    if ( ! $l || ! empty( $_COOKIE['tls_h'] ) || is_user_logged_in() ) return;
    do_action( 'litespeed_control_set_nocache', 'tls human gate' );
    nocache_headers();
    header( 'X-Robots-Tag: noindex, nofollow' );
    $GLOBALS['tls_no_lang_link'] = 1; $en = is_singular() ? get_permalink( get_queried_object_id() ) : home_url( '/' ); unset( $GLOBALS['tls_no_lang_link'] );
    $msg = TLS_LANGS[ $l ][2];
    ?><!doctype html><html lang="<?php echo esc_attr( $l ); ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>TheTelos</title><style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:system-ui,-apple-system,Segoe UI,sans-serif;background:#f6f3ec;color:#3a3326}
.b{text-align:center;padding:24px}.s{width:22px;height:22px;border:3px solid #b8922a;border-right-color:transparent;border-radius:50%;animation:r .8s linear infinite;margin:0 auto 14px}@keyframes r{to{transform:rotate(360deg)}}a{color:#8a6a14}</style></head>
<body><div class="b"><div class="s"></div><div><?php echo esc_html( $msg ); ?></div><p style="font-size:13px;opacity:.7"><a href="<?php echo esc_url( $en ); ?>">English</a></p></div>
<script>(function(){var done=false,ev=['scroll','touchstart','mousemove','keydown','click','pointerdown','wheel'],go=function(){if(done)return;done=true;document.cookie='tls_h=1; path=/; max-age=31536000; SameSite=Lax';location.reload();};ev.forEach(function(e){window.addEventListener(e,go,{capture:true,passive:true});});if(window.matchMedia&&matchMedia('(hover:none)').matches){setTimeout(function(){if(!navigator.webdriver)go();},1500);}})();</script>
</body></html><?php
    exit;
}, 0 );
