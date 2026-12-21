<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Database cleanup ("Hausmeister").
 *
 * Works in small batches so the live tables are never locked by one huge DELETE,
 * removes the meta rows that belong to deleted posts/comments (no orphans), and only
 * deletes EXPIRED transients (active ones are live caches of other plugins).
 * Stops after ~20 seconds; run it again to continue.
 *
 * @return int Number of removed rows (posts, comments, transients).
 */
function kyasshu_db_cleanup() {
    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- batched cleanup of core tables; IDs are cast to integers, table names come from $wpdb.
    $count    = 0;
    $deadline = microtime( true ) + 20;
    $batch    = 500;

    // 1. Revisions and auto-drafts, including their post meta and term relationships.
    //    Auto-drafts are status 'auto-draft' (the old query looked for a post type of that name and
    //    never matched); only those older than 7 days, so a post someone is writing right now survives.
    $selectors = [
        "post_type = 'revision'",
        $wpdb->prepare( "post_status = 'auto-draft' AND post_date < %s", gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ),
    ];
    foreach ( $selectors as $where ) {
        while ( microtime( true ) < $deadline ) {
            $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE {$where} LIMIT %d", $batch ) );
            if ( empty( $ids ) ) break;
            $in = implode( ',', array_map( 'intval', $ids ) );
            $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($in)" );
            $wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ($in)" );
            $count += (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ($in)" );
        }
    }

    // 2. Spam comments, including their comment meta
    while ( microtime( true ) < $deadline ) {
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'spam' LIMIT %d", $batch ) );
        if ( empty( $ids ) ) break;
        $in = implode( ',', array_map( 'intval', $ids ) );
        $wpdb->query( "DELETE FROM {$wpdb->commentmeta} WHERE comment_id IN ($in)" );
        $count += (int) $wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_ID IN ($in)" );
    }

    // 3. Expired transients only (WordPress core function)
    $before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%'" );
    delete_expired_transients( true );
    $after  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%'" );
    $count += max( 0, $before - $after );
    // phpcs:enable

    // The rows were deleted with SQL, past the WordPress API: drop the cached copies of the
    // affected groups so a persistent object cache does not keep serving them
    if ( $count && wp_using_ext_object_cache() && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
        foreach ( [ 'posts', 'post_meta', 'comment', 'counts', 'comment-queries', 'post-queries' ] as $group ) {
            wp_cache_flush_group( $group );
        }
    }

    return $count;
}

/* =================================================================
 * Autoload report
 * ================================================================= */

/** Values of the autoload column that mean "loaded on every request" (WordPress 6.6+ knows several). */
function kyasshu_autoload_values(): array {
    return function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : [ 'yes', 'on', 'auto-on', 'auto' ];
}

/**
 * Options WordPress itself needs on every request. Kyasshu never offers to stop autoloading them.
 */
function kyasshu_autoload_protected( string $name ): bool {
    global $wpdb;
    static $core = [
        'siteurl', 'home', 'blogname', 'blogdescription', 'users_can_register', 'admin_email', 'start_of_week',
        'use_balanceTags', 'use_smilies', 'require_name_email', 'comments_notify', 'posts_per_rss', 'rss_use_excerpt',
        'mailserver_url', 'mailserver_login', 'mailserver_pass', 'mailserver_port', 'default_category',
        'default_comment_status', 'default_ping_status', 'default_pingback_flag', 'posts_per_page', 'date_format',
        'time_format', 'links_updated_date_format', 'comment_moderation', 'moderation_notify', 'permalink_structure',
        'rewrite_rules', 'hack_file', 'blog_charset', 'moderation_keys', 'active_plugins', 'category_base', 'ping_sites',
        'comment_max_links', 'gmt_offset', 'default_email_category', 'recently_edited', 'template', 'stylesheet',
        'comment_registration', 'html_type', 'use_trackback', 'default_role', 'db_version', 'uploads_use_yearmonth_folders',
        'upload_path', 'blog_public', 'default_link_category', 'show_on_front', 'tag_base', 'show_avatars', 'avatar_rating',
        'upload_url_path', 'thumbnail_size_w', 'thumbnail_size_h', 'thumbnail_crop', 'medium_size_w', 'medium_size_h',
        'avatar_default', 'large_size_w', 'large_size_h', 'image_default_link_type', 'image_default_size',
        'image_default_align', 'close_comments_for_old_posts', 'close_comments_days_old', 'thread_comments',
        'thread_comments_depth', 'page_comments', 'comments_per_page', 'default_comments_page', 'comment_order',
        'sticky_posts', 'widget_categories', 'widget_text', 'widget_rss', 'uninstall_plugins', 'timezone_string',
        'page_for_posts', 'page_on_front', 'default_post_format', 'link_manager_enabled', 'finished_splitting_shared_terms',
        'site_icon', 'medium_large_size_w', 'medium_large_size_h', 'wp_page_for_privacy_policy', 'show_comments_cookies_opt_in',
        'admin_email_lifespan', 'disallowed_keys', 'comment_previously_approved', 'auto_plugin_theme_update_emails',
        'auto_update_core_dev', 'auto_update_core_minor', 'auto_update_core_major', 'wp_force_deactivated_plugins',
        'wp_attachment_pages_enabled', 'initial_db_version', 'cron', 'sidebars_widgets', 'current_theme', 'WPLANG',
        'fresh_site', 'can_compress_scripts', 'recently_activated', 'theme_switched', 'db_upgraded',
    ];
    return in_array( $name, $core, true )
        || $name === $wpdb->prefix . 'user_roles'
        || str_starts_with( $name, 'widget_' )
        || str_starts_with( $name, 'theme_mods_' )
        || str_starts_with( $name, 'kyasshu_' );
}

/**
 * Code that can own options: active plugins first, then inactive ones, must-use plugins and the
 * themes. Each entry: label, status (active, inactive, mu, theme) and the files to search.
 *
 * @return array<int,array{label:string,status:string,paths:string[]}>
 */
function kyasshu_owner_sources(): array {
    if ( ! function_exists( 'get_plugins' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $active  = (array) get_option( 'active_plugins', [] );
    $sources = [];
    foreach ( get_plugins() as $file => $data ) {
        $dir = dirname( WP_PLUGIN_DIR . '/' . $file );
        // Kyasshu's own options are known by their prefix; its code mentions other plugins' names
        if ( trailingslashit( $dir ) === KYASSHU_PATH ) continue;
        $sources[] = [
            'label'  => (string) ( $data['Name'] ?? $file ),
            'status' => in_array( $file, $active, true ) || ( is_multisite() && is_plugin_active_for_network( $file ) ) ? 'active' : 'inactive',
            // A plugin in its own folder: the whole folder; a single-file plugin: just that file
            'paths'  => [ $dir === WP_PLUGIN_DIR ? WP_PLUGIN_DIR . '/' . $file : $dir ],
        ];
    }
    usort( $sources, static fn( $a, $b ) => ( $a['status'] === 'active' ? 0 : 1 ) <=> ( $b['status'] === 'active' ? 0 : 1 ) );
    if ( is_dir( WPMU_PLUGIN_DIR ) ) {
        foreach ( (array) glob( WPMU_PLUGIN_DIR . '/*' ) as $path ) {
            if ( is_dir( $path ) || str_ends_with( (string) $path, '.php' ) ) {
                $sources[] = [ 'label' => basename( (string) $path, '.php' ), 'status' => 'mu', 'paths' => [ (string) $path ] ];
            }
        }
    }
    foreach ( array_unique( [ get_stylesheet_directory(), get_template_directory() ] ) as $dir ) {
        $sources[] = [ 'label' => wp_get_theme( basename( $dir ) )->get( 'Name' ) ?: basename( $dir ), 'status' => 'theme', 'paths' => [ $dir ] ];
    }
    return $sources;
}

/** PHP files below a path (skips VCS and node_modules folders and files over 2 MB). */
function kyasshu_owner_files( string $path ): Generator {
    if ( is_file( $path ) ) {
        yield $path;
        return;
    }
    if ( ! is_dir( $path ) ) return;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
                static fn( SplFileInfo $f ) => ! ( $f->isDir() && in_array( $f->getFilename(), [ '.git', '.svn', 'node_modules' ], true ) )
            )
        );
        foreach ( $it as $f ) {
            if ( $f->isFile() && strtolower( $f->getExtension() ) === 'php' && $f->getSize() < 2 * MB_IN_BYTES ) yield $f->getPathname();
        }
    } catch ( Throwable $e ) {
        return;
    }
}

