<?php
/**
 * Copyright (C) 2026 InsightX. GPLv3 or later. Original work by InsightX.
 *
 * ISXM_Tools — AJAX endpoints for InsightX Storage.
 *
 * Settings save, connection test, offload stats, and the bulk tools
 * (offload / download / remove) processed in small batches so the
 * admin UI can show live progress.
 *
 * @since 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class ISXM_Tools {

    const NONCE_ACTION       = 'isxs_admin_nonce';
    const MAX_BATCH          = 100;   // hard cap of items processed per AJAX request
    const TIME_BUDGET        = 15;    // seconds of processing per AJAX request
    /** Ceiling for set_time_limit() on AJAX requests. The batch loop itself
     *  is bounded by TIME_BUDGET, but the final bulk DB URL rewrite (and a
     *  network call whose own timeout somehow didn't fire) can outlive it.
     *  A finite ceiling protects the web server from a request that never
     *  returns, without capping the legitimately-long rewrite. */
    const MAX_REQUEST_SECONDS = 120;
    const PENDING_SCAN_WINDOW = 200;
    /** Rows per query of the one-time ledger backfill. Much larger than a
     *  transfer batch because it is pure DB work — no network, no image
     *  processing — so the cost per row is a fraction of a millisecond. */
    const BACKFILL_WINDOW     = 500;
    /** Rows per query of the one-pass end-of-run DB URL rewrite (the
     *  rewrite| phase). Also pure DB work, so like the backfill the window
     *  can be larger than a transfer batch — the real cost is the full-table
     *  probe, which runs ONCE per table per run regardless of window size. */
    const REWRITE_WINDOW      = 200;

    /** Short-lived cache of get_stats() so page loads don't re-run the COUNT
     *  + full-table-LIKE queries on every read — they dominate the DB at
     *  100k+ attachments. Anything that changes the answer (a finished run,
     *  a destination switch, any CLI command) asks for a fresh computation
     *  instead; see get_stats(). */
    const STATS_TRANSIENT = 'isxs_stats_cache';
    const STATS_TTL       = 60;

    /** @var array|null Per-request memo for get_stats(). */
    private static $stats_cache = null;

    /** @var ISXM_Job|null Job receiving intra-batch progress, if any. */
    private $progress_job = null;

    /** @var float Throttle stamp for progress_tick(). */
    private $progress_last_write = 0;

    /** @var ISXM_Tools|null Shared instance, so the background runner can
     *  reach the batch methods without re-registering every hook. */
    private static $instance = null;

    /** @var bool Guards against a second construction adding duplicate hooks. */
    private static $hooks_registered = false;

    public function __construct() {
        if ( self::$instance === null ) {
            self::$instance = $this;
        }
        if ( self::$hooks_registered ) {
            return;
        }
        self::$hooks_registered = true;

        add_action( 'wp_ajax_isxs_save_settings', [ $this, 'ajax_save_settings' ] );
        add_action( 'wp_ajax_isxs_reoptimize', [ $this, 'ajax_reoptimize' ] );
        add_action( 'wp_ajax_isxs_save_connection', [ $this, 'ajax_save_connection' ] );
        add_action( 'wp_ajax_isxs_disconnect', [ $this, 'ajax_disconnect' ] );
        add_action( 'wp_ajax_isxs_source_folders', [ $this, 'ajax_source_folders' ] );
        add_action( 'wp_ajax_isxs_server_folders', [ $this, 'ajax_server_folders' ] );
        add_action( 'wp_ajax_isxs_stats', [ $this, 'ajax_stats' ] );
        add_action( 'wp_ajax_isxs_offload_single', [ $this, 'ajax_offload_single' ] );
        add_action( 'wp_ajax_isxs_sync_scan', [ $this, 'ajax_sync_scan' ] );
        add_action( 'wp_ajax_isxs_sync_apply', [ $this, 'ajax_sync_apply' ] );
        add_action( 'wp_ajax_isxs_sync_orphan_cleanup', [ $this, 'ajax_sync_orphan_cleanup' ] );
        add_action( 'wp_ajax_isxs_diagnostic', [ $this, 'ajax_diagnostic' ] );
        add_action( self::WATCH_HOOK, [ __CLASS__, 'watch_server_folders' ] );
        add_action( self::PDF_WATCH_HOOK, [ __CLASS__, 'watch_pdf_folders' ] );
        add_filter( 'cron_schedules', [ __CLASS__, 'pdf_cron_schedule' ] );
        // Shrink first (priority 5), so the file that goes up is the small one.
        add_filter( 'isxfm_file_written', [ __CLASS__, 'auto_compress_pdf' ], 5, 2 );
        add_filter( 'isxfm_file_written', [ __CLASS__, 'offload_server_file' ], 10, 2 );
        add_filter( 'isxfm_file_removed', [ __CLASS__, 'forget_server_file' ], 10, 2 );
        add_filter( 'isxfm_cloud_exists', [ __CLASS__, 'cloud_target_exists' ], 10, 3 );
        add_filter( 'isxfm_cloud_folder_guard', [ __CLASS__, 'cloud_folder_guard' ], 10, 2 );
        add_filter( 'pre_update_option_' . ISXM_Settings::OPTION_KEY, [ __CLASS__, 'pin_legacy_cloud_destination' ] );
        add_filter( 'pre_update_option_' . ISXM_Connections::OPTION_KEY, [ __CLASS__, 'pin_legacy_cloud_destination' ] );
        add_action( 'template_redirect', [ __CLASS__, 'redirect_cloud_only' ] );
        // Sites that already had folders and auto-offload on before this
        // version get their schedule without having to save again.
        add_action( 'admin_init', [ __CLASS__, 'sync_watch_schedule' ] );
        add_action( 'admin_init', [ __CLASS__, 'sync_pdf_watch_schedule' ] );
    }

    /**
     * The shared instance. The bulk tools are no longer driven by their own
     * AJAX endpoints — ISXM_Background calls execute_batch() instead, and
     * needs the same object without side effects.
     *
     * @return ISXM_Tools
     */
    public static function instance() {
        if ( self::$instance === null ) {
            new self();
        }
        return self::$instance;
    }

    /**
     * Shared capability + nonce guard for every endpoint.
     */
    private function guard() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied', 'cargo' ) ], 403 );
        }
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
    }

    /**
     * Server folders are paths under the ABSPATH every site of a network
     * shares (other sites' uploads, the backup storage). On multisite only a
     * super admin may choose or browse them; a site administrator keeps the
     * Media Library offload of their own site.
     */
    public static function can_manage_server_folders() {
        return ! is_multisite() || is_super_admin();
    }

    /* ---------------------------------------------------------------------
     * Settings
     * ------------------------------------------------------------------ */

    /**
     * "Re-optimize existing images": one ~5 s step per request; the page
     * loops on `after` until `done`. `start` adds the total for the bar.
     */
    public function ajax_reoptimize() {
        $this->guard();
        if ( ! ISXM_Settings::get( 'optimize_images' ) ) {
            wp_send_json_error( [ 'message' => __( 'Turn on “Optimize images on upload” first', 'cargo' ) ] );
        }
        $out = ISXM_Offload::reoptimize_step( isset( $_POST['after'] ) ? absint( $_POST['after'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
        if ( ! empty( $_POST['start'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
            $out['total'] = ISXM_Offload::reoptimize_total();
        }
        wp_send_json_success( $out );
    }

    public function ajax_save_settings() {
        $this->guard();

        $current = ISXM_Settings::all();
        $bools   = [ 'offload_enabled', 'remove_local', 'persist_urls', 'use_prefix', 'use_year_month', 'use_object_version', 'deliver_enabled', 'force_https', 'assets_enabled', 'assets_force_https', 'source_use_year_month', 'use_type_folder', 'disable_thumbnails', 'optimize_images', 'letter_avatars', 'pdf_auto' ];

        $settings = [];
        foreach ( $bools as $key ) {
            $settings[ $key ] = ! empty( $_POST[ $key ] ) && $_POST[ $key ] !== 'false' && $_POST[ $key ] !== '0';
        }

        $allowed_providers     = array_keys( ISXM_Connections::providers() );
        $provider              = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'custom';
        $settings['provider']  = in_array( $provider, $allowed_providers, true ) ? $provider : 'custom';

        $source_provider              = isset( $_POST['source_provider'] ) ? sanitize_key( wp_unslash( $_POST['source_provider'] ) ) : 'custom';
        $settings['source_provider']  = in_array( $source_provider, $allowed_providers, true ) ? $source_provider : 'custom';

        $settings['cdn_domain'] = isset( $_POST['cdn_domain'] ) ? self::sanitize_cdn_domain( $_POST['cdn_domain'] ) : '';
        $settings['assets_cdn_domain'] = isset( $_POST['assets_cdn_domain'] ) ? self::sanitize_cdn_domain( $_POST['assets_cdn_domain'] ) : '';

        $settings['prefix']        = isset( $_POST['prefix'] ) ? self::sanitize_prefix( $_POST['prefix'] ) : '';
        $folders_warning = ''; $folders_notice = '';
        if ( isset( $_POST['source_folders'] ) ) {
            // The folder picker: one list, split back into the uploads root
            // and the as-is folders. Only re-classified when the selection
            // actually changed — every other autosave posts it too, and
            // classifying costs a listing request per folder.
            $folders = self::split_folders( wp_unslash( (string) $_POST['source_folders'] ) );
            $stored  = self::split_folders( ISXM_Settings::source_folders() );
            if ( self::same_folders( $folders, $stored ) ) {
                $settings['source_prefix']         = $current['source_prefix'];
                $settings['source_extra_prefixes'] = $current['source_extra_prefixes'];
                $settings['source_media']          = (bool) $current['source_media'];
            } else {
                $roles = self::assign_source_folders( $folders, $current['source_prefix'] );
                $settings['source_prefix']         = $roles['prefix'];
                $settings['source_extra_prefixes'] = $roles['extras'];
                $settings['source_media']          = $roles['media'];
                $folders_warning                   = $roles['warning'];
                $folders_notice                    = $roles['notice'];
            }
        } else {
            $settings['source_media']  = true;
            $settings['source_prefix'] = isset( $_POST['source_prefix'] ) ? self::sanitize_prefix( $_POST['source_prefix'] ) : '';
            $settings['source_extra_prefixes'] = isset( $_POST['source_extra_prefixes'] )
                ? self::sanitize_extra_prefixes( wp_unslash( (string) $_POST['source_extra_prefixes'] ), $settings['source_prefix'] )
                : '';
        }

        // Folder names go straight into an object key, so they get
        // sanitize_title() rather than sanitize_text_field() — that also
        // rules out the traversal and separator characters a key must not
        // contain. An empty name would collapse a path level (and could
        // collide two content types into one folder), so blank falls back
        // to the default instead of being stored.
        foreach ( ISXM_Settings::type_folder_fields() as $folder_key => $folder_meta ) {
            $folder_value = isset( $_POST[ $folder_key ] ) ? sanitize_title( wp_unslash( $_POST[ $folder_key ] ) ) : '';
            $settings[ $folder_key ] = $folder_value !== '' ? $folder_value : $folder_meta['default'];
        }

        $settings['source_public_base_url'] = isset( $_POST['source_public_base_url'] )
            ? esc_url_raw( trim( wp_unslash( $_POST['source_public_base_url'] ) ) )
            : '';
        // Only http(s) base URLs make sense as a DB-search target — a
        // relative or scheme-less value can never match a real URL and
        // would just pollute the rewrite map.
        if ( $settings['source_public_base_url'] !== '' && ! preg_match( '#^https?://#i', $settings['source_public_base_url'] ) ) {
            $settings['source_public_base_url'] = '';
        }

        // Server folders for the "Upload server folders" tool. Not posted →
        // keep what is stored (save() would otherwise reset it to default).
        delete_transient( self::SERVER_STATS ); // folders may change below
        $settings['offload_media_library'] = (bool) $current['offload_media_library'];
        $can_folders = self::can_manage_server_folders();
        if ( isset( $_POST['offload_folders'] ) && ! $can_folders ) {
            // Site admin on multisite: only the Media Library chip counts.
            $split = self::split_offload_folders( wp_unslash( (string) $_POST['offload_folders'] ) );
            $settings['offload_media_library']  = $split['media'];
            $settings['offload_server_folders'] = $current['offload_server_folders'];
        } elseif ( isset( $_POST['offload_folders'] ) ) {
            // The Offload card's one field: the uploads chip switches the
            // Media Library on, everything else is a server folder.
            $split = self::split_offload_folders( wp_unslash( (string) $_POST['offload_folders'] ) );
            $settings['offload_media_library']  = $split['media'];
            $settings['offload_server_folders'] = $split['folders'];
            if ( $split['inside_uploads'] ) {
                $folders_warning = trim( $folders_warning . ' ' . sprintf( __( 'Folders inside %1$s were removed — the Media Library chip already covers them: %2$s', 'cargo' ), ISXM_Settings::uploads_relative(), implode( ', ', $split['inside_uploads'] ) ) );
            }
            if ( $split['rejected'] ) {
                $folders_warning = trim( $folders_warning . ' ' . sprintf( __( 'These server folders cannot be uploaded and were removed: %s', 'cargo' ), implode( ', ', $split['rejected'] ) ) );
            }
        } elseif ( isset( $_POST['offload_server_folders'] ) && $can_folders ) {
            $server = self::sanitize_server_folders( wp_unslash( (string) $_POST['offload_server_folders'] ) );
            $settings['offload_server_folders'] = $server['value'];
            if ( $server['rejected'] ) {
                $folders_warning = trim( $folders_warning . ' ' . sprintf( __( 'These server folders cannot be uploaded and were removed: %s', 'cargo' ), implode( ', ', $server['rejected'] ) ) );
            }
        } else {
            $settings['offload_server_folders'] = $current['offload_server_folders'];
        }

        // "Optimize images on upload" options. Not posted → keep what is stored.
        $settings['optimize_max_dimension'] = isset( $_POST['optimize_max_dimension'] ) ? ISXM_Offload::pick( (int) $_POST['optimize_max_dimension'], ISXM_Offload::OPTIMIZE_MAX_CHOICES, ISXM_Offload::OPTIMIZE_MAX_DIMENSION ) : (int) $current['optimize_max_dimension'];
        $settings['optimize_product_max']   = isset( $_POST['optimize_product_max'] ) ? ISXM_Offload::pick( (int) $_POST['optimize_product_max'], ISXM_Offload::OPTIMIZE_PRODUCT_CHOICES, ISXM_Offload::OPTIMIZE_PRODUCT_MAX ) : (int) $current['optimize_product_max'];

        // "Shrink PDFs" card. Not posted → keep what is stored.
        $settings['pdf_dpi']     = isset( $_POST['pdf_dpi'] ) && isset( ISXM_Pdf::PRESETS[ (int) $_POST['pdf_dpi'] ] ) ? (int) $_POST['pdf_dpi'] : (int) $current['pdf_dpi'];
        $settings['pdf_folders'] = $current['pdf_folders'];
        $settings['pdf_backup']  = $current['pdf_backup'];
        if ( isset( $_POST['pdf_folders'] ) && $can_folders ) {
            $pdf = self::sanitize_server_folders( wp_unslash( (string) $_POST['pdf_folders'] ), true );
            $settings['pdf_folders'] = $pdf['value'];
            if ( $pdf['rejected'] ) {
                $folders_warning = trim( $folders_warning . ' ' . sprintf( __( 'These folders cannot be used and were removed: %s', 'cargo' ), implode( ', ', $pdf['rejected'] ) ) );
            }
        }
        if ( isset( $_POST['pdf_backup'] ) ) {
            $backup = self::check_pdf_backup( wp_unslash( (string) $_POST['pdf_backup'] ), $settings['pdf_folders'], $settings['offload_server_folders'] );
            if ( is_wp_error( $backup ) ) {
                $folders_warning = trim( $folders_warning . ' ' . $backup->get_error_message() );
            } else {
                $settings['pdf_backup'] = $backup;
            }
        }

        // A Source Public URL on the destination host is accepted silently:
        // it is legitimate when one CDN domain stays in front of the media
        // across the provider switch, and both the old refusal (blocked
        // every autosaved setting) and the later warning (a red toast on
        // every save) got in the way more than they helped.

        // Detect a destination switch before saving overwrites $current —
        // the frontend uses this to reset all 4 tools' UI/resume state,
        // since a stale "Resume" pointing at the previous destination is
        // meaningless once it has changed. Connection details (bucket/
        // endpoint/etc.) now live entirely in ISXM_Connections keyed by
        // provider slug, so a provider change here IS a destination change;
        // an edit to the currently-selected provider's own connection
        // details is signalled separately by ajax_save_connection().
        $destination_changed = ( $current['provider'] !== $settings['provider'] );

        ISXM_Settings::save( $settings );
        self::sync_watch_schedule();
        self::sync_pdf_watch_schedule();

        wp_send_json_success( [
            'message'              => $folders_warning !== '' ? $folders_warning : ( $folders_notice !== '' ? $folders_notice : __( 'Settings saved', 'cargo' ) ),
            'warning'              => $folders_warning !== '',
            // The picker's "Media Library" badge: none when no ticked folder is the uploads root.
            'source_prefix'        => ISXM_Settings::get( 'source_media' ) ? ISXM_Settings::get( 'source_prefix' ) : '',
            'public_base_url'      => ISXM_Settings::public_base_url(),
            'destination_changed'  => $destination_changed,
            // Refreshed on every response: an admin page left open past the
            // nonce's 24h lifetime otherwise starts failing every save with
            // a bare "An error occurred" and no way to tell why.
            'nonce'                => wp_create_nonce( self::NONCE_ACTION ),
        ] );
    }

    /**
     * Validate a custom delivery domain (CDN) value.
     *
     * cdn_domain is embedded into every rewritten media URL and into the
     * old-URL patterns of the permanent DB rewrite, so it must be a plain
     * hostname (optionally http(s)-prefixed, optionally with a port) —
     * never a path, query string or scheme-relative junk that would
     * corrupt URLs. Invalid values fall back to '' (the provider's own
     * URL is used instead) rather than producing broken links.
     *
     * @param mixed $value Raw user input.
     * @return string Normalized hostname, or '' when invalid.
     */
    private static function sanitize_cdn_domain( $value ) {
        $value = sanitize_text_field( wp_unslash( (string) $value ) );
        $value = untrailingslashit( preg_replace( '#^https?://#i', '', trim( $value ) ) );
        if ( $value === '' ) {
            return '';
        }
        // hostname[:port] — letters, digits, dots, hyphens (underscores
        // allowed for internal LAN hosts), plus an optional numeric port.
        if ( ! preg_match( '#^[A-Za-z0-9]([A-Za-z0-9._-]*[A-Za-z0-9])?(?::\d{1,5})?$#', $value ) ) {
            return '';
        }
        return $value;
    }

    /**
     * Sanitize a bucket path prefix (destination and source).
     *
     * Keeps the existing behaviour (strip '..' and backslashes) and adds
     * control-character removal. The prefix becomes object keys and URL
     * path segments — it is not an injection vector (every consumer either
     * prepares its SQL or URL-encodes path segments), so spaces/unicode
     * stay allowed while the characters that break paths are refused.
     *
     * @param mixed $value Raw user input.
     * @return string Normalized prefix (trailing slash, no leading slash), or ''.
     */
    private static function sanitize_prefix( $value ) {
        $value = sanitize_text_field( wp_unslash( (string) $value ) );
        $value = str_replace( '\\', '', $value );
        $value = preg_replace( '#[\x00-\x1f\x7f]#', '', $value );
        // Drop empty and dot-only segments rather than deleting '..' as a
        // substring: that turned "..." into ".", and a "./" segment in a key
        // is collapsed by browsers, so every URL under it 404'd.
        $segments = array_filter( explode( '/', trim( $value ) ), function ( $segment ) {
            return trim( $segment, '. ' ) !== '';
        } );
        if ( ! $segments ) {
            return '';
        }
        return implode( '/', $segments ) . '/';
    }

    /**
     * Comma-separated sanitized folders for `source_extra_prefixes` (line
     * breaks accepted too). A folder inside the main Source Prefix is
     * dropped: the Media Library pass already lists it, and copying it
     * again would duplicate every file.
     *
     * @param string $value         Raw input value (already unslashed).
     * @param string $source_prefix Sanitized Source Prefix being saved with it.
     * @return string
     */
    public static function sanitize_extra_prefixes( $value, $source_prefix ) {
        $out = [];
        foreach ( preg_split( '/[,\r\n]+/', (string) $value ) as $line ) {
            $prefix = self::sanitize_prefix( $line );
            if ( $prefix === '' || ( $source_prefix !== '' && strpos( $prefix, $source_prefix ) === 0 ) ) continue;
            $out[ $prefix ] = true;
        }
        return implode( ', ', array_keys( $out ) );
    }

    /**
     * Comma/newline-separated folders → sanitized, de-duplicated list.
     *
     * @return string[]
     */
    private static function split_folders( $value ) {
        $out = [];
        foreach ( preg_split( '/[,\r\n]+/', (string) $value ) as $part ) {
            $prefix = self::sanitize_prefix( $part );
            if ( $prefix !== '' ) $out[ $prefix ] = true;
        }
        return array_keys( $out );
    }

    private static function same_folders( array $a, array $b ) {
        sort( $a ); sort( $b );
        return $a === $b;
    }

    /**
     * Decide which picked folder is the uploads root (Source Prefix) and
     * which are copied as-is: every folder is sampled, and the one whose
     * keys resolve to the most attachments is the Media Library. The Media
     * Library is optional — when no picked folder holds attachments, the run
     * only copies the picked folders, key for key.
     *
     * @param string[]      $folders  Sanitized folders, in the user's order.
     * @param string        $previous Current Source Prefix (kept when unused, fallback when unreadable).
     * @param callable|null $score    folder => int|WP_Error; defaults to sampling the source.
     * @return array{prefix:string,extras:string,media:bool,warning:string,notice:string}
     */
    public static function assign_source_folders( array $folders, $previous, $score = null ) {
        $score = $score ?: [ 'ISXM_Migrate', 'count_attachment_matches' ];
        $best = ''; $best_score = 0; $failed = false;
        foreach ( $folders as $folder ) {
            $n = call_user_func( $score, $folder );
            if ( is_wp_error( $n ) ) { $failed = true; continue; }
            if ( $n > $best_score ) { $best = $folder; $best_score = $n; }
        }
        $out = [ 'prefix' => (string) $previous, 'media' => false, 'warning' => '', 'notice' => '' ];
        if ( $best !== '' ) {
            $out['prefix'] = $best; $out['media'] = true;
        } elseif ( $failed ) {
            // Can't tell — keep the previous root if it is still ticked.
            $out['media']   = in_array( $previous, $folders, true );
            $out['warning'] = __( 'Could not read the source bucket to find the Media Library folder — the previous setting is kept. Check the source connection.', 'cargo' );
        } elseif ( $folders ) {
            $out['notice'] = __( 'No Media Library folder selected — Migrate will copy only the selected folders, keeping their paths.', 'cargo' );
        }
        $root   = $out['media'] ? $out['prefix'] : '';
        $extras = array_values( array_diff( $folders, [ $root ] ) );
        $out['extras'] = self::sanitize_extra_prefixes( implode( ',', $extras ), $root );
        return $out;
    }

    /** Server folders that are never uploaded: core code, not content. */
    const BLOCKED_SERVER_FOLDERS = [ 'wp-admin/', 'wp-includes/', 'wp-content/plugins/', 'wp-content/mu-plugins/', 'wp-content/themes/', 'wp-content/upgrade/' ];

    /**
     * Absolute path of a server folder (relative to ABSPATH) when it may be
     * uploaded: an existing directory inside the WordPress root (symlinks
     * resolved), not hidden and not core code.
     *
     * @param string $folder Sanitized "folder/" path.
     * @return string Absolute path with trailing slash, or '' when not allowed.
     */
    public static function server_folder_path( $folder, $allow_uploads = false ) {
        if ( $folder === '' || preg_match( '#(^|/)\.#', $folder ) ) return '';
        // The uploads tree is the Media Library's (Offload's uploads chip),
        // never uploaded again as raw files.
        if ( ! $allow_uploads && strpos( $folder, ISXM_Settings::uploads_relative() ) === 0 ) return '';
        foreach ( self::BLOCKED_SERVER_FOLDERS as $blocked ) {
            if ( strpos( $folder, $blocked ) === 0 ) return '';
        }
        $root = realpath( ABSPATH );
        $path = realpath( ABSPATH . $folder );
        if ( ! $root || ! $path || ! is_dir( $path ) ) return '';
        $root = trailingslashit( $root ); $path = trailingslashit( $path );
        return ( strpos( $path, $root ) === 0 && $path !== $root ) ? $path : '';
    }

    /**
     * The Offload card's field → Media Library on/off + server folders.
     * Folders inside uploads are dropped (the uploads chip covers them).
     *
     * @return array{media:bool,folders:string,inside_uploads:string[],rejected:string[]}
     */
    public static function split_offload_folders( $value ) {
        $uploads = ISXM_Settings::uploads_relative();
        $media = false; $inside = []; $rest = [];
        foreach ( preg_split( '/[,\r\n]+/', (string) $value ) as $part ) {
            $folder = self::sanitize_prefix( $part );
            if ( $folder === '' ) continue;
            if ( $folder === $uploads ) { $media = true; continue; }
            if ( strpos( $folder, $uploads ) === 0 ) { $inside[] = $folder; continue; }
            $rest[] = trim( $part ); // as typed, so a refusal names what the user wrote
        }
        $server = self::sanitize_server_folders( implode( ',', $rest ) );
        return [ 'media' => $media, 'folders' => $server['value'], 'inside_uploads' => $inside, 'rejected' => $server['rejected'] ];
    }

    /**
     * @return array{value:string,rejected:string[]} Comma-joined allowed folders, and the ones dropped.
     */
    public static function sanitize_server_folders( $value, $allow_uploads = false ) {
        $ok = []; $rejected = [];
        foreach ( preg_split( '/[,\r\n]+/', (string) $value ) as $part ) {
            if ( trim( $part ) === '' ) continue;
            $folder = self::sanitize_prefix( $part );
            if ( $folder !== '' && self::server_folder_path( $folder, $allow_uploads ) !== '' ) {
                $ok[ $folder ] = true;
            } else {
                $rejected[] = trim( $part );
            }
        }
        return [ 'value' => implode( ', ', array_keys( $ok ) ), 'rejected' => $rejected ];
    }

    /**
     * Every file under a server folder, as paths relative to ABSPATH, sorted
     * so a cursor (the last path done) can resume the walk exactly. Hidden
     * files and folders are skipped.
     *
     * @return string[]
     */
    public static function server_folder_files( $folder, $allow_uploads = false ) {
        $base = self::server_folder_path( $folder, $allow_uploads );
        if ( $base === '' ) return [];
        $root  = trailingslashit( realpath( ABSPATH ) );
        $files = [];
        $iter  = new RecursiveIteratorIterator( new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
            function ( $item ) use ( $root, $allow_uploads ) {
                if ( strpos( $item->getFilename(), '.' ) === 0 ) return false;
                // Picking "wp-content/" must not walk into plugins/ or themes/,
                // nor into uploads (the Media Library goes up as attachments).
                return ! $item->isDir() || ! self::server_path_blocked( substr( $item->getPathname(), strlen( $root ) ) . '/', $allow_uploads );
            }
        ) );
        foreach ( $iter as $item ) {
            if ( $item->isFile() ) $files[] = substr( $item->getPathname(), strlen( $root ) );
        }
        sort( $files, SORT_STRING );
        return $files;
    }

    /* ---------------------------------------------------------------------
     * Shrink PDFs
     * ------------------------------------------------------------------ */

    /** Done PDFs: relpath => [mtime after, dpi], so a run never shrinks a file twice. */
    const PDF_DONE  = 'isxs_pdf_compressed';
    /** Bytes saved so far, shown on the card. */
    const PDF_SAVED = 'isxs_pdf_saved';
    const PDF_FAILED = 'isxs_pdf_auto_failed';
    const PDF_WATCH_HOOK = 'isxs_pdf_folder_watch';
    const PDF_WATCH_INTERVAL = 300;

    /** Check selected folders for new PDFs every five minutes. */
    public static function pdf_cron_schedule( $schedules ) {
        $schedules['isxs_pdf_five_minutes'] = [ 'interval' => self::PDF_WATCH_INTERVAL, 'display' => __( 'Every five minutes', 'cargo' ) ];
        return $schedules;
    }

    public static function sync_pdf_watch_schedule() {
        $wanted = ISXM_Settings::get( 'pdf_auto' ) && ISXM_Settings::pdf_folders();
        $scheduled = wp_next_scheduled( self::PDF_WATCH_HOOK );
        if ( $wanted && ! $scheduled ) {
            wp_schedule_event( time() + self::PDF_WATCH_INTERVAL, 'isxs_pdf_five_minutes', self::PDF_WATCH_HOOK );
        } elseif ( ! $wanted && $scheduled ) {
            wp_clear_scheduled_hook( self::PDF_WATCH_HOOK );
        }
    }

    /** Start the same background job used by the button when a PDF appears on disk. */
    public static function watch_pdf_folders() {
        if ( ! ISXM_Settings::get( 'pdf_auto' ) || ! ISXM_Settings::pdf_folders() ) return false;
        if ( ! ISXM_Pdf::available() && ! apply_filters( 'isxs_pdf_runner', null ) ) return false;
        if ( ISXM_Job::running() ) return false;
        $failed = get_option( self::PDF_FAILED, [] );
        $failed = is_array( $failed ) ? $failed : [];
        $dpi = (int) ISXM_Settings::get( 'pdf_dpi' );
        $pending = array_filter( self::pdf_pending_files(), function ( $file ) use ( $failed, $dpi ) {
            $mark = $failed[ $file ] ?? null;
            return ! is_array( $mark ) || (int) ( $mark[0] ?? -1 ) !== (int) @filemtime( ABSPATH . $file ) || (int) ( $mark[1] ?? -1 ) !== $dpi;
        } );
        if ( ! $pending ) return false;
        $result = ISXM_Background::start_job( 'compress_pdf' );
        return ! isset( $result['error'] );
    }

    /**
     * The originals folder: one folder, not inside a folder being shrunk
     * (its copies would be shrunk too) nor inside an Offload folder (they
     * would go up to the bucket). "" = keep no originals.
     *
     * @return string|WP_Error
     */
    public static function check_pdf_backup( $value, $pdf_folders, $offload_folders ) {
        $value = trim( (string) $value );
        if ( $value === '' ) return '';
        $folder = self::sanitize_prefix( $value );
        if ( $folder === '' || preg_match( '#(^|/)\.#', $folder ) || self::server_path_blocked( $folder ) ) {
            return new WP_Error( 'isxs_pdf_backup', __( 'That folder cannot hold the original PDFs', 'cargo' ) );
        }
        $pdf = trim( (string) $pdf_folders ) === '' ? ISXM_Settings::server_folders() : preg_split( '/\s*,\s*/', trim( (string) $pdf_folders ) );
        foreach ( $pdf as $f ) {
            if ( $f !== '' && strpos( $folder, trailingslashit( $f ) ) === 0 ) {
                return new WP_Error( 'isxs_pdf_backup', __( 'The originals folder cannot be inside a folder being shrunk', 'cargo' ) );
            }
        }
        foreach ( preg_split( '/\s*,\s*/', trim( (string) $offload_folders ) ) as $f ) {
            if ( $f !== '' && strpos( $folder, trailingslashit( $f ) ) === 0 ) {
                return new WP_Error( 'isxs_pdf_backup', __( 'The originals folder cannot be inside a folder on the Offload media card (the originals would go up to the bucket)', 'cargo' ) );
            }
        }
        return $folder;
    }

    /** PDFs in the chosen folders not shrunk yet at the current dpi (or lower). */
    public static function pdf_pending_files() {
        $done   = get_option( self::PDF_DONE, [] );
        $done   = is_array( $done ) ? $done : [];
        $dpi    = (int) ISXM_Settings::get( 'pdf_dpi' );
        $backup = (string) ISXM_Settings::get( 'pdf_backup' );
        $out    = [];
        foreach ( ISXM_Settings::pdf_folders() as $folder ) {
            foreach ( self::server_folder_files( $folder, true ) as $file ) {
                if ( strtolower( substr( $file, -4 ) ) !== '.pdf' ) continue;
                if ( $backup !== '' && strpos( $file, $backup ) === 0 ) continue;
                $mark = $done[ $file ] ?? null;
                if ( is_array( $mark ) && (int) $mark[0] === (int) @filemtime( ABSPATH . $file ) && (int) $mark[1] <= $dpi ) continue;
                $out[ $file ] = true;
            }
        }
        $out = array_keys( $out );
        sort( $out, SORT_STRING );
        return $out;
    }

    /**
     * Shrinks one PDF on this server. Storage sync remains a separate job.
     *
     * @return array|WP_Error {replaced, before, after, uploaded}
     */
    public static function compress_pdf_file( $relative ) {
        $relative = ltrim( (string) $relative, '/' );
        $result   = self::shrink_pdf_local( $relative );
        if ( is_wp_error( $result ) ) return $result;

        $result['uploaded'] = false;
        if ( $result['replaced'] ) delete_transient( self::SERVER_STATS );
        return $result;
    }

    /**
     * The shrinking half of compress_pdf_file(), with no upload: original
     * copied to the originals folder (when set), file replaced in place,
     * remembered as done, bytes saved counted.
     *
     * @return array|WP_Error {replaced, before, after}
     */
    public static function shrink_pdf_local( $relative ) {
        $relative = ltrim( (string) $relative, '/' );
        $path     = ABSPATH . $relative;
        $dpi      = (int) ISXM_Settings::get( 'pdf_dpi' );
        $backup   = (string) ISXM_Settings::get( 'pdf_backup' );
        if ( ! is_file( $path ) ) return new WP_Error( 'isxs_pdf_missing', __( 'File not found', 'cargo' ) );
        if ( $backup !== '' ) {
            $copy = ABSPATH . $backup . $relative;
            if ( ! file_exists( $copy ) && ( ! wp_mkdir_p( dirname( $copy ) ) || ! @copy( $path, $copy ) ) ) {
                return new WP_Error( 'isxs_pdf_backup_failed', __( 'Could not copy the original to the originals folder — the file was not shrunk', 'cargo' ) );
            }
        }
        $result = ISXM_Pdf::compress( $path, $dpi, apply_filters( 'isxs_pdf_runner', null ) );
        if ( is_wp_error( $result ) ) return $result;

        if ( ! $result['partial'] ) { // out of time: the next run does the rest
            $done              = get_option( self::PDF_DONE, [] );
            $done              = is_array( $done ) ? $done : [];
            $done[ $relative ] = [ (int) @filemtime( $path ), $dpi ];
            update_option( self::PDF_DONE, $done, false );
        }

        if ( $result['replaced'] ) {
            update_option( self::PDF_SAVED, (int) get_option( self::PDF_SAVED, 0 ) + $result['before'] - $result['after'], false );
        }
        return $result;
    }

    /**
     * "Shrink PDFs automatically": a PDF written through File Manager into
     * one of the card's folders is shrunk before it goes up. Filter
     * `isxfm_file_written`, priority 5 (before offload_server_file()).
     *
     * @return string[]
     */
    public static function auto_compress_pdf( $notes, $relative ) {
        $notes    = (array) $notes;
        $relative = ltrim( (string) $relative, '/' );
        if ( ! ISXM_Settings::get( 'pdf_auto' ) || strtolower( substr( $relative, -4 ) ) !== '.pdf' ) return $notes;
        // Heavy, and it rewrites the file: administrators only.
        if ( ! current_user_can( 'manage_options' ) ) return $notes;
        $backup = (string) ISXM_Settings::get( 'pdf_backup' );
        if ( $backup !== '' && strpos( $relative, $backup ) === 0 ) return $notes;
        $inside = false;
        foreach ( ISXM_Settings::pdf_folders() as $folder ) {
            if ( strpos( $relative, $folder ) === 0 ) { $inside = true; break; }
        }
        if ( ! $inside ) return $notes;
        if ( ! ISXM_Pdf::available() && ! apply_filters( 'isxs_pdf_runner', null ) ) return $notes;

        $result = self::shrink_pdf_local( $relative );
        if ( is_wp_error( $result ) ) {
            /* translators: %s: error. */
            $notes[] = sprintf( __( 'not shrunk: %s', 'cargo' ), $result->get_error_message() );
        } elseif ( $result['replaced'] ) {
            /* translators: 1: size before, 2: size after. */
            $notes[] = sprintf( __( 'shrunk from %1$s to %2$s', 'cargo' ), size_format( $result['before'], 1 ), size_format( $result['after'], 1 ) );
        }
        return $notes;
    }

    /** One batch of "Shrink PDFs". Cursor: the last path done. */
    private function batch_compress_pdf( $cursor ) {
        $after   = (string) $cursor;
        $started = microtime( true );
        $budget  = self::time_budget();
        $processed = 0; $errors = [];
        $failed = get_option( self::PDF_FAILED, [] );
        $failed = is_array( $failed ) ? $failed : [];
        $original_failed = $failed;
        $pending = array_values( array_filter( self::pdf_pending_files(), function ( $f ) use ( $after ) {
            return $after === '' || $after === '0' || strcmp( $f, $after ) > 0;
        } ) );
        foreach ( $pending as $relative ) {
            if ( microtime( true ) - $started >= $budget || ISXM_Job::signal( 'compress_pdf' ) !== '' ) {
                if ( $failed !== $original_failed ) update_option( self::PDF_FAILED, $failed, false );
                return [ 'processed' => $processed, 'cursor' => $after, 'done' => false, 'errors' => $errors ];
            }
            $result = self::compress_pdf_file( $relative );
            if ( is_wp_error( $result ) ) {
                $errors[] = $relative . ': ' . $result->get_error_message();
                $failed[ $relative ] = [ (int) @filemtime( ABSPATH . $relative ), (int) ISXM_Settings::get( 'pdf_dpi' ) ];
            } else {
                unset( $failed[ $relative ] );
            }
            $processed++;
            $after = $relative;
        }
        if ( $failed !== $original_failed ) update_option( self::PDF_FAILED, $failed, false );
        return [ 'processed' => $processed, 'cursor' => $after, 'done' => true, 'errors' => $errors ];
    }

    /** Under a folder that is never uploaded as raw files (site code, uploads)? */
    private static function server_path_blocked( $relative, $allow_uploads = false ) {
        $blocked_folders = $allow_uploads ? self::BLOCKED_SERVER_FOLDERS : array_merge( self::BLOCKED_SERVER_FOLDERS, [ ISXM_Settings::uploads_relative() ] );
        foreach ( $blocked_folders as $blocked ) {
            if ( strpos( $relative, $blocked ) === 0 ) return true;
        }
        // Backups never go to the bucket, whichever folder was chosen above
        // them: the Backup module's storage (whole-site archives, job secrets)
        // and any folder File Manager treats as a backup folder.
        if ( defined( 'ISX_STORAGE_PATH' ) ) {
            $storage = ltrim( substr( wp_normalize_path( (string) ISX_STORAGE_PATH ), strlen( wp_normalize_path( (string) ABSPATH ) ) ), '/' );
            if ( $storage !== '' && strpos( wp_normalize_path( ISX_STORAGE_PATH ), wp_normalize_path( ABSPATH ) ) === 0 && strpos( $relative . '/', trailingslashit( $storage ) ) === 0 ) return true;
        }
        $parts = explode( '/', strtolower( $relative ) );
        array_pop( $parts ); // folder names only: "backup-guide.pdf" is fine
        $words = class_exists( 'ISXM_File_Manager' ) ? ISXM_File_Manager::SECRET_DIRS : [ 'backup', 'updraft', 'backwpup', 'wpvivid', 'duplicator', 'ai1wm' ];
        foreach ( $parts as $part ) {
            foreach ( $words as $word ) {
                if ( $part !== '' && strpos( $part, $word ) !== false ) return true;
            }
        }
        return false;
    }

    /**
     * A File Manager write (upload, new file, copy, rename, move) anywhere
     * outside the Media Library goes up at once when "Offload Media" is on.
     * A file outside the Offload card's folders first adds its folder there
     * (so links to it are rewritten and the hourly watch retries a failed
     * upload). Filter `isxfm_file_written`: returns $notes plus lines for
     * the toast.
     *
     * @return string[]
     */
    public static function offload_server_file( $notes, $relative ) {
        $notes    = (array) $notes;
        $relative = ltrim( (string) $relative, '/' );
        if ( self::pdf_in_selected_folder( $relative ) && ! ISXM_Settings::is_configured() ) return $notes;
        if ( ! ISXM_Settings::get( 'offload_enabled' ) || ! is_file( ABSPATH . $relative ) ) return $notes;
        if ( preg_match( '#(^|/)\.#', $relative ) || self::server_path_blocked( $relative ) ) return $notes;

        // Only administrators widen the Offload card. Anyone else's file goes
        // up only when it is inside a folder already chosen there — a file
        // dropped into wp-content/updraft/ must not send every backup there
        // to a public bucket.
        $chosen = false;
        foreach ( ISXM_Settings::server_folders() as $folder ) {
            if ( strpos( $relative, $folder ) === 0 ) { $chosen = true; break; }
        }
        $added = $chosen || ! current_user_can( 'manage_options' ) ? '' : self::add_server_folder_for( $relative );
        if ( ! $chosen && $added === '' && strpos( $relative, '/' ) !== false ) return $notes;
        if ( $added !== '' ) {
            /* translators: %s: folder, e.g. download/. */
            $notes[] = sprintf( __( 'added %s to the Offload media card', 'cargo' ), $added );
        }

        $type   = wp_check_filetype( wp_basename( $relative ) );
        $client = new ISXM_Client();
        $result = $client->put_object( $relative, ABSPATH . $relative, $type['type'] ?: 'application/octet-stream', (bool) ISXM_Settings::get( 'send_public_acl' ) );
        if ( is_wp_error( $result ) ) {
            /* translators: 1: destination, e.g. "Cloudflare R2 · bucket shop", 2: storage error. */
            array_unshift( $notes, sprintf( __( 'Not on %1$s yet: %2$s (retried on the next hourly check)', 'cargo' ), self::destination_label(), $result->get_error_message() ) );
            return $notes;
        }
        self::manifest_merge( [ $relative => (int) @filemtime( ABSPATH . $relative ) ] );
        /* translators: %s: destination, e.g. "Cloudflare R2 · bucket shop". */
        array_unshift( $notes, sprintf( __( 'Uploaded to %s', 'cargo' ), self::destination_label() ) );
        $settings = ISXM_Settings::all();
        $destination = self::server_destination( $settings );
        if ( self::drop_local_on() && $settings['deliver_enabled'] && self::drop_local_copy( $relative, $client, $destination ) ) {
            $notes[] = __( 'server copy removed, the file stays on the bucket', 'cargo' );
        } elseif ( isset( self::cloud_only()[ $relative ] ) ) {
            // The file is back on this server (uploaded again): not cloud-only any more.
            self::cloud_only_merge( [], [ $relative ] );
        }
        if ( self::defer_server_drop() && ( $chosen || $added !== '' ) ) {
            self::pending_server_drop_merge( self::server_drop_candidate( $relative, $destination ) );
        } elseif ( isset( self::pending_server_drop()[ $relative ] ) ) {
            self::pending_server_drop_merge( [], [ $relative ] );
        }
        return $notes;
    }

    /**
     * A File Manager delete / rename / move: the bucket copy of a file this
     * plugin uploaded goes too, and it is forgotten. Keys it never uploaded
     * are not touched. Filter `isxfm_file_removed`.
     *
     * @return string[]
     */
    public static function forget_server_file( $notes, $relative ) {
        $notes    = (array) $notes;
        $relative = ltrim( (string) $relative, '/' );
        $manifest = self::server_manifest();
        $info = self::cloud_only()[ $relative ] ?? self::pending_server_drop()[ $relative ] ?? [];
        if ( ! isset( $manifest[ $relative ] ) && ! $info ) return $notes;
        $done = self::server_client( $info )->delete_object( $relative );
        if ( is_wp_error( $done ) ) {
            /* translators: 1: destination, 2: storage error. */
            $notes[] = sprintf( __( 'still on %1$s: %2$s', 'cargo' ), self::destination_label(), $done->get_error_message() );
            return $notes;
        }
        self::manifest_merge( [], [ $relative ] );
        self::cloud_only_merge( [], [ $relative ] );
        if ( isset( self::pending_server_drop()[ $relative ] ) ) self::pending_server_drop_merge( [], [ $relative ] );
        if ( isset( self::keep_local()[ $relative ] ) ) {
            $keep = self::keep_local();
            unset( $keep[ $relative ] );
            update_option( self::SERVER_KEEP_LOCAL, $keep, false );
        }
        /* translators: %s: destination. */
        $note = sprintf( __( 'removed from %s', 'cargo' ), self::destination_label( $info ) );
        if ( ! in_array( $note, $notes, true ) ) $notes[] = $note;
        return $notes;
    }

    /** Where offloaded files go, for people: "Cloudflare R2 · bucket shop". */
    public static function destination_label( array $info = [] ) {
        $slug      = (string) ( $info['provider'] ?? ISXM_Settings::get( 'provider' ) );
        $providers = ISXM_Connections::providers();
        $label     = $providers[ $slug ]['label'] ?? $providers['custom']['label'];
        $bucket    = (string) ( $info['bucket'] ?? ISXM_Connections::get( $slug )['bucket'] ?? '' );
        /* translators: 1: provider name, 2: bucket name. */
        return $bucket === '' ? $label : sprintf( __( '%1$s · bucket %2$s', 'cargo' ), $label, $bucket );
    }

    /**
     * Is a server file on the destination bucket right now? Asks the
     * bucket itself (HEAD), so it answers "where did my file go?".
     *
     * @return array|WP_Error {destination, key, exists, size?, modified?, url, healed}
     */
    public static function server_file_status( $relative, $heal = false ) {
        $key  = ltrim( (string) $relative, '/' );
        $head = ( new ISXM_Client() )->head_object( $key );
        if ( is_wp_error( $head ) ) return $head;
        // On the bucket with the server copy's exact size but missing from
        // the manifest (an entry lost to a concurrent write): record it, so
        // the cloud icon, bucket URL and delete-on-bucket work again.
        $head['healed'] = false;
        $local = ABSPATH . $key;
        if ( $heal && ! empty( $head['exists'] ) && is_file( $local ) && (int) $head['size'] === (int) filesize( $local )
            && (int) ( self::server_manifest()[ $key ] ?? -1 ) !== (int) filemtime( $local ) ) {
            self::manifest_merge( [ $key => (int) filemtime( $local ) ] );
            $head['healed'] = true;
        }
        return array_merge( $head, [
            'destination' => self::destination_label(),
            'key'         => $key,
            'url'         => ISXM_Settings::public_base_url() . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) ),
        ] );
    }

    /**
     * Puts a file's folder on the Offload card when no chosen folder holds
     * it: the top folder ("download/"), or under wp-content/ the one below
     * it ("wp-content/files/") so caches and backups there are not swept
     * in. Chosen folders inside the new one are folded into it. A file at
     * the site root adds nothing (robots.txt must stay on the site).
     *
     * @return string The folder added, or "".
     */
    private static function add_server_folder_for( $relative ) {
        $folders = ISXM_Settings::server_folders();
        foreach ( $folders as $folder ) {
            if ( strpos( $relative, $folder ) === 0 ) return '';
        }
        $parts = explode( '/', $relative );
        $depth = $parts[0] === 'wp-content' ? 2 : 1;
        if ( count( $parts ) <= $depth ) return '';
        $new = implode( '/', array_slice( $parts, 0, $depth ) ) . '/';
        if ( self::server_folder_path( $new ) === '' ) return '';
        // Backups, caches and logs are never added on their own.
        if ( preg_match( '#(backup|updraft|cache|upgrade|logs?/)#i', $new ) ) return '';
        $kept = array_values( array_filter( $folders, function ( $f ) use ( $new ) { return strpos( $f, $new ) !== 0; } ) );
        $kept[] = $new;
        $settings = ISXM_Settings::all();
        $settings['offload_server_folders'] = implode( ', ', $kept );
        ISXM_Settings::save( $settings );
        delete_transient( self::SERVER_STATS );
        self::sync_watch_schedule();
        return $new;
    }

    /**
     * One batch of "Upload server folders": new or changed files go up under
     * their path relative to the WordPress root, then — once every folder
     * is done and persist_urls is on — one pass over the database moves
     * links to them to the bucket. Local files are kept unless "Remove
     * Local Media" is on (see drop_local_copy()).
     *
     * Cursors: "<folder index>|<last relative path done>" while uploading,
     * "rewrite|<table>:<after id>" for the final pass.
     *
     * 0.2.34 rewrote URLs after every upload batch with four old→new pairs
     * per file as leading-wildcard LIKEs; on a large postmeta table that
     * outlived the request, so no batch was ever recorded and the run
     * restarted the same files forever.
     *
     * @return array|WP_Error
     */
    private function batch_offload_folders( $cursor, $then_rewrite = true ) {
        $cursor = (string) $cursor;
        if ( strpos( $cursor, 'rewrite|' ) === 0 ) {
            return $this->rewrite_server_links( substr( $cursor, 8 ) );
        }
        if ( strpos( $cursor, 'cleanup|' ) === 0 ) {
            return self::cleanup_server_copies( substr( $cursor, 8 ), 'offload_folders' );
        }

        $folders = ISXM_Settings::server_folders();
        $parts   = explode( '|', $cursor, 2 );
        $index   = (int) $parts[0];
        $after   = $parts[1] ?? '';
        $started = microtime( true );
        $budget  = self::time_budget();
        $client  = new ISXM_Client();
        $acl     = (bool) ISXM_Settings::get( 'send_public_acl' );
        $processed = 0; $errors = [];
        $manifest  = self::server_manifest();
        $changed   = []; $deferred = [];
        // With "Remove Local Media" on, every file still on
        // this server is visited: new/changed ones go up, then the server
        // copy of each goes once the bucket confirms it.
        $drop = self::drop_local_on();
        $defer = self::defer_server_drop();
        $destination = self::server_destination( ISXM_Settings::all() );
        $queued = $drop ? self::pending_server_drop() : [];

        while ( $index < count( $folders ) && microtime( true ) - $started < $budget ) {
            // New or changed files only (all local files when dropping), after the cursor.
            $files   = $drop ? self::server_folder_files( $folders[ $index ] ) : self::server_pending_files( $folders[ $index ], $manifest );
            $pending = array_values( array_filter( $files, function ( $f ) use ( $after ) {
                return $after === '' || strcmp( $f, $after ) > 0;
            } ) );
            foreach ( $pending as $relative ) {
                if ( microtime( true ) - $started >= $budget || ISXM_Job::signal( 'offload_folders' ) !== '' ) break 2;
                $after = $relative;
                $mtime = (int) @filemtime( ABSPATH . $relative );
                $known = $queued[ $relative ] ?? [];
                if ( (int) ( $manifest[ $relative ] ?? -1 ) !== $mtime ) {
                    $processed++; // uploads only, matching tool_total()
                    $type   = wp_check_filetype( wp_basename( $relative ) );
                    $result = $client->put_object( $relative, ABSPATH . $relative, $type['type'] ?: 'application/octet-stream', $acl );
                    if ( is_wp_error( $result ) ) {
                        $errors[] = $relative . ': ' . $result->get_error_message();
                        continue;
                    }
                    $manifest[ $relative ] = $changed[ $relative ] = (int) @filemtime( ABSPATH . $relative );
                    $known = [];
                }
                if ( $defer ) {
                    if ( (int) ( $known['mtime'] ?? -1 ) !== (int) $manifest[ $relative ] ) {
                        $deferred += self::server_drop_candidate( $relative, $destination );
                    }
                } elseif ( $drop ) {
                    // Recorded before the server copy goes: a file that is
                    // neither on disk nor in the manifest would be lost to
                    // File Manager and the link rewrite.
                    if ( $changed ) { self::manifest_merge( $changed ); $changed = []; }
                    $source = $known ?: $destination;
                    self::drop_local_copy( $relative, $known ? self::server_client( $known ) : $client, $source );
                }
            }
            $index++; $after = '';
        }

        // Saved before anything else can go wrong: a later failure must not
        // send these files up again.
        // Only what this batch uploaded is added: writing back the whole
        // snapshot read at the start lost files File Manager recorded while
        // the batch was running (on the bucket, yet "not uploaded").
        if ( $changed ) self::manifest_merge( $changed );
        if ( $deferred ) self::pending_server_drop_merge( $deferred );

        $uploaded_all = $index >= count( $folders );
        // Inside the Offload run the caller sequences the rewrite itself.
        if ( $uploaded_all && $then_rewrite && ISXM_Offload::should_persist_urls() ) {
            return [ 'processed' => $processed, 'cursor' => 'rewrite|posts:0', 'done' => false, 'errors' => $errors, 'phase' => 'rewriting' ];
        }
        return [
            'processed' => $processed,
            'cursor'    => $index . '|' . $after,
            'done'      => $uploaded_all,
            'errors'    => $errors,
        ];
    }

    /**
     * The final pass of "Upload server folders": posts → postmeta →
     * options, a window of rows at a time by id, reading only rows that
     * mention one of the folders, within this request's budget.
     *
     * @param string $rest "<table>:<after id>".
     * @return array|WP_Error
     */
    private function rewrite_server_links( $rest ) {
        list( $position, $cutoff ) = array_pad( explode( '|', $rest, 2 ), 2, sprintf( '%.6F', microtime( true ) ) );
        $probes = self::server_link_probes();
        if ( ! $probes || ! ISXM_Offload::should_persist_urls() ) {
            return [ 'processed' => 0, 'cursor' => '', 'done' => true, 'errors' => [] ];
        }
        $result = self::server_rewrite_window( $position, [ __CLASS__, 'server_url_map' ], $probes );
        if ( is_wp_error( $result ) ) return $result;
        $cleanup = $result['done'] && self::defer_server_drop() && self::pending_server_drop();
        $next = $result['done'] ? ( $cleanup ? 'cleanup|' . $cutoff : '' ) : 'rewrite|' . $result['position'] . '|' . $cutoff;
        return [ 'processed' => 0, 'cursor' => $next, 'done' => $result['done'] && ! $cleanup, 'errors' => [],
            'phase' => $cleanup ? 'cleanup' : ( $result['done'] ? '' : 'rewriting' ) ];
    }

    /** Advance the shared URL rewrite, with a caller-supplied scope and map. */
    private static function server_rewrite_window( $position, callable $map, array $probes ) {
        $deadline = microtime( true ) + self::time_budget();
        $tables = self::rewrite_tables();
        $keys = array_keys( $tables );
        $parts = explode( ':', $position, 2 );
        $index = isset( $tables[ $parts[0] ] ) ? array_search( $parts[0], $keys, true ) : 0;
        $after = (int) ( $parts[1] ?? 0 );
        while ( microtime( true ) < $deadline ) {
            $cfg = $tables[ $keys[ $index ] ];
            $window = ISXM_DB_Rewriter::rewrite_window( $cfg['table'], $cfg['id_col'], $cfg['value_col'], $map,
                $after, self::REWRITE_WINDOW, $cfg['ref_col'], $cfg['kind'], $deadline, $probes );
            if ( is_wp_error( $window ) ) return $window;
            if ( ! $window['done'] ) { $after = $window['last_id']; break; }
            $index++;
            $after = 0;
            if ( $index >= count( $keys ) ) return [ 'position' => '', 'done' => true ];
        }
        return [ 'position' => $keys[ $index ] . ':' . $after, 'done' => false ];
    }

    /**
     * Old → new map for one database value: this site's links (http or
     * https, with or without www., raw or percent-encoded, plain or
     * JSON-escaped) to files that
     * are on the bucket (in the manifest). Relative links are left alone —
     * a bare path would also match text that is not a link.
     *
     * @return array<string,string>
     */
    public static function server_url_map( $content, ?array $folders = null, ?array $verified = null ) {
        $manifest = $verified ?? self::server_manifest();
        $folders = $folders ?? ISXM_Settings::server_folders();
        if ( ! $folders || ! $manifest ) return [];
        // With or without "www.", whichever the Site Address uses: links in
        // content are often typed the other way round.
        $host  = preg_replace( '#^(https?://)?(www\.)?#i', '', untrailingslashit( home_url( '/' ) ) );
        $plain = str_replace( '\/', '/', (string) $content );
        $alts  = implode( '|', array_map( function ( $f ) { return preg_quote( $f, '#' ); }, self::server_url_folders( $folders ) ) );
        if ( ! preg_match_all( '#https?://(?:www\.)?' . preg_quote( $host, '#' ) . '/((?:' . $alts . ')[^"\'\s<>()\\\\?\#]*)#u', $plain, $m, PREG_SET_ORDER ) ) {
            return [];
        }
        $cloud = $verified === null ? self::cloud_only() : [];
        $pending = $verified === null ? self::pending_server_drop() : [];
        $map  = [];
        foreach ( $m as $hit ) {
            $relative = rawurldecode( $hit[1] );
            if ( ! isset( $manifest[ $relative ] ) ) continue;
            $new = self::server_object_url( $relative, $cloud[ $relative ] ?? $pending[ $relative ] ?? [] );
            if ( $hit[0] === $new ) continue;
            $map[ $hit[0] ] = $new;
            $map[ str_replace( '/', '\/', $hit[0] ) ] = str_replace( '/', '\/', $new );
        }
        uksort( $map, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
        return $map;
    }

    /** Hourly check of the Offload card's server folders (with "Offload Media" on). */
    const WATCH_HOOK = 'isxs_server_folders_watch';

    /**
     * Keep the hourly watch scheduled exactly while it has something to do:
     * "Offload Media" on and at least one server folder chosen.
     */
    public static function sync_watch_schedule() {
        $wanted    = ISXM_Settings::get( 'offload_enabled' ) && ISXM_Settings::server_folders();
        $scheduled = wp_next_scheduled( self::WATCH_HOOK );
        if ( $wanted && ! $scheduled ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::WATCH_HOOK );
        } elseif ( ! $wanted && $scheduled ) {
            wp_clear_scheduled_hook( self::WATCH_HOOK );
        }
    }

    /**
     * The hourly watch: files dropped into a chosen folder outside WordPress
     * (FTP, file manager) fire no upload hook, so look for new or changed
     * files — and for links to uploaded ones still pointing at this site —
     * and start an "Upload server folders" run when there is something to
     * do. Never queues behind or alongside another job.
     *
     * @return bool Whether a run was started.
     */
    public static function watch_server_folders() {
        if ( ! ISXM_Settings::get( 'offload_enabled' ) || ! ISXM_Settings::server_folders() ) return false;
        if ( ISXM_Job::running() ) return false;
        if ( self::tool_total( 'offload_folders' ) === 0 && ! ( self::defer_server_drop() && self::pending_server_drop() ) && ! self::server_links_left() ) return false;
        $result = ISXM_Background::start_job( 'offload_folders' );
        return ! isset( $result['error'] );
    }

    /**
     * LIKE patterns for links to the chosen folders on this site (with and
     * without www., plain and JSON-escaped). Host-specific on purpose: a
     * link already moved to the bucket keeps the same path, and a bare
     * path pattern made every rewrite pass re-read all of those rows.
     *
     * @return string[]
     */
    private static function server_url_folders( array $folders ) {
        $encoded = array_map( static function ( $folder ) {
            return implode( '/', array_map( 'rawurlencode', explode( '/', $folder ) ) );
        }, $folders );
        return array_unique( array_merge( $folders, $encoded ) );
    }

    public static function server_link_probes( ?array $folders = null ) {
        global $wpdb;
        $bare   = preg_replace( '#^(https?://)?(www\.)?#i', '', untrailingslashit( home_url( '/' ) ) );
        $probes = [];
        foreach ( self::server_url_folders( $folders ?? ISXM_Settings::server_folders() ) as $folder ) {
            foreach ( [ $bare, 'www.' . $bare ] as $host ) {
                $plain    = '//' . $host . '/' . $folder;
                $probes[] = '%' . $wpdb->esc_like( $plain ) . '%';
                $probes[] = '%' . $wpdb->esc_like( str_replace( '/', '\/', $plain ) ) . '%';
            }
        }
        return $probes;
    }

    /**
     * Whether posts or postmeta still hold a link to an uploaded server
     * file on this site. Looks at a handful of candidate rows only — a link
     * to a file that was never uploaded must not trigger a run every hour.
     */
    public static function server_links_left() {
        global $wpdb;
        $probes = self::server_link_probes();
        if ( ! $probes ) return false;
        foreach ( [ [ $wpdb->posts, 'post_content' ], [ $wpdb->postmeta, 'meta_value' ] ] as $t ) {
            $where = implode( ' OR ', array_fill( 0, count( $probes ), $t[1] . ' LIKE %s' ) );
            $rows  = $wpdb->get_col( $wpdb->prepare( "SELECT {$t[1]} FROM {$t[0]} WHERE {$where} LIMIT 20", $probes ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- table/column names are WordPress core's
            foreach ( (array) $rows as $value ) {
                if ( self::server_url_map( (string) $value ) ) return true;
            }
        }
        return false;
    }

    /** Server files already on the bucket: relative path => mtime when uploaded. */
    const SERVER_MANIFEST = 'isxs_server_manifest';
    /** Cached per-folder counts for the header Offload Status panel. */
    const SERVER_STATS = 'isxs_server_folder_stats';

    /**
     * Adds and removes manifest entries against its latest stored value, so
     * two requests writing at once do not drop each other's entries. The
     * per-request option cache is skipped: a long batch would otherwise
     * read its own stale copy.
     */
    public static function manifest_merge( array $set, array $unset = [] ) {
        wp_cache_delete( self::SERVER_MANIFEST, 'options' );
        $manifest = self::server_manifest();
        foreach ( $unset as $key ) unset( $manifest[ $key ] );
        foreach ( $set as $key => $mtime ) $manifest[ $key ] = (int) $mtime;
        update_option( self::SERVER_MANIFEST, $manifest, false );
        delete_transient( self::SERVER_STATS );
    }

    /** @return array<string,int> */
    public static function server_manifest() {
        $manifest = get_option( self::SERVER_MANIFEST, [] );
        return is_array( $manifest ) ? $manifest : [];
    }

    /**
     * Files of a server folder not on the bucket yet, or changed since
     * they were uploaded (their mtime moved).
     *
     * @return string[]
     */
    public static function server_pending_files( $folder, ?array $manifest = null ) {
        $manifest = $manifest ?? self::server_manifest();
        return array_values( array_filter( self::server_folder_files( $folder ), function ( $f ) use ( $manifest ) {
            return ! isset( $manifest[ $f ] ) || (int) $manifest[ $f ] !== (int) @filemtime( ABSPATH . $f );
        } ) );
    }

    /** Server files whose copy here was removed: path => size, mtime and destination. */
    const SERVER_CLOUD_ONLY = 'isxs_server_cloud_only';
    /** Confirmed uploads whose local copy must wait for the database rewrite. */
    const SERVER_PENDING_DROP = 'isxs_server_pending_drop';
    /** Server files brought back with "Bring back to the server": never removed again. */
    const SERVER_KEEP_LOCAL = 'isxs_server_keep_local';

    /** @return array<string,array> */
    public static function cloud_only() {
        $list = get_option( self::SERVER_CLOUD_ONLY, [] );
        return is_array( $list ) ? $list : [];
    }

    /** Same latest-value merge as manifest_merge(). */
    public static function cloud_only_merge( array $set, array $unset = [] ) {
        wp_cache_delete( self::SERVER_CLOUD_ONLY, 'options' );
        $list = self::cloud_only();
        foreach ( $unset as $key ) unset( $list[ $key ] );
        foreach ( $set as $key => $info ) {
            $list[ $key ] = [ 'size' => (int) $info['size'], 'mtime' => (int) $info['mtime'] ] + self::server_destination( $info );
            if ( isset( $info['cleanup_run'] ) ) $list[ $key ]['cleanup_run'] = (string) $info['cleanup_run'];
        }
        update_option( self::SERVER_CLOUD_ONLY, $list, false );
        delete_transient( self::SERVER_STATS );
    }

    /** Tie pre-1.1.15 entries to the current destination before it changes. */
    public static function pin_legacy_cloud_destination( $value ) {
        $legacy = array_filter( self::cloud_only(), function ( $info ) {
            return empty( $info['bucket'] );
        } );
        if ( $legacy && ISXM_Settings::get( 'bucket' ) !== '' ) {
            $destination = self::server_destination( ISXM_Settings::all() );
            foreach ( $legacy as &$info ) $info = $info + $destination;
            unset( $info );
            self::cloud_only_merge( $legacy );
        }
        return $value;
    }

    /**
     * Cloud-only files inside folder $dir (any depth) that are not on this
     * server. "" = the whole site.
     *
     * @return string[]
     */
    public static function cloud_only_under( $dir ) {
        $prefix = trim( (string) $dir, '/' );
        $prefix = $prefix === '' ? '' : $prefix . '/';
        return array_values( array_filter( array_keys( self::cloud_only() ), function ( $key ) use ( $prefix ) {
            return ( $prefix === '' || strpos( $key, $prefix ) === 0 )
                && ! file_exists( ABSPATH . $key ) && ! is_link( ABSPATH . $key );
        } ) );
    }

    /** A missing File Manager target can still have a bucket copy. */
    public static function cloud_target_exists( $exists, $relative, $directory ) {
        if ( $exists || isset( self::cloud_only()[ $relative ] ) ) return true;
        if ( $directory && self::cloud_folder_guard( null, $relative ) ) return true;
        foreach ( self::media_cloud_files( dirname( $relative ) ) as $path => $attachment ) {
            if ( $path === $relative ) return true;
        }
        return false;
    }

    /** Refuse operations that would leave cloud-only children behind. */
    public static function cloud_folder_guard( $error, $relative ) {
        if ( $error ) return $error;
        if ( ! self::cloud_only_under( $relative ) && ! self::media_cloud_files( $relative, true )->valid() ) return null;
        return new WP_Error( 'isxfm_cloud_inside', __( 'This folder holds files stored on the bucket only. Bring them back to the server first.', 'cargo' ) );
    }

    /** Permission check for the file itself, including when its parent is gone. */
    private static function cloud_access( ISXM_File_Manager $fs, $relative, $write = false ) {
        $path = $fs->missing_path( $relative );
        if ( is_wp_error( $path ) ) return $path;
        return $write ? $fs->changeable( $path ) : $fs->readable( $path );
    }

    /** Collect allowed cloud children before deleting or emptying their local folder. */
    public static function cloud_delete_children( ISXM_File_Manager $fs, $relative ) {
        $relative = $fs->normalize( $relative );
        if ( is_wp_error( $relative ) ) return $relative;
        $dir = $fs->resolve( $relative );
        if ( is_wp_error( $dir ) || ! is_dir( $dir ) || is_link( ABSPATH . $relative ) ) return [];
        $paths = self::cloud_only_under( $relative );
        foreach ( $paths as $path ) {
            $ok = self::cloud_access( $fs, $path, true );
            if ( is_wp_error( $ok ) ) return $ok;
        }
        return $paths;
    }

    /** Delete a cloud-only row, or return null to handle a local item normally. */
    public static function delete_cloud_file( ISXM_File_Manager $fs, $path ) {
        $relative = $fs->normalize( $path );
        if ( is_wp_error( $relative ) ) return $relative;
        if ( file_exists( ABSPATH . $relative ) || is_link( ABSPATH . $relative ) ) return null;
        $server = isset( self::cloud_only()[ $relative ] );
        if ( ! $server && ! self::cloud_target_exists( false, $relative, false ) ) return null;
        $ok = self::cloud_access( $fs, $relative, true );
        if ( is_wp_error( $ok ) ) return $ok;
        if ( ! $server ) {
            return new WP_Error( 'isxfm_media_owned', __( 'This file belongs to a Media Library item. Delete it from the Media Library.', 'cargo' ) );
        }
        $notes = self::forget_server_file( [], $relative );
        if ( isset( self::cloud_only()[ $relative ] ) ) {
            return new WP_Error( 'isxfm_failed', implode( ' · ', $notes ) ?: __( 'Could not delete.', 'cargo' ) );
        }
        return [ 'notes' => $notes ];
    }

    /** Restore only after checking every file the operation can write. */
    public static function restore_cloud_file( ISXM_File_Manager $fs, $path, $attachment_id = 0 ) {
        $relative = $fs->normalize( $path );
        if ( is_wp_error( $relative ) ) return $relative;
        $ok = self::cloud_access( $fs, $relative, true );
        if ( is_wp_error( $ok ) ) return $ok;
        if ( isset( self::cloud_only()[ $relative ] ) ) {
            $result = self::restore_server_file( $relative );
        } else {
            $record = ISXM_Offload::get_record( $attachment_id );
            if ( ! self::media_cloud_row( $attachment_id, $relative, $record ) ) {
                return new WP_Error( 'isxs_not_cloud_only', __( 'This file is not stored on the bucket only.', 'cargo' ) );
            }
            $dir = dirname( $relative );
            foreach ( $record['files'] as $name ) {
                $name = ISXM_Offload::safe_filename( $name );
                $file = $dir . '/' . $name;
                if ( $name === '' || is_link( ABSPATH . $file ) ) {
                    return new WP_Error( 'isxfm_bad_path', __( 'Invalid path.', 'cargo' ) );
                }
                if ( file_exists( ABSPATH . $file ) ) continue;
                $ok = self::cloud_access( $fs, $file, true );
                if ( is_wp_error( $ok ) ) return $ok;
            }
            $result = self::restore_media_file( $relative, $attachment_id );
        }
        return $result === true ? [ 'path' => $relative ] : $result;
    }

    /** @return array<string,bool> */
    public static function keep_local() {
        $list = get_option( self::SERVER_KEEP_LOCAL, [] );
        return is_array( $list ) ? $list : [];
    }

    /**
     * "Remove Local Media" in effect for server folder files: on, and
     * links to the removed copies still resolve.
     */
    public static function drop_local_on() {
        return ISXM_Settings::get( 'remove_local' ) && ( ISXM_Settings::get( 'persist_urls' ) || ISXM_Settings::get( 'deliver_enabled' ) );
    }

    private static function server_destination( array $info ) {
        return array_intersect_key( $info, array_flip( [ 'provider', 'bucket', 'endpoint', 'region', 'path_style' ] ) );
    }

    private static function server_client( array $info ) {
        $connection = ! empty( $info['provider'] ) ? ( ISXM_Connections::get( $info['provider'] ) ?? [] ) : [];
        return new ISXM_Client( self::server_destination( $info ) + $connection );
    }

    private static function server_object_url( $relative, array $info ) {
        return ISXM_Settings::public_base_url_for( $info ) . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $relative ) ) );
    }

    private static function defer_server_drop() {
        return self::drop_local_on() && ! ISXM_Settings::get( 'deliver_enabled' );
    }

    private static function pending_server_drop() {
        $pending = get_option( self::SERVER_PENDING_DROP, [] );
        return is_array( $pending ) ? $pending : [];
    }

    private static function server_drop_candidate( $relative, array $destination ) {
        $local = ABSPATH . $relative;
        clearstatcache( true, $local );
        if ( isset( self::keep_local()[ $relative ] ) || ! is_file( $local ) || is_link( $local ) ) return [];
        return [ $relative => [ 'mtime' => (int) filemtime( $local ), 'size' => (int) filesize( $local ), 'queued' => microtime( true ) ] + $destination ];
    }

    private static function pending_server_drop_merge( array $set, array $unset = [] ) {
        wp_cache_delete( self::SERVER_PENDING_DROP, 'options' );
        $pending = self::pending_server_drop();
        foreach ( $unset as $relative ) unset( $pending[ $relative ] );
        update_option( self::SERVER_PENDING_DROP, array_replace( $pending, $set ), false );
    }

    /** Only candidates present before the first rewrite window may be removed. */
    private static function cleanup_server_copies( $cutoff, $tool ) {
        $started = microtime( true );
        $budget = self::time_budget();
        $eligible = [];
        $folders = ISXM_Settings::server_folders();
        if ( self::drop_local_on() && ISXM_Offload::should_persist_urls() ) {
            $eligible = array_filter( self::pending_server_drop(), function ( $info ) use ( $cutoff ) {
                return $info['queued'] < (float) $cutoff;
            } );
        }
        $done = [];
        foreach ( $eligible as $relative => $info ) {
            if ( microtime( true ) - $started >= $budget || ISXM_Job::signal( $tool ) !== '' ) break;
            $selected = false;
            foreach ( $folders as $folder ) {
                if ( strpos( $relative, $folder ) === 0 ) { $selected = true; break; }
            }
            if ( $selected && ( self::server_manifest()[ $relative ] ?? null ) === $info['mtime'] ) {
                self::drop_local_copy( $relative, self::server_client( $info ), $info );
            }
            $done[ $relative ] = $info;
        }
        if ( $done ) {
            wp_cache_delete( self::SERVER_PENDING_DROP, 'options' );
            $pending = self::pending_server_drop();
            foreach ( $done as $relative => $info ) {
                if ( ( $pending[ $relative ] ?? null ) === $info ) unset( $pending[ $relative ] );
            }
            update_option( self::SERVER_PENDING_DROP, $pending, false );
        }
        $finished = count( $done ) === count( $eligible );
        return [ 'processed' => 0, 'cursor' => $finished ? '' : 'cleanup|' . $cutoff, 'done' => $finished, 'errors' => [], 'phase' => 'cleanup' ];
    }

    /**
     * Deletes a server folder file here once the bucket holds the same
     * number of bytes (asked with HEAD, never assumed), and records it as
     * cloud-only so File Manager keeps listing it.
     *
     * @return bool Whether the server copy was removed.
     */
    public static function drop_local_copy( $relative, ?ISXM_Client $client = null, array $info = [], ?array $head = null ) {
        $relative = ltrim( (string) $relative, '/' );
        $local    = ABSPATH . $relative;
        clearstatcache( true, $local );
        $canonical = rtrim( (string) realpath( ABSPATH ), '/' ) . '/' . $relative;
        if ( ! is_file( $local ) || realpath( $local ) !== $canonical
            || ( ! isset( $info['cleanup_run'] ) && isset( self::keep_local()[ $relative ] ) ) ) return false;
        $size  = (int) filesize( $local );
        $mtime = (int) filemtime( $local );
        if ( ( $info['mtime'] ?? $mtime ) !== $mtime || ( $info['size'] ?? $size ) !== $size ) return false;
        $destination = self::server_destination( $info ?: ISXM_Settings::all() );
        // $head: what a listing the caller just made says (saves a HEAD per file).
        $head  = $head ?? ( $client ?? new ISXM_Client() )->head_object( $relative );
        if ( is_wp_error( $head ) || empty( $head['exists'] ) || (int) $head['size'] !== $size ) return false;
        $etag  = self::plain_etag( $info['etag'] ?? '' );
        if ( $etag !== '' && self::plain_etag( $head['etag'] ?? '' ) !== $etag ) return false;
        if ( isset( $info['sha256'] ) && @hash_file( 'sha256', $local ) !== $info['sha256'] ) return false;
        // An MD5 ETag with no sha256: the local bytes must still be those bytes.
        if ( ! isset( $info['sha256'] ) && preg_match( '/^[0-9a-f]{32}$/i', $etag ) && @md5_file( $local ) !== strtolower( $etag ) ) return false;
        clearstatcache( true, $local );
        if ( realpath( $local ) !== $canonical || @filemtime( $local ) !== $mtime || @filesize( $local ) !== $size ) return false;
        $record = [ 'size' => $size, 'mtime' => $mtime ] + $destination;
        if ( isset( $info['cleanup_run'] ) ) $record['cleanup_run'] = $info['cleanup_run'];
        self::cloud_only_merge( [ $relative => $record ] );
        if ( ( self::cloud_only()[ $relative ] ?? null ) !== $record ) return false;
        return @unlink( $local );
    }

    /**
     * "Bring back to the server" for a cloud-only server folder file:
     * downloaded to where it was, and kept here from now on.
     *
     * @return true|WP_Error
     */
    public static function restore_server_file( $relative ) {
        $relative = ltrim( (string) $relative, '/' );
        $info = self::cloud_only()[ $relative ] ?? null;
        if ( $info === null ) return new WP_Error( 'isxs_not_cloud_only', __( 'This file is not stored on the bucket only.', 'cargo' ) );
        $local = ABSPATH . $relative;
        $dir = dirname( $local );
        if ( ! wp_mkdir_p( $dir ) || file_exists( $local ) || is_link( $local ) ) {
            return new WP_Error( 'isxfm_failed', __( 'Could not restore this file to its original path.', 'cargo' ) );
        }
        $temp = @tempnam( $dir, '.isxs-restore-' );
        if ( $temp === false || realpath( dirname( $temp ) ) !== realpath( $dir ) ) {
            if ( $temp !== false ) @unlink( $temp );
            return new WP_Error( 'isxfm_failed', __( 'Could not restore this file to its original path.', 'cargo' ) );
        }
        $got = self::server_client( $info )->get_object_to_file( $relative, $temp );
        $restored = ! is_wp_error( $got ) && @link( $temp, $local );
        @unlink( $temp );
        if ( is_wp_error( $got ) ) return $got;
        if ( ! $restored ) return new WP_Error( 'isxfm_failed', __( 'Could not restore this file to its original path.', 'cargo' ) );
        wp_cache_delete( self::SERVER_KEEP_LOCAL, 'options' );
        update_option( self::SERVER_KEEP_LOCAL, array_merge( self::keep_local(), [ $relative => true ] ), false );
        clearstatcache( true, $local );
        self::manifest_merge( [ $relative => (int) filemtime( $local ) ] );
        self::cloud_only_merge( [], [ $relative ] );
        return true;
    }

    /**
     * "Bring back to the server" for a Media Library file missing here:
     * the whole attachment it belongs to comes back (every size).
     *
     * @return true|WP_Error
     */
    public static function restore_media_file( $relative, $attachment_id ) {
        $row = self::media_cloud_row( (int) $attachment_id, ltrim( (string) $relative, '/' ) );
        if ( ! $row ) return new WP_Error( 'isxs_not_cloud_only', __( 'This file is not stored on the bucket only.', 'cargo' ) );
        return ( new ISXM_Offload() )->download_attachment( (int) $attachment_id );
    }

    /**
     * Files File Manager should list although they are not on this server:
     * cloud-only server folder files and Media Library files whose server
     * copy was removed. $query '' = direct children of $dir; otherwise
     * every file below $dir whose name contains $query.
     *
     * @return array<int,array> Listing rows: name, path, size, mtime, writable, bucket, cloud (server|media), url[, id].
     */
    public static function cloud_rows( $dir, $query = '', $limit = 500, ?ISXM_File_Manager $fs = null ) {
        $dir    = trim( (string) $dir, '/' );
        $prefix = $dir === '' ? '' : $dir . '/';
        $query  = trim( (string) $query );
        $limit  = $query === '' ? PHP_INT_MAX : max( 0, (int) $limit );
        $match  = function ( $path ) use ( $prefix, $query, $fs ) {
            if ( $prefix !== '' && strpos( $path, $prefix ) !== 0 ) return false;
            $name = wp_basename( $path );
            if ( $name === '' || $name[0] === '.' ) return false;
            $matches = $query === ''
                ? strpos( substr( $path, strlen( $prefix ) ), '/' ) === false
                : mb_stripos( $name, $query, 0, 'UTF-8' ) !== false;
            return $matches && ( $fs === null || self::cloud_access( $fs, $path ) === true );
        };
        $rows = [];
        foreach ( self::cloud_only() as $path => $info ) {
            if ( count( $rows ) >= $limit ) break;
            if ( file_exists( ABSPATH . $path ) || is_link( ABSPATH . $path ) || ! $match( $path ) ) continue;
            $rows[ $path ] = [ 'name' => wp_basename( $path ), 'path' => $path, 'size' => (int) $info['size'], 'mtime' => (int) $info['mtime'], 'writable' => false,
                'bucket' => true, 'cloud' => 'server', 'url' => self::server_object_url( $path, $info ) ];
        }

        if ( count( $rows ) < $limit ) {
            foreach ( self::media_cloud_files( $dir, $query !== '', $query === '' ? null : $limit ) as $path => $attachment ) {
                if ( ! isset( $rows[ $path ] ) && $match( $path ) ) {
                    $row = self::media_cloud_row( $attachment['id'], $path, $attachment['record'] );
                    if ( $row ) $rows[ $path ] = $row;
                }
                if ( count( $rows ) >= $limit ) break;
            }
        }
        return array_values( $rows );
    }

    /** Yield missing attachment files in or below a folder. Only search caps candidates. */
    private static function media_cloud_files( $dir, $recursive = false, $limit = null ) {
        global $wpdb;
        $dir = trim( (string) $dir, '/' );
        $prefix = $dir === '' || $dir === '.' ? '' : $dir . '/';
        $uploads = ISXM_Settings::uploads_relative();
        $inside = strpos( $prefix, $uploads ) === 0;
        if ( ! $inside && ( ! $recursive || ( $prefix !== '' && strpos( $uploads, $prefix ) !== 0 ) ) ) return;

        $sub = $inside ? substr( $prefix, strlen( $uploads ) ) : '';
        $like = $wpdb->esc_like( $sub ) . '%';
        $where = 'meta_value LIKE %s';
        $args = [ $like ];
        if ( ! $recursive ) {
            $where .= ' AND meta_value NOT LIKE %s';
            $args[] = $like . '/%';
        }
        $sql = "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND $where ORDER BY post_id";
        if ( $limit !== null ) $sql .= ' LIMIT ' . (int) $limit;
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ) ) as $hit ) { // phpcs:ignore WordPress.DB.PreparedSQL -- table is core's, values are placeholders
            $id = (int) $hit->post_id;
            $record = ISXM_Offload::get_record( $id );
            if ( ! ISXM_Offload::has_record( $record ) ) continue;
            $attached = ISXM_Offload::relative_local_path( $id );
            if ( $attached === null ) continue;
            $folder = dirname( $attached ) === '.' ? $uploads : $uploads . dirname( $attached ) . '/';
            foreach ( $record['files'] as $name ) {
                $name = ISXM_Offload::safe_filename( $name );
                if ( $name === '' ) continue;
                $path = $folder . $name;
                if ( ! file_exists( ABSPATH . $path ) && ! is_link( ABSPATH . $path ) ) {
                    yield $path => [ 'id' => $id, 'record' => $record ];
                }
            }
        }
    }

    /**
     * The listing row for one file of an offloaded attachment that is not
     * on this server, or null when it is not one (wrong folder, not in the
     * record, or still here).
     */
    private static function media_cloud_row( $attachment_id, $relative, $record = null ) {
        $record   = $record ?? ISXM_Offload::get_record( $attachment_id );
        $attached = ISXM_Offload::relative_local_path( $attachment_id );
        $name     = ISXM_Offload::safe_filename( wp_basename( $relative ) );
        if ( ! ISXM_Offload::has_record( $record ) || $attached === null || $name === '' || ! in_array( $name, $record['files'], true ) ) return null;
        $dir = dirname( $attached ) === '.' ? '' : dirname( $attached ) . '/';
        if ( $relative !== ISXM_Settings::uploads_relative() . $dir . $name || file_exists( ABSPATH . $relative ) || is_link( ABSPATH . $relative ) ) return null;
        // WordPress 6.0+ keeps each size's byte count in the metadata.
        $meta  = wp_get_attachment_metadata( $attachment_id );
        $sizes = [];
        if ( is_array( $meta ) ) {
            if ( isset( $meta['file'], $meta['filesize'] ) ) $sizes[ wp_basename( $meta['file'] ) ] = (int) $meta['filesize'];
            foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
                if ( isset( $size['file'], $size['filesize'] ) ) $sizes[ $size['file'] ] = (int) $size['filesize'];
            }
        }
        return [ 'name' => $name, 'path' => $relative, 'size' => $sizes[ $name ] ?? 0, 'mtime' => (int) get_post_time( 'U', true, $attachment_id ), 'writable' => false,
            'bucket' => true, 'cloud' => 'media', 'id' => (int) $attachment_id, 'url' => ISXM_Offload::build_remote_url( $record, $name ) ];
    }

    /**
     * An old link to a cloud-only server folder file (one the database
     * rewrite missed, or typed by hand) lands on the bucket copy instead
     * of a 404. 302, not 301: a file brought back must be served from here
     * again without browsers remembering the redirect.
     */
    public static function redirect_cloud_only() {
        if ( ! is_404() ) return;
        $path = rawurldecode( ltrim( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' ) );
        $home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
        if ( $home !== '' && strpos( $path, $home . '/' ) === 0 ) $path = substr( $path, strlen( $home ) + 1 );
        if ( $path === '' || ! isset( self::cloud_only()[ $path ] ) ) return;
        wp_redirect( self::server_object_url( $path, self::cloud_only()[ $path ] ), 302 );
        exit;
    }

    /** Whether a PDF falls under the folders chosen on the Shrink PDFs card. */
    private static function pdf_in_selected_folder( $relative ) {
        if ( strtolower( substr( $relative, -4 ) ) !== '.pdf' ) return false;
        foreach ( ISXM_Settings::pdf_folders() as $folder ) {
            if ( strpos( $relative, $folder ) === 0 ) return true;
        }
        return false;
    }

    /**
     * Per-folder counts for the Offload Status panel. Cached for five
     * minutes (it walks the disk); every upload batch and settings save
     * drops the cache.
     *
     * @return array<int,array{path:string,offloaded:int,remaining:int}>
     */
    public static function server_folder_stats() {
        $cached = get_transient( self::SERVER_STATS );
        if ( is_array( $cached ) ) return $cached;
        $manifest = self::server_manifest();
        $cloud    = array_keys( self::cloud_only() );
        $stats    = [];
        foreach ( ISXM_Settings::server_folders() as $folder ) {
            $all       = count( self::server_folder_files( $folder ) );
            $remaining = count( self::server_pending_files( $folder, $manifest ) );
            $gone      = count( array_filter( $cloud, function ( $k ) use ( $folder ) { return strpos( $k, $folder ) === 0 && ! file_exists( ABSPATH . $k ); } ) );
            $stats[]   = [ 'path' => $folder, 'offloaded' => $all - $remaining + $gone, 'remaining' => $remaining ];
        }
        set_transient( self::SERVER_STATS, $stats, 5 * MINUTE_IN_SECONDS );
        return $stats;
    }

    /**
     * Folder picker for "Upload server folders": one level of sub-folders
     * under ABSPATH . prefix, only ones that may be uploaded.
     */
    public function ajax_server_folders() {
        $this->guard();
        if ( ! self::can_manage_server_folders() ) {
            wp_send_json_error( [ 'message' => __( 'Only a network administrator can choose server folders on a multisite network', 'cargo' ) ], 403 );
        }
        $prefix  = isset( $_POST['prefix'] ) ? self::sanitize_prefix( $_POST['prefix'] ) : '';
        $allow_uploads = ! empty( $_POST['pdf'] );
        $uploads = ISXM_Settings::uploads_relative();
        if ( $prefix === $uploads && ! $allow_uploads ) {
            // The uploads chip is the whole Media Library: nothing to pick inside.
            wp_send_json_success( [ 'folders' => [], 'truncated' => false, 'prefix' => $prefix, 'media' => $uploads ] );
        }
        $base   = $prefix === '' ? trailingslashit( (string) realpath( ABSPATH ) ) : self::server_folder_path( $prefix, $allow_uploads );
        // Browsing down to the uploads folder passes through wp-content/.
        if ( $base === '' && $prefix !== '' && strpos( $uploads, $prefix ) === 0 && is_dir( ABSPATH . $prefix ) ) {
            $base = trailingslashit( (string) realpath( ABSPATH . $prefix ) );
        }
        if ( $base === '' || $base === '/' ) {
            wp_send_json_error( [ 'message' => __( 'This folder cannot be browsed', 'cargo' ) ] );
        }
        $folders = [];
        foreach ( (array) scandir( $base ) as $name ) {
            if ( $name === '' || $name[0] === '.' || ! is_dir( $base . $name ) ) continue;
            $folder = $prefix . $name . '/';
            if ( $folder === $uploads || self::server_folder_path( $folder, $allow_uploads ) !== '' ) $folders[] = $folder;
        }
        wp_send_json_success( [ 'folders' => $folders, 'truncated' => false, 'prefix' => $prefix, 'media' => $uploads ] );
    }

    /**
     * Folder picker: sub-folders of one level of the source bucket.
     */
    public function ajax_source_folders() {
        $this->guard();
        $prefix = isset( $_POST['prefix'] ) ? self::sanitize_prefix( $_POST['prefix'] ) : '';
        $result = ISXM_Migrate::list_source_folders( $prefix );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }
        wp_send_json_success( $result + [ 'prefix' => $prefix, 'media' => ISXM_Settings::get( 'source_media' ) ? ISXM_Settings::get( 'source_prefix' ) : '' ] );
    }

    /**
     * Save + test one provider's connection card (Connections tab). Save
     * and test are one action here — there's no separate "test" step,
     * matching the InsightX Backup destinations UX this tab is modelled on.
     */
    public function ajax_save_connection() {
        $this->guard();

        $providers = ISXM_Connections::providers();
        $provider  = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
        if ( ! array_key_exists( $provider, $providers ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid provider', 'cargo' ) ] );
        }

        $current = ISXM_Connections::get( $provider );

        $region = isset( $_POST['region'] ) ? sanitize_text_field( wp_unslash( $_POST['region'] ) ) : '';
        if ( $region === '' ) {
            $region = $providers[ $provider ]['region_default'];
        }

        // Blank secret keeps the stored one (same UX as ISX Form SMTP password).
        $secret = isset( $_POST['secret_key'] ) ? trim( wp_unslash( $_POST['secret_key'] ) ) : '';

        $config = [
            'endpoint'        => isset( $_POST['endpoint'] ) ? esc_url_raw( trim( wp_unslash( $_POST['endpoint'] ) ) ) : '',
            'region'          => $region,
            'bucket'          => isset( $_POST['bucket'] ) ? sanitize_text_field( wp_unslash( $_POST['bucket'] ) ) : '',
            'access_key'      => isset( $_POST['access_key'] ) ? sanitize_text_field( wp_unslash( $_POST['access_key'] ) ) : '',
            'secret_key'      => $secret !== '' ? $secret : $current['secret_key'],
            'path_style'      => ! empty( $_POST['path_style'] ) && $_POST['path_style'] !== 'false' && $_POST['path_style'] !== '0',
            'send_public_acl' => ! empty( $_POST['send_public_acl'] ) && $_POST['send_public_acl'] !== 'false' && $_POST['send_public_acl'] !== '0',
        ];

        // A provider without keys shows a blank form. Saving it half-filled
        // would overwrite the endpoint/bucket kept for media URLs.
        if ( $current['access_key'] === '' && $current['secret_key'] === '' && ( $config['bucket'] === '' || $config['access_key'] === '' || $secret === '' ) ) {
            wp_send_json_error( [ 'message' => __( 'Enter the Bucket, Access Key and Secret Key first — nothing was saved', 'cargo' ) ] );
        }

        ISXM_Connections::save_one( $provider, $config );

        $connected = false;
        $message   = __( 'Saved — some fields are still missing', 'cargo' );

        if ( ISXM_Connections::is_configured( $provider ) ) {
            $client = new ISXM_Client( ISXM_Connections::get( $provider ) );
            $result = $client->test_connection();
            if ( is_wp_error( $result ) ) {
                $message = $result->get_error_message();
                ISXM_Connections::save_status( $provider, 'error', $message );
            } else {
                $connected = true;
                $message   = __( 'Connected to the bucket successfully', 'cargo' );
                ISXM_Connections::save_status( $provider, 'ok', $message );
            }
        }

        $s = ISXM_Settings::all();

        wp_send_json_success( [
            'message'             => $message,
            'connected'           => $connected,
            'configured'          => ISXM_Connections::is_configured( $provider ),
            'affects_destination' => ( $s['provider'] === $provider ),
            'affects_source'      => ( $s['source_provider'] === $provider ),
            // See ajax_save_settings(): the "Save and connect" button was
            // the one place with no nonce refresh at all, so on a page left
            // open overnight it simply stopped connecting.
            'nonce'               => wp_create_nonce( self::NONCE_ACTION ),
        ] );
    }

    /**
     * Forget one provider's keys (Connections tab, "Disconnect").
     */
    public function ajax_disconnect() {
        $this->guard();

        $provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
        $result   = ISXM_Connections::disconnect( $provider );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }
        wp_send_json_success( [
            'message' => __( 'Disconnected', 'cargo' ),
            'form'    => ISXM_Connections::form_values( $provider ),
            'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
        ] );
    }

    /**
     * Real object count in the source bucket (List Objects V2) — reference
     * number for the Migrate tab, independent of the WP-attachment-based
     * pending count that drives the actual batch loop.
     */
    public function ajax_migrate_source_count() {
        $this->guard();

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::MAX_REQUEST_SECONDS );
        }

        $token  = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
        $result = ISXM_Migrate::count_source_objects( [], $token );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }
        wp_send_json_success( $result ); // carries total, next_token, complete
    }

    /* ---------------------------------------------------------------------
     * Sync tool — reconcile tracking meta against the real bucket
     * ------------------------------------------------------------------ */

    /**
     * One time-budgeted batch of the Sync scan. Three phases, with the big
     * expected-key set spilled to temp files (uploads/isxs-sync/) so a
     * six-figure library doesn't round-trip a giant array through a
     * transient on every request:
     *
     * 1. "expected" — append every tracked attachment's expected object
     *    keys to the run's .expected.jsonl (bounded DB windows).
     * 2. "list" — paginate the destination bucket's real listing, appending
     *    every listed key to .listed.jsonl (orphan classification happens
     *    in the finish phase, not here).
     * 3. "finish" — load the expected map once, stream .listed.jsonl, and
     *    compute stale (primary missing) / partial (some sizes missing) /
     *    orphan / outside-prefix. The result is saved for the apply step;
     *    the temp files are deleted.
     *
     * The scan never writes the database; it only reports (the client then
     * offers "Clear stale meta" which calls isxs_sync_apply).
     */
    public function ajax_sync_scan() {
        $this->guard();

        if ( ! ISXM_Settings::is_configured() ) {
            wp_send_json_error( [ 'message' => __( 'Storage is not fully configured — save the settings first', 'cargo' ) ] );
        }

        $run_id = isset( $_POST['run_id'] ) ? sanitize_key( wp_unslash( $_POST['run_id'] ) ) : '';
        if ( $run_id === '' ) {
            wp_send_json_error( [ 'message' => __( 'run_id is missing — please try again', 'cargo' ) ] );
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::MAX_REQUEST_SECONDS );
        }
        $started = microtime( true );
        $budget  = self::time_budget();

        $state = ISXM_Sync::load_state( $run_id );
        if ( $state === null ) {
            ISXM_Sync::cleanup_old_files();
            $state = [
                'phase'          => 'expected',
                'after_id'       => 0,
                'attach_count'   => 0,
                'token'          => '',
                'scanned_objects'=> 0,
                'bucket'         => ISXM_Settings::get( 'bucket' ),
                'endpoint'       => ISXM_Settings::get( 'endpoint' ),
            ];
        }

        // A scan started against one destination must not finish against
        // another — the expected keys wouldn't match anything.
        if ( $state['bucket'] !== ISXM_Settings::get( 'bucket' ) || $state['endpoint'] !== ISXM_Settings::get( 'endpoint' ) ) {
            ISXM_Sync::delete_state( $run_id );
            ISXM_Sync::cleanup_run_files( $run_id );
            wp_send_json_error( [ 'message' => __( 'The destination (bucket) changed since the scan started — run the check again', 'cargo' ) ] );
        }

        $processed = 0;
        $errors    = [];

        do {
            if ( $state['phase'] === 'expected' ) {
                $window = ISXM_Sync::scan_expected_window( self::MAX_BATCH, $state['after_id'] );
                $state['after_id']     = $window['last_id'];
                $state['attach_count'] += $window['count'];
                ISXM_Sync::append_expected( $run_id, $window['pairs'] );
                $processed += $window['count'];
                if ( $window['done'] ) {
                    $state['phase'] = 'list';
                    $state['token'] = '';
                }
            } elseif ( $state['phase'] === 'list' ) {
                $page = ( new ISXM_Client() )->list_objects_keys_page( $state['token'], 1000 );
                if ( is_wp_error( $page ) ) {
                    // Page listing failed (network/credentials/timeout) —
                    // not "no more pages". Keep the token so a resumed run
                    // retries this exact page instead of skipping it.
                    $errors[] = $page->get_error_message();
                    break;
                }
                ISXM_Sync::append_listed( $run_id, $page['keys'] );
                $state['scanned_objects'] += count( $page['keys'] );
                $processed               += count( $page['keys'] );
                $state['token']           = $page['next_token'];
                if ( $state['token'] === '' ) {
                    $state['phase'] = 'finish';
                }
            }
            $this->progress_tick( $processed );
        } while ( $state['phase'] !== 'finish' && microtime( true ) - $started < $budget );

        // Finish phase (same request when the listing just completed): load
        // the expected map, stream the listed file, classify. The map load
        // is a single disk read — seconds at worst, which is the whole
        // point of spilling to disk instead of a per-request transient.
        if ( $state['phase'] === 'finish' ) {
            $result = $this->sync_finish_scan( $run_id, $state, $processed, $errors );
            $finish_ok = empty( $result['errors'] );
            wp_send_json_success( [
                'processed' => $result['processed'],
                'last_id'   => '',
                // A failed finish (e.g. the expected-key file expired) is a
                // stall, not a completed scan — the client stops and shows
                // the error instead of rendering an empty "everything ok"
                // report.
                'done'      => $finish_ok,
                'stalled'   => ! $finish_ok,
                'errors'    => $result['errors'],
                'result'    => ISXM_Sync::get_result( $run_id ),
                'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
            ] );
        }

        ISXM_Sync::save_state( $run_id, $state );
        wp_send_json_success( [
            'processed' => $processed,
            'last_id'   => '',
            'done'      => false,
            'stalled'   => ! empty( $errors ),
            'errors'    => $errors,
            'result'    => null,
            'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
        ] );
    }

    /**
     * The "finish" phase of the sync scan: load the run's expected map,
     * stream the listed-keys file, and split the outcome into stale /
     * partial / complete, counting orphans (in-prefix, unmatched) and
     * outside-prefix objects. Saves the result and cleans up temp files.
     *
     * @param string $run_id
     * @param array  $state
     * @param int    $processed
     * @param array  $errors
     * @return array{processed:int,errors:string[]}
     */
    private function sync_finish_scan( $run_id, array $state, $processed, array $errors ) {
        // Load the expected map from the run's temp file, rebuilding from
        // the DB in one pass when the file is missing (deleted out-of-band
        // or never created — e.g. nothing tracks this destination yet).
        // A missing file is a condition to recover from, never an error to
        // show the user.
        $e = ISXM_Sync::load_or_build_expected( $run_id );
        if ( $e === null ) {
            $errors[] = __( 'The scan did not complete — please try again', 'cargo' );
            ISXM_Sync::delete_state( $run_id );
            return [ 'processed' => $processed, 'errors' => $errors ];
        }

        $listed = ISXM_Sync::listed_file( $run_id );
        $found         = [];
        $primary_found = [];
        $orphan        = 0;
        $orphan_sample = [];
        $outside       = 0;
        $prefix        = ISXM_Settings::key_prefix();

        if ( is_file( $listed ) ) {
            $fh = @fopen( $listed, 'r' );
            if ( $fh !== false ) {
                while ( ( $line = fgets( $fh ) ) !== false ) {
                    $entry = json_decode( $line, true );
                    $key   = is_array( $entry ) && isset( $entry[0] ) ? (string) $entry[0] : '';
                    if ( $key === '' ) {
                        continue;
                    }
                    if ( isset( $e['map'][ $key ] ) ) {
                        $id = $e['map'][ $key ];
                        if ( $id === 0 ) {
                            continue; // same key listed twice (page replayed after a crash)
                        }
                        // ponytail: duplicate ORPHAN keys still count twice; report-only, the delete pass re-lists.
                        $e['map'][ $key ] = 0;
                        $found[ $id ] = ( $found[ $id ] ?? 0 ) + 1;
                        if ( ( $e['primary'][ $id ] ?? '' ) === $key ) {
                            $primary_found[ $id ] = true;
                        }
                    } elseif ( $prefix !== '' && strpos( $key, $prefix ) !== 0 ) {
                        $outside++;
                    } else {
                        $orphan++;
                        if ( count( $orphan_sample ) < ISXM_Sync::ORPHAN_SAMPLE_MAX ) {
                            $orphan_sample[] = $key;
                        }
                    }
                }
                fclose( $fh );
            }
        }

        $stale_ids   = [];
        $partial_ids = [];
        foreach ( $e['counts'] as $id => $expected_n ) {
            if ( empty( $primary_found[ $id ] ) ) {
                $stale_ids[] = $id;
            } elseif ( ( $found[ $id ] ?? 0 ) < $expected_n ) {
                $partial_ids[] = $id;
            }
        }

        // Attachments whose primary is gone AND the local copy is gone too
        // are a data-loss situation worth calling out before anything is
        // cleaned (re-upload would fail with "Original file not found").
        $data_loss_ids = [];
        if ( ! empty( $stale_ids ) ) {
            ISXM_Tools::prime_caches( $stale_ids );
            foreach ( $stale_ids as $id ) {
                // Resolved against the current uploads dir — a stale
                // absolute path in the meta used to make perfectly present
                // files look like data loss.
                if ( ! ISXM_Offload::local_file_exists( (int) $id ) ) {
                    $data_loss_ids[] = (int) $id;
                }
            }
        }

        $result = [
            'stale_ids'      => $stale_ids,
            'partial_ids'    => $partial_ids,
            'data_loss_ids'  => $data_loss_ids,
            'orphan'         => $orphan,
            'orphan_sample'  => $orphan_sample,
            'outside_prefix' => $outside,
            'scanned_objects'=> $state['scanned_objects'],
            'attach_count'   => $state['attach_count'],
            'bucket'         => $state['bucket'],
            'endpoint'       => $state['endpoint'],
        ];

        ISXM_Sync::save_result( $run_id, $result );
        ISXM_Sync::delete_state( $run_id );
        ISXM_Sync::cleanup_run_files( $run_id );
        ISXM_Sync::mark_run( ISXM_Sync::result_is_clean( $result ) );

        return [ 'processed' => $processed, 'errors' => $errors ];
    }

    /**
     * Delete the tracking meta of the attachments the scan found stale
     * (records saying "on the bucket" whose files are actually gone), so
     * Offload/Migrate re-upload them. Only records still pointing at the
     * current destination are touched — each one is re-checked here, not
     * blindly trusted from the scan result.
     */
    public function ajax_sync_apply() {
        $this->guard();

        if ( ! ISXM_Settings::is_configured() ) {
            wp_send_json_error( [ 'message' => __( 'Storage is not fully configured', 'cargo' ) ] );
        }

        $run_id = isset( $_POST['run_id'] ) ? sanitize_key( wp_unslash( $_POST['run_id'] ) ) : '';
        if ( $run_id === '' ) {
            wp_send_json_error( [ 'message' => __( 'run_id is missing — sync with the bucket first', 'cargo' ) ] );
        }
        $result = ISXM_Sync::get_result( $run_id );
        if ( ! is_array( $result ) || empty( $result['stale_ids'] ) ) {
            wp_send_json_error( [ 'message' => __( 'No check results to clean up — click “Sync with bucket” first', 'cargo' ) ] );
        }
        if ( $result['bucket'] !== ISXM_Settings::get( 'bucket' ) || $result['endpoint'] !== ISXM_Settings::get( 'endpoint' ) ) {
            ISXM_Sync::delete_result( $run_id );
            wp_send_json_error( [ 'message' => __( 'The destination (bucket) changed since the check — run the check again before cleaning up', 'cargo' ) ] );
        }

        $out = ISXM_Sync::cleanup_stale( $result['stale_ids'] );
        ISXM_Sync::delete_result( $run_id );

        wp_send_json_success( [
            'processed' => $out['cleaned'],
            'data_loss' => $out['data_loss'],
            'done'      => true,
            // The numbers changed — recompute (also refreshes the cache).
            'stats'     => self::get_stats( true ),
            'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
        ] );
    }

    /* ---------------------------------------------------------------------
     * Sync tool — orphan cleanup (delete objects no attachment references)
     * ------------------------------------------------------------------ */

    /**
     * One time-budgeted batch of the orphan cleanup. Two phases:
     *
     * 1. "expected" — rebuild the expected-key file (fresh, so uploads that
     *    landed since the scan are protected — they'd be in the new map).
     * 2. "delete" — list pages, and DELETE every key that is (a) not in the
     *    expected map and (b) under the configured prefix. Objects outside
     *    the prefix are never touched — the bucket may be shared.
     *
     * Destructive by nature; the client confirms before starting.
     */
    public function ajax_sync_orphan_cleanup() {
        $this->guard();

        if ( ! ISXM_Settings::is_configured() ) {
            wp_send_json_error( [ 'message' => __( 'Storage is not fully configured', 'cargo' ) ] );
        }

        $blocked = ISXM_Sync::orphan_cleanup_blocked();
        if ( $blocked ) {
            wp_send_json_error( [ 'message' => $blocked->get_error_message() ] );
        }

        $run_id = isset( $_POST['run_id'] ) ? sanitize_key( wp_unslash( $_POST['run_id'] ) ) : '';
        if ( $run_id === '' ) {
            wp_send_json_error( [ 'message' => __( 'run_id is missing — please try again', 'cargo' ) ] );
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::MAX_REQUEST_SECONDS );
        }
        $started = microtime( true );
        $budget  = self::time_budget();

        $state = get_transient( ISXM_Sync::ORPHAN_STATE_TRANSIENT_PREFIX . $run_id );
        if ( ! is_array( $state ) ) {
            ISXM_Sync::cleanup_old_files();
            $state = [
                'phase'    => 'expected',
                'after_id' => 0,
                'token'    => '',
                'deleted'  => 0,
                'scanned'  => 0,
                'bucket'   => ISXM_Settings::get( 'bucket' ),
                'endpoint' => ISXM_Settings::get( 'endpoint' ),
                'started'  => time(),
            ];
        }
        if ( $state['bucket'] !== ISXM_Settings::get( 'bucket' ) || $state['endpoint'] !== ISXM_Settings::get( 'endpoint' ) ) {
            delete_transient( ISXM_Sync::ORPHAN_STATE_TRANSIENT_PREFIX . $run_id );
            ISXM_Sync::cleanup_run_files( $run_id );
            wp_send_json_error( [ 'message' => __( 'The destination (bucket) changed since it started — please try again', 'cargo' ) ] );
        }

        $processed = 0;
        $errors    = [];
        $done      = false;
        $e         = null;

        do {
            if ( $state['phase'] === 'expected' ) {
                $window = ISXM_Sync::scan_expected_window( self::MAX_BATCH, $state['after_id'] );
                $state['after_id'] = $window['last_id'];
                ISXM_Sync::append_expected( $run_id, $window['pairs'] );
                $processed += $window['count'];
                if ( $window['done'] ) {
                    $state['phase'] = 'delete';
                    $state['token'] = '';
                }
            } elseif ( $state['phase'] === 'delete' ) {
                // Once per request, not once per listing page: the file holds
                // every expected key of the library (~720k lines at 90k items).
                if ( $e === null ) {
                    $e = ISXM_Sync::load_or_build_expected( $run_id );
                    if ( $e === null ) {
                        $errors[] = __( 'The scan did not complete — please try again', 'cargo' );
                        break;
                    }
                    $blocked = ISXM_Sync::orphan_map_blocked( $e );
                    if ( $blocked ) {
                        $errors[] = $blocked->get_error_message();
                        break;
                    }
                }
                $client = new ISXM_Client();
                $prefix = ISXM_Settings::key_prefix();
                // Only keys inside the prefix can be orphans; don't page past them.
                $page   = $client->list_objects_keys_page( $state['token'], 1000, $prefix );
                if ( is_wp_error( $page ) ) {
                    $errors[] = $page->get_error_message();
                    break;
                }
                // Runs started before 'started' was recorded: treat as starting now.
                $run_started = isset( $state['started'] ) ? (int) $state['started'] : time();
                foreach ( $client->delete_objects( ISXM_Sync::orphan_candidates( $page, $e, $prefix, $run_started ) ) as $key => $result ) {
                    if ( ! is_wp_error( $result ) ) {
                        $state['deleted']++;
                    } else {
                        $errors[] = sprintf( __( 'Could not delete %s: %s', 'cargo' ), $key, $result->get_error_message() );
                    }
                }
                $state['scanned'] += count( $page['keys'] );
                $processed       += count( $page['keys'] );
                $state['token']   = $page['next_token'];
                if ( $state['token'] === '' ) {
                    $done = true;
                }
            }
            $this->progress_tick( $processed );
        } while ( ! $done && microtime( true ) - $started < $budget );

        if ( $done ) {
            ISXM_Sync::cleanup_run_files( $run_id );
            delete_transient( ISXM_Sync::ORPHAN_STATE_TRANSIENT_PREFIX . $run_id );
        } else {
            set_transient( ISXM_Sync::ORPHAN_STATE_TRANSIENT_PREFIX . $run_id, $state, ISXM_Sync::STATE_TTL );
        }

        wp_send_json_success( [
            'processed' => $processed,
            'deleted'   => $state['deleted'],
            'last_id'   => '',
            'done'      => $done,
            'stalled'   => ! empty( $errors ),
            'errors'    => $errors,
            'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
        ] );
    }

    /* ---------------------------------------------------------------------
     * Stats
     * ------------------------------------------------------------------ */

    /**
     * Offload progress numbers.
     *
     * Everything here is bucket+endpoint-filtered the same way
     * get_pending_ids()/get_offloaded_ids() are, so progress and ETA never
     * go wrong for any of the four bulk tools (an attachment already offloaded
     * to a *previous* destination must not count as "on this destination"
     * for the currently configured one — same bucket name reused under a
     * different provider/endpoint is a different physical bucket). All
     * four tools (offload/download/remove/migrate) are destination-aware —
     * none of them act on a destination that isn't currently configured.
     *
     * `in_bucket` counts every attachment physically on the current
     * destination regardless of which tool put it there (Offload OR
     * Migrate) — it is what the Overview ring, the CLI status and every
     * tool's denominator use, so a % shown matches what the tools will
     * actually process (`total - in_bucket`). `offloaded` is kept as a
     * secondary figure additionally filtered to the Offload tool's own
     * origin — it is nobody's denominator, but it separates the tool's own
     * work from files that arrived via Migrate.
     *
     * Two implementations. With the ledger built (ISXM_Items::ready()) the
     * destination figures are one indexed pass over an indexed table. Until
     * then — an upgraded site whose backfill hasn't finished — the original
     * path runs, where each filter is a leading-wildcard LIKE against the
     * serialized postmeta that MySQL can only answer with a full scan. Both
     * produce identical numbers; the ledger path is roughly 3x faster on a
     * 17k-attachment library and pulls further ahead as the library grows.
     *
     * Either way the result is memoized for the request and cached in a
     * short transient; callers that must see the effect of work they just
     * did pass $fresh = true.
     *
     * @param bool $fresh Recompute instead of reading the cache.
     * @return array{total:int,offloaded:int,in_bucket:int,partial:int,failed:int,percent:int,wc_total?:int}
     */
    public static function get_stats( $fresh = false ) {
        global $wpdb;

        if ( ! $fresh ) {
            if ( self::$stats_cache !== null ) {
                return self::$stats_cache;
            }
            $cached = get_transient( self::STATS_TRANSIENT );
            if ( is_array( $cached ) ) {
                self::$stats_cache = $cached;
                return $cached;
            }
        }

        // Trash excluded everywhere, matching what the Media Library screen
        // actually shows — trashed attachments are invisible there, so
        // counting them made the ring's `total` (and the tools' pending
        // denominators) disagree with the numbers users could verify.
        $total = (int) $wpdb->get_var(
            "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash'"
        );

        // Once the ledger is filled, every figure below is an indexed COUNT
        // instead of the leading-wildcard LIKE scans this method used to run
        // four times per call. Same numbers, same definitions — see
        // stats_from_items().
        if ( ISXM_Items::ready() ) {
            return self::finish_stats( self::stats_from_items( $total ) );
        }

        // Which tool put a file on the bucket. Used below to separate the
        // Offload tool's own work from files that arrived via Migrate.
        $origin_needle = 's:6:"origin";s:7:"offload"';

        $current_bucket   = ISXM_Settings::get( 'bucket' );
        $current_endpoint = ISXM_Settings::get( 'endpoint' );
        $offloaded        = 0;
        $in_bucket        = 0;
        $partial          = 0;
        if ( $current_bucket !== '' ) {
            // LIKE-match the serialized 'bucket' and 'endpoint' entries in-SQL
            // instead of unserializing every row in PHP — same technique
            // already used by ISXM_DB_Rewriter::update_table(). Both keys are
            // always written (class-isxm-offload.php), so each is a stable
            // substring of the serialized meta_value. Matching bucket alone
            // would wrongly count files offloaded to a same-named bucket
            // under a different provider/endpoint as "on this destination".
            $bucket_needle   = 's:6:"bucket";s:' . strlen( $current_bucket ) . ':"' . $current_bucket . '"';
            $endpoint_needle = 's:8:"endpoint";s:' . strlen( $current_endpoint ) . ':"' . $current_endpoint . '"';
            $offloaded = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
                 WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND m.meta_value LIKE %s AND m.meta_value LIKE %s AND m.meta_value LIKE %s",
                ISXM_Offload::META_KEY,
                '%' . $wpdb->esc_like( $bucket_needle ) . '%',
                '%' . $wpdb->esc_like( $endpoint_needle ) . '%',
                '%' . $wpdb->esc_like( $origin_needle ) . '%'
            ) );

            // Same bucket+endpoint match WITHOUT the origin needle — every
            // attachment physically in the current bucket regardless of which
            // tool put it there (Offload OR Migrate). This is the true
            // denominator for Download/Remove, which act on all of them
            // (get_offloaded_ids() keys on bucket/endpoint only). `offloaded`
            // above is origin-filtered, so it undercounts migrated files and
            // made those tools' ETA/progress never appear — hence `in_bucket`
            // is the true denominator (and what the Overview ring shows).
            $in_bucket = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
                 WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND m.meta_value LIKE %s AND m.meta_value LIKE %s",
                ISXM_Offload::META_KEY,
                '%' . $wpdb->esc_like( $bucket_needle ) . '%',
                '%' . $wpdb->esc_like( $endpoint_needle ) . '%'
            ) );

            // On the current destination but with a `missing` entry — some
            // sizes never made it up (absent locally or rejected). These are
            // counted inside `in_bucket` too, but showing them separately is
            // what lets a user tell "complete" from "almost" at a glance.
            $missing_needle = 's:7:"missing";';
            $partial = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
                 WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND m.meta_value LIKE %s AND m.meta_value LIKE %s AND m.meta_value LIKE %s",
                ISXM_Offload::META_KEY,
                '%' . $wpdb->esc_like( $missing_needle ) . '%',
                '%' . $wpdb->esc_like( $bucket_needle ) . '%',
                '%' . $wpdb->esc_like( $endpoint_needle ) . '%'
            ) );
        }

        // Attachments whose last offload attempt failed — shared with the
        // ledger path, since the presence of the error meta is the whole
        // condition either way.
        $failed = self::count_failed();

        return self::finish_stats( [
            'total'                => $total,
            'offloaded'            => $offloaded,
            'in_bucket'            => $in_bucket,
            'partial'              => $partial,
            'failed'               => $failed,
        ] );
    }

    /**
     * The same figures as the legacy postmeta path, read from the ledger:
     * indexed COUNTs on (bucket, endpoint) instead of four full scans of
     * postmeta matching a serialized substring.
     *
     * Definitions are unchanged on purpose, so switching stores cannot move
     * a number:
     *  - in_bucket  : every attachment physically on the current destination,
     *                 whichever tool put it there (this is what the Overview
     *                 ring shows and what Download/Remove drain).
     *  - offloaded  : in_bucket restricted to origin 'offload' — the
     *                 diagnostics figure that excludes migrated files.
     *  - partial    : on the destination but missing at least one size.
     *
     * @param int $total Attachment count (already computed by the caller).
     * @return array
     */
    private static function stats_from_items( $total ) {
        $bucket   = (string) ISXM_Settings::get( 'bucket' );
        $endpoint = (string) ISXM_Settings::get( 'endpoint' );

        if ( $bucket === '' ) {
            // No destination configured: nothing can be "on it". Matches the
            // legacy path, which skipped these queries entirely.
            return [
                'total'                => $total,
                'offloaded'            => 0,
                'in_bucket'            => 0,
                'partial'              => 0,
                'failed'               => self::count_failed(),
            ];
        }

        // One pass for the three destination figures — see
        // ISXM_Items::destination_counts().
        $counts = ISXM_Items::destination_counts( $bucket, $endpoint );

        return [
            'total'                => $total,
            'offloaded'            => $counts['offloaded'],
            'in_bucket'            => $counts['in_bucket'],
            'partial'              => $counts['partial'],
            'failed'               => self::count_failed(),
        ];
    }

    /**
     * Attachments whose last offload attempt failed. One indexed meta_key
     * count — this one never needed the ledger, since the presence of
     * `_isxs_offload_error` IS the condition.
     *
     * @return int
     */
    private static function count_failed() {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment' AND p.post_status <> 'trash'",
            ISXM_Offload::ERROR_META_KEY
        ) );
    }

    /**
     * Add the derived/optional figures and cache the result. Shared by both
     * the ledger path and the legacy postmeta path so they can't drift.
     *
     * @param array $stats
     * @return array
     */
    private static function finish_stats( array $stats ) {
        $stats['percent'] = $stats['total'] > 0
            ? (int) floor( $stats['in_bucket'] / $stats['total'] * 100 )
            : 0;

        // Denominator for the WooCommerce Downloadable Products tool — count
        // of downloadable products/variations it will scan. Only meaningful
        // (and only queried) when WooCommerce is active.
        if ( class_exists( 'WC_Product' ) ) {
            $stats['wc_total'] = ISXM_WC_Downloads::count_pending();
        }

        set_transient( self::STATS_TRANSIENT, $stats, self::STATS_TTL );
        self::$stats_cache = $stats;

        return $stats;
    }

    public function ajax_stats() {
        $this->guard();
        // The UI only asks for this after something changed the answer
        // (a destination switch, a finished run) — never serve it a cache.
        wp_send_json_success( self::get_stats( true ) );
    }

    /* ---------------------------------------------------------------------
     * Tool registry — the six bulk tools ISXM_Background can run
     * ------------------------------------------------------------------ */

    /**
     * Tool slug => human label. The slug is what the UI, the job records
     * and WP-CLI all use; nothing keys off the old wp_ajax action names
     * any more.
     *
     * @return array<string,string>
     */
    public static function tools() {
        return [
            'offload'      => __( 'Upload remaining files to the cloud', 'cargo' ),
            'retry_failed' => __( 'Retry only the failed items', 'cargo' ),
            // Internal since 0.2.36 (Offload's second pass does it): kept so a
            // run started from the old card can still finish or resume.
            'complete_partial' => __( 'Upload missing sizes', 'cargo' ),
            'offload_folders' => __( 'Upload server folders', 'cargo' ),
            'compress_pdf' => __( 'Shrink PDFs', 'cargo' ),
            'download'     => __( 'Download files back from the bucket', 'cargo' ),
            'clean_local'  => __( 'Delete server copies already in the bucket', 'cargo' ),
            'clean_server_local' => __( 'Delete server copies from a folder', 'cargo' ),
            'remove'       => __( 'Remove files from the bucket', 'cargo' ),
            'migrate'      => __( 'Move files from the source bucket', 'cargo' ),
            'wc_downloads' => __( 'Check WooCommerce product files', 'cargo' ),
            // Internal: has no card in the UI. Runs once per site to copy
            // legacy `_isxs_offload` postmeta into the ISXM_Items ledger,
            // and is started automatically (see maybe_start_backfill()).
            'backfill'     => __( 'Move file tracking data to the new table', 'cargo' ),
        ];
    }

    /**
     * Tools with a card in the admin UI — everything except the internal
     * backfill.
     *
     * @return array<string,string>
     */
    public static function visible_tools() {
        $tools = self::tools();
        unset( $tools['backfill'] );
        return $tools;
    }

    /**
     * Start the one-time ledger backfill if this site still needs it.
     *
     * Called from the admin page and from the background healthcheck, so
     * it begins on its own after an upgrade instead of waiting for someone
     * to find a button. Until it finishes, ISXM_Items::ready() stays false
     * and every count and scan uses the original postmeta path — the site
     * behaves exactly as it did before, just without the speed-up yet.
     *
     * @return void
     */
    public static function maybe_start_backfill() {
        if ( ISXM_Items::ready() ) {
            return;
        }

        // A site with no legacy records (fresh install) has nothing to
        // copy — switch straight over rather than queueing an empty run.
        if ( ISXM_Items::count_legacy_records() === 0 ) {
            ISXM_Items::mark_backfilled();
            self::flush_stats_cache();
            return;
        }

        $existing = ISXM_Job::get( 'backfill' );
        if ( $existing && ( $existing->state === ISXM_Job::STATE_RUNNING || $existing->is_resumable() ) ) {
            return; // already going, or waiting to be resumed
        }
        // Never elbow a real tool aside: the backfill is not urgent, and
        // only one job may run at a time.
        if ( ISXM_Job::running() ) {
            return;
        }

        ISXM_Job::start( 'backfill', ISXM_Items::count_legacy_records() );
        ISXM_Background::ensure_healthcheck_scheduled();
        ISXM_Background::dispatch();
    }

    /**
     * @param string $tool
     * @return bool
     */
    public static function is_known_tool( $tool ) {
        return array_key_exists( $tool, self::tools() );
    }

    /**
     * @param string $tool
     * @return string
     */
    public static function tool_label( $tool ) {
        $tools = self::tools();
        return isset( $tools[ $tool ] ) ? $tools[ $tool ] : $tool;
    }

    /**
     * Refuse to start a tool that cannot possibly work, with the reason —
     * far better than letting it start and fail on the first item.
     *
     * @param string $tool
     * @return true|WP_Error
     */
    public static function precheck_tool( $tool ) {
        if ( ! self::is_known_tool( $tool ) ) {
            return new WP_Error( 'isxs_unknown_tool', __( 'Unknown tool', 'cargo' ) );
        }
        // Pure database work — it must be able to run on a site whose
        // storage settings are incomplete, or an install that never
        // finished configuring would be stuck on the slow path forever.
        if ( $tool === 'backfill' ) {
            return true;
        }
        if ( $tool === 'compress_pdf' ) {
            if ( ! ISXM_Pdf::available() && ! apply_filters( 'isxs_pdf_runner', null ) ) {
                return new WP_Error( 'isxs_no_gd', __( 'The PHP GD extension is missing on this server — ask your host to turn it on', 'cargo' ) );
            }
            if ( ! ISXM_Settings::pdf_folders() ) {
                return new WP_Error( 'isxs_no_pdf_folders', __( 'Choose at least one folder first', 'cargo' ) );
            }
            return true;
        }
        if ( ! ISXM_Settings::is_configured() ) {
            return new WP_Error( 'isxs_not_configured', __( 'The destination storage is not fully configured — set it up in the “Connections” tab first', 'cargo' ) );
        }
        if ( $tool === 'migrate' ) {
            $s = ISXM_Settings::all();
            if ( $s['source_bucket'] === '' || $s['source_access_key'] === '' || $s['source_secret_key'] === '' ) {
                return new WP_Error( 'isxs_no_source', __( 'The source bucket is not fully configured — set it up in the “Connections” tab first', 'cargo' ) );
            }
            // Same bucket AND same prefix is a bucket-to-itself copy: every
            // object would be read and written back over itself. Same bucket
            // with a DIFFERENT prefix is legitimate though (moving media to
            // a new key layout), so only the truly circular case is refused.
            if ( $s['source_bucket'] === $s['bucket']
                && $s['source_endpoint'] === $s['endpoint']
                && $s['source_prefix'] === ISXM_Settings::key_prefix()
            ) {
                return new WP_Error( 'isxs_same_bucket', __( 'Source and destination point at the same bucket and prefix — choose a different source provider (or change the prefix) first', 'cargo' ) );
            }
        }
        if ( $tool === 'offload' && ! ISXM_Settings::get( 'offload_media_library' ) && ! ISXM_Settings::server_folders() ) {
            return new WP_Error( 'isxs_offload_nothing', __( 'Choose at least one folder to offload first', 'cargo' ) );
        }
        if ( in_array( $tool, [ 'clean_local', 'clean_server_local' ], true ) && ! ISXM_Settings::get( 'persist_urls' ) && ! ISXM_Settings::get( 'deliver_enabled' ) ) {
            // Same rule as Remove Local Media: with neither on, pages still
            // point at the server copies.
            return new WP_Error( 'isxs_clean_local_unsafe', __( 'Turn on “Write permanent URLs to the database” or “Deliver Offloaded Media” first — otherwise pages still point at the server copies', 'cargo' ) );
        }
        if ( $tool === 'offload_folders' && ! ISXM_Settings::server_folders() ) {
            return new WP_Error( 'isxs_no_server_folders', __( 'Choose at least one server folder first', 'cargo' ) );
        }
        if ( $tool === 'wc_downloads' && ! class_exists( 'WC_Product' ) ) {
            return new WP_Error( 'isxs_no_woocommerce', __( 'WooCommerce not found on this site', 'cargo' ) );
        }

        // is_configured() only proves the fields are filled in — it never
        // asks the provider whether the bucket is actually there. A typo'd
        // or deleted bucket therefore passed this check and the run went on
        // to fail every single item with the same 404 NoSuchBucket, tens of
        // thousands of times, before anyone could tell why. One HEAD here
        // turns that into a refusal with the real reason.
        $reachable = self::destination_reachable();
        if ( is_wp_error( $reachable ) ) {
            return $reachable;
        }

        return true;
    }

    /**
     * How long a successful destination probe is trusted. Long enough that
     * starting several tools in a row costs one round trip, short enough
     * that a bucket deleted mid-session is noticed on the next start.
     */
    const DESTINATION_PROBE_TTL = 300;

    /** Cached result of the destination HEAD probe. */
    const DESTINATION_PROBE_TRANSIENT = 'isxs_dest_probe';

    /**
     * HEAD the destination bucket, with a short cache.
     *
     * Only successes are cached: a failure is usually something the user is
     * in the middle of fixing, and making them wait out a TTL to retry
     * would be its own bug.
     *
     * @return true|WP_Error
     */
    public static function destination_reachable() {
        if ( get_transient( self::DESTINATION_PROBE_TRANSIENT ) === 'yes' ) {
            return true;
        }

        $result = ( new ISXM_Client() )->test_connection();
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        set_transient( self::DESTINATION_PROBE_TRANSIENT, 'yes', self::DESTINATION_PROBE_TTL );
        return true;
    }

    /**
     * The denominator a fresh run of this tool starts with, i.e. how many
     * items it will drain. Each tool's number matches exactly what its own
     * scan selects — mixing them up is what used to make a run finish at
     * 140% or sit at 3% forever:
     *
     *  - offload      : attachments NOT on the current destination. Uses
     *                   `in_bucket` (origin-agnostic, what get_pending_ids()
     *                   actually skips), not `offloaded` (origin-filtered
     *                   for the Overview ring, which undercounts migrated
     *                   files and would leave the counter short at 100%).
     *  - download/remove : every attachment physically on the destination.
     *  - retry_failed : attachments carrying a failure record.
     *  - wc_downloads : downloadable products/variations.
     *  - migrate      : 0 — counted for real against the source bucket by
     *                   the run's own counting phase (see execute_batch).
     *
     * @param string $tool
     * @return int Item count, or 0 when it is not known up front.
     */
    public static function tool_total( $tool ) {
        if ( $tool === 'compress_pdf' ) return count( self::pdf_pending_files() );
        if ( $tool === 'offload_folders' ) {
            // Files on disk, not attachments: no reason to run the stats queries.
            // Files to upload only. Server copies left to remove are not
            // counted: one the bucket cannot confirm would otherwise keep
            // the total above 0 and restart the hourly watch every hour.
            $manifest = self::server_manifest();
            return array_sum( array_map( function ( $f ) use ( $manifest ) { return count( self::server_pending_files( $f, $manifest ) ); }, ISXM_Settings::server_folders() ) );
        }
        $stats = self::get_stats( true );

        switch ( $tool ) {
            case 'offload':
                // Media Library: not on the bucket yet, plus items there with
                // sizes missing (the second pass). Server folders: files to send.
                return ( ISXM_Settings::get( 'offload_media_library' ) ? max( (int) $stats['total'] - (int) $stats['in_bucket'], 0 ) + (int) $stats['partial'] : 0 )
                    + self::tool_total( 'offload_folders' );
            case 'download':
            case 'remove':
            case 'clean_local':
                return (int) $stats['in_bucket'];
            case 'retry_failed':
                return (int) $stats['failed'];
            case 'complete_partial':
                return (int) $stats['partial'];
            case 'wc_downloads':
                return isset( $stats['wc_total'] ) ? (int) $stats['wc_total'] : 0;
            case 'backfill':
                return ISXM_Items::count_legacy_records();
        }
        return 0;
    }

    /**
     * Run ONE time-budgeted batch of a tool and describe what happened.
     * This is the only entry point ISXM_Background uses, so every tool
     * behaves identically with respect to pausing, resuming and counting.
     *
     * @param string     $tool   Tool slug.
     * @param int|string|array $cursor Resume cursor from the job record.
     * @return array{processed:int,cursor:mixed,done:bool,errors:string[],total_delta?:int,total_complete?:bool,phase?:string}|WP_Error
     */
    public static function execute_batch( $tool, $cursor ) {
        $precheck = self::precheck_tool( $tool );
        if ( is_wp_error( $precheck ) ) {
            return $precheck;
        }

        $instance = self::instance();
        $job      = ISXM_Job::get( $tool );
        $instance->set_progress_job( $job );

        // Retry backoff inside the client must not outlive this batch — see
        // ISXM_Client::set_deadline(). The loops below each start their own
        // clock a moment from now, so this is a hair conservative, which is
        // the right direction: it only ever ends a wait sooner.
        ISXM_Client::set_deadline( microtime( true ) + self::time_budget() );

        try {
            switch ( $tool ) {
                case 'offload':
                    return $instance->batch_offload( $cursor );
                case 'retry_failed':
                    return $instance->batch_retry_failed( $cursor );
                case 'compress_pdf':
                    return $instance->batch_compress_pdf( $cursor );
                case 'offload_folders':
                    return $instance->batch_offload_folders( $cursor );
                case 'complete_partial':
                    return $instance->batch_pending_phased( $cursor, $instance->offload_one_callback(), [ __CLASS__, 'get_partial_ids' ] );
                case 'download':
                    return $instance->batch_download( $cursor );
                case 'clean_local':
                    return $instance->batch_clean_local( $cursor );
                case 'clean_server_local':
                    return self::batch_clean_server_local( $cursor, $job ? $job->run_id : '' );
                case 'remove':
                    return $instance->batch_remove( $cursor );
                case 'migrate':
                    return $instance->batch_migrate( $cursor );
                case 'wc_downloads':
                    return $instance->batch_wc_downloads( $cursor );
                case 'backfill':
                    return $instance->batch_backfill( $cursor );
            }
            return new WP_Error( 'isxs_unknown_tool', __( 'Unknown tool', 'cargo' ) );
        } finally {
            $instance->set_progress_job( null );
            ISXM_Client::set_deadline( 0 );
        }
    }

    /**
     * Drop the memoized/transient stats so the next read recomputes. Called
     * when a run finishes, since it just changed the answer.
     */
    public static function flush_stats_cache() {
        self::$stats_cache = null;
        delete_transient( self::STATS_TRANSIENT );
        // The destination probe is about the same configuration these stats
        // describe; a settings change that invalidates one invalidates the
        // other, and a stale "reachable" would let a run start against a
        // bucket that is no longer there.
        delete_transient( self::DESTINATION_PROBE_TRANSIENT );
    }

    /* ---------------------------------------------------------------------
     * Bulk tools (batched)
     * ------------------------------------------------------------------ */

    /**
     * Attachment IDs that have NOT been offloaded to the *current* destination
     * (bucket+endpoint) yet — either no offload meta at all, or meta left
     * over from a previously configured destination (e.g. after switching
     * provider — same bucket name under a different endpoint counts as a
     * different destination).
     *
     * Scans in a bounded window (paged by last ID scanned, not last ID
     * matched) so a long run of already-current-destination attachments
     * can't get rescanned forever or make the batch loop stop early before
     * reaching the true end of the table.
     *
     * @return array{ids:int[], last_id:int, done:bool}
     */
    public static function get_pending_ids( $limit, $after_id = 0 ) {
        global $wpdb;

        // Ledger path: one indexed LEFT JOIN, every row read is a row
        // returned. The postmeta path below has to over-read a window and
        // filter in PHP, because "is this record for the current bucket?"
        // can only be answered by unserializing the value.
        if ( ISXM_Items::ready() ) {
            return ISXM_Items::pending_ids(
                $limit,
                $after_id,
                (string) ISXM_Settings::get( 'bucket' ),
                (string) ISXM_Settings::get( 'endpoint' )
            );
        }

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.ID, m.meta_value FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d
             ORDER BY p.ID ASC LIMIT %d",
            ISXM_Offload::META_KEY,
            $after_id,
            self::PENDING_SCAN_WINDOW
        ) );

        $current_bucket   = ISXM_Settings::get( 'bucket' );
        $current_endpoint = ISXM_Settings::get( 'endpoint' );
        $ids              = [];
        $last_id          = $after_id;

        foreach ( $rows as $row ) {
            $last_id = (int) $row->ID;
            $info    = $row->meta_value !== null ? maybe_unserialize( $row->meta_value ) : null;
            $on_current_bucket = is_array( $info ) && isset( $info['bucket'] ) && $info['bucket'] === $current_bucket
                && ( $info['endpoint'] ?? '' ) === $current_endpoint;

            if ( ! $on_current_bucket ) {
                $ids[] = (int) $row->ID;
                if ( count( $ids ) >= $limit ) {
                    break;
                }
            }
        }

        // A full batch means the scan stopped early at $limit — more rows may
        // remain even when this window read fewer than PENDING_SCAN_WINDOW rows.
        $hit_limit = count( $ids ) >= $limit;

        return [
            'ids'     => $ids,
            'last_id' => $last_id,
            'done'    => ! $hit_limit && count( $rows ) < self::PENDING_SCAN_WINDOW,
        ];
    }

    /**
     * Attachment IDs that HAVE been offloaded to the *current* destination
     * (bucket+endpoint), optionally paged by last ID scanned. Destination-
     * aware for the same reason get_pending_ids() is — an attachment
     * offloaded to a *previous* destination (e.g. after switching provider,
     * even under the same bucket name) must not be treated as "on this
     * destination" for Download/Remove, or those tools would act on a
     * destination that isn't actually configured anymore.
     *
     * Filtering happens in PHP after unserializing each row's meta (can't
     * filter a serialized array in SQL), so this scans in a bounded window
     * (PENDING_SCAN_WINDOW) paged by last ID *scanned*, same technique as
     * get_pending_ids().
     *
     * @return array{ids:int[], last_id:int, done:bool}
     */
    public static function get_offloaded_ids( $limit, $after_id = 0 ) {
        global $wpdb;

        // See get_pending_ids() — same reasoning, opposite condition.
        if ( ISXM_Items::ready() ) {
            return ISXM_Items::offloaded_ids(
                $limit,
                $after_id,
                (string) ISXM_Settings::get( 'bucket' ),
                (string) ISXM_Settings::get( 'endpoint' )
            );
        }

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.ID, m.meta_value FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d
             ORDER BY p.ID ASC LIMIT %d",
            ISXM_Offload::META_KEY,
            $after_id,
            self::PENDING_SCAN_WINDOW
        ) );

        $current_bucket   = ISXM_Settings::get( 'bucket' );
        $current_endpoint = ISXM_Settings::get( 'endpoint' );
        $ids              = [];
        $last_id          = $after_id;

        foreach ( $rows as $row ) {
            $last_id = (int) $row->ID;
            $info    = maybe_unserialize( $row->meta_value );
            $on_current_bucket = is_array( $info ) && isset( $info['bucket'] ) && $info['bucket'] === $current_bucket
                && ( $info['endpoint'] ?? '' ) === $current_endpoint;

            if ( $on_current_bucket ) {
                $ids[] = (int) $row->ID;
                if ( count( $ids ) >= $limit ) {
                    break;
                }
            }
        }

        // A full batch means the scan stopped early at $limit — more rows may
        // remain even when this window read fewer than PENDING_SCAN_WINDOW rows.
        $hit_limit = count( $ids ) >= $limit;

        return [
            'ids'     => $ids,
            'last_id' => $last_id,
            'done'    => ! $hit_limit && count( $rows ) < self::PENDING_SCAN_WINDOW,
        ];
    }

    /**
     * Attachment IDs whose last offload attempt failed (`_isxs_offload_error`
     * present). Unlike get_pending_ids()/get_offloaded_ids() this needs no
     * PHP-side filtering — the meta_key's presence IS the condition — so the
     * scan window and the limit are the same thing here.
     *
     * @return array{ids:int[], last_id:int, done:bool}
     */
    public static function get_partial_ids( $limit, $after_id = 0 ) {
        global $wpdb;
        $bucket   = (string) ISXM_Settings::get( 'bucket' );
        $endpoint = (string) ISXM_Settings::get( 'endpoint' );
        if ( ISXM_Items::ready() ) {
            return ISXM_Items::partial_ids( $limit, $after_id, $bucket, $endpoint );
        }
        // Legacy postmeta path: the same needles get_stats() counts partials with.
        $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d
               AND m.meta_value LIKE %s AND m.meta_value LIKE %s AND m.meta_value LIKE %s
             ORDER BY p.ID ASC LIMIT %d",
            ISXM_Offload::META_KEY,
            $after_id,
            '%' . $wpdb->esc_like( 's:7:"missing";' ) . '%',
            '%' . $wpdb->esc_like( 's:6:"bucket";s:' . strlen( $bucket ) . ':"' . $bucket . '"' ) . '%',
            '%' . $wpdb->esc_like( 's:8:"endpoint";s:' . strlen( $endpoint ) . ':"' . $endpoint . '"' ) . '%',
            $limit
        ) ) );
        return [
            'ids'     => $ids,
            'last_id' => empty( $ids ) ? $after_id : end( $ids ),
            'done'    => count( $ids ) < $limit,
        ];
    }

    public static function get_failed_ids( $limit, $after_id = 0 ) {
        global $wpdb;

        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d
             ORDER BY p.ID ASC LIMIT %d",
            ISXM_Offload::ERROR_META_KEY,
            $after_id,
            $limit
        ) );
        $ids = array_map( 'intval', $ids );

        return [
            'ids'     => $ids,
            'last_id' => empty( $ids ) ? $after_id : end( $ids ),
            'done'    => count( $ids ) < $limit,
        ];
    }

    /**
     * Load the post rows and postmeta of a whole batch in two queries.
     *
     * Each item then costs ~8–12 meta reads (get_attached_file,
     * wp_get_attachment_metadata, the `_isxs_offload` lookups,
     * collect_url_pairs...) — without priming, that is a query apiece, so a
     * 100-item batch fired ~1000 individual round trips while competing with
     * the network I/O the batch actually exists to do.
     *
     * @param int[] $ids Attachment IDs.
     */
    public static function prime_caches( array $ids ) {
        if ( empty( $ids ) ) {
            return;
        }
        _prime_post_caches( $ids, false, true );
        // The tracking records live in their own table now, which
        // _prime_post_caches() knows nothing about — without this every
        // item in the batch costs one extra SELECT.
        if ( ISXM_Items::ready() ) {
            ISXM_Items::prime( $ids );
        }
    }

    /**
     * Seconds of processing allowed in this request — TIME_BUDGET capped
     * under max_execution_time (with headroom for the post-loop bulk URL
     * rewrite and the response itself).
     */
    private static function time_budget() {
        $budget = self::TIME_BUDGET;
        $max    = (int) ini_get( 'max_execution_time' );
        if ( $max > 0 ) {
            $budget = min( $budget, max( 5, $max - 10 ) );
        }
        return $budget;
    }

    /* ---------------------------------------------------------------------
     * Live progress within one batch
     * ------------------------------------------------------------------ */

    /**
     * A batch runs for up to TIME_BUDGET seconds, and its item count is only
     * added to the job when it returns. Without an intra-batch signal the
     * progress bar would freeze for 15 seconds at a time and look stuck, so
     * the loops report here as they go and the job record carries the
     * partial count until the batch lands.
     *
     * @param int $processed_in_batch Items finished so far in this batch.
     */
    private function progress_tick( $processed_in_batch ) {
        if ( $this->progress_job === null ) {
            return;
        }
        // Throttled: at ~4 writes/sec this costs one small option update,
        // regardless of how fast the items themselves go by.
        if ( microtime( true ) - $this->progress_last_write < 0.25 ) {
            return;
        }
        $this->progress_last_write = microtime( true );
        $this->progress_job->set_batch_progress( (int) $processed_in_batch );
    }

    /**
     * Bind the job whose record intra-batch progress is written to. Cleared
     * by execute_batch() when the batch returns.
     *
     * @param ISXM_Job|null $job
     */
    private function set_progress_job( $job ) {
        $this->progress_job        = $job;
        $this->progress_last_write = 0;
    }

    /**
     * Process pending (not-yet-offloaded) attachments until the time budget
     * runs out or the scan reaches the end of the table.
     *
     * @param int           $after_id Resume after this attachment ID.
     * @param callable      $process  fn( int $id ): WP_Error|array — returns the
     *                                item's URL pairs on success (guid already
     *                                updated by the callback).
     * @param callable|null $fetch_ids fn( int $limit, int $after_id ): array{ids,last_id,done}
     *                                — which items to drain. Defaults to the
     *                                not-yet-offloaded set; the retry tool
     *                                passes get_failed_ids() instead so both
     *                                share this loop rather than forking it.
     * @param bool          $defer_rewrite When true (offload/retry runs), the
     *                                bulk DB URL rewrite of this batch is
     *                                SKIPPED — it happens once for the whole
     *                                run in the rewrite| phase instead — and
     *                                local deletions are held back unless
     *                                delivery is on (see the end of this
     *                                method). Per-batch table scans are what
     *                                made bulk offload take hours on large
     *                                libraries, so the defer is the whole
     *                                point of the two-phase run.
     * @return array{processed:int,last_id:int,done:bool,errors:string[]}
     */
    private function run_pending_batch( $after_id, callable $process, ?callable $fetch_ids = null, $defer_rewrite = false ) {
        if ( $fetch_ids === null ) {
            $fetch_ids = [ __CLASS__, 'get_pending_ids' ];
        }

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::MAX_REQUEST_SECONDS );
        }
        $started = microtime( true );
        $budget  = self::time_budget();

        $processed = 0;
        $last_id   = $after_id;
        $errors    = [];
        $url_pairs = [];
        $done      = false;

        do {
            $pending       = call_user_func( $fetch_ids, self::MAX_BATCH, $last_id );
            $stopped_early = false;

            self::prime_caches( $pending['ids'] );

            foreach ( $pending['ids'] as $id ) {
                $result = $process( $id );
                if ( is_wp_error( $result ) && $result->get_error_code() === 'isxs_protected_download' ) {
                    // Deliberately kept local (sold file) — a skip, not a failure.
                    $result = true;
                }
                if ( is_wp_error( $result ) ) {
                    $errors[] = sprintf( '#%d %s: %s', $id, wp_basename( (string) get_attached_file( $id ) ), $result->get_error_message() );
                } elseif ( is_array( $result ) && ! $defer_rewrite ) {
                    // With the rewrite deferred the pairs are only needed
                    // per item (guid update) — no point accumulating a
                    // batch-sized map that will be thrown away.
                    $url_pairs = array_merge( $url_pairs, $result );
                }
                $processed++;
                // Resume from the last item actually processed, not the end
                // of the scan window, in case we stop mid-window on time.
                $last_id = $id;
                $this->progress_tick( $processed );

                if ( microtime( true ) - $started >= $budget ) {
                    $stopped_early = true;
                    break;
                }
            }

            if ( $stopped_early ) {
                break;
            }

            $last_id = $pending['last_id'];
            $done    = $pending['done'];
        } while ( ! $done && microtime( true ) - $started < $budget );

        if ( ! empty( $url_pairs ) && ! $defer_rewrite ) {
            ISXM_DB_Rewriter::replace_urls_bulk( $url_pairs );
        }
        // "Remove Local Media": with the permanent DB rewrite deferred to
        // the end of the run, local copies may only go now when delivery is
        // on — the runtime filters still rewrite URLs at render time, so the
        // DB's stale local URLs stay harmless. Otherwise (persist_urls on,
        // delivery off) the queued paths are spilled to the run's defer file
        // and deleted only after the rewrite| phase has actually landed.
        // Deleting first would leave DB URLs pointing at files that no
        // longer exist if the run died before the rewrite ran.
        if ( ISXM_Settings::get( 'deliver_enabled' ) ) {
            ISXM_Offload::flush_local_deletions();
        } elseif ( $defer_rewrite && ISXM_Offload::should_persist_urls() ) {
            self::spill_local_deletions( $this->offload_defer_file() );
        }

        return [
            'processed' => $processed,
            'last_id'   => $last_id,
            'done'      => $done,
            'errors'    => $errors,
        ];
    }

    /**
     * The three tables the one-pass rewrite walks, in order. Columns are
     * this class's own hard-coded names — the probe pattern itself is the
     * only user-derived input, and it is esc_like()'d inside
     * ISXM_DB_Rewriter::rewrite_window().
     *
     * @return array<string,array{table:string,id_col:string,value_col:string,ref_col:string,kind:string}>
     */
    private static function rewrite_tables() {
        global $wpdb;
        return [
            'posts'    => [ 'table' => $wpdb->posts,    'id_col' => 'ID',        'value_col' => 'post_content', 'ref_col' => 'ID',         'kind' => 'posts' ],
            'postmeta' => [ 'table' => $wpdb->postmeta, 'id_col' => 'meta_id',   'value_col' => 'meta_value',   'ref_col' => 'post_id',    'kind' => 'postmeta' ],
            'options'  => [ 'table' => $wpdb->options,  'id_col' => 'option_id', 'value_col' => 'option_value', 'ref_col' => 'option_name', 'kind' => 'options' ],
        ];
    }

    /**
     * One time-budgeted slice of the run's final one-pass DB URL rewrite
     * (the rewrite| phase). Walks posts → postmeta → options, one broad
     * probe per table, paging by row id within the budget. The cursor is
     * carried in $rest as "{table}:{after_id}".
     *
     * Row changes here are NOT added to the job's item counter — the
     * denominator counts attachments, which were all processed in the
     * upload phase — so the bar sits at ~99% while the phase label says
     * 'rewriting'. When every table is done, the deferred local deletions
     * (spilled during upload) are finally flushed: the rewrite has landed,
     * so nothing the database references is being removed.
     *
     * @param string $rest "{table}:{after_id}" portion of the job cursor.
     * @return array{processed:int,last_id:string,done:bool,errors:string[],phase:string}|WP_Error
     */
    private function run_rewrite_batch( $rest ) {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::MAX_REQUEST_SECONDS );
        }
        $started = microtime( true );
        $budget  = self::time_budget();

        $parts  = explode( ':', $rest, 2 );
        $tables = self::rewrite_tables();
        $keys   = array_keys( $tables );
        $idx    = isset( $tables[ $parts[0] ] ) ? array_search( $parts[0], $keys, true ) : 0;
        $after  = isset( $parts[1] ) ? (int) $parts[1] : 0;
        $done   = false;

        while ( microtime( true ) - $started < $budget ) {
            $cfg = $tables[ $keys[ $idx ] ];

            $window = ISXM_DB_Rewriter::rewrite_window(
                $cfg['table'],
                $cfg['id_col'],
                $cfg['value_col'],
                [ ISXM_Offload::class, 'local_url_map' ],
                $after,
                self::REWRITE_WINDOW,
                $cfg['ref_col'],
                $cfg['kind'],
                $started + $budget
            );
            if ( is_wp_error( $window ) ) {
                return $window;
            }

            if ( ! $window['done'] ) {
                // More rows left in this table — resume from where we stopped.
                $after = $window['last_id'];
                break;
            }

            // This table is fully rewritten — move to the next one.
            $idx++;
            if ( $idx >= count( $keys ) ) {
                $done = true;
                break;
            }
            $after = 0;
        }

        if ( $done ) {
            // The rewrite has landed — only now may the local copies that
            // were held back during upload (persist_urls on, delivery off)
            // go. This is the whole "rewrite first, then delete" contract
            // flush_local_deletions() used to rely on per batch.
            self::flush_deferred_deletions( $this->offload_defer_file() );
            return [
                'processed' => 0,
                'last_id'   => '',
                'done'      => true,
                'errors'    => [],
                'phase'     => '',
            ];
        }

        return [
            'processed' => 0,
            'last_id'   => $keys[ $idx ] . ':' . $after,
            'done'      => false,
            'errors'    => [],
            'phase'     => 'rewriting',
        ];
    }

    /**
     * Drop what a long CLI run accumulates per item — the object cache's
     * in-request copies, ledger rows and URL lookups — so 90k items don't
     * add up to an out-of-memory fatal. Persistent caches are untouched.
     */
    public static function flush_runtime_caches() {
        ISXM_Items::flush_cache();
        ISXM_Offload::flush_url_cache();
        if ( function_exists( 'wp_cache_flush_runtime' ) ) {
            wp_cache_flush_runtime();
        }
    }

    /**
     * Run the one-pass DB URL rewrite to completion in this request (no
     * time budget) — the CLI's equivalent of the background job's rewrite|
     * phase, used by `wp isxm offload` after every chunk has uploaded.
     *
     * @return true|WP_Error
     */
    public static function rewrite_all_urls_once() {
        foreach ( self::rewrite_tables() as $cfg ) {
            $after = 0;
            do {
                self::flush_runtime_caches();
                $window = ISXM_DB_Rewriter::rewrite_window(
                    $cfg['table'],
                    $cfg['id_col'],
                    $cfg['value_col'],
                    [ ISXM_Offload::class, 'local_url_map' ],
                    $after,
                    self::REWRITE_WINDOW,
                    $cfg['ref_col'],
                    $cfg['kind']
                );
                if ( is_wp_error( $window ) ) {
                    return $window;
                }
                $after = $window['last_id'];
            } while ( ! $window['done'] );
        }
        return true;
    }

    /* ---------------------------------------------------------------------
     * Deferred local-file deletion across requests (offload's rewrite| phase)
     * ------------------------------------------------------------------ */

    /**
     * Path of one run's deferred-deletion file, where paths queued during
     * the upload phase wait for the rewrite phase to land. Lives under
     * uploads/isxs-defer/, mirroring ISXM_Sync's temp-file pattern — a
     * six-figure library's worth of paths is far too big for an option.
     *
     * @param string $run_id Job run id.
     * @return string Absolute path.
     */
    public static function defer_file_for_run( $run_id ) {
        $uploads = wp_get_upload_dir();
        return trailingslashit( $uploads['basedir'] ) . 'isxs-defer/defer-' . $run_id . '.paths';
    }

    /**
     * The defer file of the job this request is executing (or a throwaway
     * id when none — only the CLI path reaches that case, and it passes its
     * own run id instead).
     *
     * @return string Absolute path.
     */
    private function offload_defer_file() {
        $run_id = $this->progress_job ? $this->progress_job->run_id : (string) time();
        return self::defer_file_for_run( $run_id );
    }

    /**
     * Append this request's queued local deletions to the run's defer file,
     * so they survive to the rewrite phase — the per-request queue would
     * otherwise die with this request and the files would stay on disk
     * forever despite "Remove Local Media".
     *
     * @param string $file Defer file path.
     * @return void
     */
    public static function spill_local_deletions( $file ) {
        $paths = ISXM_Offload::pending_deletions();
        ISXM_Offload::clear_pending_deletions();
        if ( empty( $paths ) ) {
            return;
        }
        $dir = dirname( $file );
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        // Paths are absolute uploads-relative paths of sanitized basenames
        // (safe_filename() rejects control characters), so newline-delimited
        // lines round-trip exactly.
        @file_put_contents( $file, implode( "\n", $paths ) . "\n", FILE_APPEND );
    }

    /**
     * Delete every path the upload phase spilled to $file, then drop the
     * file. Called only after the one-pass DB rewrite has completed, so
     * nothing the database still references is removed.
     *
     * @param string $file Defer file path.
     * @return int Files deleted.
     */
    public static function flush_deferred_deletions( $file ) {
        if ( ! is_file( $file ) ) {
            return 0;
        }
        $deleted = 0;
        $fh      = @fopen( $file, 'r' );
        if ( $fh !== false ) {
            $paths = [];
            while ( ( $line = fgets( $fh ) ) !== false ) {
                $line = trim( $line );
                if ( $line === '' ) {
                    continue;
                }
                $paths[] = $line;
                // Delete in bounded chunks: a six-figure library's worth of
                // paths (~400k lines) must never load into memory at once.
                if ( count( $paths ) >= 1000 ) {
                    $deleted += ISXM_Offload::delete_local_files( $paths );
                    $paths    = [];
                }
            }
            if ( ! empty( $paths ) ) {
                $deleted += ISXM_Offload::delete_local_files( $paths );
            }
            fclose( $fh );
        }
        @unlink( $file );
        return $deleted;
    }

    /**
     * Remove defer files. A finished run already deleted its own; this
     * catches the leftovers of runs that never reached the rewrite phase
     * (cancelled, destination switched, or killed mid-upload). Deleting the
     * file only abandons the pending deletion — the files themselves stay
     * on disk, which is the safe direction to err.
     *
     * @param string|null $run_id Only this run's file, or all when null.
     * @return void
     */
    public static function cleanup_defer_files( $run_id = null ) {
        $uploads = wp_get_upload_dir();
        $dir     = trailingslashit( $uploads['basedir'] ) . 'isxs-defer';
        if ( ! is_dir( $dir ) ) {
            return;
        }
        foreach ( (array) glob( $dir . '/defer-*.paths' ) as $file ) {
            if ( $run_id === null || strpos( wp_basename( $file ), 'defer-' . $run_id . '.' ) === 0 ) {
                @unlink( $file );
            }
        }
    }

    /**
     * Process already-offloaded attachments (download/remove) until the
     * time budget runs out or none remain. A callback may return URL pairs
     * (remove's reverse rewrite) — they're aggregated and flushed as ONE
     * bulk DB rewrite after the loop, same as run_pending_batch().
     *
     * @param int      $after_id Resume after this attachment ID.
     * @param callable $process  fn( int $id ): true|array|WP_Error
     * @return array{processed:int,last_id:int,done:bool,errors:string[]}
     */
    private function run_offloaded_batch( $after_id, callable $process, ?callable $after_rewrite = null ) {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::MAX_REQUEST_SECONDS );
        }
        $started = microtime( true );
        $budget  = self::time_budget();

        $processed = 0;
        $last_id   = $after_id;
        $errors    = [];
        $url_pairs = [];
        $done      = false;

        do {
            $offloaded     = self::get_offloaded_ids( self::MAX_BATCH, $last_id );
            $stopped_early = false;

            self::prime_caches( $offloaded['ids'] );

            foreach ( $offloaded['ids'] as $id ) {
                $result = $process( $id );
                if ( is_wp_error( $result ) ) {
                    $errors[] = sprintf( '#%d: %s', $id, $result->get_error_message() );
                } elseif ( is_array( $result ) ) {
                    $url_pairs = array_merge( $url_pairs, $result );
                }
                $processed++;
                // Resume from the last item actually processed, not the end
                // of the scan window, in case we stop mid-window on time.
                $last_id = $id;
                $this->progress_tick( $processed );

                if ( microtime( true ) - $started >= $budget ) {
                    $stopped_early = true;
                    break;
                }
            }

            if ( $stopped_early ) {
                break;
            }

            $last_id = $offloaded['last_id'];
            $done    = $offloaded['done'];
        } while ( ! $done && microtime( true ) - $started < $budget );

        if ( ! empty( $url_pairs ) ) {
            ISXM_DB_Rewriter::replace_urls_bulk( $url_pairs );
        }
        if ( $after_rewrite ) {
            $after_rewrite();
        }

        return [
            'processed' => $processed,
            'last_id'   => $last_id,
            'done'      => $done,
            'errors'    => $errors,
        ];
    }

    /**
     * Drive Migrate off the source bucket's real object listing (ground
     * truth, via ISXM_Migrate::scan_source_batch()) instead of guessing
     * from WordPress' own tables. The cursor round-tripped through the
     * `last_id` response key is "{s3_continuation_token}|{items_done}":
     * the opaque S3 token for the page being scanned, plus how many of
     * that page's resolved attachments have already been fully processed.
     * Without the intra-page offset, stopping on the time budget mid-page
     * used to advance the token to the NEXT page anyway — silently
     * skipping every unprocessed item in the tail of the interrupted page.
     *
     * Progress is counted in OBJECT units (source keys), matching the
     * source-object-count denominator the UI shows — counting attachments
     * against an object total is what made a fully-completed run look like
     * it was cut off at ~14%.
     *
     * @param string $after_token Resume cursor from a previous call ('' to start).
     * @param bool   $verify      Whether to confirm against the destination
     *                            bucket before trusting a skip record (one
     *                            prefixed listing per already-migrated item —
     *                            leave ON for correctness; turn OFF for fast
     *                            re-runs after the Sync tool has reconciled).
     * @return array{processed:int,last_id:string,done:bool,stalled:bool,errors:string[]}
     */
    private function run_migrate_batch( $after_token, $verify = true ) {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::MAX_REQUEST_SECONDS );
        }
        $started = microtime( true );
        $budget  = self::time_budget();

        // Split the cursor into the S3 continuation token + how many items
        // of that page are already done. '|' can't appear in base64-style
        // continuation tokens, so the split is unambiguous.
        $parts      = explode( '|', $after_token, 2 );
        $s3_token   = $parts[0];
        $skip_items = isset( $parts[1] ) ? max( 0, (int) $parts[1] ) : 0;

        $processed      = 0;
        $errors         = [];
        $url_pairs      = [];
        $done           = false;
        $stalled        = false;
        $cursor         = $after_token;
        $current_bucket   = ISXM_Settings::get( 'bucket' );
        $current_endpoint = ISXM_Settings::get( 'endpoint' );

        do {
            $batch = ISXM_Migrate::scan_source_batch( $s3_token );
            if ( is_wp_error( $batch ) ) {
                // The page listing itself failed (network/timeout/credentials) —
                // this is not "no more pages", so don't mark the run done.
                // Leave the cursor untouched so a resumed run retries this page.
                $errors[] = $batch->get_error_message();
                $stalled  = true;
                break;
            }

            $items         = $batch['items'];
            $total_items   = count( $items );
            self::prime_caches( array_keys( $items ) );
            $stopped_early = false;
            $idx           = 0;
            $items_done    = $skip_items;

            foreach ( $items as $id => $key_map ) {
                $idx++;
                if ( $idx <= $skip_items ) {
                    // Finished (and counted) by a previous request that was
                    // interrupted mid-page — don't redo or double-count it.
                    continue;
                }

                $n = count( $key_map );

                // Already offloaded to the current destination bucket — skip
                // the expensive re-download/re-upload. This is what makes
                // re-running Migrate (and re-scanning an interrupted page)
                // fast instead of redoing completed work.
                $info = ISXM_Offload::get_record( $id );
                // Bucket AND endpoint, like status_for(): source and
                // destination may share a bucket name (MinIO "media" → R2
                // "media"), and a name-only match counted every item as
                // already migrated while nothing was copied.
                // A record for any OTHER bucket (typically the very source
                // being migrated away from) is exactly what still needs work.
                $on_destination = is_array( $info ) && isset( $info['bucket'] ) && $info['bucket'] === $current_bucket
                    && ( $info['endpoint'] ?? '' ) === $current_endpoint;
                if ( $on_destination ) {
                    // The meta record can go stale when objects are deleted
                    // out-of-band (bucket console/CLI) — it would otherwise
                    // claim the file is on the destination forever while the
                    // bucket no longer has it, and Migrate would count the
                    // item as done without ever re-uploading it. Verify the
                    // PRIMARY file actually exists there (one cheap prefixed
                    // listing) before trusting the record; a record that
                    // can't be verified falls through to migrate_attachment()
                    // below and re-uploads every file of the attachment.
                    if ( $verify && ! ISXM_Sync::primary_exists_on_destination( $info ) ) {
                        $on_destination = false;
                    }
                }
                if ( $on_destination ) {
                    // Already offloaded — skip the expensive re-download/re-upload,
                    // but still re-check the URL rewrite every time: a
                    // source_public_base_url that was wrong when this file was
                    // first migrated (or a batch that died before its flush)
                    // means simply re-running Migrate should be able to catch
                    // up stale URLs on its own, without a separate repair tool.
                    // Cheap — no network I/O, just string matching against
                    // already-known offload meta. A no-op for anything whose
                    // URL is already correct (old pattern won't be found).
                    $pairs = ISXM_Offload::collect_url_pairs( $id, ISXM_Migrate::extra_old_dirs( $id ) );
                    if ( ! empty( $pairs ) ) {
                        $url_pairs = array_merge( $url_pairs, $pairs );
                        ISXM_DB_Rewriter::update_attachment_guid( $id, $pairs );
                    }
                    $processed  += $n;
                    $items_done  = $idx;
                    $this->progress_tick( $processed );
                    continue;
                }

                $result = ISXM_Migrate::migrate_attachment( $id, $key_map, true );
                if ( is_wp_error( $result ) ) {
                    $errors[] = sprintf( '#%d %s: %s', $id, wp_basename( (string) get_attached_file( $id ) ), $result->get_error_message() );
                } else {
                    $pairs     = ISXM_Offload::collect_url_pairs( $id, ISXM_Migrate::extra_old_dirs( $id ) );
                    $url_pairs = array_merge( $url_pairs, $pairs );
                    ISXM_DB_Rewriter::update_attachment_guid( $id, $pairs );
                }

                $processed  += $n;
                $items_done  = $idx;
                $this->progress_tick( $processed );

                if ( microtime( true ) - $started >= $budget ) {
                    $stopped_early = true;
                    break;
                }
            }

            $page_complete = ! $stopped_early || $items_done >= $total_items;

            if ( $page_complete ) {
                // Keys that resolved to no attachment (outside the prefix,
                // no matching _wp_attached_file) are still part of the
                // source-object-count denominator — count them exactly once,
                // when the page finishes.
                $scanned         = isset( $batch['scanned_keys'] ) ? (int) $batch['scanned_keys'] : 0;
                $page_item_keys  = 0;
                foreach ( $items as $key_map ) {
                    $page_item_keys += count( $key_map );
                }
                $processed += max( $scanned - $page_item_keys, 0 );
                $this->progress_tick( $processed );

                $s3_token   = $batch['next_token'];
                $skip_items = 0;
                $cursor     = $s3_token;
                $done       = $batch['done'];
            } else {
                // Interrupted mid-page: stay on this page, remember how far
                // we got, and let the next request pick up from there.
                $cursor = $s3_token . '|' . $items_done;
            }

            if ( $stopped_early ) {
                break;
            }
        } while ( ! $done && microtime( true ) - $started < $budget );

        if ( ! empty( $url_pairs ) ) {
            ISXM_DB_Rewriter::replace_urls_bulk( $url_pairs );
        }
        // Same contract as run_pending_batch(): local copies go only after the
        // rewrite has landed.
        ISXM_Offload::flush_local_deletions();

        return [
            'processed' => $processed,
            'last_id'   => $cursor,
            'done'      => $done,
            'stalled'   => $stalled,
            'errors'    => $errors,
        ];
    }

    /**
     * Process downloadable products/variations (WooCommerce) until the time
     * budget runs out or none remain. Same shape as run_offloaded_batch(),
     * but the ID source is products, not attachments.
     *
     * @param int $after_id Resume after this product/variation ID.
     * @return array{processed:int,last_id:int,done:bool,errors:string[]}
     */
    private function run_wc_downloads_batch( $after_id ) {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::MAX_REQUEST_SECONDS );
        }
        $started = microtime( true );
        $budget  = self::time_budget();

        $processed = 0;
        $last_id   = $after_id;
        $errors    = [];
        $done      = false;

        do {
            $pending = ISXM_WC_Downloads::get_pending_ids( self::MAX_BATCH, $last_id );
            if ( empty( $pending['ids'] ) ) {
                $done = $pending['done'];
                if ( $done ) {
                    break;
                }
                $last_id = $pending['last_id'];
                continue;
            }

            $stopped_early = false;
            foreach ( $pending['ids'] as $id ) {
                $result = ISXM_WC_Downloads::process_product( $id );
                if ( is_wp_error( $result ) ) {
                    $errors[] = sprintf( '#%d: %s', $id, $result->get_error_message() );
                }
                $processed++;
                $last_id = $id;
                $this->progress_tick( $processed );

                if ( microtime( true ) - $started >= $budget ) {
                    $stopped_early = true;
                    break;
                }
            }

            if ( $stopped_early ) {
                break;
            }

            $last_id = $pending['last_id'];
            $done    = $pending['done'];
        } while ( ! $done && microtime( true ) - $started < $budget );

        return [
            'processed' => $processed,
            'last_id'   => $last_id,
            'done'      => $done,
            'errors'    => $errors,
        ];
    }

    /**
     * Run the offload/retry job through its two phases:
     *
     *  - upload|<id> — upload files ONLY. The per-batch DB URL rewrite is
     *    deferred (run_pending_batch(..., $defer_rewrite = true)), so a
     *    100-item batch costs uploads plus a bounded pending scan instead of
     *    the full-table LIKE passes of the old per-batch rewrite. Deletions
     *    are flushed per batch only when delivery is on; otherwise they
     *    spill to the run's defer file.
     *  - rewrite|<table>:<id> — one broad-probe pass over posts/postmeta/
     *    options rewriting every local upload URL to its remote URL, then
     *    the deferred deletions finally land.
     *
     * persist_urls off skips the rewrite phase entirely (the runtime
     * filters handle delivery on their own).
     *
     * @param int|string   $cursor Job cursor.
     * @param callable     $process
     * @param callable|null $fetch_ids
     * @return array
     */
    private function batch_pending_phased( $cursor, callable $process, ?callable $fetch_ids = null ) {
        list( $phase, $rest ) = self::split_cursor( $cursor, 'upload' );

        if ( $phase === 'rewrite' ) {
            $result = $this->run_rewrite_batch( $rest );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            return self::batch_result( $result, [
                'cursor' => 'rewrite|' . $result['last_id'],
                'phase'  => $result['phase'],
            ] );
        }

        $result = $this->run_pending_batch( (int) $rest, $process, $fetch_ids, true );

        if ( ! empty( $result['done'] ) && ISXM_Offload::should_persist_urls() ) {
            // Uploads drained — the run is NOT done yet, it moves into the
            // final one-pass rewrite (done must read false here or the
            // runner would finish the job with local URLs still in the DB).
            return self::batch_result( $result, [
                'cursor' => 'rewrite|posts:0',
                'done'   => false,
                'phase'  => 'rewriting',
            ] );
        }

        return self::batch_result( $result, [
            'cursor' => 'upload|' . $result['last_id'],
        ] );
    }

    /**
     * One time-budgeted batch of "offload remaining media".
     *
     * Deliberately just the pending drain. An earlier version bolted a
     * second pass onto the end of every run that re-listed the bucket once
     * per already-offloaded attachment to catch objects deleted
     * out-of-band. It was wrong twice over: its item count was added to the
     * same counter while the denominator only covered the pending set (so
     * the run reported far past 100%), and it overwrote the pending scan's
     * cursor with its own — two different scans sharing one resume pointer,
     * which made "Resume" skip real work. Reconciling meta against the real
     * bucket is what the Sync tool does, with ONE bucket listing for the
     * whole library instead of one per attachment.
     *
     * @param int|string $cursor Attachment ID to resume after (upload|<id>
     *                           or rewrite|<table>:<id>).
     * @return array
     */
    /**
     * The Offload card's run, in order — each step only when selected:
     *   upload|  Media Library items not on the bucket yet
     *   sizes|   find offloaded items whose sizes never reached the bucket
     *   partial| Media Library items with sizes missing
     *   folders| server folders outside uploads, uploaded under their path
     *   rewrite| one pass moving Media Library URLs to the bucket
     *   frewrite| one pass moving server-folder links to the bucket
     *   fcleanup| remove confirmed server copies after the rewrite succeeds
     * Cursors from older versions (upload|, partial|, rewrite|) resume as is.
     */
    private function batch_offload( $cursor ) {
        list( $phase, $rest ) = self::split_cursor( $cursor, 'upload' );
        $media   = (bool) ISXM_Settings::get( 'offload_media_library' );
        $folders = (bool) ISXM_Settings::server_folders();
        $persist = ISXM_Offload::should_persist_urls();

        // Where the run goes once a step is finished.
        $after_media_uploads = function () use ( $folders, $media, $persist ) {
            if ( $folders ) return 'folders|0|';
            if ( $media && $persist ) return 'rewrite|posts:0';
            return '';
        };
        $after_folder_uploads = function () use ( $media, $folders, $persist ) {
            if ( $media && $persist ) return 'rewrite|posts:0';
            if ( $folders && $persist ) return 'frewrite|posts:0';
            return '';
        };
        $step = function ( array $result, $next ) {
            if ( $next === '' ) {
                $result['done'] = true;
                return $result;
            }
            $result['cursor'] = $next;
            $result['done']   = false;
            $result['phase']  = strpos( $next, 'rewrite|' ) !== false ? 'rewriting' : '';
            return $result;
        };

        if ( $phase === 'upload' && ! $media ) {
            $phase = 'folders'; $rest = '0|';
        }

        if ( $phase === 'folders' ) {
            $result = $this->batch_offload_folders( $rest, false );
            if ( is_wp_error( $result ) ) return $result;
            if ( empty( $result['done'] ) ) {
                $result['cursor'] = 'folders|' . $result['cursor'];
                return $result;
            }
            return $step( $result, $after_folder_uploads() );
        }

        if ( $phase === 'frewrite' ) {
            $result = $this->rewrite_server_links( $rest );
            if ( is_wp_error( $result ) || ! empty( $result['done'] ) ) return $result;
            $result['cursor'] = 'f' . $result['cursor'];
            return $result;
        }

        if ( $phase === 'fcleanup' ) {
            $result = self::cleanup_server_copies( $rest, 'offload' );
            if ( ! $result['done'] ) $result['cursor'] = 'f' . $result['cursor'];
            return $result;
        }

        if ( $phase === 'sizes' ) {
            $result = self::find_missing_sizes( (int) $rest );
            $result['cursor'] = $result['done'] ? 'partial|0' : 'sizes|' . $result['cursor'];
            $result['phase']  = $result['done'] ? '' : 'sizes';
            $result['done']   = false;
            return $result;
        }

        if ( $phase === 'partial' ) {
            $result = self::batch_result( $this->run_pending_batch( (int) $rest, $this->offload_one_callback(), [ __CLASS__, 'get_partial_ids' ], true ) );
            if ( empty( $result['done'] ) ) {
                $result['cursor'] = 'partial|' . $result['cursor'];
                return $result;
            }
            return $step( $result, $after_media_uploads() );
        }

        $result = $this->batch_pending_phased( $cursor, $this->offload_one_callback() );
        if ( is_wp_error( $result ) ) return $result;
        if ( $phase === 'upload' && ( ! empty( $result['done'] ) || strpos( (string) $result['cursor'], 'rewrite|' ) === 0 ) ) {
            // New uploads drained: find sizes that never reached the bucket,
            // then fill in missing sizes.
            $result = $step( $result, 'sizes|0' );
            $result['phase'] = 'sizes';
            return $result;
        }
        if ( $phase === 'rewrite' && ! empty( $result['done'] ) && $folders && $persist ) {
            return $step( $result, 'frewrite|posts:0' );
        }
        return $result;
    }

    /**
     * One time-budgeted window of the Offload run's "sizes" step: walk the
     * items already on the current destination and mark the sizes their
     * metadata names but their record lacks (ISXM_Offload::mark_missing_sizes),
     * so the partial| pass right after uploads them. Every item marked joins
     * the run's denominator; nothing is uploaded here.
     *
     * @param int $after_id Attachment ID to resume after.
     * @return array{processed:int,cursor:int,done:bool,errors:string[],total_delta:int}
     */
    private static function find_missing_sizes( $after_id ) {
        $deadline = microtime( true ) + self::time_budget();
        $marked   = 0;
        do {
            $page = self::get_offloaded_ids( self::PENDING_SCAN_WINDOW, $after_id );
            self::prime_caches( $page['ids'] );
            foreach ( $page['ids'] as $id ) {
                if ( ISXM_Offload::mark_missing_sizes( $id ) ) {
                    $marked++;
                }
            }
            $after_id = (int) $page['last_id'];
        } while ( ! $page['done'] && microtime( true ) < $deadline );

        return [ 'processed' => 0, 'cursor' => $after_id, 'done' => (bool) $page['done'], 'errors' => [], 'total_delta' => $marked ];
    }

    /**
     * One time-budgeted batch of "retry the attachments whose last offload
     * attempt failed". Same work as the Offload tool, different source set:
     * a failed item has no offload meta, so it's already in the pending set —
     * this just goes straight at it instead of rescanning the whole library
     * to find the handful that need another try. Shares the same two-phase
     * run (upload| → rewrite|) as the Offload tool.
     *
     * @param int|string $cursor Attachment ID to resume after.
     * @return array
     */
    private function batch_retry_failed( $cursor ) {
        return $this->batch_pending_phased( $cursor, $this->offload_one_callback(), [ __CLASS__, 'get_failed_ids' ] );
    }

    /**
     * Normalize what the run_*_batch() loops return into the shape
     * ISXM_Background expects.
     *
     * @param array $result  Loop result (processed/last_id/done/errors).
     * @param array $extra   Extra keys to merge (total_delta, phase...).
     * @return array
     */
    private static function batch_result( array $result, array $extra = [] ) {
        return array_merge( [
            'processed' => isset( $result['processed'] ) ? (int) $result['processed'] : 0,
            'cursor'    => isset( $result['last_id'] ) ? $result['last_id'] : 0,
            'done'      => ! empty( $result['done'] ),
            'errors'    => isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : [],
        ], $extra );
    }

    /**
     * Offload one attachment and hand back its URL pairs — the unit of work
     * shared by the Offload tool, the retry tool and the Media Library's
     * single-item action, so all three behave identically.
     *
     * @return callable fn( int $id ): array|WP_Error
     */
    private function offload_one_callback() {
        $offload = new ISXM_Offload();

        return function ( $id ) use ( $offload ) {
            // Sizes the metadata names but the record lacks (WP 7.1 sideloads
            // before 1.1.22) count as missing too, so Retry and Offload Now
            // fill them in instead of failing on the removed original.
            ISXM_Offload::mark_missing_sizes( $id );
            // Already on the bucket with sizes missing: upload only those —
            // a full re-offload would fail on an original that "Remove Local
            // Media" has already deleted.
            $res = ISXM_Offload::status_for( $id )['status'] === 'partial'
                ? ISXM_Offload::complete_missing_sizes( $id )
                : $offload->offload_attachment( $id, null, true );
            if ( is_wp_error( $res ) ) {
                return $res;
            }
            $pairs = ISXM_Offload::collect_url_pairs( $id );
            ISXM_DB_Rewriter::update_attachment_guid( $id, $pairs );
            return $pairs;
        };
    }

    /**
     * Offload a single attachment — the Media Library row action. Runs the
     * DB URL rewrite immediately (no batch to defer it to).
     */
    public function ajax_offload_single() {
        $this->guard();

        if ( ! ISXM_Settings::is_configured() ) {
            wp_send_json_error( [ 'message' => __( 'Storage is not fully configured — save the settings first', 'cargo' ) ] );
        }

        $id = isset( $_POST['attachment_id'] ) ? (int) $_POST['attachment_id'] : 0;
        if ( ! $id || get_post_type( $id ) !== 'attachment' ) {
            wp_send_json_error( [ 'message' => __( 'Media file not found', 'cargo' ) ] );
        }

        $pairs = call_user_func( $this->offload_one_callback(), $id );
        if ( is_wp_error( $pairs ) ) {
            wp_send_json_error( [ 'message' => $pairs->get_error_message() ] );
        }
        if ( ! empty( $pairs ) ) {
            ISXM_DB_Rewriter::replace_urls_bulk( $pairs );
        }
        // offload_one_callback() defers persist, so it also defers the local
        // delete — release it now that the rewrite has run.
        ISXM_Offload::flush_local_deletions();

        $status = ISXM_Offload::status_for( $id );
        wp_send_json_success( [
            'status'  => $status['status'],
            'message' => $status['status'] === 'partial'
                ? __( 'In the cloud, but not all sizes uploaded', 'cargo' )
                : __( 'In the cloud', 'cargo' ),
        ] );
    }

    /**
     * One time-budgeted batch of "download all files from bucket to server".
     *
     * @param int|string $cursor Attachment ID to resume after.
     * @return array
     */
    /**
     * One batch of "Delete server copies already in the bucket": for each
     * attachment on the current destination, delete the local copies of
     * its recorded files that are confirmed to exist in the bucket. Files
     * the bucket lacks are kept and reported; anything that is not one of
     * the record's files (other plugins' folders, orphans) is never touched.
     */
    private function batch_clean_local( $cursor ) {
        $result = $this->run_offloaded_batch( (int) $cursor, [ __CLASS__, 'clean_local_one' ] );
        return self::batch_result( $result );
    }

    /** The selection must be a real directory inside a configured offload folder. */
    private static function server_cleanup_folder( $input ) {
        $relative = ( new ISXM_File_Manager() )->normalize( $input );
        if ( is_wp_error( $relative ) || $relative === '' ) return '';
        $folder = $relative . '/';
        $root = trailingslashit( (string) realpath( ABSPATH ) );
        if ( self::server_folder_path( $folder ) !== $root . $folder ) return '';
        foreach ( ISXM_Settings::server_folders() as $selected ) {
            if ( strpos( $folder, $selected ) === 0 ) return $folder;
        }
        return '';
    }

    /** Capture the selected folder and the destination the administrator confirmed. */
    public static function server_cleanup_cursor( $input ) {
        $folder = self::server_cleanup_folder( $input );
        if ( $folder === '' ) {
            return new WP_Error( 'isxs_cleanup_folder', __( 'Choose a folder within the server folders configured for offload.', 'cargo' ) );
        }
        $settings = ISXM_Settings::all();
        return [
            'folder' => $folder, 'destination' => self::server_destination( $settings ),
            'base' => ISXM_Settings::public_base_url(), 'rewrite' => (bool) $settings['persist_urls'],
            'phase' => 'verifying', 'after' => '', 'position' => 'posts:0', 'files' => [], 'deleted' => 0, 'bytes' => 0,
        ];
    }

    /** Compare actual bytes so an unrelated object of the same size cannot approve a deletion. */
    private static function verify_server_copy( ISXM_Client $client, $relative ) {
        $local = ABSPATH . $relative;
        clearstatcache( true, $local );
        $size = @filesize( $local );
        $mtime = @filemtime( $local );
        if ( $size === false || $mtime === false ) return null;
        $before = $client->head_object( $relative );
        if ( is_wp_error( $before ) || empty( $before['exists'] ) || $before['size'] !== $size ) return null;
        $hash = @hash_file( 'sha256', $local );
        $temp = $hash !== false ? @tempnam( get_temp_dir(), 'isxs-check-' ) : false;
        if ( $temp === false ) return null;
        try {
            $download = $client->get_object_to_file( $relative, $temp );
            if ( is_wp_error( $download ) || @hash_file( 'sha256', $temp ) !== $hash ) return null;
        } finally {
            @unlink( $temp );
        }
        $after = $client->head_object( $relative );
        if ( is_wp_error( $after ) || empty( $after['exists'] ) || $after['size'] !== $size
            || $after['etag'] !== $before['etag'] || $after['modified'] !== $before['modified'] ) return null;
        return [ 'size' => $size, 'mtime' => $mtime, 'sha256' => $hash, 'etag' => $after['etag'] ];
    }

    private static function batch_clean_server_local( $cursor, $run_id ) {
        if ( ! is_array( $cursor ) || $run_id === '' || self::server_cleanup_folder( $cursor['folder'] ?? '' ) === '' ) {
            return new WP_Error( 'isxs_cleanup_folder', __( 'Choose a folder within the server folders configured for offload.', 'cargo' ) );
        }
        $settings = ISXM_Settings::all();
        if ( $cursor['destination'] !== self::server_destination( $settings ) || $cursor['base'] !== ISXM_Settings::public_base_url()
            || $cursor['rewrite'] !== (bool) $settings['persist_urls'] ) {
            return new WP_Error( 'isxs_cleanup_destination', __( 'The destination or URL settings changed. Cancel this job and start it again.', 'cargo' ) );
        }
        if ( $cursor['phase'] === 'rewriting' ) {
            $folders = [ $cursor['folder'] ];
            $map = static function ( $content ) use ( $cursor, $folders ) {
                return self::server_url_map( $content, $folders, $cursor['files'] );
            };
            $rewrite = self::server_rewrite_window( $cursor['position'], $map, self::server_link_probes( $folders ) );
            if ( is_wp_error( $rewrite ) ) return $rewrite;
            $cursor['position'] = $rewrite['position'];
            if ( $rewrite['done'] ) $cursor['phase'] = 'cleanup';
            return [ 'processed' => 0, 'cursor' => $cursor, 'done' => false, 'errors' => [], 'phase' => $cursor['phase'] ];
        }

        $deadline = microtime( true ) + self::time_budget();
        $client = self::server_client( $cursor['destination'] );
        $verifying = $cursor['phase'] === 'verifying';
        // Both phases walk keys in byte order, the order ListObjectsV2 uses:
        // one listing page (1,000 keys with size and ETag) answers for every
        // file up to its last key, instead of a HEAD (and, before 1.1.17, a
        // full download) per file.
        $mark  = $verifying ? 'after' : 'clean_after';
        $after = (string) ( $cursor[ $mark ] ?? '' );
        $paths = array_values( array_filter( $verifying ? self::server_folder_files( $cursor['folder'] ) : array_keys( $cursor['files'] ),
            function ( $p ) use ( $after ) { return strcmp( $p, $after ) > 0; } ) );
        usort( $paths, 'strcmp' );
        $fs = new ISXM_File_Manager();
        $skipped = [];
        $processed = 0;
        $list_after = $after;
        $i = 0;
        $out_of_time = function () use ( $deadline ) {
            return microtime( true ) >= $deadline || ISXM_Job::signal( 'clean_server_local' ) !== '';
        };
        while ( $i < count( $paths ) ) {
            if ( $out_of_time() ) {
                return [ 'processed' => $processed, 'cursor' => $cursor, 'done' => false, 'errors' => $skipped, 'phase' => $cursor['phase'] ];
            }
            $page = $client->list_objects_keys_page( '', 1000, $cursor['folder'], $list_after );
            if ( is_wp_error( $page ) ) return $page;
            // A full page covers keys up to its last one; a short page covers the rest.
            $last = $page['next_token'] !== '' && $page['keys'] ? end( $page['keys'] ) : null;
            for ( ; $i < count( $paths ) && ( $last === null || strcmp( $paths[ $i ], $last ) <= 0 ); $i++ ) {
                $relative = $paths[ $i ];
                if ( $out_of_time() ) {
                    return [ 'processed' => $processed, 'cursor' => $cursor, 'done' => false, 'errors' => $skipped, 'phase' => $cursor['phase'] ];
                }
                $local = ABSPATH . $relative;
                $resolved = $fs->resolve( $relative );
                $canonical = trailingslashit( (string) realpath( ABSPATH ) ) . $relative;
                $changeable = $resolved === $canonical && ! is_link( $local ) && $fs->changeable( $resolved ) === true;
                $head = isset( $page['sizes'][ $relative ] )
                    ? [ 'exists' => true, 'size' => (int) $page['sizes'][ $relative ], 'etag' => self::plain_etag( $page['etags'][ $relative ] ?? '' ) ]
                    : [ 'exists' => false ];
                $cursor[ $mark ] = $relative;
                if ( $verifying ) {
                    $processed++; // every file looked at moves the bar
                    $verified = $changeable ? self::verify_listed_copy( $client, $relative, $head ) : null;
                    if ( $verified ) {
                        $cursor['files'][ $relative ] = $verified;
                        continue;
                    }
                } else {
                    $verified = $cursor['files'][ $relative ];
                    unset( $cursor['files'][ $relative ] );
                    $record = self::cloud_only()[ $relative ] ?? [];
                    $already_deleted = ! file_exists( $local ) && ( $record['cleanup_run'] ?? '' ) === $run_id;
                    $etag = self::plain_etag( $verified['etag'] ?? '' );
                    $same_copy = $changeable && ( $etag !== ''
                        ? ! empty( $head['exists'] ) && $head['size'] === (int) $verified['size'] && $head['etag'] === $etag
                        : self::verify_server_copy( $client, $relative ) === $verified );
                    if ( $already_deleted || ( $same_copy && self::drop_local_copy( $relative, $client, $verified + $cursor['destination'] + [ 'cleanup_run' => $run_id ], $etag !== '' ? $head : null ) ) ) {
                        self::manifest_merge( [ $relative => $verified['mtime'] ] );
                        $cursor['deleted']++;
                        $cursor['bytes'] += $verified['size'];
                        continue;
                    }
                }
                $skipped[] = sprintf( __( 'Kept on the server because a matching bucket copy or a safe local path could not be confirmed: %s', 'cargo' ), $relative );
            }
            if ( $last === null ) break;
            $list_after = $last;
        }
        if ( $verifying ) {
            $done = ! $cursor['files'];
            if ( ! $done ) $cursor['phase'] = $cursor['rewrite'] ? 'rewriting' : 'cleanup';
        } else {
            $done = ! $cursor['files'];
        }
        return [ 'processed' => $processed, 'cursor' => $cursor, 'done' => $done, 'errors' => $skipped, 'phase' => $done ? '' : $cursor['phase'] ];
    }

    /** ETag without the quotes S3 puts around it. */
    private static function plain_etag( $etag ) {
        return trim( (string) $etag, "\" \t" );
    }

    /**
     * Verifying a server copy against its listing entry: same size, and
     * the ETag — the MD5 of the bytes for an object sent in one PUT, as
     * this plugin always sends them — equals the local file's MD5. Any
     * other ETag (multipart "…-N", encryption) falls back to downloading
     * the object and comparing bytes.
     *
     * @return array|null {size, mtime, etag} when the bucket holds these exact bytes.
     */
    private static function verify_listed_copy( ISXM_Client $client, $relative, array $head ) {
        $local = ABSPATH . $relative;
        clearstatcache( true, $local );
        $size  = @filesize( $local );
        $mtime = @filemtime( $local );
        if ( $size === false || $mtime === false || empty( $head['exists'] ) || $head['size'] !== $size ) return null;
        if ( ! preg_match( '/^[0-9a-f]{32}$/i', $head['etag'] ) ) return self::verify_server_copy( $client, $relative );
        return @md5_file( $local ) === strtolower( $head['etag'] ) ? [ 'size' => $size, 'mtime' => $mtime, 'etag' => strtolower( $head['etag'] ) ] : null;
    }

    /**
     * @return true|WP_Error
     */
    public static function clean_local_one( $id ) {
        if ( ISXM_Offload::is_protected_download( $id ) ) return true;
        $record = ISXM_Offload::get_record( $id );
        $local  = ISXM_Offload::local_path( $id );
        if ( ! is_array( $record ) || $local === '' ) return true;
        $dir   = trailingslashit( dirname( $local ) );
        $names = [];
        foreach ( (array) ( $record['files'] ?? [] ) as $name ) {
            $name = ISXM_Offload::safe_filename( $name );
            if ( $name !== '' && is_file( $dir . $name ) ) $names[] = $name;
        }
        if ( ! $names ) return true;

        // One listing of the record's folder; per-file checks only when the
        // folder is too broad to list.
        $listed = ISXM_Sync::list_record_folder( $record );
        $verified = []; $missing = [];
        foreach ( $names as $name ) {
            if ( $listed !== null ) {
                $there = isset( $listed[ $record['base_key'] . $name ] );
            } else {
                $probe = $record; $probe['files'] = [ $name ];
                $there = ISXM_Sync::primary_exists_on_destination( $probe );
            }
            if ( $there ) { $verified[] = $dir . $name; } else { $missing[] = $name; }
        }
        ISXM_Offload::delete_local_files( $verified );
        return $missing
            ? new WP_Error( 'isxs_not_in_bucket', sprintf( __( 'Kept on the server, not found in the bucket: %s', 'cargo' ), implode( ', ', $missing ) ) )
            : true;
    }

    private function batch_download( $cursor ) {
        $offload = new ISXM_Offload();

        $result = $this->run_offloaded_batch( (int) $cursor, function ( $id ) use ( $offload ) {
            return $offload->download_attachment( $id );
        } );

        return self::batch_result( $result );
    }

    /**
     * One time-budgeted batch of "remove all files from bucket".
     *
     * @param int|string $cursor Attachment ID to resume after.
     * @return array
     */
    private function batch_remove( $cursor ) {
        $offload = new ISXM_Offload();

        $removed = [];
        $result = $this->run_offloaded_batch( (int) $cursor, function ( $id ) use ( $offload, &$removed ) {
            // defer_persist: reverse URL pairs are returned and flushed as
            // one bulk DB rewrite per batch (guid already updated inside).
            $pairs = $offload->remove_remote_attachment( $id, true );
            if ( ! is_wp_error( $pairs ) ) {
                $removed[] = $id;
            }
            return $pairs;
        }, function () use ( &$removed ) {
            // Records go only after the batch's rewrite has landed.
            ISXM_Offload::finish_removal( $removed );
        } );

        return self::batch_result( $result );
    }

    /**
     * One time-budgeted batch of "migrate remaining media from the source
     * bucket", in two phases carried in the cursor:
     *
     *  count|<token>  — page through the source listing counting objects,
     *                   with no transfers, to establish a REAL denominator.
     *                   The old UI did this from JS in parallel with the
     *                   run, so a stop lost the count and the bar jumped
     *                   around; here it is part of the job and survives
     *                   pause/resume like everything else.
     *  run|<token>    — the actual pull-and-push, counted in OBJECT units
     *                   to match that denominator.
     *
     * @param int|string $cursor Job cursor.
     * @return array
     */
    private function batch_migrate( $cursor ) {
        list( $phase, $token ) = self::split_cursor( $cursor, 'count' );

        if ( $phase === 'count' && ! ISXM_Settings::get( 'source_media' ) ) {
            // Only the picked folders will be copied: count exactly those,
            // folder by folder, so the bar shows a fixed total (no "~").
            // Cursor: "count|<folder index>:<listing token>".
            $prefixes = ISXM_Settings::extra_prefixes();
            $at       = explode( ':', (string) $token, 2 );
            $index    = (int) $at[0];
            $delta    = 0;
            if ( $index < count( $prefixes ) ) {
                $counted = ISXM_Migrate::count_source_objects( [], $at[1] ?? '', $prefixes[ $index ] );
                if ( is_wp_error( $counted ) ) {
                    return $counted;
                }
                $delta = (int) $counted['total'];
                $next  = $counted['complete'] ? ( $index + 1 ) . ':' : $index . ':' . $counted['next_token'];
                $index = (int) explode( ':', $next, 2 )[0];
            }
            $complete = $index >= count( $prefixes );
            return [
                'processed'      => 0,
                'cursor'         => $complete ? 'run|' : 'count|' . ( $next ?? '' ),
                'done'           => false,
                'errors'         => [],
                'total_delta'    => $delta,
                'total_complete' => $complete,
                'phase'          => $complete ? '' : 'counting',
            ];
        }
        if ( $phase === 'count' ) {
            $counted = ISXM_Migrate::count_source_objects( [], $token );
            if ( is_wp_error( $counted ) ) {
                return $counted;
            }

            $complete = ! empty( $counted['complete'] );

            return [
                // Counting is not migrating: it must not move the item
                // counter, only the denominator it will be measured against.
                'processed'      => 0,
                'cursor'         => $complete ? 'run|' : 'count|' . $counted['next_token'],
                'done'           => false,
                'errors'         => [],
                'total_delta'    => (int) $counted['total'],
                'total_complete' => $complete,
                'phase'          => $complete ? '' : 'counting',
            ];
        }

        $job = ISXM_Job::get( 'migrate' );
        if ( $job && $job->state === ISXM_Job::STATE_RUNNING ) {
            return ISXM_Migrate_Queue::step( $job, self::time_budget() );
        }

        $result = $this->run_migrate_batch( $token, true );

        if ( ! empty( $result['stalled'] ) ) {
            // The source listing failed (network/credentials/timeout) —
            // report it as a run-level error so the job stops as RESUMABLE
            // on the same page instead of claiming it finished.
            $message = ! empty( $result['errors'] )
                ? $result['errors'][0]
                : __( 'Could not list files in the source bucket', 'cargo' );
            return new WP_Error( 'isxs_source_unreachable', $message );
        }

        return self::batch_result( $result, [
            'cursor' => 'run|' . $result['last_id'],
        ] );
    }

    /**
     * One time-budgeted batch of "verify and update WooCommerce downloadable
     * products" — marks offloaded download files private in the bucket and
     * fixes any stale stored URL.
     *
     * @param int|string $cursor Product/variation ID to resume after.
     * @return array
     */
    private function batch_wc_downloads( $cursor ) {
        $result = $this->run_wc_downloads_batch( (int) $cursor );
        return self::batch_result( $result );
    }

    /**
     * One window of the one-time ledger backfill: copy legacy
     * `_isxs_offload` postmeta into the ISXM_Items table.
     *
     * Pure database work with no network I/O, so the window can be far
     * larger than a transfer batch. Idempotent — put() upserts on
     * (source_type, source_id) — so an interrupted run just resumes.
     *
     * @param int|string $cursor Post ID to resume after.
     * @return array
     */
    private function batch_backfill( $cursor ) {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::MAX_REQUEST_SECONDS );
        }

        $started   = microtime( true );
        $budget    = self::time_budget();
        $after_id  = (int) $cursor;
        $processed = 0;
        $done      = false;

        do {
            $window     = ISXM_Items::backfill_window( self::BACKFILL_WINDOW, $after_id );
            $processed += $window['copied'] + $window['skipped'];
            $after_id   = $window['last_id'];
            $done       = $window['done'];
            $this->progress_tick( $processed );
            // The per-request record cache would otherwise grow by one entry
            // per row copied, for rows nothing is going to read back.
            ISXM_Items::flush_cache();
        } while ( ! $done && microtime( true ) - $started < $budget );

        if ( $done ) {
            // Only now may every count and scan switch to the table.
            ISXM_Items::mark_backfilled();
            self::flush_stats_cache();
            isxm_log_error( 'Items ledger backfill complete — counts and bulk scans now use the indexed table.' );
        }

        return [
            'processed' => $processed,
            'cursor'    => $after_id,
            'done'      => $done,
            'errors'    => [],
        ];
    }

    /**
     * Split a "phase|rest" cursor. A cursor with no phase marker (a fresh
     * run's 0, or a record written before phases existed) starts at
     * $default_phase with an empty remainder.
     *
     * The separator is '|' because S3 continuation tokens are base64-ish
     * and can never contain it.
     *
     * @param int|string $cursor
     * @param string     $default_phase
     * @return array{0:string,1:string} [ phase, remainder ]
     */
    private static function split_cursor( $cursor, $default_phase ) {
        $cursor = is_string( $cursor ) ? $cursor : (string) $cursor;
        if ( strpos( $cursor, '|' ) === false ) {
            return [ $default_phase, '' ];
        }
        $parts = explode( '|', $cursor, 2 );
        return [ $parts[0], isset( $parts[1] ) ? $parts[1] : '' ];
    }

    /* ---------------------------------------------------------------------
     * Diagnostics
     * ------------------------------------------------------------------ */

    /**
     * Diagnostic report text for the Support tab.
     */
    public static function diagnostic_text() {
        global $wp_version;

        $s     = ISXM_Settings::all();
        $stats = self::get_stats( true );

        $lines = [
            '=== CargoX Diagnostic ===',
            'Generated: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC',
            '',
            'Site URL: ' . site_url(),
            'WordPress: ' . $wp_version,
            'PHP: ' . PHP_VERSION,
            'Plugin: CargoX v' . ISXM_PLUGIN_VERSION,
            'OpenSSL: ' . ( function_exists( 'openssl_encrypt' ) ? 'available' : 'MISSING' ),
            '',
            '--- Settings ---',
            'Provider: ' . $s['provider'],
            'Endpoint: ' . ( $s['endpoint'] !== '' ? $s['endpoint'] : '(AWS default)' ),
            'Region: ' . $s['region'],
            'Bucket: ' . ( $s['bucket'] !== '' ? $s['bucket'] : '(not set)' ),
            'Access Key: ' . ( $s['access_key'] !== '' ? substr( $s['access_key'], 0, 4 ) . '••••' : '(not set)' ),
            'Secret Key: ' . ( $s['secret_key'] !== '' ? '(set, encrypted at rest)' : '(not set)' ),
            'Path-style: ' . ( $s['path_style'] ? 'yes' : 'no' ),
            'Public ACL on upload: ' . ( $s['send_public_acl'] ? 'yes' : 'no' ),
            'Offload enabled: ' . ( $s['offload_enabled'] ? 'yes' : 'no' ),
            'Remove local media: ' . ( $s['remove_local'] ? 'yes' : 'no' ),
            'Persist URLs to DB: ' . ( $s['persist_urls'] ? 'yes' : 'no' ),
            'Prefix: ' . ( $s['use_prefix'] ? $s['prefix'] : '(off)' ),
            'Year/Month in path: ' . ( $s['use_year_month'] ? 'yes' : 'no' ),
            'Object version in path: ' . ( $s['use_object_version'] ? 'yes' : 'no' ),
            'Delivery enabled: ' . ( $s['deliver_enabled'] ? 'yes' : 'no' ),
            'Force HTTPS: ' . ( $s['force_https'] ? 'yes' : 'no' ),
            'CDN domain: ' . ( $s['cdn_domain'] !== '' ? $s['cdn_domain'] : '(none)' ),
            'Public base URL: ' . ISXM_Settings::public_base_url(),
            '',
            '--- Media ---',
            sprintf(
                'Attachments: %d total, %d on bucket (%d%%), %d partial, %d failed',
                $stats['total'],
                $stats['in_bucket'],
                $stats['percent'],
                $stats['partial'],
                $stats['failed']
            ),
            '',
            '--- Background runs ---',
            // Whether the site can drive its own bulk runs is the single
            // most useful thing to know when someone reports "the tool
            // stops when I close the tab" — read from cache so generating
            // a diagnostic never costs an HTTP round trip.
            'Loopback: ' . ( get_transient( 'isxs_bg_loopback' ) === 'no' ? 'unavailable (browser-driven fallback)' : ( get_transient( 'isxs_bg_loopback' ) === 'yes' ? 'available' : '(not checked yet)' ) ),
            'Healthcheck cron: ' . ( wp_next_scheduled( ISXM_Background::CRON_HOOK ) ? gmdate( 'Y-m-d H:i:s', wp_next_scheduled( ISXM_Background::CRON_HOOK ) ) . ' UTC' : '(not scheduled)' ),
            'Runner lock: ' . ( ISXM_Background::runner_lock_held() ? 'held' : 'free' ),
            'Runner lease age: ' . ( ISXM_Background::runner_lock_age() === null ? '(none)' : ISXM_Background::runner_lock_age() . ' seconds' ),
            'Tracking ledger: ' . ( ISXM_Items::ready()
                ? 'active (indexed table)'
                : sprintf( 'not built — using postmeta path, %d legacy records to copy (wp isxm backfill)', ISXM_Items::count_legacy_records() ) ),
            'WP-Cron: ' . ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'DISABLED (DISABLE_WP_CRON)' : 'enabled' ),
        ];

        foreach ( ISXM_Job::all() as $tool => $job ) {
            $lines[] = sprintf(
                '  %s: %s %d/%s items, cursor %s, updated %s UTC%s',
                $tool,
                $job->state,
                $job->processed,
                $job->total > 0 ? (string) $job->total : '?',
                is_scalar( $job->cursor ) ? (string) $job->cursor : '(complex)',
                gmdate( 'Y-m-d H:i:s', (int) $job->updated ),
                $job->error_count > 0 ? sprintf( ', %d errors', $job->error_count ) : ''
            );
            if ( $job->activity ) {
                $lines[] = sprintf( '    stage=%s, attachment=%d, durable=%d, provisional=%d, restarts=%d, last progress=%s UTC, rewrite=%s',
                    $job->activity['stage'] ?? '', (int) ( $job->activity['attachment'] ?? 0 ),
                    $job->processed, $job->batch_progress, (int) ( $job->activity['restarts'] ?? 0 ),
                    gmdate( 'Y-m-d H:i:s', (int) ( $job->activity['last_progress'] ?? $job->updated ) ),
                    wp_json_encode( $job->migration['rewrite'] ?? [] ) );
                if ( ! empty( $job->migration['skipped']['count'] ) ) {
                    $lines[] = sprintf( '    source objects not matched to any attachment: %d (e.g. %s)', (int) $job->migration['skipped']['count'], implode( ', ', array_slice( $job->migration['skipped']['sample'], 0, 5 ) ) );
                }
                if ( ! empty( $job->activity['finalize'] ) ) {
                    $f = $job->activity['finalize'];
                    $lines[] = sprintf( '    finalize %s: %d/%d, about %d min left', $job->activity['stage'] ?? '', (int) $f['done'], (int) $f['total'], (int) ceil( (int) $f['eta'] / 60 ) );
                }
            }
            // Why the run stopped, and which items failed and why — the
            // card only ever showed a count.
            if ( (string) $job->message !== '' ) {
                $lines[] = '    stopped because: ' . $job->message;
            }
            if ( $job->errors ) {
                $lines[] = sprintf( '    last %d of %d item errors:', count( $job->errors ), $job->error_count );
                foreach ( $job->errors as $error ) {
                    $lines[] = '      ' . $error;
                }
            }
        }

        // Every attachment whose last offload attempt failed, newest first.
        global $wpdb;
        $failed = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id DESC LIMIT 30",
            ISXM_Offload::ERROR_META_KEY
        ) );
        $lines[] = '';
        $lines[] = '--- Failed items (newest 30) ---';
        if ( ! $failed ) {
            $lines[] = '(none)';
        }
        foreach ( (array) $failed as $row ) {
            $e = maybe_unserialize( $row->meta_value );
            if ( is_array( $e ) ) {
                $lines[] = sprintf( '#%d %s [%s] %s (tries %d, %s UTC)', $row->post_id, $e['file'] ?? '', $e['code'] ?? '', $e['message'] ?? '',
                    (int) ( $e['tries'] ?? 1 ), gmdate( 'Y-m-d H:i:s', (int) ( $e['time'] ?? 0 ) ) );
            }
        }
        if ( ! ISXM_Job::all() ) {
            $lines[] = '  (no runs recorded)';
        }

        if ( class_exists( 'ISXM_Media_Library' ) ) {
            $lines[] = '';
            $lines[] = 'User profile pictures in the Media Library: ' . ISXM_Media_Library::count_avatars();
        }

        $lines = array_merge( $lines, [
            '',
            '--- Recent Log ---',
        ] );

        $log = get_option( 'isxs_log', [] );
        if ( empty( $log ) || ! is_array( $log ) ) {
            $lines[] = '(empty) — isxm_log_error() writes here even with WP_DEBUG off';
        } else {
            foreach ( array_slice( $log, -60 ) as $entry ) {
                $count = ! empty( $entry['count'] ) && $entry['count'] > 1 ? sprintf( ' [x%d]', (int) $entry['count'] ) : '';
                $lines[] = sprintf( '%s%s %s', $entry['time'] ?? '?', $count, $entry['message'] ?? '' );
            }
        }

        $lines[] = '';
        $lines[] = '--- Active Plugins ---';

        foreach ( (array) get_option( 'active_plugins', [] ) as $plugin ) {
            $lines[] = $plugin;
        }

        return implode( "\n", $lines );
    }

    public function ajax_diagnostic() {
        $this->guard();
        wp_send_json_success( [ 'text' => self::diagnostic_text() ] );
    }
}
