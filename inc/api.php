<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'kyasshu_flush', 'kyasshu_purge_all', 10, 0 );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'kyasshu flush', function () {
        kyasshu_purge_all();
        WP_CLI::success( __( 'Kyasshu cache cleared, preloader started.', 'kyasshu' ) );
    } );

    WP_CLI::add_command( 'kyasshu gc', function () {
        kyasshu_run_gc();
        WP_CLI::success( __( 'Cleanup finished.', 'kyasshu' ) );
    } );

    WP_CLI::add_command( 'kyasshu warmup', 'kyasshu_cli_warmup' );
}

/**
 * wp kyasshu warmup: fetches the home page, the sitemap URLs, pages and categories through the
 * preloader and checks that the cache file was really written.
 */
function kyasshu_cli_warmup() {
    WP_CLI::log( __( 'Starting cache warmup...', 'kyasshu' ) );

    $urls = [ home_url( '/' ) ];

    // 1. Sitemap (optional; errors are ignored)
    $sitemap_url = kyasshu_get_setting( 'kyasshu_sitemap_url', '' );
    if ( ! empty( $sitemap_url ) ) {
        $xml_resp = wp_remote_get( $sitemap_url, [ 'timeout' => 5 ] );
        if ( ! is_wp_error( $xml_resp ) && wp_remote_retrieve_response_code( $xml_resp ) === 200 ) {
            $body = wp_remote_retrieve_body( $xml_resp );
            if ( preg_match_all( '/<loc>(.*?)<\/loc>/', $body, $matches ) ) {
                $urls = array_merge( $urls, array_map( 'trim', $matches[1] ) );
            }
        }
    }

    // 2. Pages and categories
    $pages = get_posts( [
        'numberposts' => 100,
        'post_status' => 'publish',
        'post_type'   => 'page',
    ] );
    foreach ( $pages as $p ) {
        $urls[] = get_permalink( $p->ID );
    }

    $cats = get_terms( [ 'taxonomy' => 'category', 'number' => 5000, 'hide_empty' => true ] );
    if ( ! is_wp_error( $cats ) && ! empty( $cats ) ) {
        foreach ( $cats as $c ) {
            $link = get_term_link( $c );
            if ( ! is_wp_error( $link ) ) $urls[] = $link;
        }
    }

    // Clean up: no .xml, no skipped URLs (e.g. short link redirects), no duplicates; at most 5000
    $urls = array_unique( array_filter( array_map( 'strval', $urls ), function ( $u ) {
        return $u !== '' && strpos( $u, '.xml' ) === false && ! kyasshu_skip_url( $u );
    } ) );
    $urls = array_slice( $urls, 0, 5000 );

    $count    = 0;
    $site_url = home_url( '/' );
    foreach ( $urls as $url ) {
        if ( strpos( $url, $site_url ) !== 0 ) {
            /* translators: %s: URL */
            WP_CLI::warning( sprintf( __( 'Skipped (external URL): %s', 'kyasshu' ), $url ) );
            continue;
        }

        $response = wp_remote_get( $url, kyasshu_preload_request_args( 'CLI-Preloader', 30 ) );

        // A successful HTTP request alone does not mean that the cache file was written.
        if ( is_wp_error( $response ) ) {
            /* translators: 1: URL, 2: error message */
            WP_CLI::warning( sprintf( __( 'Warmup failed: %1$s | %2$s', 'kyasshu' ), $url, $response->get_error_message() ) );
            continue;
        }

        $status = (int) wp_remote_retrieve_response_code( $response );

        if ( in_array( $status, [ 301, 302, 307, 308 ], true ) ) {
            /* translators: %s: URL */
            WP_CLI::log( sprintf( __( 'Skipped (redirect): %s', 'kyasshu' ), $url ) );
            continue;
        }

        if ( $status !== 200 ) {
            /* translators: 1: URL, 2: HTTP status code */
            WP_CLI::warning( sprintf( __( 'Warmup failed: %1$s | HTTP %2$d', 'kyasshu' ), $url, $status ) );
            continue;
        }

        // Check exactly the cache path the engine writes to.
        $host = parse_url( $url, PHP_URL_HOST );
        $uri  = urldecode( (string) parse_url( $url, PHP_URL_PATH ) );
        if ( empty( $host ) ) {
            /* translators: %s: URL */
            WP_CLI::warning( sprintf( __( 'Warmup failed: no host in URL %s', 'kyasshu' ), $url ) );
            continue;
        }
        if ( $uri === '' ) $uri = '/';

        $host = preg_replace( '/[^a-zA-Z0-9.-]/', '', $host );
        if ( strpos( $uri, '..' ) !== false ) {
            /* translators: %s: URL */
            WP_CLI::warning( sprintf( __( 'Warmup failed: invalid path %s', 'kyasshu' ), $url ) );
            continue;
        }

        $cache_path = KYASSHU_CACHE_ROOT . $host . $uri;
        if ( substr( $cache_path, -1 ) !== '/' ) $cache_path .= '/';
        $cache_file = $cache_path . 'index.html';

        if ( ! is_file( $cache_file ) || filesize( $cache_file ) < 1000 ) {
            /* translators: 1: URL, 2: expected cache file */
            WP_CLI::warning( sprintf( __( 'Warmup failed: HTTP 200, but no valid Kyasshu cache file | %1$s | expected: %2$s', 'kyasshu' ), $url, $cache_file ) );
            continue;
        }

        // Which compressed copies exist next to it
        $variants = [];
        if ( is_file( $cache_path . 'index.html_gzip' ) ) $variants[] = 'gzip';
        if ( is_file( $cache_path . 'index.html_br' ) )   $variants[] = 'br';
        if ( is_file( $cache_path . 'index.html_zst' ) )  $variants[] = 'zstd';
        if ( glob( $cache_path . 'index.html_dcb_*' ) )   $variants[] = 'dcb';
        if ( glob( $cache_path . 'index.html_dcz_*' ) )   $variants[] = 'dcz';

        WP_CLI::log( sprintf( 'Warmed up: %s [HTTP 200, Cache OK%s]', $url, $variants ? ' + ' . implode( ' + ', $variants ) : '' ) );
        $count++;
    }

    /* translators: %d: number of URLs */
    WP_CLI::success( sprintf( __( 'Warmup finished: %d URLs cached.', 'kyasshu' ), $count ) );
}

function kyasshu_purge_and_preload() {
    kyasshu_purge_all();
    kyasshu_trigger_preload();
}
add_action( 'kyasshu_after_flush', 'kyasshu_trigger_preload' );