/**
 * Finds the plugin, must-use plugin or theme whose code uses each option name. Looks for the
 * name in quotes ('name' or "name"); names built at runtime are found by their stem
 * (a name ending in "_v2" is also found as its stem plus "_"). The result is kept for a day and built again as
 * soon as plugins or themes change. At most about 8 seconds per run.
 *
 * @param string[] $names
 * @return array<string,array{label:string,status:string}>
 */
function kyasshu_autoload_owners( array $names ): array {
    $sources = kyasshu_owner_sources();
    $sig     = md5( wp_json_encode( array_map( static fn( $s ) => $s['label'] . $s['status'], $sources ) ) );
    $cache   = get_transient( 'kyasshu_autoload_owners' );
    $known   = ( is_array( $cache ) && ( $cache['sig'] ?? '' ) === $sig ) ? (array) $cache['map'] : [];

    $todo = array_values( array_diff( $names, array_keys( $known ) ) );
    if ( $todo ) {
        // Search patterns per name: exact name first, then stems ending in "_" (at least 6 characters)
        $needles = [];
        foreach ( $todo as $name ) {
            $list = [ "'" . $name . "'", '"' . $name . '"' ];
            $stem = $name;
            while ( ( $pos = strrpos( $stem, '_' ) ) !== false && $pos >= 6 ) {
                $stem   = substr( $stem, 0, $pos );
                $list[] = "'" . $stem . '_';
                $list[] = '"' . $stem . '_';
            }
            $needles[ $name ] = $list;
        }
        $best     = []; // name => [rank, label, status]; rank 0 = exact match
        $deadline = microtime( true ) + 8;
        foreach ( $sources as $src ) {
            foreach ( $src['paths'] as $path ) {
                foreach ( kyasshu_owner_files( $path ) as $file ) {
                    if ( microtime( true ) > $deadline ) break 3;
                    $code = (string) @file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- read-only search in local plugin files.
                    foreach ( $needles as $name => $list ) {
                        if ( isset( $best[ $name ] ) && $best[ $name ][0] === 0 ) continue;
                        foreach ( $list as $rank => $needle ) {
                            $r = intdiv( $rank, 2 ); // both quote styles of one pattern share a rank
                            if ( isset( $best[ $name ] ) && $best[ $name ][0] <= $r ) break;
                            if ( str_contains( $code, $needle ) ) {
                                $best[ $name ] = [ $r, $src['label'], $src['status'] ];
                                break;
                            }
                        }
                    }
                }
            }
        }
        foreach ( $todo as $name ) {
            $known[ $name ] = isset( $best[ $name ] )
                ? [ 'label' => $best[ $name ][1], 'status' => $best[ $name ][2] ]
                : [ 'label' => '', 'status' => 'none' ];
        }
        set_transient( 'kyasshu_autoload_owners', [ 'sig' => $sig, 'map' => $known ], DAY_IN_SECONDS );
    }
    return array_intersect_key( $known, array_flip( $names ) );
}

