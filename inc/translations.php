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
];
const TLS_TR_DAILY_CAP = 300;   // günde en fazla yeni çeviri (maliyet emniyeti)

/* ── Adresler: /tr/yazi-adi/ ── */
add_action( 'init', function () {
    add_rewrite_rule( '^(' . implode( '|', array_keys( TLS_LANGS ) ) . ')/([^/]+)/?$', 'index.php?name=$matches[2]&tls_lang=$matches[1]', 'top' );
    if ( get_option( 'tls_lang_rw' ) !== 'v1' ) { flush_rewrite_rules( false ); update_option( 'tls_lang_rw', 'v1' ); }
} );
add_filter( 'query_vars', function ( $v ) { $v[] = 'tls_lang'; return $v; } );
add_filter( 'redirect_canonical', function ( $r ) { return get_query_var( 'tls_lang' ) ? false : $r; } );

function tls_cur_lang() {
    $l = (string) get_query_var( 'tls_lang' );
    return ( isset( TLS_LANGS[ $l ] ) && is_singular( 'post' ) ) ? $l : '';
}
function tls_lang_url( $pid, $lang ) {
    if ( $lang === '' || $lang === 'en' ) return get_permalink( $pid );
    return home_url( '/' . $lang . '/' . get_post_field( 'post_name', $pid ) . '/' );
}
function tls_tr_src( $pid ) { return md5( (string) get_post_field( 'post_content', $pid ) . '|' . get_post_field( 'post_title', $pid ) ); }
function tls_tr_get( $pid, $lang ) {
    $t = get_post_meta( $pid, '_tls_tr_' . $lang, true );
    return ( is_array( $t ) && ! empty( $t['content'] ) && ( $t['src'] ?? '' ) === tls_tr_src( $pid ) ) ? $t : null;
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
    if ( $t ) return $t['content'];
    // Henüz çeviri yok → İngilizce metin + "çevriliyor" notu (betik çeviriyi başlatır). Bu durum önbelleğe alınmaz.
    do_action( 'litespeed_control_set_nocache', 'tls translation pending' );
    if ( ! headers_sent() ) header( 'Cache-Control: no-store' );
    $note = '<div class="tls-tr-wait" data-pid="' . (int) get_the_ID() . '" data-lang="' . esc_attr( $l ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'tls_tr' ) ) . '">'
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
    if ( tls_cur_lang() ) echo '<meta name="robots" content="noindex, follow">' . "\n";
}, 1 );
add_filter( 'wpseo_robots', function ( $r ) { return tls_cur_lang() ? 'noindex, follow' : $r; } );          // Yoast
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
    $urls = [ 'en' => get_permalink( $pid ) ];
    foreach ( TLS_LANGS as $code => $v ) $urls[ $code ] = tls_lang_url( $pid, $code );
    ?>
