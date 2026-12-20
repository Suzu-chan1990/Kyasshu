<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/*
 * Frontend tweaks. Every tweak has its own switch on the "Frontend" tab.
 * The five site tweaks (YouTube facade, rendering CSS, title-only search, no row counting,
 * no 404 guessing) change how the site itself behaves: they are off for new installs and on
 * for installs that had them before they got switches (see kyasshu_site_tweak_keys()).
 */

add_action('init', 'kyasshu_tweaks_init');
add_action('wp_head', 'kyasshu_head_optimizations', 1);
add_action('wp_enqueue_scripts', 'kyasshu_frontend_assets');

// 1. YouTube facade (click to load)
add_filter('the_content', 'kyasshu_youtube_facade', 20);

// 3. Pagination & DB performance
add_action('pre_get_posts', 'kyasshu_optimize_infinite_scroll', 100);
add_filter('do_redirect_guess_404_permalink', 'kyasshu_guess_404_permalink');
add_filter('posts_search', 'kyasshu_limit_search_to_titles', 500, 2);

/** On/off state of a site tweak (a key that was never written counts as on, see above). */
function kyasshu_tweak_on( string $key ): bool {
    return (bool) kyasshu_get_setting( $key, 1 );
}

/** Scripts and styles of the frontend tweaks, from the plugin folder (nothing from a CDN). */
function kyasshu_frontend_assets() {
    if ( kyasshu_get_setting( 'kyasshu_instant_page', 1 ) ) {
        // instant.page 5.2.0 (MIT license), bundled: preloads a link when the pointer rests on it
        wp_enqueue_script_module( 'kyasshu-instantpage', KYASSHU_URL . 'js/instantpage.js', [], '5.2.0' );
    }
    if ( kyasshu_tweak_on( 'kyasshu_yt_facade' ) ) {
        wp_enqueue_style( 'kyasshu-frontend', KYASSHU_URL . 'css/frontend.css', [], KYASSHU_VERSION );
        wp_enqueue_script( 'kyasshu-yt-facade', KYASSHU_URL . 'js/yt-facade.js', [], KYASSHU_VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );
    }
    if ( kyasshu_tweak_on( 'kyasshu_render_fix' ) ) {
        // "auto" keeps the real card height once rendered: no jumping while the grid scrolls and reloads
        wp_register_style( 'kyasshu-render-fix', false, [], KYASSHU_VERSION );
        wp_enqueue_style( 'kyasshu-render-fix' );
        wp_add_inline_style( 'kyasshu-render-fix', 'article,.post,.type-post,.status-publish{content-visibility:auto;contain-intrinsic-size:auto 420px}' );
    }
}

// --- INIT & BASE TWEAKS ---
function kyasshu_tweaks_init() {
    if ( kyasshu_get_setting('kyasshu_tweak_bloat', 1) ) {
        remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
        remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
        remove_action( 'wp_print_styles', 'print_emoji_styles' );
        remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
        remove_filter( 'comment_text_rss', 'wp_staticize_emoji' ); 
        if (!is_admin()) {
            wp_deregister_script('wp-embed');
            // remove_action() needs hook AND callback (the 1-argument call was a fatal error on PHP 8).
            remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
        }
        add_filter('xmlrpc_enabled', '__return_false');
        // The "?ver=" query strings are kept: they are the cache busters that make browsers
        // load new CSS/JS after a plugin or theme update.
    }
    if ( kyasshu_get_setting('kyasshu_lazy_load', 0) && !is_admin() ) {
        add_filter('the_content', 'kyasshu_add_lazy_loading');
    }
}

function kyasshu_add_lazy_loading($content) {
    $content = str_replace('<img ', '<img loading="lazy" ', $content);
    // Iframes are handled by the YouTube facade
    return str_replace('loading="lazy" loading="lazy"', 'loading="lazy"', $content);
}

function kyasshu_head_optimizations() {
    if ( kyasshu_get_setting('kyasshu_tweak_dns', 1) ) {
        echo '<link rel="dns-prefetch" href="//www.youtube.com" />' . "\n";
        echo '<link rel="dns-prefetch" href="//i.ytimg.com" />' . "\n";
        echo '<link rel="dns-prefetch" href="//fonts.googleapis.com" />' . "\n";
    }
    $fonts = kyasshu_get_setting('kyasshu_tweak_fonts', '');
    if ( !empty($fonts) ) {
        $lines = explode("\n", $fonts);
        foreach ($lines as $line) {
            $line = trim($line);
            if ( empty($line) ) continue;
            echo '<link rel="preload" href="' . esc_url($line) . '" as="font" type="font/woff2" crossorigin />' . "\n";
        }
    }
}

// --- FEATURE 1: YOUTUBE FACADE (Click-to-Load) ---
function kyasshu_youtube_facade($content) {
    if ( ! kyasshu_tweak_on( 'kyasshu_yt_facade' ) ) return $content;
    if ( is_feed() || is_preview() || is_admin() ) return $content;

    return preg_replace_callback('/<iframe.*?src="(?:https?:)?\/\/(?:www\.)?(?:youtube\.com\/embed\/|youtube-nocookie\.com\/embed\/)([a-zA-Z0-9_-]+)".*?><\/iframe>/i', function($matches) {
        $video_id = $matches[1];
        // maxresdefault does not exist for every video: hqdefault is layered underneath as fallback.
        $max = "https://i.ytimg.com/vi/$video_id/maxresdefault.jpg";
        $hq  = "https://i.ytimg.com/vi/$video_id/hqdefault.jpg";

        return '<div class="kyasshu-yt-facade" data-id="' . esc_attr( $video_id ) . '" style="background-image:url(' . esc_url( $max ) . '),url(' . esc_url( $hq ) . ');">
                    <button type="button" class="play-btn" aria-label="' . esc_attr__( 'Play video', 'kyasshu' ) . '">▶</button>
                </div>';
    }, $content);
}

// --- FEATURE 3: PAGINATION OPTIMIZER ---
function kyasshu_optimize_infinite_scroll($query) {
    if ( ! kyasshu_tweak_on( 'kyasshu_no_found_rows' ) ) return;
    if (is_admin() || !$query->is_main_query()) return;
    $query->set('no_found_rows', true);
}

// --- FEATURE 4: DB PROTECTION (Search & 404) ---
/** Turns off WordPress' guessing of a similar URL for a 404 (a slow LIKE query on big sites). */
function kyasshu_guess_404_permalink( $guess ) {
    return kyasshu_tweak_on( 'kyasshu_no_guess_404' ) ? false : $guess;
}

function kyasshu_limit_search_to_titles( $search, $wp_query ) {
    if ( ! kyasshu_tweak_on( 'kyasshu_search_titles' ) ) return $search;
    if ( ! empty( $search ) && ! is_admin() && $wp_query->is_search() && $wp_query->is_main_query() ) {
        global $wpdb;
        $q = $wp_query->query_vars;
        $n = ! empty( $q['exact'] ) ? '' : '%';
        $search = "";
        $searchand = "";
        foreach ( (array) $q['search_terms'] as $term ) {
            $term = esc_sql( $wpdb->esc_like( $term ) );
            $search .= "{$searchand}($wpdb->posts.post_title LIKE '{$n}{$term}{$n}')";
            $searchand = " AND ";
        }
        if ( ! empty( $search ) ) {
            $search = " AND ({$search}) ";
            if ( ! is_user_logged_in() )
                $search .= " AND ($wpdb->posts.post_password = '') ";
        }
    }
    return $search;
}