/**
 * Which plugin, theme or part of WordPress an option belongs to.
 *
 * @return array{label:string,status:string} status: core, transient, active, inactive, mu, theme, none
 */
function kyasshu_autoload_origin( string $name, array $owners = [] ): array {
    if ( str_starts_with( $name, 'kyasshu_' ) ) return [ 'label' => 'Kyasshu', 'status' => 'active' ];
    if ( kyasshu_autoload_protected( $name ) ) return [ 'label' => 'WordPress', 'status' => 'core' ];
    if ( str_starts_with( $name, '_transient_' ) || str_starts_with( $name, '_site_transient_' ) ) return [ 'label' => __( 'Transient', 'kyasshu' ), 'status' => 'transient' ];
    if ( isset( $owners[ $name ] ) && $owners[ $name ]['status'] !== 'none' ) return $owners[ $name ];
    return [ 'label' => '', 'status' => 'none' ];
}

/**
 * The biggest autoloaded options.
 *
 * @return array{total:int,count:int,rows:array<int,array{name:string,size:int,origin:string,status:string,protected:bool}>}
 */
function kyasshu_autoload_report( int $limit = 30 ): array {
    global $wpdb;
    $vals = kyasshu_autoload_values();
    $in   = implode( ',', array_fill( 0, count( $vals ), '%s' ) );
    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- read-only report on the options table; placeholders are built above.
    $sum  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)),0) AS total FROM {$wpdb->options} WHERE autoload IN ($in)", ...$vals ) );
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS size FROM {$wpdb->options} WHERE autoload IN ($in) ORDER BY size DESC LIMIT %d", ...array_merge( $vals, [ $limit ] ) ) );
    // phpcs:enable
    $names  = array_map( static fn( $r ) => (string) $r->option_name, (array) $rows );
    $search = array_values( array_filter( $names, static fn( $n ) => ! kyasshu_autoload_protected( $n ) && ! str_starts_with( $n, '_transient_' ) && ! str_starts_with( $n, '_site_transient_' ) ) );
    $owners = $search ? kyasshu_autoload_owners( $search ) : [];
    $out    = [];
    foreach ( (array) $rows as $r ) {
        $o     = kyasshu_autoload_origin( (string) $r->option_name, $owners );
        $out[] = [
            'name'      => (string) $r->option_name,
            'size'      => (int) $r->size,
            'origin'    => $o['label'],
            'status'    => $o['status'],
            'protected' => kyasshu_autoload_protected( (string) $r->option_name ),
        ];
    }
    return [ 'total' => (int) ( $sum->total ?? 0 ), 'count' => (int) ( $sum->n ?? 0 ), 'rows' => $out ];
}