<style>
.tls-lang-bar{font-family:var(--tls-sans);font-size:13px;color:var(--tls-muted);margin:0 0 22px;padding:10px 14px;border:1px solid var(--tls-border);border-radius:8px;background:#faf8f3}
.tls-lang-bar a{color:var(--tls-muted);text-decoration:none}.tls-lang-bar a:hover{color:var(--tls-gold)}.tls-lang-bar b{color:var(--tls-bg-dark)}
.tls-tr-wait{font-family:var(--tls-sans);font-size:14px;margin:0 0 22px;padding:12px 16px;border-radius:8px;background:rgba(184,146,42,.1);color:#7a5f16}
.tls-tr-spin{display:inline-block;width:12px;height:12px;border:2px solid #b8922a;border-right-color:transparent;border-radius:50%;animation:tlsspin .8s linear infinite;vertical-align:-1px}
@keyframes tlsspin{to{transform:rotate(360deg)}}
</style>
<script>
(function(){
  var cur=<?php echo wp_json_encode( $cur ); ?>, urls=<?php echo wp_json_encode( $urls ); ?>;
  function setPref(l){ try{ localStorage.setItem('tls_lang_pref', l); }catch(e){} }
  function getPref(){ try{ return localStorage.getItem('tls_lang_pref'); }catch(e){ return null; } }
  document.querySelectorAll('[data-tls-lang]').forEach(function(a){ a.addEventListener('click', function(){ setPref(a.getAttribute('data-tls-lang')); }); });
  if (cur !== 'en') setPref(cur);
  // Tarayıcı dili: okur seçim yapmadıysa ve tarayıcısı listedeki bir dildeyse o dile geç
  if (cur === 'en') {
    var pref = getPref();
    if (!pref) { var nl = ((navigator.languages && navigator.languages[0]) || navigator.language || 'en').slice(0,2).toLowerCase(); if (urls[nl] && nl !== 'en') pref = nl; }
    if (pref && pref !== 'en' && urls[pref] && !/bot|crawl|spider/i.test(navigator.userAgent)) { location.replace(urls[pref]); return; }
  }
  // Çeviri bekleniyor → başlat, bitince sayfayı yenile
  var w = document.querySelector('.tls-tr-wait');
  if (w) {
    var fd = new FormData(); fd.append('action','tls_translate'); fd.append('pid', w.dataset.pid); fd.append('lang', w.dataset.lang); fd.append('_n', w.dataset.nonce);
    fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, {method:'POST', body:fd, credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(j){ if (j && j.success) { location.reload(); } else { w.innerHTML = 'Translation is not available right now. <a href="'+urls.en+'">Read in English</a>'; } })
      .catch(function(){ w.innerHTML = 'Translation is not available right now. <a href="'+urls.en+'">Read in English</a>'; });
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
    if ( get_transient( $lock ) ) {   // başka bir okur çeviriyi başlattı → bitmesini bekle (en çok ~2 dk)
        for ( $i = 0; $i < 40; $i++ ) { sleep( 3 ); wp_cache_delete( $pid, 'post_meta' ); if ( tls_tr_get( $pid, $lang ) ) wp_send_json_success( [ 'waited' => 1 ] ); }
        wp_send_json_error( 'busy' );
    }
    set_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );
    @set_time_limit( 300 ); @ignore_user_abort( true );

    $ok = tls_translate_post( $pid, $lang, $err );
    delete_transient( $lock );
    if ( ! $ok ) { error_log( "tls_translate $pid/$lang: $err" ); wp_send_json_error( 'fail' ); }
    $cnt['n']++; update_option( 'tls_tr_daily', $cnt, false );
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
    $prompts['meta'] = "Translate into natural $L. Line 1 is a book title: use the established $L title if widely known, otherwise keep it. "
        . "Line 2 is a one-sentence description: translate it naturally. Return exactly two lines, nothing else.\n" . $book . "\n" . ( $excerpt ?: '-' );

    $res = proto_deepseek_multi( $prompts, 8000, null, 6 );
    $out = '';
    foreach ( $chunks as $i => $c ) {
        $t = trim( (string) ( $res[ 'c' . $i ] ?? '' ) );
        $t = preg_replace( '/^```(?:html)?\s*|\s*```$/i', '', $t );
        $src_len = mb_strlen( wp_strip_all_tags( $c ) );
        if ( $t === '' || mb_strlen( wp_strip_all_tags( $t ) ) < $src_len * 0.5 ) { $err = "parça $i eksik"; return false; }
        $out .= $t . "\n";
    }
    $m = array_map( 'trim', explode( "\n", trim( (string) ( $res['meta'] ?? '' ) ) ) );
    $tbook = ( $m[0] ?? '' ) !== '' ? $m[0] : $book;
    $tex   = ( $m[1] ?? '' ) !== '-' ? ( $m[1] ?? '' ) : '';
    update_post_meta( $pid, '_tls_tr_' . $lang, [
        'title' => $author !== '' ? $tbook . ' – ' . $author : $tbook, 'content' => $out, 'excerpt' => $tex,
        'src' => tls_tr_src( $pid ), 't' => time(),
    ] );
    return true;
}
