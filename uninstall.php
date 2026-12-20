<?php
/**
 * Kyasshu – Uninstall
 *
 * Removes the settings table, all kyasshu_* options and transients, the scheduled events and
 * Kyasshu's own files in the cache folder (cached pages and their compressed copies, the
 * compression dictionary and the debug log). Other files in wp-content/cache are left alone.
 * The server rules (nginx or .htaccess) are not touched: remove the Kyasshu block yourself.
 *
 * @package Kyasshu
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

/** Removes Kyasshu's files below the cache folder: page files, dictionary, debug log. */
function kyasshu_uninstall_files( string $root ): void {
    if ( ! is_dir( $root ) ) return;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $it as $f ) {
            if ( $f->isLink() ) continue;
            $path = $f->getPathname();
            if ( $f->isDir() ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only empty folders, the call fails otherwise.
                @rmdir( $path );
                continue;
            }
            $name = $f->getFilename();
            $mine = $name === 'index.html' || str_starts_with( $name, 'index.html_' ) || $name === '.kyasshu-lock'
                 || str_contains( $name, '.tmp.' ) || $name === 'kyasshu-debug.log'
                 || ( basename( dirname( $path ) ) === 'dictionary' && str_ends_with( $name, '.dict' ) );
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- files written by Kyasshu.
            if ( $mine ) @unlink( $path );
        }
    } catch ( Throwable $e ) {
        return;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only if empty.
    @rmdir( $root );
}

function kyasshu_uninstall_site(): void {
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'kyasshu_settings' ) );

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE 'kyasshu\\_%'
            OR option_name LIKE '\\_transient\\_kyasshu\\_%'
            OR option_name LIKE '\\_transient\\_timeout\\_kyasshu\\_%'"
    );

    // Stored state of the GitHub update checker
    delete_option( 'external_updates-kyasshu' );
    delete_site_option( 'external_updates-kyasshu' );

    foreach ( [ 'kyasshu_gc_event', 'kyasshu_preload_batch', 'kyasshu_rewarm', 'puc_cron_check_updates-kyasshu' ] as $hook ) {
        wp_clear_scheduled_hook( $hook );
    }
    wp_cache_delete( 'kyasshu_all_settings', 'kyasshu' );
}

if ( is_multisite() ) {
    foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $kyasshu_site_id ) {
        switch_to_blog( (int) $kyasshu_site_id );
        kyasshu_uninstall_site();
        restore_current_blog();
    }
} else {
    kyasshu_uninstall_site();
}

// One cache folder for all sites of the installation
kyasshu_uninstall_files( WP_CONTENT_DIR . '/cache/wp-rocket' );
