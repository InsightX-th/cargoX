<?php
/**
 * Copyright (C) 2026 InsightX. GPLv3 or later. Original work by InsightX.
 *
 * ISXM_Admin — Admin page for Cargo (top-level menu).
 *
 * Single-page app-style UI: sidebar navigation (Media / Connections /
 * Assets / Tools / Migrate / Support), card layout, toggle switches,
 * live URL preview and AJAX save — no full-page reloads.
 *
 * @since 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class ISXM_Admin {

    const PAGE_SLUG = 'cargo';
    const GUIDE_SLUG = 'cargo-guide';

    private $guide_hook = '';

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'register_menu' ] );
        // Append help after File Manager (20) and Backup (30).
        add_action( 'admin_menu', [ $this, 'register_guide_menu' ], 99 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
    }

    public function register_menu() {
        add_menu_page(
            __( 'CargoX', 'cargo' ),
            __( 'CargoX', 'cargo' ),
            'manage_options',
            self::PAGE_SLUG,
            [ $this, 'render_page' ],
            'dashicons-cloud-upload',
            77 // Right after InsightX Backup (76) — keeps the InsightX tools together.
        );
        // Same slug as the parent: renames the first sub-item (WordPress
        // would repeat "Cargo") now that File Manager sits under it.
        add_submenu_page( self::PAGE_SLUG, __( 'CargoX', 'cargo' ), __( 'Offload', 'cargo' ), 'manage_options', self::PAGE_SLUG, [ $this, 'render_page' ] );
    }

    public function register_guide_menu() {
        $this->guide_hook = add_submenu_page( self::PAGE_SLUG, __( 'User Guide', 'cargo' ), __( 'User Guide', 'cargo' ), 'manage_options', self::GUIDE_SLUG, [ $this, 'render_guide_page' ] );
    }

    public function enqueue_assets( $hook ) {
        if ( $this->guide_hook && $hook === $this->guide_hook ) {
            wp_enqueue_style( 'isxs-admin', ISXM_PLUGIN_URL . 'assets/css/admin.css', [], filemtime( ISXM_PLUGIN_DIR . 'assets/css/admin.css' ) );
            wp_enqueue_style( 'isxs-user-guide', ISXM_PLUGIN_URL . 'assets/css/user-guide.css', [ 'isxs-admin' ], filemtime( ISXM_PLUGIN_DIR . 'assets/css/user-guide.css' ) );
            wp_enqueue_script( 'isxs-user-guide', ISXM_PLUGIN_URL . 'assets/js/user-guide.js', [], filemtime( ISXM_PLUGIN_DIR . 'assets/js/user-guide.js' ), true );
            return;
        }

        if ( $hook !== 'toplevel_page_' . self::PAGE_SLUG ) {
            return;
        }

        // filemtime() instead of the static ISXM_PLUGIN_VERSION constant so
        // browsers pick up admin.css/admin.js changes immediately on the
        // next load instead of serving a stale cached copy forever (the
        // version query string only changes when the file's content does).
        wp_enqueue_style( 'isxs-admin', ISXM_PLUGIN_URL . 'assets/css/admin.css', [], filemtime( ISXM_PLUGIN_DIR . 'assets/css/admin.css' ) );
        wp_enqueue_script( 'isxs-admin', ISXM_PLUGIN_URL . 'assets/js/admin.js', [ 'jquery' ], filemtime( ISXM_PLUGIN_DIR . 'assets/js/admin.js' ), true );

        // An upgraded site still has its tracking records only in postmeta;
        // this kicks off the one-time copy into the ledger the first time an
        // admin opens the page. Everything keeps working on the old path
        // until it finishes, so there is nothing to wait for.
        ISXM_Tools::maybe_start_backfill();

        $settings = ISXM_Settings::all();
        $stats    = ISXM_Tools::get_stats();

        wp_localize_script( 'isxs-admin', 'isxsAdmin', [
            'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
            'nonce'       => wp_create_nonce( ISXM_Tools::NONCE_ACTION ),
            'sourceMedia' => ISXM_Settings::get( 'source_prefix' ),
            'uploadsPath' => ISXM_Settings::uploads_relative(),
            'stats'       => $stats,
            'configured'  => ISXM_Settings::is_configured(),
            'hasSecret'   => $settings['secret_key'] !== '',
            'siteHost'    => wp_parse_url( site_url(), PHP_URL_HOST ),
            // Where a run's failures can be inspected one by one.
            'mediaFailedUrl' => admin_url( 'upload.php?mode=list&isxs_status=failed' ),
            'connections' => ISXM_Connections::js_data(),
            // slug => inline SVG brand marks, so the JS picker dropdown can
            // render provider logos without duplicating the SVG source.
            'providerLogos' => $this->provider_logo_map(),
            // BCP 47 tag for the date/time formatting in admin.js.
            'locale'     => str_replace( '_', '-', get_user_locale() ),
            'i18n'       => [
                'saving'        => __( 'Saving…', 'cargo' ),
                'saved'         => __( 'Saved ✓', 'cargo' ),
                'save'          => __( 'Save Settings', 'cargo' ),
                'connSave'      => __( 'Save', 'cargo' ),
                'testing'       => __( 'Testing…', 'cargo' ),
                'loading'       => __( 'Loading…', 'cargo' ),
                'noData'        => __( 'No leftover migration data', 'cargo' ),
                'loadFailed'    => __( 'Could not read the migration data', 'cargo' ),
                'colRun'        => __( 'Run (started)', 'cargo' ),
                'colStatus'     => __( 'Status', 'cargo' ),
                'colTotal'      => __( 'Total', 'cargo' ),
                'kindUrl'       => __( 'Links (url)', 'cargo' ),
                'kindReplay'    => __( 'Already moved (replay)', 'cargo' ),
                'kindGuid'      => __( 'GUID', 'cargo' ),
                'kindCleanup'   => __( 'Files to delete (cleanup)', 'cargo' ),
                'runLive'       => __( 'Current run — kept', 'cargo' ),
                'runOld'        => __( 'Old run — can be cleared', 'cargo' ),
                'unknownDate'   => __( 'Unknown date', 'cargo' ),
                'colOld'        => __( 'Old URL', 'cargo' ),
                'colNew'        => __( 'New URL', 'cargo' ),
                'colUrl'        => __( 'URL', 'cargo' ),
                'colMedia'      => __( 'Media', 'cargo' ),
                'colFile'       => __( 'File', 'cargo' ),
                'fileExists'    => __( 'Still on the server', 'cargo' ),
                'fileGone'      => __( 'Already deleted', 'cargo' ),
                /* translators: 1: kind name, 2: run start date */
                'sampleTitle'   => __( '%1$s — run of %2$s', 'cargo' ),
                'reoptTitle'    => __( 'Re-optimize existing images?', 'cargo' ),
                'reoptBody'     => __( 'Every image in the Media Library is resized and recompressed to the current settings, replacing its file. This cannot be undone — keep a backup of wp-content/uploads first', 'cargo' ),
                /* translators: 1: images checked so far, 2: images in total, 3: images changed */
                'reoptProgress' => __( 'Checked %1$s / %2$s images · %3$s optimized', 'cargo' ),
                'reoptStop'     => __( 'Stop', 'cargo' ),
                'reoptDone'     => __( 'Existing images re-optimized. If the site is behind a CDN (e.g. Cloudflare), purge its cache — the files keep their URLs, so visitors may see the old ones until then', 'cargo' ),
                'reoptStopped'  => __( 'Stopped — press the button again to continue', 'cargo' ),
                'reoptFailed'   => __( 'Could not re-optimize the images', 'cargo' ),
                'clearTitle'    => __( 'Clear old migration data?', 'cargo' ),
                'clearBody'     => __( 'Deletes the working notes of migrations that finished or were cancelled. Files on the bucket and URLs on the site are not touched. This cannot be undone', 'cargo' ),
                'clearBodyKeep' => __( 'A migration that can still be resumed keeps its own data; only older runs are deleted', 'cargo' ),
                'clearing'      => __( 'Clearing…', 'cargo' ),
                /* translators: 1: rows deleted so far, 2: rows to delete */
                'clearProgress' => __( 'Deleted %1$s / %2$s rows', 'cargo' ),
                'clearStop'     => __( 'Stop clearing', 'cargo' ),
                'clearStopped'  => __( 'Stopped — the rest is cleared in the background, or press Clear again', 'cargo' ),
                'cleared'       => __( 'Old migration data cleared', 'cargo' ),
                'clearedChunked' => __( 'Part cleared — the rest continues in the background', 'cargo' ),
                'clearFailed'   => __( 'Could not clear the migration data', 'cargo' ),
                'confirmCleanLocal' => __( "Delete the server copies of media already in the bucket?\n\nOnly files confirmed in the bucket are deleted; pages keep loading them from the bucket. Keep a backup first", 'cargo' ),
                'confirmCleanServer' => __( "Delete the verified server copies in %s, including its subfolders?\n\nThe copies on the bucket are kept.", 'cargo' ),
                'chooseCleanupFolder' => __( 'Choose a folder within the server folders configured for offload.', 'cargo' ),
                'serverCleanupResult' => __( '%1$s · %2$s server copies deleted · %3$s freed · %4$s skipped', 'cargo' ),
                'serverCleanupVerifying' => __( 'Checking bucket copies…', 'cargo' ),
                'serverCleanupRemoving' => __( 'Deleting verified server copies…', 'cargo' ),
                'confirmRemove' => __( "Remove all files from the bucket?\n\nFiles missing from the server will be downloaded back before removal, but always keep a backup first", 'cargo' ),
                'working'       => __( 'Working…', 'cargo' ),
                'done'          => __( 'Done ✓', 'cargo' ),
                'error'         => __( 'An error occurred', 'cargo' ),
                'stop'          => __( 'Stop', 'cargo' ),
                'stopping'      => __( 'Stopping…', 'cargo' ),
                'stopped'       => __( 'Stopped', 'cargo' ),
                'cancel'        => __( 'Cancel', 'cargo' ),
                'cancelling'    => __( 'Cancelling…', 'cargo' ),
                // Cancel throws the resume cursor away, so it asks first —
                // "Stop" is the one that is always safe.
                'confirmCancel' => __( "Cancel this job?\n\nWork already done stays intact, but the saved checkpoint is deleted — the next run will scan from the beginning", 'cargo' ),
                // A run whose driver went quiet (loopback killed, PHP fatal,
                // server restart). Nothing is lost — the cursor is in the
                // database and the healthcheck picks it back up.
                'stalled'       => __( 'Stalled — waiting for a worker', 'cargo' ),
                'workerWaiting' => __( 'Stalled — waiting for the current worker lease', 'cargo' ),
                'restartSent'   => __( 'Stalled — restart request sent', 'cargo' ),
                'resume'        => __( 'Resume', 'cargo' ),
                'connecting'    => __( 'Connecting…', 'cargo' ),
                'retrying'      => __( 'Connection hiccup — retrying', 'cargo' ),
                'connectionLost' => __( 'The connection dropped several times in a row — paused here. All work so far is saved; click "Resume" to continue from the same point', 'cargo' ),
                // Bulk tools now run server-side; these cover the states
                // only the job records can be in.
                'counting'      => __( 'Counting files in the source bucket…', 'cargo' ),
                // The final one-pass DB URL rewrite at the end of an offload
                // run — uploads are all done, the bar sits near 100% while
                // this phase rewrites stored URLs table by table.
                'indexing'      => __( 'Building attachment index…', 'cargo' ),
                'finalizing'    => __( 'Finalizing migration…', 'cargo' ),
                'copyingExtras' => __( 'Copying extra folders… %s files', 'cargo' ),
                'folderLoading' => __( 'Loading folders…', 'cargo' ),
                'folderEmpty'   => __( 'No sub-folders here', 'cargo' ),
                'folderMore'    => __( 'Showing the first folders only — type deeper paths by hand', 'cargo' ),
                'folderMedia'   => __( 'Media Library', 'cargo' ),
                'folderOpen'    => __( 'Open', 'cargo' ),
                'folderRemove'  => __( 'Remove', 'cargo' ),
                /* translators: 1: rows done, 2: rows in total */
                'finalizeGuid'    => __( 'updating GUIDs %1$s/%2$s', 'cargo' ),
                /* translators: 1: files checked, 2: files in total */
                'finalizeCleanup' => __( 'removing local copies %1$s/%2$s', 'cargo' ),
                'rewriting'     => __( 'Writing URLs to the database…', 'cargo' ),
                'findingSizes'  => __( 'Looking for sizes that never reached the bucket…', 'cargo' ),
                'keepTabOpen'   => __( 'This site cannot call itself — keep this page open until the job finishes', 'cargo' ),
                'sessionExpired' => __( 'Session expired or logged out — refresh this page and try again (all work so far is saved)', 'cargo' ),
                'connNotConfigured' => __( 'This provider is not configured yet — set it up in the “Connections” tab', 'cargo' ),
                'connOk'            => __( 'Connected successfully', 'cargo' ),
                'connFailed'        => __( 'Connection failed', 'cargo' ),
                'connUntested'      => __( 'Connection not tested yet', 'cargo' ),
                /* translators: %s: storage provider name */
                'disconnectTitle'   => __( 'Disconnect %s?', 'cargo' ),
                'disconnectBody'    => __( 'The saved keys will be deleted from this site and every field on this card will be cleared — note down the Endpoint, Region and Bucket if you plan to reconnect. Files on the bucket are not deleted, and media already offloaded keeps its current URLs.', 'cargo' )
                    . "\n\n" . __( 'Until you reconnect, new uploads stay on the server, protected WooCommerce downloads that exist only on the bucket may not download, and deleting media leaves its files on the bucket.', 'cargo' ),
                'noBucket'          => __( '%s · (no bucket set)', 'cargo' ),
                'sampleProduct'     => __( 'product-name', 'cargo' ),
                'sampleTheme'       => __( 'theme-name', 'cargo' ),
                'items'             => __( '%s items', 'cargo' ),
                'elapsedParen'      => __( '%1$s (elapsed %2$s)', 'cargo' ),
                'elapsed'           => __( 'Elapsed %s', 'cargo' ),
                'eta'               => __( 'About %1$s left · done around %2$s', 'cargo' ),
                'doneIn'            => __( 'Done — took %s in total', 'cargo' ),
                'pausedAfter'       => __( 'Paused — %s elapsed', 'cargo' ),
                'cancelledAfter'    => __( 'Cancelled — after %s', 'cargo' ),
                'andMore'           => __( '…and %s more', 'cargo' ),
                'failedCount'       => __( '%s failed — ', 'cargo' ),
                'viewInMedia'       => __( 'View them on the Media page', 'cargo' ),
                'checkedToday'      => __( 'Last checked today', 'cargo' ),
                'checkedDaysAgo'    => __( 'Last checked %s days ago', 'cargo' ),
                'neverChecked'      => __( 'Never checked against the real bucket', 'cargo' ),
                'allMatch'          => __( 'Everything matches', 'cargo' ),
                'mismatch'          => __( 'Mismatches found', 'cargo' ),
                'staleCheck'        => __( ' — a while ago, check again', 'cargo' ),
                'otherJobRunning'   => __( 'Another job is running — stop it before starting a new one', 'cargo' ),
                'timeAt'            => __( '%s', 'cargo' ),
                'tomorrowAt'        => __( 'tomorrow %s', 'cargo' ),
                'dateAt'            => __( '%1$s %2$s', 'cargo' ),
                'zeroSec'           => __( '0 sec', 'cargo' ),
                'hrMin'             => __( '%1$s hr %2$s min', 'cargo' ),
                'minSec'            => __( '%1$s min %2$s sec', 'cargo' ),
                'sec'               => __( '%s sec', 'cargo' ),
                'staleFound'        => __( '%s items with stale meta', 'cargo' ),
                'dataLossOf'        => __( 'of which %s are missing everywhere (see the red badge on the Media page)', 'cargo' ),
                'dataLoss'          => __( '%s items missing everywhere (see the red badge on the Media page)', 'cargo' ),
                'partialFound'      => __( '%s items with missing sizes', 'cargo' ),
                'orphanFound'       => __( '%s objects with no matching media', 'cargo' ),
                'outsideFound'      => __( '%s objects outside the prefix (left alone)', 'cargo' ),
                'clearStaleN'       => __( 'Clear stale meta (%s)', 'cargo' ),
                'clearStale'        => __( 'Clear stale meta', 'cargo' ),
                'deleteOrphansN'    => __( 'Delete orphan objects (%s)', 'cargo' ),
                'deleteOrphans'     => __( 'Delete orphan objects', 'cargo' ),
                'syncRun'           => __( 'Sync with bucket', 'cargo' ),
                'syncFailed'        => __( 'Sync failed', 'cargo' ),
                'syncing'           => __( 'Syncing…', 'cargo' ),
                'syncChecking'      => __( 'Checking against the bucket…', 'cargo' ),
                'syncScanning'      => __( 'Syncing with the real bucket…', 'cargo' ),
                'clearing'          => __( 'Clearing…', 'cargo' ),
                'staleCleared'      => __( 'Cleared stale meta for %s items — click “Start Offload” to upload them again', 'cargo' ),
                'confirmOrphans'    => __( "Delete all orphan objects from the bucket?\n\nEvery object under the current prefix that no media on THIS site uses will be deleted — including files another site keeps under the same prefix in this bucket (e.g. a staging copy). Objects outside the prefix are left alone. Always keep a backup first", 'cargo' ),
                'deleting'          => __( 'Deleting…', 'cargo' ),
                'orphanListing'     => __( 'Listing and deleting orphans…', 'cargo' ),
                'orphansDeleted'    => __( 'Deleted %s orphan objects — the bucket is clean', 'cargo' ),
            ],
        ] );
    }

    public function render_guide_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        require ISXM_PLUGIN_DIR . 'includes/views/user-guide.php';
    }

    public function render_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $s     = ISXM_Settings::all();
        $stats = ISXM_Tools::get_stats();

        // Destination provider facts for the Storage/Delivery card heads.
        $isxm_providers = ISXM_Connections::providers();
        $isxm_pmeta     = isset( $isxm_providers[ $s['provider'] ] ) ? $isxm_providers[ $s['provider'] ] : $isxm_providers['custom'];
        $isxm_pconn     = ISXM_Connections::get( $s['provider'] );
        $isxm_pcfg      = ISXM_Connections::is_configured( $s['provider'] );
        $isxm_pst       = ISXM_Connections::status( $s['provider'] );
        $isxm_pok       = $isxm_pcfg && $isxm_pst['state'] === 'ok';

        $isxm_delivery_alert = '';
        if ( $s['deliver_enabled'] && ! $isxm_pok ) {
            $isxm_delivery_alert = __( 'Media delivery cannot be tested until storage connects successfully — see the "File Storage Settings" section on the left', 'cargo' );
        }
        ?>
        <div class="isxs-wrap" id="isxs-app">

            <header class="isxs-header">
                <div class="isxs-header-top">
                    <div class="isxs-header-brand">
                        <div class="isxs-logo" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 16.6A5 5 0 0 0 18 7h-1.3A7 7 0 1 0 5 15.7"/><path d="M12 12v9"/><path d="m8.5 17.5 3.5 3.5 3.5-3.5"/></svg>
                        </div>
                        <div>
                            <h1><?php esc_html_e( 'CargoX', 'cargo' ); ?></h1>
                            <p class="isxs-tagline"><?php esc_html_e( 'Media and server folders on cloud storage, with CDN delivery, File Manager and PDF compression', 'cargo' ); ?></p>
                        </div>
                    </div>

                    <div class="isxs-status-group">
                    <div class="isxs-status-wrap">
                        <button type="button" class="isxs-status-widget" aria-expanded="false">
                            <span class="isxs-status-text"><strong id="isxs-status-percent">0%</strong> Offloaded</span>
                            <span class="isxs-status-bar"><span class="isxs-status-bar-fill" id="isxs-status-fill"></span></span>
                            <span class="isxs-status-chev" aria-hidden="true">▾</span>
                        </button>
                        <div class="isxs-status-panel" id="isxs-status-panel" hidden>
                            <div class="isxs-status-panel-head">
                                <strong><?php esc_html_e( 'Offload Status', 'cargo' ); ?></strong>
                                <button type="button" class="isxs-status-refresh">
                                    <svg class="isxs-status-refresh-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/></svg>
                                    <?php esc_html_e( 'Refresh', 'cargo' ); ?>
                                </button>
                            </div>
                            <table class="isxs-status-table">
                                <thead>
                                    <tr><th><?php esc_html_e( 'Source', 'cargo' ); ?></th><th class="is-num"><?php esc_html_e( 'Offloaded', 'cargo' ); ?></th><th class="is-num"><?php esc_html_e( 'Remaining', 'cargo' ); ?></th></tr>
                                </thead>
                                <tbody id="isxs-status-rows">
                                    <tr>
                                        <td title="Media Library"><?php echo esc_html( ISXM_Settings::uploads_relative() ); ?></td>
                                        <td class="isxs-status-num" id="isxs-status-offloaded">0</td>
                                        <td class="isxs-status-num" id="isxs-status-remaining">0</td>
                                    </tr>
                                </tbody>
                            </table>
                            <div class="isxs-status-action">
                                <button type="button" class="isxs-btn isxs-btn-primary isxs-status-offload-btn"><?php printf( esc_html__( 'Offload Remaining %s items', 'cargo' ), '<span id="isxs-status-remaining-num">0</span>' ); ?></button>
                            </div>
                            <div class="isxs-status-foot"><?php printf( esc_html__( 'Total %1$s items · %2$s on the bucket', 'cargo' ), '<span id="isxs-status-total">0</span>', '<span id="isxs-status-onbucket">0</span>' ); ?></div>
                        </div>
                    </div>

                    <div class="isxs-status-wrap">
                        <button type="button" class="isxs-status-widget isxs-migrate-widget" aria-expanded="false">
                            <span class="isxs-status-text"><strong id="isxs-migrate-percent">0%</strong> <?php esc_html_e( 'Migrated', 'cargo' ); ?></span>
                            <span class="isxs-status-bar"><span class="isxs-status-bar-fill" id="isxs-migrate-fill"></span></span>
                            <span class="isxs-status-chev" aria-hidden="true">▾</span>
                        </button>
                        <div class="isxs-status-panel" id="isxs-migrate-panel" hidden>
                            <div class="isxs-status-panel-head">
                                <strong><?php esc_html_e( 'Migrate Status', 'cargo' ); ?></strong>
                            </div>
                            <table class="isxs-status-table">
                                <thead>
                                    <tr><th class="is-num"><?php esc_html_e( 'Migrated', 'cargo' ); ?></th><th class="is-num"><?php esc_html_e( 'Remaining', 'cargo' ); ?></th></tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="isxs-status-num" id="isxs-migrate-done">0</td>
                                        <td class="isxs-status-num" id="isxs-migrate-remaining">—</td>
                                    </tr>
                                </tbody>
                            </table>
                            <div class="isxs-status-action">
                                <button type="button" class="isxs-btn isxs-btn-primary isxs-migrate-open-btn"><?php esc_html_e( 'Open Migrate', 'cargo' ); ?></button>
                            </div>
                            <div class="isxs-status-foot" id="isxs-migrate-state" data-empty="<?php esc_attr_e( 'No migration yet', 'cargo' ); ?>"><?php esc_html_e( 'No migration yet', 'cargo' ); ?></div>
                        </div>
                    </div>
                    </div>
                </div>

                <nav class="isxs-nav" role="tablist">
                    <button type="button" class="isxs-nav-item is-active" data-tab="media" role="tab"><?php esc_html_e( 'Media', 'cargo' ); ?></button>
                    <button type="button" class="isxs-nav-item" data-tab="images" role="tab"><?php esc_html_e( 'Images & Files', 'cargo' ); ?></button>
                    <button type="button" class="isxs-nav-item" data-tab="assets" role="tab"><?php esc_html_e( 'Assets', 'cargo' ); ?></button>
                    <button type="button" class="isxs-nav-item" data-tab="tools" role="tab"><?php esc_html_e( 'Tools', 'cargo' ); ?></button>
                    <button type="button" class="isxs-nav-item" data-tab="migrate" role="tab"><?php esc_html_e( 'Migrate', 'cargo' ); ?></button>
                    <button type="button" class="isxs-nav-item" data-tab="connections" role="tab"><?php esc_html_e( 'Connections', 'cargo' ); ?></button>
                    <button type="button" class="isxs-nav-item" data-tab="support" role="tab"><?php esc_html_e( 'Support', 'cargo' ); ?></button>
                </nav>
            </header>

            <main class="isxs-main">

                    <!-- ============ MEDIA: Storage + Delivery settings ============ -->
                    <section class="isxs-tab is-active" data-tab-panel="media">

                        <div class="isxs-settings-grid">

                            <!-- Storage Settings card -->
                            <div class="isxs-card isxs-storage-card">
                                <div class="isxs-card-head">
                                    <div class="isxs-card-head-title" id="isxs-storage-head-title">
                                        <span class="isxs-provider-icon is-logo" id="isxs-storage-head-logo"><?php echo $this->provider_logo_svg( $s['provider'] ); ?></span>
                                        <div>
                                            <h2><?php esc_html_e( 'File Storage Settings', 'cargo' ); ?></h2>
                                            <p class="isxs-card-sub" id="isxs-storage-head-sub"><?php echo esc_html( $isxm_pmeta['label'] ); ?><?php echo $isxm_pconn['bucket'] !== '' ? ' · ' . esc_html( $isxm_pconn['bucket'] ) : ''; ?><?php echo $isxm_pconn['region'] !== '' ? ' · ' . esc_html( $isxm_pconn['region'] ) : ''; ?></p>
                                        </div>
                                    </div>
                                    <div class="isxs-card-head-actions">
                                        <?php $this->connection_status_line( $s['provider'], 'isxs-dest-status-badge' ); ?>
                                        <div class="isxs-picker" id="isxs-dest-provider-picker">
                                            <button type="button" class="isxs-picker-trigger" aria-haspopup="listbox" aria-expanded="false" aria-controls="isxs-dest-provider-menu">
                                                <span class="isxs-picker-selected">
                                                    <span class="isxs-provider-icon is-logo" id="isxs-dest-provider-selected-logo"><?php echo $this->provider_logo_svg( $s['provider'] ); ?></span>
                                                    <span class="isxs-picker-label" id="isxs-dest-provider-selected-label"><?php echo esc_html( $isxm_pmeta['label'] ); ?></span>
                                                </span>
                                                <svg class="isxs-picker-caret" viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path fill="currentColor" d="M4.5 6l3.5 3.5L11.5 6l1 1-4.5 4.5L3.5 7z"/></svg>
                                            </button>
                                            <ul class="isxs-picker-menu" id="isxs-dest-provider-menu" role="listbox" aria-label="<?php esc_attr_e( 'Choose a storage provider', 'cargo' ); ?>" hidden>
                                                <?php foreach ( $isxm_providers as $isxm_slug => $isxm_meta ) :
                                                    $isxm_sel_verified = ISXM_Connections::is_configured( $isxm_slug ) && ISXM_Connections::status( $isxm_slug )['state'] === 'ok';
                                                    ?>
                                                    <li role="option" data-provider="<?php echo esc_attr( $isxm_slug ); ?>" aria-selected="<?php echo $s['provider'] === $isxm_slug ? 'true' : 'false'; ?>" aria-disabled="<?php echo $isxm_sel_verified ? 'false' : 'true'; ?>" class="isxs-picker-option<?php echo $s['provider'] === $isxm_slug ? ' is-selected' : ''; ?><?php echo $isxm_sel_verified ? '' : ' is-disabled'; ?>">
                                                        <span class="isxs-provider-icon is-logo"><?php echo $this->provider_logo_svg( $isxm_slug ); ?></span>
                                                        <span class="isxs-picker-label"><?php echo esc_html( $isxm_meta['label'] ); ?></span>
                                                        <span class="isxs-picker-check">✓</span>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </div>
                                    </div>
                                </div>
                                <div class="isxs-card-body">
                                    <?php $this->toggle( 'offload_enabled', $s['offload_enabled'], __( 'Offload Media', 'cargo' ), __( 'Copy files to storage automatically: media right after upload, and new files in the folders chosen on the Offload media card every hour', 'cargo' ) ); ?>
                                    <?php $this->toggle( 'remove_local', $s['remove_local'], __( 'Remove Local Media', 'cargo' ), __( 'Delete the server copy once a file is confirmed in the bucket, to save disk space: media, and files in the folders chosen on the Offload media card (e.g. download/). File Manager still lists them with a cloud icon and opens them from the bucket. Files are only deleted while “Write permanent URLs to the database” or “Deliver Offloaded Media” is on. Note: image editing plugins need the server copy', 'cargo' ), 'warn' ); ?>
                                    <?php $this->toggle( 'persist_urls', $s['persist_urls'], __( 'Write permanent URLs to the database', 'cargo' ), __( 'Replace old media URLs stored in the database with bucket URLs. Offload and Migrate do this once at the end of each run', 'cargo' ) ); ?>
                                    <?php $this->toggle( 'use_prefix', $s['use_prefix'], __( 'Add Prefix to Bucket Path', 'cargo' ), __( 'Group this site\'s files under a prefix in the bucket', 'cargo' ) ); ?>
                                    <div class="isxs-field isxs-indent" id="isxs-prefix-field">
                                        <input type="text" id="isxs-prefix" value="<?php echo esc_attr( $s['prefix'] ); ?>" placeholder="wp-content/uploads/">
                                    </div>
                                    <?php $this->toggle( 'use_year_month', $s['use_year_month'], __( 'Add Year & Month to Bucket Path', 'cargo' ), __( 'Add the upload year/month to the path for extra organization', 'cargo' ) ); ?>
                                    <?php $this->toggle( 'use_object_version', $s['use_object_version'], __( 'Add Object Version to Bucket Path', 'cargo' ), __( 'Add a version number to the path so the CDN always serves the latest file', 'cargo' ) ); ?>
                                </div>
                            </div>

                            <!-- Folder structure card -->
                            <div class="isxs-card isxs-typefolder-card">
                                <div class="isxs-card-head">
                                    <div class="isxs-card-head-title">
                                        <div>
                                            <h2><?php esc_html_e( 'Folder Structure', 'cargo' ); ?></h2>
                                            <p class="isxs-card-sub"><?php esc_html_e( 'Group files in the bucket by content type', 'cargo' ); ?></p>
                                        </div>
                                    </div>
                                </div>
                                <div class="isxs-card-body">
                                    <?php $this->toggle( 'use_type_folder', $s['use_type_folder'], __( 'Folders by content type', 'cargo' ), __( 'Bucket folder name for each content type. Changes apply to new uploads only', 'cargo' ) ); ?>
                                    <div class="isxs-grid-2 isxs-indent" id="isxs-typefolder-fields">
                                        <?php foreach ( ISXM_Settings::type_folder_fields() as $isxm_folder_key => $isxm_folder_meta ) :
                                            $isxm_folder_id = 'isxs-' . str_replace( '_', '-', $isxm_folder_key );
                                            ?>
                                            <div class="isxs-field">
                                                <label for="<?php echo esc_attr( $isxm_folder_id ); ?>"><?php echo esc_html( $isxm_folder_meta['label'] ); ?></label>
                                                <input type="text" id="<?php echo esc_attr( $isxm_folder_id ); ?>" data-folder-field="<?php echo esc_attr( $isxm_folder_key ); ?>" placeholder="<?php echo esc_attr( $isxm_folder_meta['default'] ); ?>" value="<?php echo esc_attr( $s[ $isxm_folder_key ] ); ?>">
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <p class="isxs-hint isxs-indent"><?php echo wp_kses( __( 'Matching files skip Year & Month and Object Version, giving short paths such as <code>products/product-name/file.jpg</code>. For the shortest paths, also turn off Prefix under “File Storage Settings”', 'cargo' ), [ 'code' => [] ] ); ?></p>
                                    <p class="isxs-hint isxs-indent"><?php esc_html_e( 'Files not linked to a product, post, page or category keep Year & Month and Object Version', 'cargo' ); ?></p>
                                    <p class="isxs-hint isxs-indent"><?php esc_html_e( 'Caution: without Year & Month and Object Version, two files with the same name under the same product overwrite each other', 'cargo' ); ?></p>
                                </div>
                            </div>

                            <!-- Delivery Settings card -->
                            <div class="isxs-card isxs-delivery-card">
                                <div class="isxs-card-head">
                                    <div class="isxs-card-head-title" id="isxs-delivery-head-title">
                                        <span class="isxs-provider-icon is-logo" id="isxs-delivery-head-logo"><?php echo $this->provider_logo_svg( $s['provider'] ); ?></span>
                                        <div>
                                            <h2><?php esc_html_e( 'Delivery', 'cargo' ); ?></h2>
                                            <p class="isxs-card-sub" id="isxs-delivery-head-sub"><?php echo esc_html( $isxm_pmeta['label'] ); ?> · <?php echo esc_html( $isxm_pconn['bucket'] !== '' ? $isxm_pconn['bucket'] : __( '(no bucket set)', 'cargo' ) ); ?></p>
                                        </div>
                                    </div>
                                </div>
                                <?php if ( $isxm_delivery_alert !== '' ) : ?>
                                    <div class="isxs-alert isxs-alert-warn isxs-delivery-alert"><?php echo esc_html( $isxm_delivery_alert ); ?></div>
                                <?php endif; ?>
                                <div class="isxs-card-body">
                                    <?php $this->toggle( 'deliver_enabled', $s['deliver_enabled'], __( 'Deliver Offloaded Media', 'cargo' ), __( 'Rewrite URLs of offloaded media to point at storage/CDN', 'cargo' ) ); ?>
                                    <?php $this->toggle( 'force_https', $s['force_https'], __( 'Force HTTPS', 'cargo' ), __( 'Always use https for every rewritten URL', 'cargo' ) ); ?>
                                    <div class="isxs-field">
                                        <label for="isxs-cdn-domain"><?php esc_html_e( 'Custom Delivery Domain (CDN)', 'cargo' ); ?></label>
                                        <input type="text" id="isxs-cdn-domain" placeholder="cdn.example.com" value="<?php echo esc_attr( $s['cdn_domain'] ); ?>">
                                        <p class="isxs-hint"><?php esc_html_e( 'Enter the CDN domain if one already points at the bucket. Leave empty to use the bucket URL', 'cargo' ); ?></p>
                                    </div>
                                </div>
                            </div>

                        </div>

                        <?php $this->url_preview_card(); ?>
                    </section>

                    <!-- ============ IMAGES ============ -->
                    <section class="isxs-tab" data-tab-panel="images">
                        <div class="isxs-card isxs-card-half">
                            <div class="isxs-card-head">
                                <div class="isxs-card-head-title">
                                    <span class="isxs-icon-box" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/></svg>
                                    </span>
                                    <div>
                                        <h2><?php esc_html_e( 'Images', 'cargo' ); ?></h2>
                                        <p class="isxs-card-sub"><?php esc_html_e( 'Image sizes and profile pictures', 'cargo' ); ?></p>
                                    </div>
                                </div>
                            </div>
                            <div class="isxs-card-body">
                                    <?php $this->toggle( 'disable_thumbnails', $s['disable_thumbnails'], __( 'Disable intermediate image sizes', 'cargo' ), __( 'Stop WordPress from generating resized copies, so each upload is a single file in the bucket. Responsive images (srcset) are no longer available. Suitable for headless sites that resize images themselves. Applies to new uploads only', 'cargo' ), 'warn' ); ?>
                                    <?php $this->toggle( 'optimize_images', $s['optimize_images'], __( 'Optimize images on upload', 'cargo' ), __( 'Shrink each uploaded image to the size below and recompress it at quality 80, replacing the uploaded file. Images uploaded from a product\'s edit screen get the product size right away. Works with or without intermediate image sizes. Applies to new uploads and newly assigned product images only', 'cargo' ) ); ?>
                                    <div class="isxs-indent" id="isxs-optimize-fields">
                                        <div class="isxs-field">
                                            <label for="isxs-optimize-max"><?php esc_html_e( 'Longest side', 'cargo' ); ?></label>
                                            <select id="isxs-optimize-max" class="isxs-select">
                                                <?php foreach ( ISXM_Offload::OPTIMIZE_MAX_CHOICES as $px ) : ?>
                                                    <option value="<?php echo esc_attr( $px ); ?>" <?php selected( ISXM_Offload::optimize_max(), $px ); ?>><?php echo esc_html( $px . ' px' ); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="isxs-field">
                                            <label for="isxs-optimize-product-max"><?php esc_html_e( 'Product images (WooCommerce)', 'cargo' ); ?></label>
                                            <select id="isxs-optimize-product-max" class="isxs-select">
                                                <?php foreach ( ISXM_Offload::OPTIMIZE_PRODUCT_CHOICES as $px ) : ?>
                                                    <option value="<?php echo esc_attr( $px ); ?>" <?php selected( ISXM_Offload::optimize_product_max(), $px ); ?>><?php echo esc_html( $px . ' px' ); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="isxs-field">
                                            <button type="button" class="isxs-btn isxs-btn-ghost" id="isxs-reoptimize"><?php esc_html_e( 'Re-optimize existing images', 'cargo' ); ?></button>
                                            <p class="description"><?php esc_html_e( 'Apply the sizes above to images already in the Media Library. Images that already match are skipped', 'cargo' ); ?></p>
                                            <p class="description" id="isxs-reoptimize-progress" aria-live="polite" hidden></p>
                                        </div>
                                    </div>
                                    <?php $this->toggle( 'letter_avatars', $s['letter_avatars'], __( 'Letter avatars', 'cargo' ), __( 'Show every profile picture as a coloured circle with the person\'s initials (two letters), drawn in the page itself. Nothing is stored or loaded from Gravatar; stored profile pictures are kept and return if this is turned off', 'cargo' ) ); ?>
                            </div>
                        </div>
                        <div class="isxs-pdf-wrap">
                            <?php $this->pdf_card( $s ); ?>
                        </div>
                    </section>

                    <!-- ============ ASSETS ============ -->
                    <section class="isxs-tab" data-tab-panel="assets">
                        <div class="isxs-card isxs-card-half">
                            <div class="isxs-card-head">
                                <div class="isxs-card-head-title">
                                    <span class="isxs-icon-box" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m16 18 6-6-6-6"/><path d="m8 6-6 6 6 6"/></svg>
                                    </span>
                                    <div>
                                        <h2><?php esc_html_e( 'Assets Pull', 'cargo' ); ?></h2>
                                        <p class="isxs-card-sub"><?php esc_html_e( 'Serve theme and plugin CSS / JS through a CDN', 'cargo' ); ?></p>
                                    </div>
                                </div>
                            </div>
                            <div class="isxs-card-body">
                                <?php $this->toggle( 'assets_enabled', $s['assets_enabled'], __( 'Rewrite Asset URLs', 'cargo' ), __( 'Serve theme and plugin CSS/JS files from the CDN domain', 'cargo' ) ); ?>
                                <?php $this->toggle( 'assets_force_https', $s['assets_force_https'], __( 'Force HTTPS', 'cargo' ), __( 'Always use https for every rewritten asset URL', 'cargo' ) ); ?>
                                <div class="isxs-field">
                                    <label for="isxs-assets-cdn-domain"><?php esc_html_e( 'CDN Domain (Assets)', 'cargo' ); ?></label>
                                    <input type="text" id="isxs-assets-cdn-domain" placeholder="cdn.example.com" value="<?php echo esc_attr( $s['assets_cdn_domain'] ); ?>">
                                    <p class="isxs-hint"><?php esc_html_e( 'Requires a CDN that uses this site as its origin (e.g. CloudFront). Fonts and images referenced inside CSS are still served from this site', 'cargo' ); ?></p>
                                </div>
                                <p class="isxs-hint"><?php esc_html_e( 'Sample asset URLs after rewrite (live preview):', 'cargo' ); ?></p>
                                <div class="isxs-url-preview" data-url-preview="assets">
                                    <span class="isxs-url-part" data-part="ascheme"><em>Scheme</em><code>https://</code></span>
                                    <span class="isxs-url-part" data-part="adomain"><em>Domain</em><code>—</code></span>
                                    <span class="isxs-url-part" data-part="apath"><em>Path</em><code>wp-content/themes/…/style.css</code></span>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- ============ TOOLS ============ -->
                    <section class="isxs-tab" data-tab-panel="tools">

                        <div class="isxs-tools-grid">
                            <?php
                            $this->sync_card();
                            // One Offload card: the uploads chip is the whole Media
                            // Library, any other folder goes up under its own path.
                            ob_start();
                            ?>
                            <div class="isxs-field isxs-folder-field">
                                <label for="isxs-offload-folders-type"><?php esc_html_e( 'Folders to offload', 'cargo' ); ?></label>
                                <input type="hidden" id="isxs-offload-folders" value="<?php echo esc_attr( ISXM_Settings::offload_folders() ); ?>">
                                <?php $this->folder_picker_markup( 'isxs-offload-folders-type' ); ?>
                            </div>
                            <?php
                            $offload_fields = ob_get_clean();
                            $this->tool_card(
                                'offload',
                                __( 'Offload media', 'cargo' ),
                                sprintf( __( 'Choose the folders to offload. %s is the whole Media Library (new files and missing image sizes); other folders go up under their own path and keep their server copies. Runs on the server, so you can close this tab', 'cargo' ), ISXM_Settings::uploads_relative() ),
                                __( 'Start Offload', 'cargo' ),
                                '',
                                false,
                                $offload_fields
                            );

                            // Only worth showing when something actually failed —
                            // the card is also toggled live from JS after a run.
                            $this->tool_card(
                                'retry_failed',
                                __( 'Retry failed offloads', 'cargo' ),
                                __( 'Upload again only the files that failed last time. Review them with the “Offload failed” filter on the Media page', 'cargo' ),
                                __( 'Retry', 'cargo' ),
                                '',
                                empty( $stats['failed'] )
                            );
                            $can_folders = ISXM_Tools::can_manage_server_folders();
                            $delete_modes = [
                                'clean_local' => [ __( 'Delete server copies already in the bucket', 'cargo' ), __( 'Free disk space: delete the server copy of each media file that is confirmed to be in the bucket. Files missing from the bucket and other plugins\' folders are not touched', 'cargo' ), __( 'Delete Server Copies', 'cargo' ) ],
                                'remove'      => [ __( 'Remove all files from the bucket', 'cargo' ), __( 'Delete all media files from the bucket. Files missing from the server are downloaded first', 'cargo' ), __( 'Remove from Bucket', 'cargo' ) ],
                            ];
                            if ( $can_folders ) {
                                $delete_modes['clean_server_local'] = [ __( 'Delete server copies from a folder', 'cargo' ), __( 'Choose an offload folder or one of its subfolders. The bucket copy is verified before each server copy is deleted.', 'cargo' ), __( 'Delete Folder Copies', 'cargo' ) ];
                            }
                            ob_start();
                            ?>
                            <div class="isxs-field">
                                <label for="isxs-delete-mode"><?php esc_html_e( 'What to delete', 'cargo' ); ?></label>
                                <select id="isxs-delete-mode" class="isxs-select">
                                    <?php foreach ( $delete_modes as $mode => $texts ) : ?>
                                        <option value="<?php echo esc_attr( $mode ); ?>" data-desc="<?php echo esc_attr( $texts[1] ); ?>" data-button="<?php echo esc_attr( $texts[2] ); ?>"><?php echo esc_html( $texts[0] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php if ( $can_folders ) : ?>
                                <div id="isxs-cleanup-folder-field" class="isxs-field isxs-folder-field" hidden>
                                    <label for="isxs-cleanup-folder-type"><?php esc_html_e( 'Folder to clean up', 'cargo' ); ?></label>
                                    <input type="hidden" id="isxs-cleanup-folder" value="">
                                    <?php $this->folder_picker_markup( 'isxs-cleanup-folder-type' ); ?>
                                </div>
                                <p class="isxs-server-cleanup-result" hidden></p>
                            <?php endif; ?>
                            <?php
                            $delete_fields = ob_get_clean();
                            $this->tool_card( 'clean_local', __( 'Delete files', 'cargo' ), $delete_modes['clean_local'][1], $delete_modes['clean_local'][2], 'danger', false, $delete_fields );
                            $this->tool_card( 'download', __( 'Download files back from the bucket', 'cargo' ), __( 'Download files back to the server, for example after “Remove Local Media” has deleted them', 'cargo' ), __( 'Download Files', 'cargo' ) );
                            if ( class_exists( 'WC_Product' ) ) {
                                $this->tool_card( 'wc_downloads', __( 'Check and update WooCommerce downloadable products', 'cargo' ), __( 'Make downloadable product files private in the bucket and update their URLs', 'cargo' ), __( 'Check and Update', 'cargo' ) );
                            }
                            ?>
                        </div>
                    </section>

                    <!-- ============ MIGRATE ============ -->
                    <section class="isxs-tab" data-tab-panel="migrate">

                        <div class="isxs-migrate-content">

                        <div class="isxs-card">
                            <div class="isxs-card-head"><h2><?php esc_html_e( 'Choose Providers to Migrate', 'cargo' ); ?></h2></div>
                            <div class="isxs-card-body">
                                <p class="isxs-hint"><?php echo wp_kses( __( 'Choose the provider to copy from (left) and to (right), from the connections set up in the “Connections” tab. Files are <strong>copied only — the source is never modified</strong>', 'cargo' ), [ 'strong' => [] ] ); ?></p>
                                <div class="isxs-migrate-columns">
                                    <div class="isxs-migrate-col">
                                        <h3><span class="isxs-migrate-col-dot isxs-migrate-col-dot-from"></span><?php esc_html_e( 'From (Source)', 'cargo' ); ?></h3>
                                        <?php $this->provider_grid( 'isxs-source-provider', 'isxs-source-provider-card', $s['source_provider'] ); ?>
                                    </div>
                                    <div class="isxs-migrate-arrow" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m13 6 6 6-6 6"/></svg>
                                    </div>
                                    <div class="isxs-migrate-col">
                                        <h3><span class="isxs-migrate-col-dot isxs-migrate-col-dot-to"></span><?php esc_html_e( 'To (Destination)', 'cargo' ); ?></h3>
                                        <?php $this->provider_grid( 'isxs-provider-migrate-mirror', 'isxs-dest-provider-card', $s['provider'] ); ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="isxs-card">
                            <div class="isxs-card-head"><h2><?php esc_html_e( 'Source Path Structure', 'cargo' ); ?></h2></div>
                            <div class="isxs-card-body">
                                <p class="isxs-hint"><?php esc_html_e( 'Choose the folders on the source bucket to migrate', 'cargo' ); ?></p>
                                <div class="isxs-field isxs-folder-field">
                                    <label for="isxs-source-folders-type"><?php esc_html_e( 'Folders to migrate', 'cargo' ); ?></label>
                                    <input type="hidden" id="isxs-source-folders" value="<?php echo esc_attr( ISXM_Settings::source_folders() ); ?>">
                                    <?php $this->folder_picker_markup( 'isxs-source-folders-type' ); ?>
                                    <p class="isxs-hint"><?php esc_html_e( 'Select one or more folders. A folder containing your uploads (e.g. wp-content/uploads/) is migrated as the Media Library; other folders are copied with their original paths, and links to them are updated', 'cargo' ); ?></p>
                                </div>
                                <?php $this->toggle( 'source_use_year_month', $s['source_use_year_month'], __( 'Year & Month in path', 'cargo' ), __( 'e.g. wp-content/uploads/2025/08/file.jpg', 'cargo' ) ); ?>
                            </div>
                        </div>

                        <div class="isxs-card">
                            <div class="isxs-card-head"><h2><?php esc_html_e( 'Replace URLs in the Database', 'cargo' ); ?></h2></div>
                            <div class="isxs-card-body">
                                <p class="isxs-hint"><?php echo wp_kses( __( 'The URL your existing media is <strong>served from today</strong>. After migrating, it is replaced with the destination URL throughout the database', 'cargo' ), [ 'strong' => [] ] ); ?></p>
                                <div class="isxs-field">
                                    <label for="isxs-source-public-url"><?php esc_html_e( 'Source Public URL (current)', 'cargo' ); ?></label>
                                    <input type="url" id="isxs-source-public-url" placeholder="<?php esc_attr_e( 'Leave empty to infer it from the Endpoint/Bucket above', 'cargo' ); ?>" value="<?php echo esc_attr( $s['source_public_base_url'] ); ?>">
                                    <p class="isxs-hint"><?php esc_html_e( 'For example https://old-bucket.s3.ap-southeast-1.amazonaws.com or your current CDN domain. Leave empty if media still uses this site\'s URLs (wp-content/uploads)', 'cargo' ); ?></p>
                                </div>
                            </div>
                        </div>

                        <?php $this->tool_card(
                            'migrate',
                            __( 'Migrate from Source to Destination', 'cargo' ),
                            __( 'Copy files from the source bucket to the destination and update database URLs at the end. The source is never modified', 'cargo' ),
                            __( 'Start Migration', 'cargo' ),
                            '',
                            false
                        ); ?>

                        <?php $isxm_work = ISXM_Migration_Store::stats(); ?>
                        <div class="isxs-card" id="isxs-migration-data">
                            <div class="isxs-card-head"><h2><?php esc_html_e( 'Leftover Migration Data', 'cargo' ); ?></h2></div>
                            <div class="isxs-card-body">
                                <p class="isxs-hint"><?php esc_html_e( 'Working notes each Migrate run keeps in the database (which URL moved where). Runs that finished or were cancelled no longer need them, and a large table slows the database down', 'cargo' ); ?></p>
                                <p class="isxs-migration-data-size"><strong data-migration-size>
                                    <?php echo esc_html( ISXM_Migration_Store::size_label( $isxm_work ) ); ?>
                                </strong></p>
                                <?php if ( ISXM_Migration_Store::has_live_run() ) : ?>
                                    <p class="isxs-hint"><?php esc_html_e( 'A migration that can still be resumed keeps its own data — only older runs are cleared', 'cargo' ); ?></p>
                                <?php endif; ?>
                                <div class="isxs-migration-data-actions">
                                    <button type="button" class="isxs-btn isxs-btn-ghost" id="isxs-migration-details-toggle" aria-expanded="false" aria-controls="isxs-migration-details"><?php esc_html_e( 'View details', 'cargo' ); ?></button>
                                    <button type="button" class="isxs-btn isxs-btn-danger" id="isxs-migration-clear" data-live="<?php echo ISXM_Migration_Store::has_live_run() ? '1' : '0'; ?>" <?php disabled( $isxm_work['rows'] === 0 ); ?>><?php esc_html_e( 'Clear old data', 'cargo' ); ?></button>
                                </div>
                                <div class="isxs-tool-progress isxs-migration-clear-progress" hidden>
                                    <div class="isxs-progress-track"><div class="isxs-progress-fill"></div></div>
                                    <span class="isxs-tool-percent"></span>
                                    <span class="isxs-tool-count"></span>
                                </div>
                                <div class="isxs-migration-details" id="isxs-migration-details" hidden>
                                    <div class="isxs-table-scroll"><table class="isxs-migration-runs"></table></div>
                                    <dl class="isxs-migration-kinds">
                                        <dt><?php esc_html_e( 'Links (url)', 'cargo' ); ?></dt><dd><?php esc_html_e( 'Old URL → new URL of one file (an image has one row per size). Used to fix links in the database', 'cargo' ); ?></dd>
                                        <dt><?php esc_html_e( 'Already moved (replay)', 'cargo' ); ?></dt><dd><?php esc_html_e( 'New URLs that are already correct, so a resumed run does not rewrite them twice', 'cargo' ); ?></dd>
                                        <dt><?php esc_html_e( 'GUID', 'cargo' ); ?></dt><dd><?php esc_html_e( 'Media items whose GUID is updated when the migration finishes', 'cargo' ); ?></dd>
                                        <dt><?php esc_html_e( 'Files to delete (cleanup)', 'cargo' ); ?></dt><dd><?php esc_html_e( 'Server copies deleted after the migration finishes (with Remove Local Media on)', 'cargo' ); ?></dd>
                                    </dl>
                                    <div class="isxs-migration-sample" hidden>
                                        <h3 class="isxs-migration-sample-title"></h3>
                                        <div class="isxs-table-scroll"><table class="isxs-migration-sample-table"></table></div>
                                        <button type="button" class="isxs-btn isxs-btn-ghost isxs-migration-more" hidden><?php esc_html_e( 'Load more', 'cargo' ); ?></button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        </div>
                    </section>

                    <!-- ============ CONNECTIONS ============ -->
                    <section class="isxs-tab" data-tab-panel="connections">

                        <!-- Selected destination provider lives in this hidden
                             input — set from the Media-tab dropdown (or the
                             Migrate tab), never re-entered here. -->
                        <input type="hidden" id="isxs-provider" value="<?php echo esc_attr( $s['provider'] ); ?>">

                        <div class="isxs-conn-cards">
                            <?php foreach ( $isxm_providers as $isxm_slug => $isxm_meta ) : ?>
                                <?php $this->connection_card( $isxm_slug, $isxm_meta ); ?>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <!-- ============ SUPPORT ============ -->
                    <section class="isxs-tab" data-tab-panel="support">

                        <div class="isxs-card">
                            <div class="isxs-card-head"><h2><?php esc_html_e( 'Diagnostics', 'cargo' ); ?></h2></div>
                            <div class="isxs-card-body">
                                <pre class="isxs-diagnostic"><?php echo esc_html( ISXM_Tools::diagnostic_text() ); ?></pre>
                            </div>
                        </div>
                    </section>
                </main>

            <div class="isxs-fm-modal" id="isxs-confirm-modal" hidden>
                <div class="isxs-fm-dialog" role="dialog" aria-modal="true" aria-labelledby="isxs-confirm-title">
                    <button type="button" class="isxs-modal-close" data-modal="cancel" aria-label="<?php esc_attr_e( 'Close', 'cargo' ); ?>">&times;</button>
                    <h2 id="isxs-confirm-title"></h2>
                    <div class="isxs-fm-modal-body"></div>
                    <div class="isxs-fm-modal-actions">
                        <button type="button" class="isxs-btn isxs-btn-ghost" data-modal="cancel"><?php esc_html_e( 'Cancel', 'cargo' ); ?></button>
                        <button type="button" class="isxs-btn isxs-btn-danger" data-modal="ok"><?php esc_html_e( 'OK', 'cargo' ); ?></button>
                    </div>
                </div>
            </div>
            <div class="isxs-toast" id="isxs-toast"></div>
        </div>
        <?php
    }

    /**
     * Render one toggle switch row.
     *
     * @param string $key     Setting key (becomes data-setting).
     * @param bool   $checked Current value.
     * @param string $label   Row label.
     * @param string $desc    Description line.
     * @param string $variant '' or 'warn'.
     */
    private function toggle( $key, $checked, $label, $desc, $variant = '' ) {
        ?>
        <div class="isxs-toggle <?php echo $variant ? 'isxs-toggle-' . esc_attr( $variant ) : ''; ?>">
            <button type="button" class="isxs-switch <?php echo $checked ? 'is-on' : ''; ?>" data-setting="<?php echo esc_attr( $key ); ?>" role="switch" aria-checked="<?php echo $checked ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr( $label ); ?>">
                <span class="isxs-switch-knob"></span>
            </button>
            <div class="isxs-toggle-text">
                <strong><?php echo esc_html( $label ); ?></strong>
                <p><?php echo esc_html( $desc ); ?></p>
            </div>
        </div>
        <?php
    }

    /**
     * Render one full connection card (Connections tab) — a provider's own
     * endpoint/region/bucket/keys form with its own Save button, which
     * saves + tests in one action. Modelled on InsightX Backup's per-
     * provider destination cards.
     *
     * @param string $slug Provider slug.
     * @param array  $meta Provider metadata from ISXM_Connections::providers().
     */
    private function connection_card( $slug, $meta ) {
        $config     = ISXM_Connections::form_values( $slug );
        $status     = ISXM_Connections::status( $slug );
        $has_secret = $config['secret_key'] !== '';
        $configured = ISXM_Connections::is_configured( $slug );
        $badge_state = $configured ? $status['state'] : 'unknown';
        ?>
        <div class="isxs-card isxs-connection-card <?php echo $configured ? '' : 'is-unconfigured'; ?>" data-provider="<?php echo esc_attr( $slug ); ?>">
            <div class="isxs-card-head">
                <div class="isxs-card-head-title">
                    <span class="isxs-provider-icon is-logo"><?php echo $this->provider_logo_svg( $slug ); ?></span>
                    <h2><?php echo esc_html( $meta['label'] ); ?></h2>
                </div>
                <span class="isxs-conn-badge" data-state="<?php echo esc_attr( $badge_state ); ?>" data-conn-badge>
                    <span class="isxs-conn-dot"></span>
                    <span data-conn-badge-text><?php echo esc_html( $this->conn_badge_text( $configured, $status ) ); ?></span>
                </span>
            </div>
            <div class="isxs-card-body">
                <div class="isxs-grid-2">
                    <div class="isxs-field">
                        <label><?php esc_html_e( 'Endpoint URL', 'cargo' ); ?></label>
                        <input type="url" class="isxs-conn-endpoint" placeholder="<?php echo esc_attr( $meta['endpoint_placeholder'] ); ?>" value="<?php echo esc_attr( $config['endpoint'] ); ?>" <?php disabled( $meta['endpoint_locked'] ); ?>>
                        <p class="isxs-hint"><?php echo esc_html( $meta['endpoint_hint'] ); ?></p>
                    </div>
                    <div class="isxs-field">
                        <label><?php esc_html_e( 'Region', 'cargo' ); ?></label>
                        <input type="text" class="isxs-conn-region" placeholder="<?php echo esc_attr( $meta['region_default'] ); ?>" value="<?php echo esc_attr( $config['region'] ); ?>">
                        <p class="isxs-hint"><?php echo esc_html( $meta['region_hint'] ); ?></p>
                    </div>
                    <div class="isxs-field">
                        <label><?php esc_html_e( 'Bucket', 'cargo' ); ?></label>
                        <input type="text" class="isxs-conn-bucket" placeholder="<?php echo esc_attr( $meta['bucket_placeholder'] ); ?>" value="<?php echo esc_attr( $config['bucket'] ); ?>">
                    </div>
                    <div class="isxs-field">
                        <label><?php esc_html_e( 'Access Key', 'cargo' ); ?></label>
                        <input type="text" class="isxs-conn-access-key" autocomplete="off" placeholder="<?php echo esc_attr( $meta['access_key_placeholder'] ); ?>" value="<?php echo esc_attr( $config['access_key'] ); ?>">
                    </div>
                    <div class="isxs-field isxs-col-span">
                        <label><?php esc_html_e( 'Secret Key', 'cargo' ); ?></label>
                        <input type="password" class="isxs-conn-secret-key" autocomplete="new-password" data-has-secret="<?php echo $has_secret ? '1' : '0'; ?>" value="<?php echo $has_secret ? esc_attr( str_repeat( '•', 16 ) ) : ''; ?>" placeholder="<?php echo esc_attr( $meta['secret_key_placeholder'] ); ?>">
                        <p class="isxs-hint"><?php esc_html_e( '🔐 Encrypted (AES-256-GCM) before it is saved. The dots are a placeholder, not the actual key', 'cargo' ); ?></p>
                    </div>
                </div>
                <div class="isxs-toggle-row">
                    <?php $this->toggle( 'path_style', $config['path_style'], __( 'Path-style URL', 'cargo' ), __( 'Required for Minio/Garage — off for AWS S3 (virtual-hosted)', 'cargo' ) ); ?>
                    <?php $this->toggle( 'send_public_acl', $config['send_public_acl'], __( 'Send ACL public-read', 'cargo' ), __( 'Turn on if the bucket supports ACLs. Turn off if the bucket already has a public-read policy', 'cargo' ) ); ?>
                </div>
                <div class="isxs-card-foot">
                    <button type="button" class="isxs-btn isxs-btn-danger isxs-conn-disconnect-btn"<?php echo $has_secret || $config['access_key'] !== '' ? '' : ' hidden'; ?>><?php esc_html_e( 'Disconnect', 'cargo' ); ?></button>
                    <button type="button" class="isxs-btn isxs-btn-primary isxs-conn-save-btn"><?php esc_html_e( 'Save', 'cargo' ); ?></button>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Status text for a connection badge.
     *
     * @param bool  $configured
     * @param array $status {state,message}
     */
    private function conn_badge_text( $configured, $status ) {
        if ( ! $configured ) {
            return __( 'Not configured', 'cargo' );
        }
        if ( $status['state'] === 'ok' ) {
            return __( 'Connected successfully', 'cargo' );
        }
        if ( $status['state'] === 'error' ) {
            return $status['message'] !== '' ? $status['message'] : __( 'Connection failed', 'cargo' );
        }
        return __( 'Connection not tested yet', 'cargo' );
    }

    /**
     * Small inline status line under a Storage/Migrate tab provider picker,
     * reflecting the selected provider's saved connection status (read-only
     * here — testing/editing happens on the Connections tab).
     *
     * @param string $slug      Selected provider slug.
     * @param string $badge_id  Element id for the badge (JS updates it on picker clicks).
     */
    private function connection_status_line( $slug, $badge_id ) {
        $configured = ISXM_Connections::is_configured( $slug );
        $status     = ISXM_Connections::status( $slug );
        $state      = $configured ? $status['state'] : 'unknown';
        $text       = $configured ? $this->conn_badge_text( true, $status ) : __( 'Not configured — go to the “Connections” tab', 'cargo' );
        ?>
        <span class="isxs-conn-badge" data-state="<?php echo esc_attr( $state ); ?>" id="<?php echo esc_attr( $badge_id ); ?>">
            <span class="isxs-conn-dot"></span>
            <span><?php echo esc_html( $text ); ?></span>
        </span>
        <?php
    }

    /**
     * Render the provider picker grid (hidden input + clickable cards),
     * shared by the Storage tab (destination) and the Migrate tab (source).
     *
     * @param string $input_id Hidden input id/name that holds the selected provider key.
     * @param string $card_class CSS class for each card button (used by admin.js click handlers).
     * @param string $active_provider Currently selected provider key.
     */
    private function provider_grid( $input_id, $card_class, $active_provider ) {
        $providers = [
            'aws'    => [ 'Amazon S3', 'logo' ],
            'minio'  => [ 'Minio', 'logo' ],
            'garage' => [ 'Garage', 'logo' ],
            'r2'     => [ 'Cloudflare R2', 'logo' ],
            'spaces' => [ 'DigitalOcean Spaces', 'logo' ],
            'gcs'    => [ 'Google Cloud Storage', 'logo' ],
            'custom' => [ 'Other (S3-compatible)', 'badge', '#64748b', '⋯' ],
        ];
        ?>
        <input type="hidden" id="<?php echo esc_attr( $input_id ); ?>" value="<?php echo esc_attr( $active_provider ); ?>">
        <div class="isxs-provider-grid">
            <?php foreach ( $providers as $key => $meta ) :
                $active      = ( $active_provider === $key );
                $configured  = ISXM_Connections::is_configured( $key );
                // "Selectable" means actually verified working, not just
                // filled in — a saved-but-failing connection (wrong keys,
                // 401, etc.) shouldn't be pickable as a live destination/source.
                $verified     = $configured && ISXM_Connections::status( $key )['state'] === 'ok';
                $card_classes = trim( $card_class . ( $active ? ' is-active' : '' ) . ( $verified ? '' : ' is-unconfigured' ) );
                $title        = $verified ? '' : ( $configured ? __( 'This provider has not connected successfully yet — check it in the “Connections” tab first', 'cargo' ) : __( 'This provider is not configured yet — set it up in the “Connections” tab first', 'cargo' ) );
                ?>
                <button type="button" class="<?php echo esc_attr( $card_classes ); ?>" data-provider="<?php echo esc_attr( $key ); ?>" <?php disabled( ! $verified ); ?> title="<?php echo esc_attr( $title ); ?>">
                    <?php if ( 'logo' === $meta[1] ) : ?>
                        <span class="isxs-provider-icon is-logo"><?php echo $this->provider_logo_svg( $key ); ?></span>
                    <?php else : ?>
                        <span class="isxs-provider-icon is-badge" style="--badge-color:<?php echo esc_attr( $meta[2] ); ?>"><?php echo esc_html( $meta[3] ); ?></span>
                    <?php endif; ?>
                    <span class="isxs-provider-name"><?php echo esc_html( $meta[0] ); ?></span>
                    <span class="isxs-provider-check">✓</span>
                </button>
            <?php endforeach; ?>
        </div>
        <?php
    }

    /**
     * Inline brand-mark SVG for a storage provider (static markup, no user input).
     *
     * @param string $key Provider key (aws|minio|r2|spaces|gcs).
     */
    private function provider_logo_svg( $key ) {
        switch ( $key ) {
            case 'aws':
                return '<svg viewBox="0 0 512 512" xmlns:xlink="http://www.w3.org/1999/xlink"><path fill="#e05243" d="M260 348l-137 33V131l137 32z"/><path fill="#8c3123" d="M256 349l133 32V131l-133 32v186"/><g fill="#e05243"><path id="isxs-s3-a" d="M256 64v97l58 14V93zm133 67v250l26-13V143zm-133 77v97l58-8v-82zm58 129l-58 14v97l58-29z"/></g><use fill="#8c3123" transform="rotate(180 256 256)" xlink:href="#isxs-s3-a"/><path fill="#5e1f18" d="M314 175l-58 11-58-11 58-15 58 15"/><path fill="#f2b0a9" d="M314 337l-58-11-58 11 58 16 58-16"/></svg>';
            case 'minio':
                return '<svg viewBox="0 0 24 24"><path fill="#C6234A" d="M12 2 21 7v10l-9 5-9-5V7l9-5Z"/><path fill="#E4344F" d="M12 2 21 7l-9 5-9-5 9-5Z"/></svg>';
            case 'garage':
                return '<svg viewBox="0 0 30 30"><style>.isxs-gar-a{fill:#4E4E4E}.isxs-gar-b{fill:#45C8FF}.isxs-gar-c{fill:#FF9329}</style><g transform="translate(-47.531142,-150.58196)"><g transform="matrix(0.26458333,0,0,0.26458333,27.649536,132.01223)"><g transform="matrix(0.92473907,0,0,0.92473907,11.032718,11.165159)"><g transform="matrix(1.0300991,0,0,1.0300991,3.770254,-1.2763086)"><path d="m 136.06214,99.13643 c -0.8681,0.09646 -1.83266,0 -2.70078,-0.289369 L 99.794436,89.780144 c -0.868109,-0.28937 -1.736218,-0.675196 -2.507872,-1.157479 z"/><path class="isxs-gar-a" d="m 85.036565,156.14226 c 1.919127,0.0226 3.842264,-0.048 5.758577,0.0407 1.109916,0.0647 2.081695,0.96893 2.125517,2.09821 0.05763,2.83895 0.0096,5.68171 0.02535,8.52216 0.0387,0.72125 -1.165534,0.55433 -1.656924,0.86227 -2.84639,0.78316 -5.867198,1.08468 -8.793555,0.62567 -2.484003,-0.4206 -4.607002,-2.18507 -5.651194,-4.45399 -1.332604,-2.83308 -1.546544,-6.07759 -1.21852,-9.15366 0.293175,-2.57048 1.448442,-5.0874 3.473195,-6.74732 2.184175,-1.91934 5.23662,-2.62252 8.078891,-2.19703 2.061965,0.25939 4.063024,1.01333 5.768107,2.20419 -0.194486,1.20116 -0.887464,2.34273 -1.929135,2.99015 -1.865545,-1.36891 -4.253598,-2.12198 -6.568068,-1.87184 -2.02236,0.3166 -3.762605,1.87404 -4.283558,3.85841 -0.666251,2.35645 -0.668458,4.88015 -0.252316,7.28143 0.337055,1.92315 1.48217,3.89047 3.44592,4.49149 1.860151,0.60901 3.846702,0.22762 5.72889,-0.0627 0.02323,-1.64043 -0.05713,-3.28547 0.06461,-4.92211 0.04478,-0.38456 -0.694745,-0.10524 -1.004029,-0.19009 -1.009365,-0.0553 -2.115945,0.1939 -3.015314,-0.38583 -0.860219,-0.80391 -0.327291,-2.03804 -0.09646,-2.99015 z"/><path class="isxs-gar-a" d="m 109.82594,166.17374 c -0.0965,0.38583 -0.28937,0.77165 -0.57875,1.15748 -0.19291,0.38583 -0.48228,0.6752 -0.77164,0.86811 -1.25394,-0.0965 -2.31497,-0.77165 -2.99017,-1.92913 -1.15748,1.25393 -2.89369,2.02559 -4.62991,2.02559 -1.639774,0 -2.893709,-0.48229 -3.76182,-1.44685 -0.771653,-0.96457 -1.253937,-2.12205 -1.253937,-3.37598 0,-1.83268 0.57874,-3.18307 1.736221,-4.05118 1.350393,-0.96456 2.893706,-1.44685 4.533456,-1.35039 0.96458,0 1.92914,0 2.79726,0.0965 v -0.96457 c 0,-1.73622 -0.77166,-2.50787 -2.41143,-2.50787 -1.15747,0 -2.797241,0.38583 -4.919286,1.15748 -0.675197,-0.77165 -1.061024,-1.83268 -1.061024,-2.8937 2.218503,-0.96456 4.53347,-1.44685 6.94488,-1.44685 1.44686,-0.0965 2.79725,0.38583 3.95473,1.3504 0.96457,0.86811 1.5433,2.2185 1.5433,4.05117 v 6.55905 c -0.0965,1.44685 0.19291,2.2185 0.86812,2.70078 z m -8.10237,-0.77165 c 1.25394,-0.0965 2.41142,-0.57874 3.18308,-1.54331 v -2.79724 c -0.77166,-0.0965 -1.63977,-0.0965 -2.41143,-0.0965 -0.77165,-0.0965 -1.44684,0.19291 -2.02558,0.67519 -0.482291,0.48229 -0.675204,1.06103 -0.675204,1.73622 0,0.57874 0.192913,1.15748 0.578744,1.63976 0.38583,0.19292 0.86811,0.38583 1.35039,0.38583 z"/><path class="isxs-gar-a" d="m 112.43026,153.92376 c 0.0965,-0.38583 0.28937,-0.77165 0.57874,-1.15748 0.19292,-0.38583 0.48229,-0.6752 0.77165,-0.86811 1.63976,0.19291 2.8937,1.35039 3.37599,2.8937 0.86811,-1.92913 2.2185,-2.8937 4.14764,-2.8937 0.57874,0 1.25392,0.0965 1.83267,0.19291 0,1.3504 -0.28937,2.60433 -0.96456,3.76181 -0.48229,-0.0965 -0.96457,-0.19291 -1.44685,-0.19291 -1.3504,0 -2.31496,0.67519 -3.18308,2.12204 v 10.2244 c -0.67519,0.0965 -1.35039,0.19291 -1.92914,0.19291 -0.67518,0 -1.35038,-0.0965 -2.02558,-0.19291 v -10.80314 c 0,-1.5433 -0.38582,-2.60433 -1.15748,-3.27952 z"/><path class="isxs-gar-a" d="m 138.08774,166.17374 c -0.0965,0.38583 -0.28937,0.77165 -0.57874,1.15748 -0.19291,0.38583 -0.48228,0.6752 -0.77165,0.86811 -1.25394,-0.0965 -2.31496,-0.77165 -2.99017,-1.92913 -1.15747,1.25393 -2.89369,2.02559 -4.62992,2.02559 -1.63975,0 -2.8937,-0.48229 -3.7618,-1.44685 -0.77166,-0.96457 -1.25394,-2.12205 -1.25394,-3.37598 0,-1.83268 0.57874,-3.18307 1.73622,-4.05118 1.25393,-0.96456 2.8937,-1.44685 4.43701,-1.35039 0.96456,0 1.92914,0 2.79724,0.0965 v -0.96457 c 0,-1.73622 -0.77164,-2.50787 -2.41142,-2.50787 -1.15748,0 -2.79724,0.38583 -4.91929,1.15748 -0.6752,-0.77165 -1.06102,-1.83268 -1.06102,-2.8937 2.2185,-0.96456 4.53346,-1.44685 6.94488,-1.44685 1.44685,-0.0965 2.79725,0.38583 3.95473,1.3504 0.96456,0.86811 1.5433,2.2185 1.5433,4.05117 v 6.55905 c 0,1.44685 0.38583,2.2185 0.96457,2.70078 z m -8.10236,-0.77165 c 1.25393,-0.0965 2.41142,-0.57874 3.18307,-1.54331 v -2.79724 c -0.77165,-0.0965 -1.63977,-0.0965 -2.41142,-0.0965 -0.77165,-0.0965 -1.44686,0.19291 -2.02559,0.67519 -0.48228,0.48229 -0.67519,1.06103 -0.67519,1.73622 0,0.57874 0.19291,1.15748 0.57874,1.63976 0.38582,0.19292 0.8681,0.38583 1.35039,0.38583 z"/><path class="isxs-gar-a" d="m 142.04247,166.07729 c -0.96457,-1.44685 -1.44686,-3.47244 -1.44686,-6.07677 0,-2.60433 0.57875,-4.62991 1.83268,-6.07676 1.06103,-1.35039 2.70079,-2.2185 4.43701,-2.2185 1.63977,0 3.18307,0.57874 4.34055,1.63976 0.57874,-0.77165 1.54332,-1.25394 2.50787,-1.35039 0.38583,0.19291 0.6752,0.57874 0.86812,0.86811 0.19291,0.38582 0.38583,0.67519 0.57874,1.15747 -0.57874,0.48229 -0.86812,1.44685 -0.86812,2.79725 v 9.06691 c 0,3.37598 -0.57874,5.7874 -1.63975,7.23424 -1.06103,1.44685 -2.99017,2.12205 -5.49804,2.12205 -1.92914,0 -3.95472,-0.38583 -5.7874,-1.06102 0,-1.06103 0.28937,-2.12205 0.96457,-2.8937 1.35039,0.6752 2.79724,0.96457 4.34054,0.96457 1.44686,0 2.41143,-0.38583 2.89371,-1.06103 0.57874,-0.86811 0.86811,-1.92913 0.77165,-2.99015 v -1.25394 c -1.15748,0.96457 -2.50787,1.54331 -4.05118,1.54331 -1.73622,-0.0965 -3.37599,-0.96457 -4.24409,-2.41141 z m 8.19882,-2.60433 v -7.42716 c -0.6752,-0.77165 -1.73622,-1.25393 -2.79725,-1.35039 -0.86811,0 -1.73621,0.57874 -2.12205,1.35039 -0.57874,1.25394 -0.86811,2.60433 -0.77165,3.95472 0,1.73622 0.19291,2.99016 0.67519,3.76181 0.28938,0.67519 1.06103,1.15748 1.83268,1.25393 1.3504,0 2.50788,-0.57874 3.18308,-1.5433 z"/><path class="isxs-gar-b" d="m 136.73735,113.02618 18.42323,-7.42716 c 0.38583,-0.19291 0.57874,-0.57874 0.48228,-1.06102 -0.0965,-0.19292 -0.19291,-0.38583 -0.48228,-0.48229 -2.12204,-0.8681 -4.82284,-1.92913 -7.42716,-2.99015 -0.4823,-0.19291 -5.01576,3.08661 -5.40158,3.37598 l -7.90945,6.36613 c -1.83268,1.73622 -0.19291,3.27953 2.31496,2.21851 z"/><ellipse class="isxs-gar-b" cx="123.42634" cy="120.26041" rx="9.645668" ry="9.6456566"/><path d="m 136.06214,99.13643 c -0.8681,0.09646 -1.83266,0 -2.70078,-0.289369 L 99.794436,89.780144 c -0.868109,-0.28937 -1.736218,-0.675196 -2.507872,-1.157479 z"/><path class="isxs-gar-a" d="m 170.6901,161.35091 h -8.97047 c 0,1.06103 0.28937,2.02559 0.86811,2.8937 0.48228,0.6752 1.35039,1.06102 2.60432,1.06102 1.44686,-0.0965 2.89371,-0.48228 4.2441,-1.15748 0.6752,0.6752 1.06102,1.54331 1.15748,2.41142 -1.83267,1.25393 -3.95472,1.92913 -6.17323,1.83267 -2.41141,0 -4.14764,-0.77165 -5.20865,-2.31495 -1.06104,-1.54331 -1.54331,-3.5689 -1.54331,-6.07677 0,-2.50787 0.57873,-4.53346 1.73622,-6.07676 1.15747,-1.54331 2.99015,-2.41142 4.91928,-2.31496 2.12206,0 3.76182,0.6752 4.9193,1.92913 1.15748,1.35039 1.83267,3.08661 1.73622,4.91929 0,0.96456 -0.0965,1.92913 -0.28937,2.89369 z m -6.17323,-6.84841 c -1.73622,0 -2.70079,1.35039 -2.79724,3.95472 h 5.59448 v -0.38583 c 0,-0.86811 -0.19292,-1.83267 -0.67519,-2.60433 -0.48228,-0.67519 -1.3504,-0.96456 -2.12205,-0.96456 z"/><path class="isxs-gar-c" d="m 123.0405,70.199461 c -1.44685,0 -2.89371,0.28937 -4.14765,0.868109 L 76.259006,89.973057 c -0.771652,0.289369 -1.157479,1.253935 -0.868109,2.025588 0,0 0,0 0,0 0,0.09646 0,0.09646 0.09646,0.192913 l 6.848424,13.503922 h 5.980314 l -0.86811,-4.72638 c -0.09646,-0.38582 -0.675197,-3.086605 -1.253937,-5.015736 l 19.966532,6.269676 c 0.28937,1.25394 0.57874,2.41141 1.06103,3.47244 h 32.31298 c 0.38582,-1.06103 0.67519,-2.2185 0.86811,-3.47244 l 19.87007,-6.17322 c -0.57873,1.929131 -1.15747,4.62992 -1.25393,5.01574 l -0.86812,4.72637 h 5.98032 l 6.75197,-13.407459 0.0965,-0.09646 0.0965,-0.192913 c 0,0 0,0 0,0 0.0965,-0.192913 0.0965,-0.28937 0.0965,-0.482283 0,-0.675196 -0.38583,-1.253935 -0.96457,-1.543305 l -42.6339,-18.905486 c -1.54332,-0.675196 -2.99017,-1.061022 -4.53347,-0.964566 z"/><path class="isxs-gar-a" d="m 123.0405,79.073465 c -1.44685,0 -2.89371,0.28937 -4.14765,0.868109 L 76.259006,98.847061 c -0.771652,0.289369 -1.157479,1.253939 -0.868109,2.025589 0,0 0,0 0,0 0,0.0965 0,0.0965 0.09646,0.19291 l 3.665353,7.3307 h 7.909449 c -0.289371,-1.06102 -0.578742,-2.31496 -0.964568,-3.56889 l 11.285433,3.56889 h 51.507866 l 11.28542,-3.56889 c -0.38581,1.15748 -0.67518,2.50787 -0.96455,3.56889 h 7.90943 l 3.66536,-7.23424 0.0965,-0.0965 0.0965,-0.19291 c 0,0 0,0 0,0 0.0965,-0.19291 0.0965,-0.28937 0.0965,-0.48228 0,-0.6752 -0.38582,-1.25394 -0.96457,-1.543309 L 127.47751,79.941574 c -1.44686,-0.578739 -2.89371,-0.868109 -4.43701,-0.868109 z"/><path class="isxs-gar-c" d="m 171.07592,109.45728 c 0,0.19292 0,0.28937 -0.0965,0.48229 0,0 0,0 0,0 l -0.0965,0.19291 v 0 l -0.0965,0.0965 -10.32087,20.44879 c -1.44684,2.79724 -4.05116,2.70078 -3.66533,-0.0965 l 2.12203,-11.57479 c 0.0965,-0.38582 0.6752,-3.08661 1.25394,-5.01574 l -19.87014,6.17322 c -3.08661,20.35234 -29.90156,20.64171 -34.24212,0 L 86.0974,113.89428 c 0.578741,1.92914 1.157481,4.62992 1.253938,5.01575 l 2.122046,11.57478 c 0.482284,2.8937 -2.218503,2.99016 -3.665353,0.0965 L 75.390897,110.03602 c 0,-0.0964 -0.09646,-0.0964 -0.09646,-0.19291 -0.385827,-0.77165 0,-1.73622 0.771653,-2.02559 0,0 0,0 0,0 l 42.63386,-18.905486 c 2.70078,-1.157478 5.88385,-1.157478 8.58464,0 l 42.63385,18.905486 c 0.77166,0.38583 1.15748,0.96457 1.15748,1.63976 z"/><path class="isxs-gar-a" d="m 136.73735,113.02618 18.42323,-7.42716 c 0.38583,-0.19291 0.57874,-0.57874 0.48228,-1.06102 -0.0965,-0.19292 -0.19291,-0.38583 -0.48228,-0.48229 -2.12204,-0.8681 -4.82284,-1.92913 -7.42716,-2.99015 -0.4823,-0.19291 -5.01576,3.08661 -5.40158,3.37598 l -7.90945,6.36613 c -1.83268,1.73622 -0.19291,3.27953 2.31496,2.21851 z"/><ellipse class="isxs-gar-a" cx="123.42634" cy="120.26041" rx="9.645668" ry="9.6456566"/></g></g></g></g></svg>';
            case 'r2':
                return '<svg viewBox="0 0 24 24"><path fill="#F38020" d="M17.5 10.1a5.5 5.5 0 0 0-10.5-1.5A4 4 0 0 0 4 12.4 4 4 0 0 0 8 16.4h9.3a3.3 3.3 0 0 0 .2-6.3Z"/></svg>';
            case 'spaces':
                return '<svg viewBox="0 0 24 24"><path fill="#0080FF" d="M12 2a10 10 0 1 0 0 20v-4a6 6 0 1 1 0-12V2Z"/></svg>';
            case 'gcs':
                return '<svg viewBox="0 0 24 24"><path fill="#4285F4" d="M15.7 9.2a5.5 5.5 0 0 0-10.4 1.9A4 4 0 0 0 6 19h9.3a4.3 4.3 0 0 0 .4-9.8Z"/><circle cx="6.2" cy="20.6" r="1.1" fill="#EA4335"/><circle cx="9.4" cy="20.6" r="1.1" fill="#FBBC05"/><circle cx="12.6" cy="20.6" r="1.1" fill="#34A853"/></svg>';
            case 'custom':
                // Generic S3-compatible storage mark (no single vendor to brand),
                // matching the grey badge tone used for this entry everywhere else.
                return '<svg viewBox="0 0 24 24"><ellipse cx="12" cy="5.5" rx="7" ry="2.5" fill="#64748b"/><path fill="#64748b" fill-opacity="0.55" d="M5 5.5v13c0 1.4 3.1 2.5 7 2.5s7-1.1 7-2.5v-13C19 6.9 15.9 8 12 8S5 6.9 5 5.5Z"/><path fill="#64748b" d="M5 11.2c0 1.4 3.1 2.5 7 2.5s7-1.1 7-2.5V8.7c-1.3 1-4 1.6-7 1.6s-5.7-.6-7-1.6v2.5Z"/></svg>';
        }
        return '';
    }

    /**
     * slug => inline SVG brand mark for every known provider.
     *
     * @return array<string,string>
     */
    private function provider_logo_map() {
        $map = [];
        foreach ( array_keys( ISXM_Connections::providers() ) as $slug ) {
            $map[ $slug ] = $this->provider_logo_svg( $slug );
        }
        return $map;
    }

    /**
     * Render the live URL preview card (used on both Storage and Delivery tabs).
     */
    private function url_preview_card() {
        ?>
        <div class="isxs-card">
            <div class="isxs-card-head"><h2><?php esc_html_e( 'URL Preview', 'cargo' ); ?></h2></div>
            <div class="isxs-card-body">
                <p class="isxs-hint"><?php esc_html_e( 'Media URL structure with the current settings (live preview):', 'cargo' ); ?></p>
                <div class="isxs-url-preview" data-url-preview>
                    <span class="isxs-url-part" data-part="scheme"><em>Scheme</em><code>https://</code></span>
                    <span class="isxs-url-part" data-part="domain"><em>Domain</em><code>—</code></span>
                    <span class="isxs-url-part" data-part="prefix"><em>Prefix</em><code>—</code></span>
                    <span class="isxs-url-part" data-part="typefolder"><em>Type Folder</em><code>—</code></span>
                    <span class="isxs-url-part" data-part="yearmonth"><em>Year &amp; Month</em><code>—</code></span>
                    <span class="isxs-url-part" data-part="version"><em>Version</em><code>—</code></span>
                    <span class="isxs-url-part" data-part="file"><em>Filename</em><code>example.jpg</code></span>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Chips of the picked folders + a lazy folder tree. admin.js fills both;
     * the hidden input next to it holds the comma-separated value that is saved.
     *
     * @param string $type_id id of the "type a path" input (the label's target).
     */
    private function folder_picker_markup( $type_id ) {
        ?>
        <div class="isxs-folder-chips">
            <input type="text" class="isxs-folder-type" id="<?php echo esc_attr( $type_id ); ?>" placeholder="<?php esc_attr_e( 'Type a path and press Enter', 'cargo' ); ?>">
            <button type="button" class="isxs-btn isxs-btn-ghost isxs-folder-browse" aria-expanded="false">+ <?php esc_html_e( 'Add folder', 'cargo' ); ?></button>
        </div>
        <div class="isxs-folder-picker" hidden>
            <ul class="isxs-folder-tree" role="tree"></ul>
            <p class="isxs-folder-status"></p>
        </div>
        <?php
    }

    /**
     * Inline icon for a bulk-tool card (static markup, no user input).
     *
     * @param string $id Tool id.
     */
    private function tool_icon_svg( $id ) {
        switch ( $id ) {
            case 'offload':
                // Upload arrow into a picture frame.
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M12 3v9"/><path d="m8.5 8.5 3.5-3.5 3.5 3.5"/></svg>';
            case 'retry_failed':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg>';
            case 'offload_folders':
                // Folder with an up arrow.
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/><path d="M12 17v-6"/><path d="m9 13 3-3 3 3"/></svg>';
            case 'complete_partial':
                // Picture frame with a plus: fill in what's missing.
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M12 9v8"/><path d="M8 13h8"/></svg>';
            case 'clean_local':
                // Server stack with a minus: copies removed from the server.
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M9 16.5h6"/></svg>';
            case 'download':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>';
            case 'remove':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M6 6l1 14h10l1-14"/></svg>';
            case 'wc_downloads':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a4.5 4.5 0 0 0-6 6L3 18l3 3 5.7-5.7a4.5 4.5 0 0 0 6-6L14 13l-3-3 3.7-3.7Z"/></svg>';
            case 'migrate':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 3h4v4"/><path d="m20 3-8 8"/><path d="M8 21H4v-4"/><path d="m4 21 8-8"/></svg>';
            case 'compress_pdf':
                // Document with arrows pointing inwards.
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6"/><path d="m10.5 11 1.5 2-1.5 2"/><path d="m13.5 11-1.5 2 1.5 2"/></svg>';
            case 'sync':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/></svg>';
        }
        return '';
    }

    /**
     * "Shrink PDFs": folders, resolution, where the originals go, and
     * whether Ghostscript is there — then the usual tool card controls.
     */
    private function pdf_card( array $s ) {
        $version = ISXM_Pdf::version();
        $saved   = (int) get_option( ISXM_Tools::PDF_SAVED, 0 );
        ob_start();
        ?>
        <p class="isxs-gs-line">
            <span class="isxs-conn-badge isxs-gs-status" data-state="<?php echo $version !== '' ? 'ok' : 'error'; ?>" data-ok="<?php echo $version !== '' ? '1' : '0'; ?>">
                <span class="isxs-conn-dot"></span>
                <span><?php
                if ( $version !== '' ) {
                    /* translators: %s: Ghostscript version. */
                    printf( esc_html__( 'Ghostscript %s found', 'cargo' ), esc_html( $version ) );
                } else {
                    esc_html_e( 'Ghostscript (gs) was not found on this server. Ask your host to install it (for example: apt install ghostscript)', 'cargo' );
                }
                ?></span>
            </span>
        </p>
        <div class="isxs-field isxs-folder-field">
            <label for="isxs-pdf-folders-type"><?php esc_html_e( 'Folders to shrink', 'cargo' ); ?></label>
            <input type="hidden" id="isxs-pdf-folders" value="<?php echo esc_attr( implode( ', ', ISXM_Settings::pdf_folders() ) ); ?>">
            <?php $this->folder_picker_markup( 'isxs-pdf-folders-type' ); ?>
        </div>
        <div class="isxs-field">
            <label for="isxs-pdf-dpi"><?php esc_html_e( 'Resolution', 'cargo' ); ?></label>
            <select id="isxs-pdf-dpi" class="isxs-select">
                <?php
                $dpis = [
                    72  => __( '72 dpi — smallest, for screens only', 'cargo' ),
                    150 => __( '150 dpi — balanced, sharp text (recommended)', 'cargo' ),
                    300 => __( '300 dpi — print quality, smaller savings', 'cargo' ),
                ];
                foreach ( $dpis as $dpi => $label ) :
                    ?>
                    <option value="<?php echo esc_attr( $dpi ); ?>" <?php selected( (int) $s['pdf_dpi'], $dpi ); ?>><?php echo esc_html( $label ); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php $this->toggle( 'pdf_auto', $s['pdf_auto'], __( 'Shrink automatically', 'cargo' ), __( 'New PDFs in the selected folders are shrunk automatically, including files copied there outside WordPress. Checked every five minutes when WP-Cron runs. Needs Ghostscript', 'cargo' ) ); ?>
        <div class="isxs-field isxs-folder-field isxs-folder-single">
            <label for="isxs-pdf-backup-type"><?php esc_html_e( 'Keep the originals in', 'cargo' ); ?></label>
            <input type="hidden" id="isxs-pdf-backup" value="<?php echo esc_attr( $s['pdf_backup'] ); ?>">
            <?php $this->folder_picker_markup( 'isxs-pdf-backup-type' ); ?>
            <p class="isxs-hint"><?php esc_html_e( 'One folder outside the folders above, e.g. pdf-originals/. Each original is copied there under its own path before it is shrunk. Leave empty to keep no originals — the files are then overwritten and cannot be restored', 'cargo' ); ?></p>
        </div>
        <?php if ( $saved > 0 ) : ?>
            <p class="isxs-hint isxs-pdf-saved">
                <?php
                /* translators: %s: size, e.g. 120 MB. */
                printf( esc_html__( 'Saved so far: %s', 'cargo' ), esc_html( size_format( $saved, 1 ) ) );
                ?>
            </p>
        <?php endif; ?>
        <?php
        $extra = ob_get_clean();
        $this->tool_card(
            'compress_pdf',
            __( 'Shrink PDFs', 'cargo' ),
            __( 'Shrink PDFs in the selected folders with Ghostscript, without a Storage connection. Files that would shrink by less than 10% stay unchanged. Storage uploads follow the Offload settings separately.', 'cargo' ),
            __( 'Shrink PDFs', 'cargo' ),
            '',
            false,
            $extra
        );
    }

    /**
     * Render one bulk-tool card (Bulk Management Tools style: icon + title
     * + action button on top, divider, then description + progress).
     *
     * @param string $id      Tool id (offload|download|remove).
     * @param string $title   Card title.
     * @param string $desc    Description.
     * @param string $button  Button label.
     * @param string $variant '' or 'danger'.
     * @param bool   $hidden  Render the card collapsed (JS un-hides it when
     *                        the stats it depends on become non-zero).
     * @param string $extra   Optional extra HTML rendered after the description.
     */
    private function tool_card( $id, $title, $desc, $button, $variant = '', $hidden = false, $extra = '' ) {
        ?>
        <div class="isxs-card isxs-tool" data-tool="<?php echo esc_attr( $id ); ?>"<?php echo $hidden ? ' hidden' : ''; ?>>
            <div class="isxs-tool-top">
                <span class="isxs-tool-icon"><?php echo $this->tool_icon_svg( $id ); ?></span>
                <h2><?php echo esc_html( $title ); ?></h2>
                <div class="isxs-tool-actions">
                    <button type="button" class="isxs-btn isxs-btn-ghost isxs-tool-stop" hidden><?php esc_html_e( 'Stop', 'cargo' ); ?></button>
                    <button type="button" class="isxs-btn isxs-btn-danger isxs-tool-cancel" hidden><?php esc_html_e( 'Cancel', 'cargo' ); ?></button>
                    <button type="button" class="isxs-btn <?php echo $variant === 'danger' ? 'isxs-btn-danger' : 'isxs-btn-primary'; ?> isxs-tool-run"><?php echo esc_html( $button ); ?></button>
                </div>
            </div>
            <div class="isxs-tool-body">
                <p><?php echo esc_html( $desc ); ?></p>
                <?php echo $extra; ?>
                <div class="isxs-tool-progress" hidden>
                    <div class="isxs-progress-track"><div class="isxs-progress-fill"></div></div>
                    <span class="isxs-tool-percent"></span>
                    <span class="isxs-tool-count"><?php printf( esc_html__( '%s items', 'cargo' ), 0 ); ?></span>
                </div>
                <p class="isxs-tool-eta"></p>
                <ul class="isxs-tool-errors" hidden></ul>
            </div>
        </div>
        <?php
    }

    /**
     * Render the Sync/Verify card — reconciles `_isxs_offload` tracking
     * meta against what's actually in the bucket (see ISXM_Sync). This is
     * NOT a tool_card(): it's driven entirely by its own client-side batch
     * loop in admin.js (isxs_sync_scan / isxs_sync_apply /
     * isxs_sync_orphan_cleanup), not the generic server-side job engine —
     * so its run button deliberately does NOT use the `isxs-tool-run`
     * class or an `isxs-tool` wrapper, which would otherwise get picked up
     * by the generic job-engine click handlers (`.isxs-tool .isxs-tool-run`)
     * bound elsewhere in admin.js.
     */
    private function sync_card() {
        $last_run = ISXM_Sync::last_run();
        // The badge carries the verdict, not just "when" — green when the
        // last scan found everything in sync, red when it found
        // differences. `last_clean()` is null for a scan from a version
        // before the verdict was recorded, which falls back to the old
        // "checked N ago" wording rather than claiming either outcome.
        $last_clean = ISXM_Sync::last_clean();
        if ( $last_run === null ) {
            $badge_state = 'unknown';
            $badge_text  = __( 'Never checked against the real bucket', 'cargo' );
        } elseif ( $last_clean === true ) {
            $badge_state = 'ok';
            $badge_text  = __( 'Everything matches', 'cargo' );
        } elseif ( $last_clean === false ) {
            $badge_state = 'error';
            $badge_text  = __( 'Mismatches found', 'cargo' );
        } else {
            $badge_state = 'ok';
            $badge_text  = sprintf( /* translators: %s: human-readable time difference */ __( 'Last checked %s ago', 'cargo' ), human_time_diff( $last_run, time() ) );
        }
        // When the verdict replaces the timestamp in the label, the
        // timestamp still has to be reachable — hence the tooltip.
        $badge_title = $last_run === null
            ? ''
            : sprintf( /* translators: %s: human-readable time difference */ __( 'Last checked %s ago', 'cargo' ), human_time_diff( $last_run, time() ) );
        ?>
        <div class="isxs-card isxs-sync-card">
            <div class="isxs-tool-top">
                <span class="isxs-tool-icon"><?php echo $this->tool_icon_svg( 'sync' ); ?></span>
                <h2><?php esc_html_e( 'Sync with bucket', 'cargo' ); ?></h2>
                <div class="isxs-tool-actions">
                    <span class="isxs-conn-badge isxs-sync-status" data-state="<?php echo esc_attr( $badge_state ); ?>" title="<?php echo esc_attr( $badge_title ); ?>">
                        <span class="isxs-conn-dot"></span>
                        <span class="isxs-sync-status-text"><?php echo esc_html( $badge_text ); ?></span>
                    </span>
                    <button type="button" class="isxs-btn isxs-btn-primary isxs-sync-run"><?php esc_html_e( 'Sync with bucket', 'cargo' ); ?></button>
                </div>
            </div>
            <div class="isxs-tool-body">
                <p><?php esc_html_e( 'Compare the bucket with the plugin\'s records. Files deleted from the bucket outside the plugin are marked for upload again', 'cargo' ); ?></p>
                <div class="isxs-tool-progress" hidden>
                    <div class="isxs-progress-track"><div class="isxs-progress-fill"></div></div>
                    <span class="isxs-tool-percent"></span>
                    <span class="isxs-tool-count"><?php printf( esc_html__( '%s items', 'cargo' ), 0 ); ?></span>
                </div>
                <p class="isxs-tool-eta"></p>
                <ul class="isxs-tool-errors" hidden></ul>
                <div class="isxs-sync-result" hidden>
                    <div class="isxs-sync-summary"></div>
                    <div class="isxs-sync-sample"></div>
                    <button type="button" class="isxs-btn isxs-btn-danger isxs-sync-apply" hidden><?php esc_html_e( 'Clear stale meta', 'cargo' ); ?></button>
                    <div class="isxs-sync-orphan-actions" hidden>
                        <button type="button" class="isxs-btn isxs-btn-danger isxs-sync-orphan-run"><?php esc_html_e( 'Delete orphan objects', 'cargo' ); ?></button>
                        <p class="isxs-hint"><?php esc_html_e( 'Objects in the current prefix with no matching WordPress media', 'cargo' ); ?></p>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
}
