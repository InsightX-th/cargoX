<?php
/**
 * Plugin Name: CargoX
 * Plugin URI:  https://insightx.in.th/
 * Version:     1.1.20
 * Requires at least: 7.0
 * Requires PHP: 7.4
 * Author:      InsightX
 * Author URI:  https://www.insightx.in.th
 * Text Domain: cargo
 * Domain Path: /languages
 * Description: Offload media and server folders to S3-compatible storage with CDN delivery and provider migration, plus File Manager, PDF compression, full-site backup and a user guide — by InsightX (formerly InsightX AllHub)
 * License:     GPLv3 or later
 * Update URI:  https://github.com/InsightX-th/cargo
 *
 * Copyright (C) 2026 InsightX. Original work — not derived from any third-party plugin.
 * CargoX (formerly Cargo / InsightX AllHub / InsightX Offload) is a fork of InsightX Storage (same DB identifiers: options,
 * postmeta, ledger table, cron hooks, AJAX actions), so it can be swapped in
 * for the original plugin without re-offloading anything. Deactivate the
 * original before activating this one — running both would double-hook the
 * same data.
 *
 * This program is free software: you can redistribute it and/or modify it under
 * the terms of the GNU General Public License as published by the Free Software
 * Foundation, either version 3 of the License, or (at your option) any later version.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/*
 * Renamed InsightX Offload (folder insightx-offload) → InsightX AllHub
 * (insightx-allhub) → Cargo (cargo) → CargoX. They carry the same ISXM_* classes,
 * so they must never load together. While an old copy is still active (or has
 * already loaded, as on the request that activates this one) stand aside, and
 * on activation deactivate the old copies — the next request runs CargoX on the
 * same data.
 */
if ( ! function_exists( 'isxm_old_plugins_active' ) ) {
    function isxm_old_plugins() {
        return [ 'insightx-offload/insightx-offload.php', 'insightx-allhub/insightx-allhub.php' ];
    }
    function isxm_old_plugins_active() {
        $active   = (array) get_option( 'active_plugins', [] );
        $sitewide = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', [] ) : [];
        foreach ( isxm_old_plugins() as $old ) {
            if ( in_array( $old, $active, true ) || isset( $sitewide[ $old ] ) ) return true;
        }
        return false;
    }
}
if ( defined( 'ISXM_PLUGIN_DIR' ) || isxm_old_plugins_active() ) {
    register_activation_hook( __FILE__, function ( $network_wide ) {
        deactivate_plugins( isxm_old_plugins(), true, $network_wide );
    } );
    $isxm_notice = function () {
        echo '<div class="notice notice-warning"><p><strong>CargoX:</strong> '
            . esc_html__( 'InsightX AllHub (formerly InsightX Offload) is now CargoX. Deactivate and delete the old plugin — CargoX starts on the next page load with all your settings, offloaded files and backups.', 'cargo' )
            . '</p></div>';
    };
    add_action( 'admin_notices', $isxm_notice );
    add_action( 'network_admin_notices', $isxm_notice );
    return;
}

define( 'ISXM_PLUGIN_DIR', trailingslashit( plugin_dir_path( __FILE__ ) ) );
define( 'ISXM_PLUGIN_URL', trailingslashit( plugin_dir_url( __FILE__ ) ) );
define( 'ISXM_PLUGIN_VERSION', '1.1.20' );

/*
 * GitHub update checker.
 *
 * The plugin is not on wordpress.org, so nothing would otherwise tell
 * WordPress that a newer version exists — releases were built and tagged,
 * and every site kept sitting on whatever was installed by hand.
 *
 * enableReleaseAssets() points the checker at the zip attached to each
 * GitHub Release (built by .github/workflows/release.yml from the tag),
 * not at a tarball of the branch, so what a site installs is exactly what
 * was released. The repository is public; no authentication is involved.
 */
require_once ISXM_PLUGIN_DIR . 'libs/plugin-update-checker/plugin-update-checker.php';

$isxm_update_checker = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
    'https://github.com/InsightX-th/cargo',
    __FILE__,
    'cargo'
);
$isxm_update_checker->getVcsApi()->enableReleaseAssets();

