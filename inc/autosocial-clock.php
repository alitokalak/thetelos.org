<?php
/**
 * autosocial-clock.php — Otomatik sosyal paylaşımın SAATİ, cron'a gerek kalmadan.
 * Sitenin kendi ziyaretleri (okurlar + arama motoru botları) saat görevi görür: en çok 5 dakikada bir,
 * sayfa ziyaretçiye gönderildikten SONRA (bağlantı kapanınca) paneldeki zamanlayıcı çalıştırılır.
 * Ziyaretçi beklemez. Mantık panelde: thetelos-panel/api/_autosocial.php (as_tick).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'shutdown', function () {
    if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || PHP_SAPI === 'cli' ) return;
    $last = (int) get_option( 'tls_autosocial_clock', 0 );
    if ( time() - $last < 300 ) return;
    // Kilit: aynı anda iki ziyaret çalıştırmasın (add_option yalnız biri için başarılı olur)
    if ( ! add_option( 'tls_autosocial_clock_lock', time(), '', false ) ) {
        if ( time() - (int) get_option( 'tls_autosocial_clock_lock', 0 ) < 600 ) return;   // takılı kilit 10 dk sonra düşer
        update_option( 'tls_autosocial_clock_lock', time(), false );
    }
    update_option( 'tls_autosocial_clock', time(), false );

    $panel = ABSPATH . 'thetelos-panel/';
    if ( ! is_file( $panel . 'api/_autosocial.php' ) || ! is_file( $panel . 'config.php' ) ) { delete_option( 'tls_autosocial_clock_lock' ); return; }

    // Ziyaretçiye cevabı hemen bitir, iş arka planda sürsün
    if ( function_exists( 'litespeed_finish_request' ) ) @litespeed_finish_request();
    elseif ( function_exists( 'fastcgi_finish_request' ) ) @fastcgi_finish_request();
    @ignore_user_abort( true ); @set_time_limit( 180 );

    try {
        require_once $panel . 'config.php';
        require_once $panel . 'api/_verify.php';
        require_once $panel . 'api/_autosocial.php';
        $GLOBALS['tls_no_claude'] = true;   // yalnız DeepSeek (maliyet kuralı)
        @file_put_contents( $panel . 'jobs/.autosocial-last', time() );
        as_tick();
    } catch ( Throwable $t ) {
        error_log( 'autosocial clock: ' . $t->getMessage() );
    }
    delete_option( 'tls_autosocial_clock_lock' );
}, 999 );