/**
 * Stops (or restarts) autoloading of one option. Kyasshu remembers what it changed, so every
 * change can be undone on the Database tab.
 *
 * @return true|WP_Error
 */
function kyasshu_autoload_set( string $name, bool $autoload ) {
    global $wpdb;
    if ( $name === '' || kyasshu_autoload_protected( $name ) ) {
        return new WP_Error( 'kyasshu_autoload', __( 'WordPress needs this option on every request; it stays autoloaded.', 'kyasshu' ) );
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence check of one option.
    $exists = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name ) );
    if ( ! $exists ) return new WP_Error( 'kyasshu_autoload', __( 'This option does not exist (any more).', 'kyasshu' ) );

    wp_set_option_autoload( $name, $autoload );

    $changed = (array) kyasshu_get_setting( 'kyasshu_autoload_off', [] );
    if ( $autoload ) {
        $changed = array_values( array_diff( $changed, [ $name ] ) );
    } elseif ( ! in_array( $name, $changed, true ) ) {
        $changed[] = $name;
    }
    kyasshu_update_setting( 'kyasshu_autoload_off', $changed );
    kyasshu_log( 'AUTOLOAD ' . ( $autoload ? 'on' : 'off' ) . ': ' . $name );
    return true;
}

/* =================================================================
 * Orphaned data
 * ================================================================= */

/**
 * The kinds of orphaned rows: meta of posts, comments, terms and users that no longer exist,
 * and term relationships of deleted posts (links of the old link manager are left alone).
 * Each entry: table, id column, FROM ... WHERE part that selects the orphans.
 */
function kyasshu_orphan_kinds(): array {
    global $wpdb;
    return [
        'postmeta'    => [ 'label' => __( 'Post meta of deleted posts', 'kyasshu' ),        'table' => $wpdb->postmeta,    'id' => 'meta_id',
                           'from' => "{$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.ID IS NULL" ],
        'commentmeta' => [ 'label' => __( 'Comment meta of deleted comments', 'kyasshu' ),  'table' => $wpdb->commentmeta, 'id' => 'meta_id',
                           'from' => "{$wpdb->commentmeta} m LEFT JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_ID IS NULL" ],
        'termmeta'    => [ 'label' => __( 'Term meta of deleted terms', 'kyasshu' ),        'table' => $wpdb->termmeta,    'id' => 'meta_id',
                           'from' => "{$wpdb->termmeta} m LEFT JOIN {$wpdb->terms} t ON t.term_id = m.term_id WHERE t.term_id IS NULL" ],
        'usermeta'    => [ 'label' => __( 'User meta of deleted users', 'kyasshu' ),        'table' => $wpdb->usermeta,    'id' => 'umeta_id',
                           'from' => "{$wpdb->usermeta} m LEFT JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE u.ID IS NULL" ],
        'relations'   => [ 'label' => __( 'Term relationships of deleted posts', 'kyasshu' ), 'table' => $wpdb->term_relationships, 'id' => '',
                           'from' => "{$wpdb->term_relationships} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.object_id INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = m.term_taxonomy_id WHERE p.ID IS NULL AND tt.taxonomy <> 'link_category'" ],
    ];
}