// Not hosted on wordpress.org, so WP never fetches a language pack for this
// plugin — load the bundled languages/*.mo ourselves. English is the source
// language; any locale without a .mo falls back to it.
add_action( 'init', function () {
    load_plugin_textdomain( 'cargo', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

$isxm_files_to_load = [
    'includes/class-isxm-crypto.php',
    'includes/class-isxm-connections.php',
    'includes/class-isxm-settings.php',
    'includes/class-isxm-client.php',
    'includes/class-isxm-db-rewriter.php',
    'includes/class-isxm-offload.php',
    'includes/class-isxm-migrate.php',
    'includes/class-isxm-migrate-queue.php',
    'includes/class-isxm-migration-store.php',
    'includes/class-isxm-migration-pipeline.php',
    'includes/class-isxm-sync.php',
    'includes/class-isxm-items.php',
    'includes/class-isxm-job.php',
    'includes/class-isxm-background.php',
    'includes/class-isxm-wc-downloads.php',
    'includes/class-isxm-assets.php',
    'includes/class-isxm-pdf.php',
    'includes/class-isxm-tools.php',
    'includes/class-isxm-admin.php',
    'includes/class-isxm-file-manager.php',
    'includes/class-isxm-file-manager-access.php',
    'includes/class-isxm-file-manager-admin.php',
    'includes/class-isxm-media-library.php',
    'includes/class-isxm-letter-avatars.php',
    'includes/class-isxm-cli.php',
    'includes/class-isxm-cli-connection.php',
    'includes/class-isxm-cli-job.php',
];

foreach ( $isxm_files_to_load as $isxm_file ) {
    if ( file_exists( ISXM_PLUGIN_DIR . $isxm_file ) ) {
        require_once ISXM_PLUGIN_DIR . $isxm_file;
    }
}

// Backup (formerly the separate InsightX Backup plugin) — see modules/backup/load.php.
if ( require ISXM_PLUGIN_DIR . 'modules/backup/load.php' ) {
    register_activation_hook( __FILE__, 'isx_activate' );
    // As the standalone plugin did: no scheduled-backup event left behind
    // with nothing to run it (it is put back from the saved schedule later).
    register_deactivation_hook( __FILE__, 'isx_deactivate' );
}

/**
 * Custom error logger for CargoX (forked from InsightX Storage's
 * logger — same option sink `isxs_log`, so historical entries carry over).
 *
 * Two sinks: WP_DEBUG's error_log (dev) and a persistent option-based log
 * (always on) so important events — sync mismatches, failed remote deletes,
 * offload errors on libraries too big to scroll — survive even when
 * WP_DEBUG is off. The persistent log is capped, and consecutive identical
 * messages collapse into one entry with a counter instead of flooding it.
 *
 * @param mixed $message The message to log.
 */
if ( ! function_exists( 'isxm_log_error' ) ) {
    function isxm_log_error( $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            if ( is_array( $message ) || is_object( $message ) ) {
                error_log( '[CargoX Debug] ' . print_r( $message, true ) );
            } else {
                error_log( '[CargoX Debug] ' . $message );
            }
        }

        $text = ( is_array( $message ) || is_object( $message ) ) ? print_r( $message, true ) : (string) $message;
        if ( $text === '' ) {
            return;
        }

        $log = get_option( 'isxs_log', [] );
        if ( ! is_array( $log ) ) {
            $log = [];
        }
        $now = time();
        $last_index = count( $log ) - 1;
        // Collapse repeats within the same hour into one counted entry.
        if ( $last_index >= 0 && isset( $log[ $last_index ]['message'] ) && $log[ $last_index ]['message'] === $text ) {
            $prev_time = strtotime( (string) $log[ $last_index ]['time'] );
            if ( $prev_time !== false && ( $now - $prev_time ) < 3600 ) {
                $log[ $last_index ]['count'] = (int) ( $log[ $last_index ]['count'] ?? 1 ) + 1;
                $log[ $last_index ]['time']  = gmdate( 'Y-m-d H:i:s', $now );
                update_option( 'isxs_log', $log, false );
                return;
            }
        }
        $log[] = [
            'time'    => gmdate( 'Y-m-d H:i:s', $now ),
            'message' => mb_substr( $text, 0, 1000 ),
            'count'   => 1,
        ];
        $log = array_slice( $log, -200 );
        update_option( 'isxs_log', $log, false );
    }
}

// Deferred to plugins_loaded — this file loads before wp-includes/pluggable.php
// (wp_salt(), used by ISXM_Crypto), so calling anything that decrypts a
// secret here at file-scope would fatal. plugins_loaded also runs after
// isxm_log_error() above is defined, which maybe_migrate_legacy() can call.
add_action( 'plugins_loaded', function () {
    // Drop-in guard: this fork shares every DB identifier with InsightX
    // Storage (options, postmeta, ledger table, cron hooks, AJAX actions).
    // Running both at once would double-hook the same data and double-run
    // background jobs — refuse to boot and tell the admin which plugin to
    // deactivate instead.
    if ( defined( 'ISXS_PLUGIN_VERSION' ) || class_exists( 'ISXS_Offload' ) || class_exists( 'ISXS_Tools' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p><strong>CargoX:</strong> '
                . wp_kses(
                    __( 'InsightX Storage is still active — both plugins share the same data (options / postmeta / ledger table) and must never run together. Please <strong>deactivate InsightX Storage</strong> first, then re-activate CargoX. All existing data is picked up immediately, nothing needs to be offloaded again.', 'cargo' ),
                    [ 'strong' => [] ]
                )
                . '</p></div>';
        } );
        return;
    }

    if ( class_exists( 'ISXM_Connections' ) ) {
        ISXM_Connections::maybe_migrate_legacy();
    }
    // Creates/upgrades the offload ledger table. One option read when the
    // schema is already current, so it is safe on every request — and it
    // has to be here rather than on activation, because an update
    // installed over an active plugin never fires the activation hook.
    if ( class_exists( 'ISXM_Items' ) ) {
        ISXM_Items::maybe_install();
    }
    // v0.1.8 shipped a daily auto-check cron; the feature is gone (the UI
    // keeps only the manual sync button) — clear any leftover event once
    // so it doesn't keep firing as an orphaned no-op.
    if ( get_option( 'isxs_sync_auto_check_cleaned' ) !== '1' ) {
        wp_clear_scheduled_hook( 'isxs_sync_daily_check' );
        update_option( 'isxs_sync_auto_check_cleaned', '1', true );
    }
    // v0.2.0 moved bulk runs onto server-side job records (isxs_jobs); the
    // browser-driven progress option they replaced is dead weight in the
    // options table on every upgraded site.
    if ( get_option( 'isxs_bulk_progress_cleaned' ) !== '1' ) {
        delete_option( 'isxs_bulk_progress' );
        update_option( 'isxs_bulk_progress_cleaned', '1', true );
    }

    // Up to 1.1.2 every Migrate run left all of its work rows behind for
    // good (millions on a large library). Queue one purge of whatever no
    // live run needs; it reschedules itself until the table is clean.
    if ( get_option( 'isxs_migration_purge_queued' ) !== '1' && class_exists( 'ISXM_Migration_Store' ) ) {
        ISXM_Migration_Store::schedule_purge();
        update_option( 'isxs_migration_purge_queued', '1', true );
    }

    // Options read on every request were stored non-autoloaded — one
    // SELECT each per page view. Flip the rows that already exist, once.
    if ( get_option( 'isxs_autoload_fixed' ) !== '1' ) {
        if ( function_exists( 'wp_set_options_autoload' ) ) {
            wp_set_options_autoload( [ 'isxs_settings', 'isxs_connections', 'isxs_connections_migrated', 'isxs_items_db_version',
                'isxs_items_backfilled', 'isxs_sync_auto_check_cleaned', 'isxs_bulk_progress_cleaned' ], true );
        }
        update_option( 'isxs_autoload_fixed', '1', true );
    }

    // Boot the plugin proper. Needs to live here (not file-scope) so the
    // drop-in guard above can veto it when the original plugin is active.
    if ( class_exists( 'ISXM_Offload' ) ) new ISXM_Offload();
    if ( class_exists( 'ISXM_Tools' ) )   new ISXM_Tools();
    // Must load on every request, not just admin ones: the loopback runner
    // arrives at admin-ajax.php unauthenticated, and WP-Cron fires the
    // healthcheck from the front end.
    if ( class_exists( 'ISXM_Background' ) ) new ISXM_Background();
    if ( class_exists( 'ISXM_Admin' ) )   new ISXM_Admin();
    if ( is_admin() && class_exists( 'ISXM_File_Manager_Admin' ) ) new ISXM_File_Manager_Admin();
    if ( is_admin() && class_exists( 'ISXM_Media_Library' ) ) new ISXM_Media_Library();
    if ( class_exists( 'ISXM_Assets' ) )  new ISXM_Assets();
    if ( class_exists( 'ISXM_Letter_Avatars' ) ) new ISXM_Letter_Avatars();
    // Paid downloads are served as short-lived signed links, never as the
    // plain bucket URL (see ISXM_WC_Downloads::presign_download_path()).
    if ( class_exists( 'ISXM_WC_Downloads' ) ) {
        add_filter( 'woocommerce_file_download_path', [ 'ISXM_WC_Downloads', 'presign_download_path' ], 20 );
    }
} );

register_uninstall_hook( __FILE__, 'isxm_plugin_uninstall' );

function isxm_plugin_uninstall() {
    delete_option( 'isxs_settings' );
    delete_option( 'isxs_connections' );
    delete_option( 'isxs_connection_status' );
    delete_option( 'isxs_connections_migrated' );
    delete_option( 'isxs_conn_status' );
    delete_option( 'isxs_source_conn_status' );
    delete_option( 'isxs_bulk_progress' );
    delete_option( 'isxs_bulk_progress_cleaned' );
    delete_option( 'isxs_jobs' );
    delete_option( 'isxs_migrate_last' );
    delete_option( 'isxs_server_manifest' );
    delete_option( 'isxs_fm_access' );
    delete_option( 'isxs_pdf_compressed' );
    delete_option( 'isxs_pdf_saved' );
    delete_option( 'isxs_pdf_auto_failed' );
    wp_clear_scheduled_hook( 'isxs_pdf_folder_watch' );
    delete_transient( 'isxs_server_folder_stats' );
    delete_option( 'isxs_items_db_version' );
    delete_option( 'isxs_items_backfilled' );
    delete_option( 'isxs_bg_token' );
    delete_option( 'isxs_log' );
    delete_option( 'isxs_sync_last_check' );
    wp_clear_scheduled_hook( 'isxs_sync_daily_check' );
    wp_clear_scheduled_hook( 'isxs_server_folders_watch' );
    delete_transient( 'isxs_stats_cache' );
    delete_transient( 'isxs_bg_lock' );
    delete_transient( 'isxs_bg_loopback' );
    wp_clear_scheduled_hook( 'isxs_bg_healthcheck' );
    delete_metadata( 'post', 0, '_isxs_offload', '', true );
    delete_metadata( 'post', 0, '_isxs_offload_error', '', true );
    // Written by the Sync tool's cleanup; it was the one tracking meta the
    // uninstall left behind on every attachment it had flagged.
    delete_metadata( 'post', 0, '_isxs_data_loss', '', true );

    global $wpdb;
    $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}isxs_items" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- table name from $wpdb->prefix, uninstall cleanup
    $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}isxs_migration_paths, {$wpdb->prefix}isxs_migration_work" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- table names from $wpdb->prefix, uninstall cleanup
    delete_option( 'isxs_migration_schema' );
    delete_option( 'isxs_migration_index_ready' );
    delete_option( 'isxs_autoload_fixed' );
    delete_option( 'isxs_migration_purge_queued' );
    wp_clear_scheduled_hook( 'isxs_migration_purge' );
}

