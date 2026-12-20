<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'kyasshu_gc_event', 'kyasshu_run_gc' );

/**
 * Hourly cleanup: removes cache files older than the cache timeout (hours) and the folders
 * that are empty afterwards. The compression dictionary is not a cached page and stays.
 */
function kyasshu_run_gc() {
    if ( ! kyasshu_get_setting( 'kyasshu_enabled', 0 ) ) return;
    $lifespan = (int) kyasshu_get_setting( 'kyasshu_lifespan', 10 );
    if ( $lifespan <= 0 ) return;

    $expire = time() - $lifespan * HOUR_IN_SECONDS;
    $count  = 0;
    kyasshu_walk_cache( static function ( SplFileInfo $f ) use ( $expire, &$count ) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- cache files written by Kyasshu.
        if ( $f->getMTime() < $expire && @unlink( $f->getPathname() ) ) $count++;
    }, true );
    if ( $count ) {
        delete_transient( 'kyasshu_stats' );
        kyasshu_log( "GC: $count files older than $lifespan h removed" );
    }
}
