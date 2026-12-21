<?php
/**
 * ajax-monitor.php — 21.12.2026 teşhis: CPU %97, admin-ajax süreçleri işlemciyi dolduruyordu.
 * Her admin-ajax isteğinin işini (action), süresini ve CPU süresini küçük bir dosyaya yazar.
 * Görüntüleme (yalnız yönetici): /wp-admin/admin-ajax.php?action=tls_ajax_stats
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( true ) {   // 21.12: sayfa render'ları da kaydedilir (önbellekten gelenler PHP'ye uğramaz)
    $GLOBALS['tls_am_t0'] = microtime( true );
    $GLOBALS['tls_am_cpu'] = function () { $ru = function_exists( 'getrusage' ) ? getrusage() : []; return isset( $ru['ru_utime.tv_sec'] ) ? $ru['ru_utime.tv_sec'] + $ru['ru_utime.tv_usec'] / 1e6 + $ru['ru_stime.tv_sec'] + $ru['ru_stime.tv_usec'] / 1e6 : 0; };
    $GLOBALS['tls_am_c0'] = $GLOBALS['tls_am_cpu']();
    register_shutdown_function( function () {
        if ( wp_doing_ajax() ) $act = sanitize_key( (string) ( $_REQUEST['action'] ?? '-' ) );
        else {
            $u = (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
            if ( preg_match( '#^/(tr|es|de|fr|pt|zh|ru|ja|ar)(/|$)#', $u, $m ) ) $act = 'SAYFA dil /' . $m[1] . '/';
            elseif ( $u === '/' || $u === '' ) $act = 'SAYFA ana sayfa';
            elseif ( strpos( $u, '/category/' ) === 0 ) $act = 'SAYFA kategori';
            elseif ( strpos( $u, '/wp-' ) === 0 ) $act = 'PHP ' . substr( $u, 0, 30 );
            else $act = 'SAYFA yazı/diğer';
            if ( ! empty( $_SERVER['QUERY_STRING'] ) ) $act .= ' ?';
        }
        if ( $act === 'tls_ajax_stats' ) return;
        $cpu = $GLOBALS['tls_am_cpu']() - $GLOBALS['tls_am_c0'];
        $ua  = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
        $line = time() . "\t" . $act . "\t" . round( microtime( true ) - $GLOBALS['tls_am_t0'], 2 ) . "\t" . round( $cpu, 2 ) . "\t"
              . substr( md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ), 0, 6 ) . "\t" . substr( preg_replace( '/\s+/', ' ', $ua ), 0, 90 ) . "\t"
              . substr( (string) ( $_SERVER['HTTP_REFERER'] ?? '' ), 0, 90 ) . "\n";
        $f = WP_CONTENT_DIR . '/uploads/tls-ajax-monitor.log';
        if ( @filesize( $f ) > 3000000 ) @rename( $f, $f . '.1' );
        @file_put_contents( $f, $line, FILE_APPEND | LOCK_EX );
    } );
}

add_action( 'wp_ajax_tls_ajax_stats', function () {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'yetki yok' );
    header( 'Content-Type: text/plain; charset=utf-8' );
    $f = WP_CONTENT_DIR . '/uploads/tls-ajax-monitor.log';
    $lines = is_file( $f ) ? array_slice( file( $f, FILE_IGNORE_NEW_LINES ), -20000 ) : [];
    $since = time() - 3600; $agg = []; $ips = []; $n = 0;
    foreach ( $lines as $l ) {
        $p = explode( "\t", $l ); if ( count( $p ) < 5 || (int) $p[0] < $since ) continue;
        $n++; $a = $p[1];
        $agg[ $a ]['n'] = ( $agg[ $a ]['n'] ?? 0 ) + 1;
        $agg[ $a ]['cpu'] = ( $agg[ $a ]['cpu'] ?? 0 ) + (float) $p[3];
        $agg[ $a ]['sec'] = ( $agg[ $a ]['sec'] ?? 0 ) + (float) $p[2];
        $ips[ $p[4] . ' ' . ( $p[5] ?? '' ) ] = ( $ips[ $p[4] . ' ' . ( $p[5] ?? '' ) ] ?? 0 ) + 1;
    }
    uasort( $agg, fn( $x, $y ) => $y['cpu'] <=> $x['cpu'] );
    arsort( $ips );
    echo "SON 1 SAAT: $n PHP isteği (önbellekten gelenler sayılmaz)\n\nİŞ (action)                 ADET   TOPLAM CPU sn   TOPLAM SÜRE sn\n";
    foreach ( $agg as $a => $v ) printf( "%-26s %6d %14.1f %16.1f\n", $a, $v['n'], $v['cpu'], $v['sec'] );
    echo "\nEN ÇOK İSTEK ATANLAR (ip-kısa + tarayıcı):\n";
    foreach ( array_slice( $ips, 0, 15, true ) as $k => $c ) echo str_pad( (string) $c, 6 ) . " $k\n";
    exit;
} );