add_action( 'added_post_meta', [ 'ISXM_Migration_Store', 'meta_changed' ], 10, 4 );
add_action( 'updated_post_meta', [ 'ISXM_Migration_Store', 'meta_changed' ], 10, 4 );
add_action( 'deleted_post_meta', [ 'ISXM_Migration_Store', 'meta_changed' ], 10, 4 );
add_action( 'delete_attachment', [ 'ISXM_Migration_Store', 'delete_attachment' ] );
// Closure, not the method: do_action() hands an arg-less cron hook an empty
// string, which would land in purge()'s $budget.
add_action( ISXM_Migration_Store::PURGE_HOOK, function () { ISXM_Migration_Store::purge(); } );

// Every core meta prime (WP_Query, the Media Library list and grid, product
// loops) also loads those attachments' ledger rows in one query, instead of
// one SELECT per image when its URL is built. All ids go in unfiltered: the
// ledger lookup is one indexed IN() either way and non-attachments simply
// cache as "no row" — the old get_post_type() filter cost one SELECT per id
// whenever the post itself was not cached yet (ids-only queries, WooCommerce).
add_filter( 'update_post_metadata_cache', function ( $check, $ids ) {
    if ( ISXM_Items::ready() ) {
        ISXM_Items::prime( (array) $ids );
    }
    return $check;
}, 10, 2 );