/**
 * Counts orphaned rows (read-only). On big sites this takes a few seconds, so it only runs
 * when asked for, and the result is kept for an hour.
 *
 * @return array<string,int>
 */
function kyasshu_orphans_count(): array {
    global $wpdb;
    $out = [];
    foreach ( kyasshu_orphan_kinds() as $key => $k ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- fixed query on core tables, no user input.
        $out[ $key ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$k['from']}" );
    }
    set_transient( 'kyasshu_orphans', [ 'time' => time(), 'counts' => $out ], HOUR_IN_SECONDS );
    return $out;
}

/**
 * Deletes orphaned rows in batches of 1000, at most about 20 seconds per call.
 *
 * @return array{deleted:int,done:bool}
 */
function kyasshu_orphans_delete(): array {
    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- batched cleanup on core tables; IDs are cast to integers.
    $deadline = microtime( true ) + 20;
    $deleted  = 0;
    $done     = true;
    foreach ( kyasshu_orphan_kinds() as $key => $k ) {
        while ( true ) {
            if ( microtime( true ) > $deadline ) {
                $done = false;
                break 2;
            }
            if ( $k['id'] !== '' ) {
                $ids = $wpdb->get_col( "SELECT m.{$k['id']} FROM {$k['from']} LIMIT 1000" );
                if ( empty( $ids ) ) break;
                $deleted += (int) $wpdb->query( "DELETE FROM {$k['table']} WHERE {$k['id']} IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' );
            } else {
                // Term relationships have no id column of their own: delete by (object, term) pairs
                $rows = $wpdb->get_results( "SELECT m.object_id, m.term_taxonomy_id FROM {$k['from']} LIMIT 1000" );
                if ( empty( $rows ) ) break;
                $pairs = implode( ',', array_map( static fn( $r ) => '(' . (int) $r->object_id . ',' . (int) $r->term_taxonomy_id . ')', $rows ) );
                $deleted += (int) $wpdb->query( "DELETE FROM {$k['table']} WHERE (object_id, term_taxonomy_id) IN ($pairs)" );
            }
        }
    }
    // phpcs:enable
    if ( $deleted ) kyasshu_flush_meta_cache();
    delete_transient( 'kyasshu_orphans' );
    kyasshu_log( "ORPHANS: $deleted rows deleted" . ( $done ? '' : ' (time limit, more left)' ) );
    return [ 'deleted' => $deleted, 'done' => $done ];
}

/**
 * Rows were deleted with SQL, past the WordPress API: drop the cached copies of meta data, terms
 * and term relationships from a persistent object cache, so it does not keep serving them.
 * Uses flush_group where the cache supports it (Kyasshu's drop-in does), else a full flush.
 */
function kyasshu_flush_meta_cache(): void {
    if ( ! wp_using_ext_object_cache() ) return;
    if ( ! function_exists( 'wp_cache_supports' ) || ! wp_cache_supports( 'flush_group' ) ) {
        wp_cache_flush();
        return;
    }
    $groups = [ 'post_meta', 'comment_meta', 'term_meta', 'user_meta', 'terms', 'term-queries', 'posts', 'post-queries' ];
    // Term relationships are cached per taxonomy ("category_relationships", ...)
    foreach ( get_taxonomies() as $tax ) $groups[] = $tax . '_relationships';
    foreach ( array_unique( $groups ) as $group ) wp_cache_flush_group( $group );
    wp_cache_set_last_changed( 'terms' );
    wp_cache_set_last_changed( 'posts' );
}

