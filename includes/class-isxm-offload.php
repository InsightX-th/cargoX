<?php
/**
 * Copyright (C) 2026 InsightX. GPLv3 or later. Original work by InsightX.
 *
 * ISXM_Offload — Core offload engine + URL rewriting for InsightX Storage.
 *
 * Uploads attachments (original + all sizes) to the configured bucket on
 * upload, deletes remote objects when the attachment is deleted, and
 * rewrites media URLs to the bucket/CDN when delivery is enabled.
 *
 * Attachment meta `_isxs_offload`:
 *   [
 *     'bucket'     => 'my-bucket',
 *     'base_key'   => 'wp-content/uploads/2026/07/08114412/',
 *     'version'    => '12345678',
 *     'files'      => [ 'example.jpg', 'example-300x200.jpg', ... ],
 *     'endpoint'   => 'minio.example.com',   // recorded so download/remove
 *     'region'     => 'us-east-1',           // always target the bucket
 *     'path_style' => true,                  // this file actually lives in,
 *     'origin'     => 'offload',             // not whatever is configured now
 *     'missing'    => [ 'example-150x150.jpg' ], // sizes that could NOT be
 *   ]                                        // uploaded (absent locally or
 *                                             // rejected) — the attachment is
 *                                             // on the bucket but INCOMPLETE
 *                                             // 'origin' is 'offload'|'migrate' — which
 *                                             // tool put it here; get_stats() only
 *                                             // counts 'offload' toward the
 *                                             // Overview ring (see class-isxm-tools.php)
 *
 * Attachment meta `_isxs_offload_error` (present only while the last attempt
 * failed; deleted the moment one succeeds):
 *   [ 'code' => 'isxs_upload_failed', 'message' => '…', 'file' => 'x.jpg',
 *     'time' => 1767225600, 'tries' => 2 ]
 *
 * @since 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class ISXM_Offload {

    const META_KEY = '_isxs_offload';

    /** Set by the Sync tool's cleanup on attachments whose LOCAL copy is
     *  ALSO gone (nothing left to re-upload from) — the Media Library shows
     *  a distinct "File missing everywhere" state for these instead of a plain
     *  pending that would just fail with "Original file not found". Cleared the
     *  moment a real offload succeeds. */
    const DATA_LOSS_META_KEY = '_isxs_data_loss';

    /** Records why the last offload attempt failed, so the failure is visible
     *  after the run ends (the tool UI only shows errors while it's running)
     *  and so "retry only what failed" can find these without a full scan. */
    const ERROR_META_KEY = '_isxs_offload_error';

    /** Keep stored failure messages short — this meta is read for every row
     *  on the Media Library screen. */
    const ERROR_MESSAGE_MAX = 500;

    /**
     * Auto-optimize (`optimize_images` setting): the stored original is
     * capped and recompressed on upload. The caps are picked from these
     * choices in Images & Files (anything else falls back to the default).
     */
    const OPTIMIZE_MAX_CHOICES     = [ 1000, 1200, 1600, 2048 ];
    const OPTIMIZE_MAX_DIMENSION   = 1600;
    /** WooCommerce product images (featured + gallery) are capped smaller. */
    const OPTIMIZE_PRODUCT_CHOICES = [ 400, 600, 800, 1000 ];
    const OPTIMIZE_PRODUCT_MAX     = 800;
    const OPTIMIZE_QUALITY         = 80;
    const OPTIMIZE_MIME_TYPES      = [ 'image/jpeg', 'image/png', 'image/webp' ];
    /** Attachment meta: the max dimension already applied, so a file is never recompressed twice at the same cap. */
    const OPTIMIZED_META_KEY       = '_isxs_optimized_max';

    /* ---------------------------------------------------------------------
     * Tracking record access
     *
     * Since 0.2.0 the record lives in the ISXM_Items table (indexed, so the
     * counts and scans stop being full-table LIKE scans) AND in the
     * original postmeta. Reads prefer the table once its backfill has
     * finished; writes always update both, so the postmeta stays a
     * complete, current copy for a downgrade or for third-party code that
     * reads `_isxs_offload` directly.
     * ------------------------------------------------------------------ */

    /**
     * One attachment's tracking record, or null when it isn't on a bucket.
     *
     * @param int $attachment_id
     * @return array|null
     */
    public static function get_record( $attachment_id ) {
        if ( ISXM_Items::ready() ) {
            $record = ISXM_Items::get( $attachment_id );
            if ( $record !== null ) {
                return $record;
            }
            // Fall through: an attachment offloaded by an older version
            // between the backfill finishing and this read is vanishingly
            // unlikely, but reading the postmeta costs nothing when the
            // table says "no row" and it can only ever add correctness.
        }

        $record = get_post_meta( $attachment_id, self::META_KEY, true );
        return is_array( $record ) ? $record : null;
    }

    /**
     * Whether a tracking record can actually be acted on.
     *
     * `base_key` may legitimately be the empty string: that is a
     * bucket-root object, which is exactly what an empty prefix plus a
     * content type nothing could classify produces. So the test is
     * isset(), not empty() — empty('') is true, and every guard that used
     * it treated a perfectly good root object as "never offloaded",
     * silently disabling delivery, the permanent URL rewrite and Sync for
     * those files.
     *
     * `files` still has to be a non-empty array: with no recorded
     * filenames there is nothing to serve, delete or verify.
     *
     * @param mixed $info The `_isxs_offload` meta array, or anything else.
     * @return bool
     */
    public static function has_record( $info ) {
        return is_array( $info )
            && isset( $info['base_key'] )
            && ! empty( $info['files'] )
            && is_array( $info['files'] );
    }

    /**
     * The directory part of an object key, ready to splice into a URL:
     * either '' for a bucket-root object or the segments with a trailing
     * slash.
     *
     * Built from non-empty segments only. explode( '/', '' ) yields [ '' ],
     * so joining the raw split emitted a leading empty segment and every
     * root-object URL came out with a doubled slash.
     *
     * @param array $info   The `_isxs_offload` meta array.
     * @param bool  $encode Whether to rawurlencode each segment.
     * @return string
     */
    public static function key_path( $info, $encode = true ) {
        $base     = ( is_array( $info ) && isset( $info['base_key'] ) ) ? (string) $info['base_key'] : '';
        $segments = array_filter( explode( '/', untrailingslashit( $base ) ), 'strlen' );
        if ( ! $segments ) {
            return '';
        }
        if ( $encode ) {
            $segments = array_map( 'rawurlencode', $segments );
        }
        return implode( '/', $segments ) . '/';
    }

    /**
     * Persist one attachment's tracking record to both stores.
     *
     * @param int   $attachment_id
     * @param array $record
     * @return bool Whether BOTH stores now hold this record.
     */
    public static function set_record( $attachment_id, array $record ) {
        update_post_meta( $attachment_id, self::META_KEY, $record );
        // update_post_meta() also returns false for an unchanged value, so
        // the read-back is the only reliable success signal.
        $saved = get_post_meta( $attachment_id, self::META_KEY, true ) === $record;
        return ISXM_Items::put( $attachment_id, $record ) && $saved;
    }

    /**
     * Forget one attachment's tracking record in both stores.
     *
     * @param int $attachment_id
     */
    public static function delete_record( $attachment_id ) {
        delete_post_meta( $attachment_id, self::META_KEY );
        ISXM_Items::delete( $attachment_id );
    }

    /**
     * Build a client pinned to the bucket/endpoint an attachment was
     * actually offloaded to, per its own tracking meta — not whatever the
     * destination settings currently say. Falls back to current settings
     * for the fields a record doesn't have (older records written before
     * `endpoint`/`region`/`path_style` were tracked), which reproduces the
     * previous behaviour for that case exactly.
     *
     * @param array $info The `_isxs_offload` meta array.
     * @return ISXM_Client
     */
    public static function client_for_info( array $info ) {
        $overrides = [];
        // Only pass along fields the record actually has — an empty/missing
        // key must NOT override live settings with '' (ISXM_Client's
        // wp_parse_args() treats a present-but-empty key as an explicit
        // choice, not "unset"), or older records predating this field would
        // silently lose their working endpoint instead of falling back.
        foreach ( [ 'endpoint', 'bucket', 'region', 'path_style' ] as $key ) {
            if ( isset( $info[ $key ] ) && $info[ $key ] !== '' ) {
                $overrides[ $key ] = $info[ $key ];
            }
        }
        return new ISXM_Client( $overrides );
    }

    /** @var array Per-request cache for content URL → attachment id lookups. */
    private static $url_post_cache = [];

    public function __construct() {
        // Ahead of offload_on_generate below: the sizes have to be gone from
        // the metadata before collect_filenames() reads it, or the files it
        // uploads and the files WordPress actually made disagree.
        add_filter( 'intermediate_image_sizes_advanced', [ $this, 'maybe_drop_image_sizes' ], 99, 1 );
        add_filter( 'big_image_size_threshold', [ $this, 'maybe_keep_original_size' ], 99, 1 );
        add_action( 'add_attachment', [ $this, 'maybe_optimize_new_attachment' ], 10, 1 );
        add_action( 'added_post_meta', [ $this, 'maybe_optimize_product_images' ], 10, 4 );
        add_action( 'updated_post_meta', [ $this, 'maybe_optimize_product_images' ], 10, 4 );

        add_filter( 'wp_generate_attachment_metadata', [ $this, 'offload_on_generate' ], 110, 3 );
        add_action( 'delete_attachment', [ $this, 'delete_remote_on_delete' ], 10, 1 );

        add_filter( 'wp_get_attachment_url', [ $this, 'rewrite_attachment_url' ], 99, 2 );
        add_filter( 'wp_get_attachment_image_src', [ $this, 'fix_image_src' ], 99, 2 );
        add_filter( 'wp_calculate_image_srcset_meta', [ $this, 'fix_srcset_meta' ], 99, 4 );
        add_filter( 'wp_calculate_image_srcset', [ $this, 'rewrite_srcset' ], 99, 5 );
        add_filter( 'the_content', [ $this, 'rewrite_content_urls' ], 99 );
    }

    /* ---------------------------------------------------------------------
     * Image size generation
     * ------------------------------------------------------------------ */

    /**
     * Filter: intermediate_image_sizes_advanced.
     *
     * With `disable_thumbnails` on, hand WordPress an empty size list so an
     * upload produces exactly one file — the original — and therefore one
     * object on the bucket instead of a dozen. Every registered size goes,
     * core's and WooCommerce's and the theme's alike: a partial list would
     * just be the Media settings screen again, and the point here is one
     * file per upload.
     *
     * Only new uploads are affected — sizes already generated stay on disk
     * and in the attachment metadata, so nothing that is already published
     * changes.
     *
     * @param array $sizes Size definitions keyed by name.
     * @return array
     */
    public function maybe_drop_image_sizes( $sizes ) {
        if ( ! ISXM_Settings::get( 'disable_thumbnails' ) ) {
            return $sizes;
        }
        return [];
    }

    /**
     * Filter: big_image_size_threshold.
     *
     * Dropping the intermediate sizes is not enough on its own: above the
     * threshold (2560px by default) WordPress resizes the upload and makes
     * the `-scaled` copy the attached file, so a "one file" upload still
     * arrives on the bucket as a downsized derivative and the original is
     * only reachable through `original_image`. Returning false keeps the
     * file that was uploaded as the file that is stored.
     *
     * @param int $threshold Width/height in pixels, or false to disable.
     * @return int|false
     */
    public function maybe_keep_original_size( $threshold ) {
        if ( ! ISXM_Settings::get( 'disable_thumbnails' ) ) {
            return $threshold;
        }
        return false;
    }

    /**
     * Action: add_attachment.
     *
     * Fires once the attachment exists (so its parent is known) and before
     * wp_generate_attachment_metadata() runs (so width/height/filesize, and
     * the offload, see the optimized file). An image uploaded from a product's
     * edit screen (Product image / gallery) has the product as parent and
     * gets the product cap here, in one pass; the marker then lets "Set
     * product image" skip it instead of recompressing it a second time.
     * Only with the `optimize_images` setting on.
     *
     * @param int $attachment_id
     */
    public function maybe_optimize_new_attachment( $attachment_id ) {
        if ( ! ISXM_Settings::get( 'optimize_images' ) || ! wp_attachment_is_image( $attachment_id ) ) {
            return;
        }
        $path = get_attached_file( $attachment_id );
        if ( ! $path || ! is_file( $path ) ) {
            return;
        }
        $parent  = (int) wp_get_post_parent_id( $attachment_id );
        $product = $parent && in_array( get_post_type( $parent ), [ 'product', 'product_variation' ], true );
        $max     = $product ? self::optimize_product_max() : self::optimize_max();
        self::optimize_image_file( $path, $max );
        update_post_meta( $attachment_id, self::OPTIMIZED_META_KEY, (string) $max );
    }

    /** Longest side for ordinary uploads, from the settings (validated against the choices). */
    public static function optimize_max() {
        return self::pick( (int) ISXM_Settings::get( 'optimize_max_dimension' ), self::OPTIMIZE_MAX_CHOICES, self::OPTIMIZE_MAX_DIMENSION );
    }

    /** Longest side for product images, from the settings. */
    public static function optimize_product_max() {
        return self::pick( (int) ISXM_Settings::get( 'optimize_product_max' ), self::OPTIMIZE_PRODUCT_CHOICES, self::OPTIMIZE_PRODUCT_MAX );
    }

    /** $value when it is one of $choices, else $default. */
    public static function pick( $value, array $choices, $default ) {
        return in_array( (int) $value, $choices, true ) ? (int) $value : $default;
    }

    /**
     * Actions: added_post_meta / updated_post_meta.
     *
     * An image becomes a product image when it is set as a product's
     * featured image or added to its gallery, whether it was uploaded from
     * the product screen or picked from the library, so that is where the
     * smaller product cap is applied.
     */
    public function maybe_optimize_product_images( $meta_id, $post_id, $meta_key, $meta_value ) {
        if ( ! in_array( $meta_key, [ '_thumbnail_id', '_product_image_gallery' ], true )
            || ! in_array( get_post_type( $post_id ), [ 'product', 'product_variation' ], true )
            || ! ISXM_Settings::get( 'optimize_images' ) ) {
            return;
        }
        foreach ( wp_parse_id_list( $meta_value ) as $attachment_id ) {
            self::optimize_attachment( $attachment_id, self::optimize_product_max() );
        }
    }

    /**
     * "Re-optimize existing images" button: one time-boxed step over the
     * image attachments after $after_id (ID order), applying the current
     * settings. optimize_attachment() skips what already matches, so a
     * second run or a stopped-and-restarted run costs only the reads.
     *
     * @param int $after_id Last attachment ID handled by the previous step.
     * @param int $budget   Seconds per step.
     * @return array{after:int,processed:int,replaced:int,done:bool}
     */
    public static function reoptimize_step( $after_id, $budget = 5 ) {
        global $wpdb;
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg','image/png','image/webp') AND ID > %d ORDER BY ID ASC LIMIT 100",
            (int) $after_id
        ) ) );
        $out = self::reoptimize_ids( $ids, self::product_image_ids( $ids ), $budget );
        $out['after'] = $out['after'] ?: (int) $after_id;
        $out['done']  = $out['processed'] === count( $ids ) && count( $ids ) < 100;
        return $out;
    }

    /** Image attachments the step will walk (for the progress total). */
    public static function reoptimize_total() {
        global $wpdb;
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg','image/png','image/webp')" );
    }

    /**
     * Of $ids, those used as a product's featured or gallery image.
     *
     * @param int[] $ids
     * @return array<int,true>
     */
    public static function product_image_ids( array $ids ) {
        global $wpdb;
        if ( ! $ids ) {
            return [];
        }
        $in   = implode( ',', array_map( 'intval', $ids ) );
        $used = [];
        $rows = (array) $wpdb->get_col(
            "SELECT pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE p.post_type IN ('product','product_variation')
               AND ( ( pm.meta_key = '_thumbnail_id' AND pm.meta_value IN ($in) ) OR pm.meta_key = '_product_image_gallery' )"
        );
        // ponytail: reads every gallery value per step; fine for thousands of products, index a lookup table if it ever is not.
        foreach ( $rows as $value ) {
            foreach ( wp_parse_id_list( $value ) as $id ) {
                $used[ $id ] = true;
            }
        }
        return array_intersect_key( $used, array_flip( $ids ) );
    }

    /**
     * Optimize $ids in order until $budget seconds pass (always at least one).
     *
     * @param int[]           $ids
     * @param array<int,true> $product_ids
     * @return array{after:int,processed:int,replaced:int}
     */
    public static function reoptimize_ids( array $ids, array $product_ids, $budget = 5 ) {
        $start = microtime( true );
        $out   = [ 'after' => 0, 'processed' => 0, 'replaced' => 0 ];
        foreach ( $ids as $id ) {
            if ( $out['processed'] && microtime( true ) - $start >= $budget ) {
                break;
            }
            $max = isset( $product_ids[ $id ] ) ? self::optimize_product_max() : self::optimize_max();
            if ( self::optimize_attachment( $id, $max ) ) {
                $out['replaced']++;
            }
            $out['after'] = (int) $id;
            $out['processed']++;
        }
        return $out;
    }

    /**
     * Optimize an existing attachment's file to $max and refresh its
     * metadata (width/height/filesize; re-runs the offload when enabled).
     * Skipped when a cap at least as small was already applied, so a smaller
     * cap re-optimizes but the same cap never recompresses a file twice.
     *
     * @return bool True when the file was replaced.
     */
    public static function optimize_attachment( $attachment_id, $max = self::OPTIMIZE_MAX_DIMENSION ) {
        // (int) of "600" and of the 1.1.8–1.1.10 "600:200" format alike.
        $done_max = (int) get_post_meta( $attachment_id, self::OPTIMIZED_META_KEY, true );
        if ( $done_max && $done_max <= $max ) {
            return false;
        }
        $path = get_attached_file( $attachment_id );
        if ( ! $path || ! wp_attachment_is_image( $attachment_id ) ) {
            return false;
        }
        $replaced = self::optimize_image_file( $path, $max );
        update_post_meta( $attachment_id, self::OPTIMIZED_META_KEY, (string) $max );
        if ( $replaced ) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $path ) );
        }
        return $replaced;
    }

    /**
     * Downscale to $max and recompress at OPTIMIZE_QUALITY, in place, same
     * format. The original is kept unless the result is downscaled or
     * actually smaller.
     *
     * @param string $path Absolute file path.
     * @param int    $max  Longest side in pixels.
     * @return bool True when the file was replaced.
     */
    public static function optimize_image_file( $path, $max = self::OPTIMIZE_MAX_DIMENSION ) {
        $type = wp_check_filetype( $path );
        if ( ! is_file( $path ) || ! in_array( $type['type'], self::OPTIMIZE_MIME_TYPES, true ) ) {
            return false;
        }

        // WordPress keeps a lossless WebP lossless whatever quality is asked
        // for (WP_Image_Editor_GD::set_quality forces IMG_WEBP_LOSSLESS from
        // the source file), so it would never shrink: work from a lossy
        // quality-100 copy instead.
        $source = self::lossy_source( $path, $type['type'] );
        if ( $source === '' ) {
            return false;
        }
        try {
            return self::optimize_from( $source, $path, $type, $max );
        } finally {
            if ( $source !== $path ) {
                wp_delete_file( $source );
            }
        }
    }

    /** optimize_image_file() body: encode $source into $path's place. */
    private static function optimize_from( $source, $path, array $type, $max ) {
        $editor = wp_get_image_editor( $source );
        if ( is_wp_error( $editor ) ) {
            return false;
        }

        $size = $editor->get_size();
        $resize = max( (int) $size['width'], (int) $size['height'] ) > $max;
        if ( $resize ) {
            $resized = $editor->resize( $max, $max, false );
            if ( is_wp_error( $resized ) ) {
                return false;
            }
            $size = $editor->get_size();
        }
        $editor->set_quality( self::OPTIMIZE_QUALITY );
        $saved = $editor->save( $path . '.cargo-tmp.' . $type['ext'], $type['type'] );
        if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_file( $saved['path'] ) ) {
            return false;
        }
        clearstatcache();

        // Never replace a good file with a bad one: the written image must
        // read back at the dimensions the editor reported (1px tolerance for
        // rounding), whatever the editor or its delegate libraries did.
        $written = @getimagesize( $saved['path'] );
        if ( ! $written || abs( (int) $written[0] - (int) $size['width'] ) > 1 || abs( (int) $written[1] - (int) $size['height'] ) > 1 ) {
            wp_delete_file( $saved['path'] );
            return false;
        }

        // A downscale always wins (correct dimensions matter more than bytes).
        if ( ! $resize && filesize( $saved['path'] ) >= filesize( $path ) ) {
            wp_delete_file( $saved['path'] );
            return false;
        }
        return rename( $saved['path'], $path );
    }

    /**
     * $path itself, or for a lossless WebP a lossy quality-100 copy next to
     * it ('' when that copy cannot be made, e.g. no GD WebP support).
     */
    private static function lossy_source( $path, $mime ) {
        if ( $mime !== 'image/webp' || ! function_exists( 'wp_get_webp_info' ) ) {
            return $path;
        }
        $info = wp_get_webp_info( $path );
        if ( empty( $info['type'] ) || $info['type'] !== 'lossless' ) {
            return $path;
        }
        $img = function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $path ) : false;
        if ( ! $img ) {
            return '';
        }
        imagepalettetotruecolor( $img );
        imagealphablending( $img, false );
        imagesavealpha( $img, true );
        $copy = $path . '.cargo-lossy.webp';
        $ok   = imagewebp( $img, $copy, 100 );
        imagedestroy( $img );
        return $ok && is_file( $copy ) ? $copy : '';
    }

    /* ---------------------------------------------------------------------
     * Offload
     * ------------------------------------------------------------------ */

    /**
     * Hook: offload right after WordPress generates attachment metadata.
     */
    public function offload_on_generate( $metadata, $attachment_id, $context = 'update' ) {
        if ( ISXM_Settings::get( 'offload_enabled' ) && ISXM_Settings::is_configured() ) {
            // A brand-new upload cannot be referenced anywhere yet, so the
            // permanent rewrite only needs its guid — not three full-table
            // LIKE scans per file. Regenerating an existing one ('update')
            // keeps the full rewrite.
            self::$new_upload = $context === 'create' ? (int) $attachment_id : 0;
            try {
                $result = self::upload_sideloaded_sizes( $attachment_id, $metadata );
                if ( $result === null ) {
                    $result = $this->offload_attachment( $attachment_id, $metadata );
                }
            } finally {
                self::$new_upload = 0;
            }
            if ( is_wp_error( $result ) && $result->get_error_code() !== 'isxs_protected_download' ) {
                isxm_log_error( 'Offload failed for #' . $attachment_id . ': ' . $result->get_error_message() );
            }
        }
        return $metadata;
    }

    /**
     * List in `missing` every file the attachment metadata names that the
     * record neither holds nor already lists as missing, so the Offload
     * run's missing-sizes pass (complete_missing_sizes) picks it up.
     *
     * Catches records written before 1.1.22, when sizes sideloaded by
     * WordPress 7.1's client-side media processing never reached the
     * bucket and never made it into the record either — status said
     * "offloaded", so no tool would ever look at them.
     *
     * @param int $attachment_id
     * @return bool Whether the record gained missing sizes.
     */
    public static function mark_missing_sizes( $attachment_id ) {
        $state = self::status_for( $attachment_id );
        if ( ! in_array( $state['status'], [ 'offloaded', 'partial' ], true ) || ! self::has_record( $state['info'] ) ) {
            return false;
        }
        $record  = $state['info'];
        $file    = self::local_path( $attachment_id );
        $primary = wp_basename( $file );
        // The original never goes in `missing` (run_offload fails the whole
        // item instead). 1.1.23 put it there for records whose original is
        // not on the bucket — lost files no size can be built from, which
        // then failed on every run. Undo that; Sync reports them as stale.
        if ( $file !== '' && in_array( $primary, $record['missing'] ?? [], true ) ) {
            unset( $record['missing'] );
            self::set_record( $attachment_id, $record );
            return false;
        }
        // Without the original on the bucket this is not a few missing sizes
        // but a stale record — nothing to build them from.
        $meta = wp_get_attachment_metadata( $attachment_id );
        if ( $file === '' || ! is_array( $meta ) || ! in_array( $primary, $record['files'], true ) ) {
            return false;
        }
        $new = array_diff( self::collect_filenames( $file, $meta ), $record['files'], $record['missing'] ?? [] );
        if ( ! $new ) {
            return false;
        }
        $record['missing'] = array_values( array_merge( $record['missing'] ?? [], $new ) );
        return self::set_record( $attachment_id, $record );
    }

    /**
     * Sizes that arrive after the original is already on the bucket.
     *
     * With client-side media processing (WordPress 7.1+) the editor uploads
     * the original alone (generate_sub_sizes=false) — which is offloaded and,
     * with "Remove Local Media", deleted from the server right away — then
     * sideloads the sizes the browser made and calls /finalize, which fires
     * wp_generate_attachment_metadata again. A full re-offload then fails on
     * the missing original (isxs_local_removed) and every size stays local,
     * off the record, so delivery 404s on them. Upload just those sizes into
     * the record's folder instead.
     *
     * @param int   $attachment_id
     * @param array $metadata Metadata about to be saved (not yet in the DB).
     * @return true|WP_Error|null Null when this case does not apply.
     */
    public static function upload_sideloaded_sizes( $attachment_id, $metadata ) {
        $state = self::status_for( $attachment_id );
        if ( ! in_array( $state['status'], [ 'offloaded', 'partial' ], true ) || self::local_file_exists( $attachment_id ) ) {
            return null;
        }
        $record = $state['info'];
        $file   = self::local_path( $attachment_id );
        $new    = array_diff( self::collect_filenames( $file, is_array( $metadata ) ? $metadata : [] ), $record['files'], [ wp_basename( $file ) ] );
        if ( ! $new ) {
            return true;
        }
        if ( ! self::lock_attachment( $attachment_id ) ) {
            return new WP_Error( 'isxs_busy', __( 'Another process is uploading this item right now — it will be picked up again later', 'cargo' ) );
        }
        try {
            $record['missing'] = array_values( array_unique( array_merge( $record['missing'] ?? [], $new ) ) );
            if ( ! self::set_record( $attachment_id, $record ) ) {
                return new WP_Error( 'isxs_record_write', __( 'Could not save the upload record to the database; local files were kept', 'cargo' ) );
            }
            return self::complete_missing_sizes( $attachment_id, false );
        } finally {
            delete_option( 'isxs_lock_' . (int) $attachment_id );
        }
    }

    /**
     * Offload one attachment (original + sizes) to the bucket.
     *
     * @param int        $attachment_id Attachment post ID.
     * @param array|null $metadata      Attachment metadata (loaded if null).
     * @param bool       $defer_persist Skip the per-attachment DB URL rewrite —
     *                                  bulk callers collect the pairs of a whole
     *                                  batch (collect_url_pairs) and run one
     *                                  ISXM_DB_Rewriter::replace_urls_bulk() instead.
     * @param string     $origin        Which tool caused this offload — 'offload'
     *                                  (default: standalone Offload tool, auto-offload
     *                                  on upload, WP-CLI) or 'migrate' (ISXM_Migrate).
     *                                  Recorded in the meta so get_stats() can count
     *                                  only 'offload'-origin files toward the Overview
     *                                  ring, without changing which files the Offload/
     *                                  Remove tools themselves treat as pending.
     * @return true|WP_Error
     */
    public function offload_attachment( $attachment_id, $metadata = null, $defer_persist = false, $origin = 'offload', array $migration_paths = [], $stage_dir = '' ) {
        if ( self::is_protected_download( $attachment_id ) ) {
            // Not a failure — a deliberate skip, so no error record.
            self::clear_error( $attachment_id );
            return new WP_Error( 'isxs_protected_download', __( 'Protected download (WooCommerce / Easy Digital Downloads) — kept on the server so it is never publicly readable in the bucket', 'cargo' ) );
        }

        // An upload's own offload and a background run can reach the same
        // attachment at once; each would pick its own object version and the
        // first one's Remove Local could delete files the other still reads.
        if ( ! self::lock_attachment( $attachment_id ) ) {
            return new WP_Error( 'isxs_busy', __( 'Another process is uploading this item right now — it will be picked up again later', 'cargo' ) );
        }
        try {
            $result = $this->run_offload( $attachment_id, $metadata, $defer_persist, $origin, $migration_paths, $stage_dir );
        } finally {
            delete_option( 'isxs_lock_' . (int) $attachment_id );
        }

        if ( is_wp_error( $result ) ) {
            self::record_error( $attachment_id, $result );
        } else {
            self::clear_error( $attachment_id );
        }

        return $result;
    }

    /**
     * Give a duplicate attachment the record of a twin that points at the
     * same file and is already on the current destination.
     *
     * @param int $attachment_id
     * @return bool Whether a record was adopted.
     */
    public static function adopt_shared_record( $attachment_id ) {
        global $wpdb;
        $path = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
        if ( $path === '' ) {
            return false;
        }
        $twins = $wpdb->get_col( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d ORDER BY post_id",
            $path,
            $attachment_id
        ) );
        $s = ISXM_Settings::all();
        foreach ( (array) $twins as $twin ) {
            $info = self::get_record( (int) $twin );
            if ( self::has_record( $info ) && ( $info['bucket'] ?? '' ) === $s['bucket'] && ( $info['endpoint'] ?? '' ) === $s['endpoint'] ) {
                return self::set_record( $attachment_id, $info );
            }
        }
        return false;
    }

    /**
     * The object keys of a record that no OTHER attachment still uses —
     * duplicates share objects, and deleting one must not break the other.
     *
     * @param int   $attachment_id
     * @param array $info Tracking record.
     * @return string[]
     */
    public static function unshared_keys( $attachment_id, array $info ) {
        $shared = ISXM_Items::files_shared( (string) $info['bucket'], (string) ( $info['endpoint'] ?? '' ), (string) $info['base_key'], (int) $attachment_id );
        $keys   = [];
        foreach ( $info['files'] as $filename ) {
            if ( ! in_array( $filename, $shared, true ) ) {
                $keys[] = $info['base_key'] . $filename;
            }
        }
        return $keys;
    }

    /** Forget memoized URL lookups (long CLI runs). */
    public static function flush_url_cache() {
        self::$url_post_cache = [];
    }

    /**
     * Object key folder and version for one attachment's files. Shared by
     * run_offload() and the migration prefetch, which uploads ahead of the
     * offload and must land on exactly the same keys.
     *
     * @param int        $attachment_id
     * @param string     $relative  Uploads-relative path of the primary file.
     * @param array|null $existing  Current tracking record (its version is reused).
     * @param string     $stage_dir Migration staging dir ('' for a normal offload):
     *                              seeds a deterministic version so a retried
     *                              migration reuses the objects it already sent.
     * @return array{base_key:string,version:string}
     */
    public static function destination_key( $attachment_id, $relative, $existing, $stage_dir = '' ) {
        $settings = ISXM_Settings::all();
        $base_key = ISXM_Settings::key_prefix();
        // Content-type folder sits between the site prefix and year/month:
        // the prefix namespaces the whole site, while grouping by product/
        // post has to stay OUTSIDE year/month or one product's files scatter
        // across every month it was ever edited in. Empty when the feature is
        // off or nothing matched — then the key is exactly what it was before.
        $type_segment = ISXM_Settings::type_folder_segment( $attachment_id );
        if ( $type_segment !== '' ) {
            $base_key .= trailingslashit( $type_segment );
        }
        // Once a file is filed under its own content folder, year/month and
        // version are just noise in the middle of the path — the point of the
        // content folder is a short, readable key. They still apply to
        // anything the content rules could NOT classify ($type_segment ===
        // ''), where they remain the only thing keeping same-named files in
        // different months apart.
        $flatten = ( $type_segment !== '' );
        if ( $settings['use_year_month'] && ! $flatten ) {
            // From the normalised relative path, not the raw meta: a stale
            // absolute path used to turn the whole server path into object
            // keys (".../home/oldsite/public_html/wp-content/uploads/2017/08/").
            $subdir = dirname( $relative );
            if ( $subdir !== '.' && $subdir !== '' ) {
                $base_key .= trailingslashit( $subdir );
            }
        }
        if ( $settings['use_object_version'] && ! $flatten ) {
            if ( is_array( $existing ) && ! empty( $existing['version'] ) ) {
                $version = $existing['version'];
            } else {
                $version = $stage_dir !== '' ? (string) ( 10000000 + ( hexdec( substr( hash( 'sha256', $stage_dir ), 0, 7 ) ) % 90000000 ) ) : (string) wp_rand( 10000000, 99999999 );
            }
            $base_key .= $version . '/';
        } else {
            $version = '';
        }

        return [ 'base_key' => $base_key, 'version' => $version, 'flat' => $flatten ];
    }

    /** Attachment ID being offloaded from its own first upload, else 0. */
    private static $new_upload = 0;

    /** Lease that expires, so a fatal mid-upload never wedges an item. */
    const LOCK_TTL = 600;

    /**
     * Per-attachment mutex. add_option() is an INSERT on the unique
     * option_name, so exactly one caller wins it.
     *
     * @param int $attachment_id
     * @return bool
     */
    private static function lock_attachment( $attachment_id ) {
        $key = 'isxs_lock_' . (int) $attachment_id;
        if ( add_option( $key, time(), '', false ) ) {
            return true;
        }
        wp_cache_delete( $key, 'options' );
        if ( time() - (int) get_option( $key ) < self::LOCK_TTL ) {
            return false;
        }
        // ponytail: stale-lease takeover is not atomic; two takers within the same second both win. Rare enough after a 10-minute expiry.
        update_option( $key, time(), false );
        return true;
    }

    /**
     * The actual offload. Every failure path returns a WP_Error, which
     * offload_attachment() turns into the `_isxs_offload_error` record —
     * keeping the bookkeeping in exactly one place.
     *
     * @return true|WP_Error
     */
    private function run_offload( $attachment_id, $metadata, $defer_persist, $origin, array $migration_paths = [], $stage_dir = '' ) {
        if ( ! ISXM_Settings::is_configured() ) {
            return new WP_Error( 'isxs_not_configured', __( 'Storage is not fully configured', 'cargo' ) );
        }

        // Resolved against the CURRENT uploads dir, so an absolute path left
        // in `_wp_attached_file` by a migration from another host still
        // finds the file — see relative_local_path().
        $relative = self::relative_local_path( $attachment_id );
        if ( $relative === null ) {
            // Not the same thing as a missing file: there is no usable path
            // to look for one at, and the fix is repairing the meta.
            return new WP_Error( 'isxs_bad_meta', __( 'Attachment file data (_wp_attached_file) is corrupted — repair the meta before offloading', 'cargo' ) );
        }

        $file = self::local_path( $attachment_id );
        if ( $file !== '' && isset( $migration_paths[ wp_basename( $file ) ] ) ) $file = $migration_paths[ wp_basename( $file ) ];
        if ( $file === '' || ! file_exists( $file ) ) {
            // A duplicate attachment (same _wp_attached_file as another one)
            // whose twin is already on this destination: the objects are
            // there, it only needs to know — uploading is neither possible
            // (the shared local file is gone) nor needed.
            if ( ! $migration_paths && self::adopt_shared_record( $attachment_id ) ) {
                return true;
            }
            // With "Remove Local Media" on, a file already living in some
            // bucket legitimately has no local copy — say so, because the fix
            // (download it back first) is different from a genuinely lost file.
            if ( self::get_record( $attachment_id ) !== null ) {
                return new WP_Error(
                    'isxs_local_removed',
                    __( 'The file was deleted from the server (it is still in the original bucket) — run "Download files back from the bucket" first, then offload again', 'cargo' )
                );
            }
            return new WP_Error( 'isxs_missing_local', __( 'Original file not found on the server', 'cargo' ) );
        }

        if ( $metadata === null ) {
            $metadata = wp_get_attachment_metadata( $attachment_id );
        }

        $settings  = ISXM_Settings::all();
        $local_dir = trailingslashit( dirname( $file ) );
        $filenames = self::collect_filenames( $file, $metadata );

        // Reuse the existing object version on re-offload so URLs stay stable.
        $existing = self::get_record( $attachment_id );

        $destination = self::destination_key( $attachment_id, $relative, $existing, $migration_paths ? $stage_dir : '' );
        $base_key    = $destination['base_key'];
        $version     = $destination['version'];

        // A content-type folder drops year/month and the version, so the key
        // comes from things an uploader controls (a draft's title, a referer).
        // Never PUT over an object another attachment already owns: give this
        // one its own sub-folder instead. A re-offload keeps the sub-folder it
        // already has, so its URLs stay put. (Year/month keys mirror the local
        // folder, where WordPress already keeps names unique.)
        if ( ! empty( $destination['flat'] ) ) {
            $own = $base_key . (int) $attachment_id . '/';
            if ( is_array( $existing ) && ( $existing['base_key'] ?? '' ) === $own ) {
                $base_key = $own;
            } elseif ( ! is_array( $existing ) || ( $existing['base_key'] ?? '' ) !== $base_key ) {
                $taken = ISXM_Items::files_shared( (string) $settings['bucket'], (string) $settings['endpoint'], $base_key, (int) $attachment_id );
                if ( array_intersect( (array) $filenames, $taken ) ) {
                    $base_key = $own;
                }
            }
        }

        $client   = new ISXM_Client();
        $uploaded = [];
        $missing  = [];
        $prior = $origin === 'migrate' && is_array( $existing ) && ( $existing['bucket'] ?? '' ) === $settings['bucket'] && ( $existing['endpoint'] ?? '' ) === $settings['endpoint'] ? ( $existing['files'] ?? [] ) : [];
        $parallel = [];
        if ( $migration_paths ) {
            $prior = array_values( array_filter( $prior, function ( $name ) use ( $existing, $migration_paths ) {
                if ( isset( $migration_paths[ $name ] ) ) return false;
                $probe = $existing; $probe['files'] = [ $name ];
                return ISXM_Sync::primary_exists_on_destination( $probe );
            } ) );
            foreach ( $migration_paths as $name => $path ) {
                $type = wp_check_filetype( $name );
                $parallel[ $name ] = [ 'key' => $base_key . $name, 'path' => $path, 'mime' => $type['type'] ?: 'application/octet-stream', 'acl' => ! empty( $settings['send_public_acl'] ) ];
            }
            $parallel = $client->transfer_many( 'PUT', $parallel, null, $stage_dir );
            foreach ( $parallel as $outcome ) if ( is_wp_error( $outcome ) ) return $outcome;
            $filenames = array_values( array_unique( array_merge( $filenames, array_keys( $migration_paths ) ) ) );
        }

        // The original file is the one that matters: without it the
        // attachment simply isn't on the bucket, so a failure there fails the
        // whole item. A generated size failing is worth recording but must
        // not throw away the sizes that DID upload — that used to leave the
        // attachment with no meta at all, so every retry started from zero.
        $primary = wp_basename( $file );

        // Every size after the original goes up in parallel once the
        // original itself has succeeded (it must still fail the whole item).
        $sizes = [];
        if ( ! $migration_paths ) {
            foreach ( $filenames as $filename ) {
                if ( $filename !== $primary && file_exists( $local_dir . $filename ) ) {
                    $type = wp_check_filetype( $filename );
                    $sizes[ $filename ] = [ 'key' => $base_key . $filename, 'path' => $local_dir . $filename, 'mime' => $type['type'] ?: 'application/octet-stream', 'acl' => ! empty( $settings['send_public_acl'] ) ];
                }
            }
        }

        foreach ( $filenames as $filename ) {
            if ( $sizes && $filename !== $primary ) {
                $parallel = $client->transfer_many( 'PUT', $sizes, null, '', '' );
                $sizes    = [];
            }
            $path = $migration_paths[ $filename ] ?? ( $local_dir . $filename );
            if ( ! file_exists( $path ) ) {
                if ( in_array( $filename, $prior, true ) ) { $uploaded[] = $filename; continue; }
                if ( $filename === $primary ) {
                    return new WP_Error( 'isxs_missing_local', __( 'Original file not found on the server', 'cargo' ) );
                }
                $missing[] = $filename;
                continue;
            }
            $filetype = wp_check_filetype( $filename );
            $mime     = $filetype['type'] ? $filetype['type'] : 'application/octet-stream';

            $result = $parallel[ $filename ] ?? $client->put_object( $base_key . $filename, $path, $mime, ! empty( $settings['send_public_acl'] ) );
            if ( is_wp_error( $result ) ) {
                if ( $filename === $primary ) {
                    return new WP_Error( 'isxs_upload_failed', sprintf( __( 'Upload of %s failed: %s', 'cargo' ), $filename, $result->get_error_message() ) );
                }
                isxm_log_error( sprintf( 'Offload #%d: size %s failed — %s', $attachment_id, $filename, $result->get_error_message() ) );
                $missing[] = $filename;
                continue;
            }
            $uploaded[] = $filename;
        }

        if ( empty( $uploaded ) ) {
            return new WP_Error( 'isxs_nothing_uploaded', __( 'No files to upload', 'cargo' ) );
        }

        $uploaded = array_values( array_unique( array_merge( $uploaded, $prior ) ) );
        $missing = array_values( array_diff( $missing, $uploaded ) );
        $record = [
            'bucket'     => $settings['bucket'],
            'base_key'   => $base_key,
            'version'    => $version,
            'files'      => $uploaded,
            // Appended after the original 4 keys on purpose — get_stats()
            // LIKE-matches the serialized meta assuming 'bucket' is the
            // first key (class-isxm-tools.php); inserting before it would
            // silently break that.
            'endpoint'   => $settings['endpoint'],
            'region'     => $settings['region'],
            'path_style' => $settings['path_style'],
            'origin'     => $origin,
        ];
        if ( ! empty( $missing ) ) {
            // Same reason as above: appended last, never inserted.
            $record['missing'] = $missing;
        }
        // Nothing local may be deleted, and no URL rewritten, for an upload
        // the database does not remember.
        if ( ! self::set_record( $attachment_id, $record ) ) {
            return new WP_Error( 'isxs_record_write', __( 'Could not save the upload record to the database; local files were kept', 'cargo' ) );
        }
        // A real upload succeeded — whatever "file missing both places"
        // flag the Sync tool may have left is now wrong.
        delete_post_meta( $attachment_id, self::DATA_LOSS_META_KEY );

        // Rewrite any local upload URLs already hard-coded into the DB
        // (post_content, postmeta, options, guid) to the new remote URL —
        // the runtime rewrite filters (rewrite_attachment_url/srcset/content)
        // stay active as a fallback for anything this pass doesn't reach.
        // No-op when the permanent rewrite is switched off (persist_urls).
        if ( ! $defer_persist && self::$new_upload === (int) $attachment_id ) {
            ISXM_DB_Rewriter::update_attachment_guid( $attachment_id, self::collect_url_pairs( $attachment_id ) );
        } elseif ( ! $defer_persist ) {
            self::persist_permanent_urls( $attachment_id );
        }

        // Order matters here and is deliberately safe: the permanent DB URL
        // rewrite above (persist_permanent_urls, unless deferred) runs
        // BEFORE any local file is deleted, so a crash between the two
        // leaves the local copies on disk — the worst case is wasted disk,
        // never DB URLs pointing at files that no longer exist. (The
        // reverse order is exactly the failure mode "Remove Local Media"
        // must avoid, which is why bulk runs queue deletions until their
        // batch rewrite has actually landed; see queue_local_deletion().)
        //
        // With the permanent rewrite OFF, the database never gets the remote
        // URLs — so local files may only be removed when the runtime
        // delivery filters will still rewrite them at render time
        // (deliver_enabled). With both off, deleting local copies would
        // leave DB URLs pointing at files that no longer exist, so the
        // files are kept instead (the toggle simply has no effect).
        $urls_stay_resolvable = $settings['persist_urls'] || $settings['deliver_enabled'];
        if ( $settings['remove_local'] && $urls_stay_resolvable ) {
            $paths = [];
            foreach ( $uploaded as $filename ) {
                $paths[] = $local_dir . $filename;
            }
            if ( $defer_persist ) {
                // Bulk callers flush the DB URL rewrite once at the end of the
                // batch, so deleting here would leave a window where the local
                // file is gone but the database still points at it — and if
                // the request dies in that window (504, fatal), the images
                // stay broken for good unless delivery rewriting happens to be
                // switched on. Queue instead; the caller deletes only after
                // the rewrite has actually landed.
                self::queue_local_deletion( $paths );
            } else {
                self::delete_local_files( $paths );
            }
        }

        return true;
    }

    /**
     * Upload just the sizes a partial record lists as `missing`, into the
     * record's own folder. The original is already on the bucket and may
     * well be gone locally ("Remove Local Media"), so re-running the whole
     * offload would only fail on it — while the never-uploaded sizes sit
     * untouched in uploads/.
     *
     * @param int  $attachment_id Attachment post ID.
     * @param bool $defer_persist Queue local deletions for the caller's batch rewrite.
     * @return true|WP_Error True when at least one missing size went up.
     */
    public static function complete_missing_sizes( $attachment_id, $defer_persist = true ) {
        $state  = self::status_for( $attachment_id );
        $record = $state['info'];
        if ( $state['status'] !== 'partial' ) {
            return new WP_Error( 'isxs_not_partial', __( 'This item has no missing sizes on the current bucket', 'cargo' ) );
        }

        $settings  = ISXM_Settings::all();
        $local_dir = trailingslashit( dirname( self::local_path( $attachment_id ) ) );
        $client    = self::client_for_info( $record );
        $uploaded  = []; $absent = []; $failed = [];
        foreach ( $record['missing'] as $name ) {
            $path = $local_dir . $name;
            if ( ! is_file( $path ) ) { $absent[] = $name; continue; }
            $type   = wp_check_filetype( $name );
            $result = $client->put_object( $record['base_key'] . $name, $path, $type['type'] ?: 'application/octet-stream', ! empty( $settings['send_public_acl'] ) );
            if ( is_wp_error( $result ) ) {
                $failed[] = $name . ' (' . $result->get_error_message() . ')';
                continue;
            }
            $uploaded[] = $name;
        }

        // Sizes WordPress lists but never wrote to disk (sizes registered
        // later, items migrated without them): build them from the original.
        $built = [ 'uploaded' => [], 'failed' => [] ];
        if ( $absent ) {
            $built    = self::generate_sizes( $attachment_id, $record, $absent, $client, ! empty( $settings['send_public_acl'] ) );
            $uploaded = array_merge( $uploaded, $built['uploaded'] );
        }

        if ( ! $uploaded ) {
            // Say where we looked, so the folder can be checked by hand, and
            // why the sizes could not be rebuilt either.
            $parts = [];
            if ( $absent ) {
                $parts[] = sprintf( __( 'Not found in %1$s: %2$s', 'cargo' ), self::display_dir( $local_dir ), implode( ', ', $absent ) )
                    . ( $built['failed'] ? ' — ' . implode( '; ', array_unique( $built['failed'] ) ) : '' );
            }
            if ( $failed ) {
                $parts[] = sprintf( __( 'Could not upload the missing sizes: %s', 'cargo' ), implode( ', ', $failed ) );
            }
            return new WP_Error( 'isxs_missing_sizes_unavailable', implode( ' ', $parts ) );
        }

        $record['files']   = array_values( array_unique( array_merge( $record['files'] ?? [], $uploaded ) ) );
        $record['missing'] = array_values( array_diff( $record['missing'], $uploaded ) );
        if ( ! $record['missing'] ) unset( $record['missing'] );
        if ( ! self::set_record( $attachment_id, $record ) ) {
            return new WP_Error( 'isxs_record_write', __( 'Could not save the upload record to the database; local files were kept', 'cargo' ) );
        }
        delete_post_meta( $attachment_id, self::ERROR_META_KEY );

        // Same rule as run_offload(): only delete what stays resolvable.
        if ( $settings['remove_local'] && ( $settings['persist_urls'] || $settings['deliver_enabled'] ) ) {
            $paths = array_map( function ( $name ) use ( $local_dir ) { return $local_dir . $name; }, $uploaded );
            if ( $defer_persist ) {
                self::queue_local_deletion( $paths );
            } else {
                self::delete_local_files( $paths );
            }
        }
        return true;
    }

    /**
     * Build sizes listed in the attachment metadata from the original and
     * upload them into the record's folder. The original is the local copy,
     * or — when "Remove Local Media" already took it — a temporary download
     * from the bucket. Nothing generated is kept on the server.
     *
     * @param string[] $names Missing size filenames with no local file.
     * @return array{uploaded:string[],failed:string[]}
     */
    private static function generate_sizes( $attachment_id, array $record, array $names, ISXM_Client $client, $acl ) {
        $out  = [ 'uploaded' => [], 'failed' => [] ];
        // A reason shared by every size (no editor, no original) is said once.
        $fail = function ( $reason ) use ( &$out ) {
            $out['failed'][] = sprintf( __( 'could not be created: %s', 'cargo' ), $reason );
            return $out;
        };
        if ( ! function_exists( 'wp_get_image_editor' ) || ! wp_attachment_is_image( $attachment_id ) ) {
            return $fail( __( 'not an image, or no image editor on this server', 'cargo' ) );
        }

        $meta    = wp_get_attachment_metadata( $attachment_id );
        $by_file = [];
        foreach ( (array) ( $meta['sizes'] ?? [] ) as $size_name => $size ) {
            if ( ! empty( $size['file'] ) ) $by_file[ $size['file'] ] = [ 'name' => $size_name ] + $size;
        }

        $original = self::local_path( $attachment_id );
        $temp     = '';
        if ( $original === '' || ! is_file( $original ) ) {
            $primary = wp_basename( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );
            $ext     = pathinfo( $primary, PATHINFO_EXTENSION );
            $base    = tempnam( get_temp_dir(), 'isxs-orig-' );
            if ( $base === false ) return $fail( __( 'could not create a temporary file', 'cargo' ) );
            @unlink( $base );
            $temp = $base . ( $ext !== '' ? '.' . $ext : '' ); // image editors read the type from the extension
            $got  = $client->get_object_to_file( $record['base_key'] . $primary, $temp );
            if ( is_wp_error( $got ) ) {
                @unlink( $temp );
                return $fail( sprintf( __( 'the original could not be downloaded from the bucket (%s)', 'cargo' ), $got->get_error_message() ) );
            }
            $original = $temp;
        }

        $subsizes = function_exists( 'wp_get_registered_image_subsizes' ) ? wp_get_registered_image_subsizes() : [];
        $orig_dim = @getimagesize( $original );
        $work_dir = trailingslashit( get_temp_dir() );
        foreach ( $names as $name ) {
            if ( ! isset( $by_file[ $name ] ) ) {
                $out['failed'][] = sprintf( __( 'Could not create size %1$s: %2$s', 'cargo' ), $name, __( 'it is not in the image data', 'cargo' ) );
                continue;
            }
            $size = $by_file[ $name ];
            $w = (int) $size['width']; $h = (int) $size['height'];
            $crop = $subsizes[ $size['name'] ]['crop'] ?? (
                // Unregistered size: crop when it doesn't keep the original's shape.
                $orig_dim && $h > 0 && abs( $orig_dim[0] / max( 1, $orig_dim[1] ) - $w / $h ) > 0.01
            );
            $editor = wp_get_image_editor( $original );
            $saved  = is_wp_error( $editor ) ? $editor : $editor->resize( $w, $h, $crop );
            $saved  = is_wp_error( $saved ) ? $saved : $editor->save( $work_dir . $name );
            if ( is_wp_error( $saved ) ) {
                $out['failed'][] = sprintf( __( 'Could not create size %1$s: %2$s', 'cargo' ), $name, $saved->get_error_message() );
                continue;
            }
            $type = wp_check_filetype( $name );
            $put  = $client->put_object( $record['base_key'] . $name, $saved['path'], $type['type'] ?: 'application/octet-stream', $acl );
            @unlink( $saved['path'] );
            if ( is_wp_error( $put ) ) {
                $out['failed'][] = $name . ' (' . $put->get_error_message() . ')';
                continue;
            }
            $out['uploaded'][] = $name;
        }
        if ( $temp !== '' ) @unlink( $temp );
        return $out;
    }

    /** "wp-content/uploads/2021/05/" — a local folder as shown in messages (no absolute path). */
    private static function display_dir( $dir ) {
        $root = wp_normalize_path( ABSPATH );
        $dir  = wp_normalize_path( $dir );
        return strpos( $dir, $root ) === 0 ? substr( $dir, strlen( $root ) ) : wp_basename( untrailingslashit( $dir ) ) . '/';
    }

    /* ---------------------------------------------------------------------
     * Deferred local-file deletion ("Remove Local Media" during bulk runs)
     * ------------------------------------------------------------------ */

    /** @var string[] Local files to delete once the batch's DB rewrite lands. */
    private static $pending_deletions = [];

    /**
     * Hold local files back until the batch's URL rewrite has been written.
     *
     * @param string[] $paths Absolute local paths.
     */
    private static function queue_local_deletion( array $paths ) {
        foreach ( $paths as $path ) {
            self::$pending_deletions[] = $path;
        }
    }

    /**
     * The local files queued so far this request. Bulk callers that must
     * hold deletions until a later phase (the one-pass DB rewrite at the
     * end of an offload run) spill these somewhere durable instead of
     * letting the per-request queue die with the request — see
     * ISXM_Tools::spill_local_deletions().
     *
     * @return string[] Absolute local paths.
     */
    public static function pending_deletions() {
        return self::$pending_deletions;
    }

    /**
     * Drop the per-request deletion queue without deleting anything —
     * called by a caller that has just spilled the paths elsewhere.
     *
     * @return void
     */
    public static function clear_pending_deletions() {
        self::$pending_deletions = [];
    }

    /**
     * Delete every local file queued during this batch. Call AFTER
     * ISXM_DB_Rewriter::replace_urls_bulk() — never before.
     *
     * A batch that dies before reaching this simply leaves the local copies
     * in place. That wastes disk until the tool is run again, which is the
     * right way to fail: the alternative (deleting first) loses the file
     * while the database still points at it.
     *
     * @return int Files deleted.
     */
    public static function flush_local_deletions() {
        $paths                   = array_unique( self::$pending_deletions );
        self::$pending_deletions = [];

        return self::delete_local_files( $paths );
    }

    /**
     * @param string[] $paths Absolute local paths.
     * @return int Files deleted.
     */
    public static function delete_local_files( array $paths ) {
        $deleted = 0;
        // Last gate before any unlink: only delete files that resolve
        // INSIDE the uploads directory. collect_filenames()/safe_filename()
        // already refuse traversal names, but this is the final chance for
        // a name that somehow slipped through — it must not be able to
        // take out an arbitrary file (e.g. wp-config.php) via "Remove
        // Local Media".
        $uploads = wp_get_upload_dir();
        $base    = wp_normalize_path( trailingslashit( $uploads['basedir'] ) );
        // Resolve the uploads dir through symlinks too, so a site whose
        // uploads path goes through one (e.g. /var/www → /private/var/www)
        // still matches the realpath() of its own files — otherwise the
        // containment check below would silently skip EVERY deletion.
        $real_base = realpath( $base );
        if ( $real_base !== false ) {
            $base = wp_normalize_path( trailingslashit( $real_base ) );
        }
        foreach ( $paths as $path ) {
            $real = realpath( (string) $path );
            // realpath() returns false for a missing file, which also keeps
            // the previous "only count existing files" behaviour.
            if ( $real === false || strpos( wp_normalize_path( $real ), $base ) !== 0 ) {
                continue;
            }
            wp_delete_file( $real );
            $deleted++;
        }
        return $deleted;
    }

    /* ---------------------------------------------------------------------
     * Failure bookkeeping
     * ------------------------------------------------------------------ */

    /**
     * Remember why an attachment could not be offloaded. `tries` accumulates
     * across attempts so a file that keeps failing is distinguishable from
     * one that just hit a blip.
     *
     * @param int      $attachment_id Attachment post ID.
     * @param WP_Error $error         The failure.
     */
    public static function record_error( $attachment_id, $error ) {
        $previous = get_post_meta( $attachment_id, self::ERROR_META_KEY, true );
        $tries    = is_array( $previous ) && isset( $previous['tries'] ) ? (int) $previous['tries'] : 0;

        update_post_meta( $attachment_id, self::ERROR_META_KEY, [
            'code'    => $error->get_error_code(),
            'message' => mb_substr( $error->get_error_message(), 0, self::ERROR_MESSAGE_MAX ),
            'file'    => wp_basename( (string) get_attached_file( $attachment_id ) ),
            'time'    => time(),
            'tries'   => $tries + 1,
        ] );
    }

    /**
     * Drop the failure record — the attachment made it to the bucket.
     */
    public static function clear_error( $attachment_id ) {
        delete_post_meta( $attachment_id, self::ERROR_META_KEY );
    }

    /**
     * Offload status of one attachment, for the Media Library column.
     *
     * @param int        $attachment_id Attachment post ID.
     * @param array|null $info          Pre-fetched `_isxs_offload` meta (avoids a lookup).
     * @param array|null $error         Pre-fetched `_isxs_offload_error` meta.
     * @return array{status:string,info:array|null,error:array|null}
     *         status: offloaded|partial|failed|other_bucket|pending
     */
    public static function status_for( $attachment_id, $info = null, $error = null ) {
        if ( $info === null ) {
            $info = self::get_record( $attachment_id );
        }
        if ( $error === null ) {
            $error = get_post_meta( $attachment_id, self::ERROR_META_KEY, true );
        }
        $info  = is_array( $info ) ? $info : null;
        $error = is_array( $error ) ? $error : null;

        // Destination-aware, exactly like ISXM_Tools::get_pending_ids() —
        // a record pointing at a bucket/endpoint that isn't configured
        // anymore is not "on the cloud" as far as this site is concerned.
        $on_current = $info
            && isset( $info['bucket'] ) && $info['bucket'] === ISXM_Settings::get( 'bucket' )
            && ( $info['endpoint'] ?? '' ) === ISXM_Settings::get( 'endpoint' );

        if ( $on_current ) {
            $status = empty( $info['missing'] ) ? 'offloaded' : 'partial';
        } elseif ( $error ) {
            $status = 'failed';
        } elseif ( $info ) {
            $status = 'other_bucket';
        } else {
            $status = 'pending';
        }

        return [ 'status' => $status, 'info' => $info, 'error' => $error ];
    }

    /**
     * Download an offloaded attachment's files back to the server.
     *
     * @param int $attachment_id Attachment post ID.
     * @return true|WP_Error
     */
    public function download_attachment( $attachment_id ) {
        $info = self::get_record( $attachment_id );
        if ( ! is_array( $info ) || empty( $info['files'] ) ) {
            return new WP_Error( 'isxs_not_offloaded', __( 'This item has not been offloaded', 'cargo' ) );
        }

        // Same normalisation as run_offload(): downloading back to a stale
        // absolute path from another server would either fail outright or
        // (worse) recreate that directory tree under the web root.
        $file = self::local_path( $attachment_id );
        if ( $file === '' ) {
            return new WP_Error( 'isxs_no_path', __( 'Unknown destination file location', 'cargo' ) );
        }
        $local_dir = trailingslashit( dirname( $file ) );
        wp_mkdir_p( $local_dir );

        $client  = self::client_for_info( $info );
        $missing = [];
        $wanted  = [];
        foreach ( $info['files'] as $filename ) {
            // Stored meta is the one place a traversal name could have
            // been persisted without going through collect_filenames() —
            // validate before it becomes a write target, and refuse the
            // whole attachment rather than silently skip the file (a
            // skipped file would later look "downloaded" to Remove).
            $filename = self::safe_filename( $filename );
            if ( $filename === '' ) {
                return new WP_Error( 'isxs_unsafe_filename', __( 'Invalid file name in the attachment data — check the meta', 'cargo' ) );
            }
            if ( ! file_exists( $local_dir . $filename ) ) {
                $wanted[ $filename ] = [ 'key' => $info['base_key'] . $filename, 'path' => $local_dir . $filename ];
            }
        }
        // Streamed to disk (never held in memory) through a temp file that is
        // only renamed into place once complete, several files at a time.
        foreach ( $client->transfer_many( 'GET', $wanted, null, '', '' ) as $filename => $fetched ) {
            if ( ! is_wp_error( $fetched ) ) {
                continue;
            }
            // "Already gone from the bucket" (404) is not a reason to stop:
            // remove_remote_attachment() proceeds on isxs_download_missing,
            // so every other size must be home first. Any OTHER failure
            // (auth, network, truncation) must never be read as "missing",
            // or Remove would delete objects that were never restored.
            if ( $fetched->get_error_code() === 'isxs_http_404' ) {
                $missing[] = $filename;
                continue;
            }
            return new WP_Error( 'isxs_download_failed', sprintf( __( 'Download of %s failed: %s', 'cargo' ), $filename, $fetched->get_error_message() ) );
        }

        if ( $missing ) {
            // Real failures (auth/network) returned above; only objects that
            // no longer exist remain, which remove_remote_attachment() treats
            // as safe to proceed with instead of getting stuck on this item.
            return new WP_Error( 'isxs_download_missing', sprintf( __( 'Download of %s failed: %s', 'cargo' ), implode( ', ', $missing ), 'HTTP 404' ) );
        }

        return true;
    }

    /**
     * Remove an attachment's objects from the bucket (downloading any
     * locally-missing file first), then rewrite the remote URLs already
     * persisted into the database back to the local upload URLs, and
     * finally clear the offload meta.
     *
     * Without the reverse rewrite, every URL persist_permanent_urls() wrote
     * (guid, post_content, postmeta, options) keeps pointing at objects
     * that no longer exist — and a later re-offload mints a NEW version
     * folder, so those stale URLs would stay broken forever.
     *
     * @param int  $attachment_id Attachment post ID.
     * @param bool $defer_persist Skip the per-attachment DB URL rewrite —
     *                            bulk callers collect the pairs of a whole
     *                            batch and run one replace_urls_bulk()
     *                            instead (guid is still updated here).
     * @return true|array|WP_Error True, or the reverse URL pairs when deferring.
     */
    public function remove_remote_attachment( $attachment_id, $defer_persist = false ) {
        $info = self::get_record( $attachment_id );
        if ( ! is_array( $info ) || empty( $info['files'] ) ) {
            return new WP_Error( 'isxs_not_offloaded', __( 'This item has not been offloaded', 'cargo' ) );
        }

        $restored = $this->download_attachment( $attachment_id );
        if ( is_wp_error( $restored ) && $restored->get_error_code() !== 'isxs_download_missing' ) {
            return $restored;
        }
        // isxs_download_missing means the object is already gone from the
        // bucket too (e.g. deleted out-of-band via CLI) — nothing left to
        // protect by refusing to proceed, so fall through and clear the
        // stale tracking meta instead of getting stuck on this item forever.

        $client = self::client_for_info( $info );
        $keys   = self::unshared_keys( $attachment_id, $info );
        foreach ( $client->delete_objects( $keys ) as $key => $result ) {
            if ( is_wp_error( $result ) ) {
                return new WP_Error( 'isxs_delete_failed', sprintf( __( 'Could not delete %s from the bucket: %s', 'cargo' ), wp_basename( $key ), $result->get_error_message() ) );
            }
        }

        // Reverse-rewrite BEFORE dropping the meta (the pairs need base_key).
        $pairs = self::reverse_url_pairs( $attachment_id, $info );
        if ( ! empty( $pairs ) ) {
            ISXM_DB_Rewriter::update_attachment_guid( $attachment_id, $pairs );
            if ( ! $defer_persist ) {
                ISXM_DB_Rewriter::replace_urls_bulk( $pairs );
            }
        }

        // Gone from the bucket AND not restorable: say so, the same way the
        // Sync tool does, instead of silently forgetting the item.
        if ( is_wp_error( $restored ) && ! self::local_file_exists( $attachment_id ) ) {
            update_post_meta( $attachment_id, self::DATA_LOSS_META_KEY, time() );
        }

        // Deferred: the caller's bulk rewrite has not run yet, and the record
        // is what lets a resumed run find this item again — dropping it
        // first meant a request dying in between left remote URLs pointing at
        // deleted objects for good. The caller calls finish_removal().
        if ( $defer_persist ) {
            return $pairs;
        }
        self::finish_removal( [ $attachment_id ] );
        return true;
    }

    /**
     * Forget removed items once their reverse URL rewrite has landed.
     *
     * @param int[] $attachment_ids
     */
    public static function finish_removal( array $attachment_ids ) {
        foreach ( $attachment_ids as $attachment_id ) {
            self::delete_record( $attachment_id );
            // The file is deliberately off the bucket now — any stale failure
            // record would otherwise keep it flagged red forever.
            self::clear_error( $attachment_id );
        }
    }

    /**
     * Remote-URL → local-upload-URL pairs for one offloaded attachment,
     * i.e. the exact inverse of collect_url_pairs(), used by Remove to
     * repair URLs that persist_permanent_urls() already wrote into the DB.
     *
     * The persisted URLs were built against the settings at offload time,
     * so the old-URL candidates are reconstructed from the attachment's own
     * tracking meta (endpoint/bucket/path_style, both schemes) in addition
     * to the currently configured public base URL — not from current
     * settings alone.
     *
     * @param int   $attachment_id Attachment post ID.
     * @param array $info          The `_isxs_offload` meta array.
     * @return array List of [ 'old' => string, 'new' => string ].
     */
    public static function reverse_url_pairs( $attachment_id, array $info ) {
        if ( ! self::has_record( $info ) ) {
            return [];
        }

        $uploads   = wp_get_upload_dir();
        $relative  = (string) self::relative_local_path( $attachment_id );
        $subdir    = $relative === '' ? '' : dirname( $relative );
        $local_dir = trailingslashit( $uploads['baseurl'] );
        if ( $subdir !== '.' && $subdir !== '' ) {
            $local_dir .= trailingslashit( $subdir );
        }

        // Every base URL the remote copy may have been persisted under.
        $bases    = [ ISXM_Settings::public_base_url() ];
        $endpoint = isset( $info['endpoint'] ) ? $info['endpoint'] : '';
        $bucket   = isset( $info['bucket'] ) ? $info['bucket'] : '';
        if ( $endpoint !== '' && $bucket !== '' ) {
            $host       = preg_replace( '#^https?://#', '', untrailingslashit( $endpoint ) );
            $path_style = ! empty( $info['path_style'] );
            foreach ( [ 'https', 'http' ] as $scheme ) {
                $bases[] = $path_style
                    ? $scheme . '://' . $host . '/' . $bucket
                    : $scheme . '://' . $bucket . '.' . $host;
            }
        }
        $bases = array_unique( $bases );

        $encoded_base = self::key_path( $info );

        $pairs = [];
        foreach ( $info['files'] as $filename ) {
            $new = $local_dir . $filename;
            foreach ( $bases as $base ) {
                $pairs[] = [ 'old' => $base . '/' . $encoded_base . rawurlencode( $filename ), 'new' => $new ];
            }
        }
        return self::with_escaped_pairs( $pairs );
    }

    /**
     * Add the escaped-slash JSON form of every pair ("https:\/\/…"), the
     * way Elementor and most page builders store URLs in postmeta. Without
     * it the permanent rewrite (and its reverse on Remove) skipped all of
     * that content, leaving it pointing at local files that may be gone.
     *
     * @param array $pairs [ [ 'old' => string, 'new' => string ], … ]
     * @return array
     */
    public static function with_escaped_pairs( array $pairs ) {
        $out = $pairs;
        foreach ( $pairs as $pair ) {
            $old = str_replace( '/', '\\/', $pair['old'] );
            if ( $old !== $pair['old'] ) {
                $out[] = [ 'old' => $old, 'new' => str_replace( '/', '\\/', $pair['new'] ) ];
            }
        }
        return $out;
    }

    /**
     * Hook: delete remote objects when the attachment is deleted in WP.
     */
    public function delete_remote_on_delete( $attachment_id ) {
        $info = self::get_record( $attachment_id );
        if ( ! is_array( $info ) || empty( $info['files'] ) ) {
            // Still drop any ledger row: WordPress cleans up the postmeta of
            // a deleted attachment on its own, but knows nothing about the
            // items table, so a row here would outlive its attachment
            // forever and keep being counted as "on the bucket".
            ISXM_Items::delete( $attachment_id );
            return;
        }

        if ( ISXM_Settings::is_configured() ) {
            $client = self::client_for_info( $info );
            $keys   = self::unshared_keys( $attachment_id, $info );
            foreach ( $client->delete_objects( $keys ) as $key => $result ) {
                if ( is_wp_error( $result ) ) {
                    isxm_log_error( 'Remote delete failed for #' . $attachment_id . ' ' . $key . ': ' . $result->get_error_message() );
                }
            }
        } else {
            isxm_log_error( 'Storage not configured: objects of deleted attachment #' . $attachment_id . ' were left in the bucket: ' . $info['base_key'] . implode( ', ', $info['files'] ) );
        }

        // Unconditional: whether or not the remote objects could be removed,
        // the attachment itself is going away, so its tracking row must go
        // with it. A failed remote delete is already logged above.
        ISXM_Items::delete( $attachment_id );
    }

    /* ---------------------------------------------------------------------
     * URL rewriting
     * ------------------------------------------------------------------ */

    /**
     * Public remote URL for one file of an offloaded attachment,
     * or false when delivery does not apply.
     *
     * @param int    $attachment_id Attachment post ID.
     * @param string $filename      File name within the attachment's dir.
     * @return string|false
     */
    public function remote_url( $attachment_id, $filename ) {
        if ( ! ISXM_Settings::get( 'deliver_enabled' ) ) {
            return false;
        }
        $info = self::get_record( $attachment_id );
        if ( ! self::has_record( $info ) ) {
            return false;
        }
        // Only files that actually reached the bucket may be rewritten. A
        // size listed in `missing` (absent locally, or rejected by the
        // bucket) has no object to serve, so pointing the browser at one
        // turns a working local image into a 404 — the whole srcset of a
        // partially-uploaded attachment used to break this way.
        if ( ! in_array( $filename, $info['files'], true ) ) {
            return false;
        }
        return self::build_remote_url( $info, $filename );
    }

    /**
     * Build the public remote URL for one file given its offload meta,
     * regardless of the `deliver_enabled` toggle (used when permanently
     * persisting URLs into the database, where the URL must be correct
     * even before delivery is switched on).
     *
     * @param array  $info     The `_isxs_offload` meta array (needs `base_key`).
     * @param string $filename File name within the attachment's directory.
     * @return string
     */
    public static function build_remote_url( $info, $filename ) {
        // Built against the bucket this file actually lives in (per its own
        // record), not whichever destination happens to be selected now —
        // see ISXM_Settings::public_base_url_for().
        $base = ISXM_Settings::public_base_url_for( is_array( $info ) ? $info : [] );
        return $base . '/' . self::key_path( $info ) . rawurlencode( $filename );
    }

    /**
     * Whether the permanent DB URL rewrite is enabled for this site.
     *
     * When off, offloading only uploads files (and may remove local copies
     * when delivery is on) — no full-table LIKE scans of
     * posts/postmeta/options after every batch, which is what dominated
     * bulk-offload time on large libraries. URL rewriting then relies on
     * the runtime filters (rewrite_attachment_url/srcset/content) alone.
     *
     * @return bool
     */
    public static function should_persist_urls() {
        return (bool) ISXM_Settings::get( 'persist_urls' );
    }

    /**
     * Permanently rewrite a just-offloaded attachment's local URLs to its
     * remote URL across the database (post_content, postmeta, options,
     * and its own guid), instead of relying solely on the runtime
     * `wp_get_attachment_url`/`the_content` filters. Those filters stay
     * active as a fallback for anything this pass doesn't reach.
     *
     * Skipped entirely when the permanent rewrite is switched off
     * (persist_urls) — every caller (single offload, auto-offload on
     * upload, bulk callback, CLI, migrate) funnels through here or
     * collect_url_pairs(), so one gate covers them all.
     *
     * @param int      $attachment_id  Attachment post ID.
     * @param string[] $extra_old_dirs Additional base directory URLs (already
     *                                 trailingslashit-ed by the caller is not
     *                                 required) whose files should also be
     *                                 replaced — e.g. the migration source's
     *                                 public URL, which the DB may already
     *                                 reference instead of a local URL.
     * @return array{guid:int,posts:int,postmeta:int,options:int} Row counts changed.
     */
    public static function persist_permanent_urls( $attachment_id, array $extra_old_dirs = [] ) {
        if ( ! self::should_persist_urls() ) {
            return [ 'guid' => 0, 'posts' => 0, 'postmeta' => 0, 'options' => 0 ];
        }

        $pairs = self::collect_url_pairs( $attachment_id, $extra_old_dirs );

        if ( empty( $pairs ) ) {
            return [ 'guid' => 0, 'posts' => 0, 'postmeta' => 0, 'options' => 0 ];
        }

        $stats = ISXM_DB_Rewriter::replace_attachment_urls( $attachment_id, $pairs );
        // Debug-only: this fires once per attachment, and isxm_log_error()
        // writes an option every time — a 17k-item run turned into 17k extra
        // DB writes for a line nobody reads on a healthy site.
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            isxm_log_error( sprintf(
                'Persisted permanent URLs for #%d: guid=%d posts=%d postmeta=%d options=%d',
                $attachment_id, $stats['guid'], $stats['posts'], $stats['postmeta'], $stats['options']
            ) );
        }
        return $stats;
    }

    /**
     * Old-URL → new-remote-URL pairs for one offloaded attachment, without
     * executing any DB rewrite. Bulk callers aggregate these across a batch
     * and run ISXM_DB_Rewriter::replace_urls_bulk() once (plus
     * update_attachment_guid() per attachment).
     *
     * Returns [] (and the bulk rewrite becomes a no-op) when the permanent
     * rewrite is switched off (persist_urls) — see should_persist_urls().
     *
     * @param int      $attachment_id  Attachment post ID.
     * @param string[] $extra_old_dirs Additional base directory URLs whose files
     *                                 should also be replaced — e.g. the migration
     *                                 source's public URL.
     * @return array List of [ 'old' => string, 'new' => string ].
     */
    public static function collect_url_pairs( $attachment_id, array $extra_old_dirs = [] ) {
        if ( ! self::should_persist_urls() ) {
            return [];
        }

        $info = self::get_record( $attachment_id );
        if ( ! self::has_record( $info ) ) {
            return [];
        }

        $relative = (string) self::relative_local_path( $attachment_id );
        $subdir   = $relative === '' ? '' : dirname( $relative );
        $uploads  = wp_get_upload_dir();
        $base_url = $uploads['baseurl'];
        $base_alt = ( strpos( $base_url, 'https://' ) === 0 )
            ? 'http://' . substr( $base_url, 8 )
            : 'https://' . substr( $base_url, 7 );

        $old_dirs = [ trailingslashit( $base_url ), trailingslashit( $base_alt ) ];
        if ( $subdir !== '.' && $subdir !== '' ) {
            $old_dirs = array_map( function ( $dir ) use ( $subdir ) {
                return $dir . trailingslashit( $subdir );
            }, $old_dirs );
        }

        foreach ( $extra_old_dirs as $dir ) {
            if ( $dir !== '' ) {
                $old_dirs[] = trailingslashit( $dir );
            }
        }
        $old_dirs = array_unique( $old_dirs );

        $pairs = [];
        foreach ( $info['files'] as $filename ) {
            $remote = self::build_remote_url( $info, $filename );
            foreach ( $old_dirs as $old_dir ) {
                $pairs[] = [ 'old' => $old_dir . $filename, 'new' => $remote ];
            }
        }

        return self::with_escaped_pairs( $pairs );
    }

    /**
     * Filter: wp_get_attachment_url.
     */
    public function rewrite_attachment_url( $url, $attachment_id ) {
        $remote = $this->remote_url( $attachment_id, wp_basename( $url ) );
        return $remote !== false ? $remote : $url;
    }

    /**
     * Filter: wp_calculate_image_srcset_meta.
     *
     * When delivery is on, wp_get_attachment_image_src() has already been
     * rewritten to the remote URL — but core's wp_calculate_image_srcset()
     * only builds a srcset if it can find "{dirname}/{size-file}" inside
     * that src. The remote path differs from the local one in two ways the
     * meta can't know about: the object-version folder, and %-encoding of
     * non-ASCII filenames. Without this filter the match fails and core
     * returns false BEFORE rewrite_srcset() ever runs, silently dropping
     * responsive srcset site-wide.
     *
     * Rebuild the meta paths to mirror the remote URL exactly (base_key +
     * encoded filenames) so the match succeeds; rewrite_srcset() below then
     * maps the resulting source URLs onto the remote base as usual.
     */
    public function fix_srcset_meta( $image_meta, $size_array, $image_src, $attachment_id ) {
        if ( ! is_array( $image_meta ) || empty( $image_meta['file'] ) || ! $attachment_id ) {
            return $image_meta;
        }
        if ( ! ISXM_Settings::get( 'deliver_enabled' ) ) {
            return $image_meta;
        }
        $info = self::get_record( $attachment_id );
        if ( ! is_array( $info ) || ! isset( $info['base_key'] ) ) {
            return $image_meta;
        }

        // The src may carry the filename %-encoded (full-size URLs from
        // wp_get_attachment_url / the_content rewrite) or raw UTF-8 (sized
        // URLs — image_downsize() splices the raw size filename into the
        // URL). Core matches with a plain strpos, so the rebuilt meta paths
        // must use whichever form THIS src actually uses.
        $use_encoded = ( rawurldecode( $image_src ) !== $image_src );

        $base_for_match = self::key_path( $info, $use_encoded );

        // Only adjust when the src actually points at the offloaded copy.
        // A bucket-root key has no path to look for, and testing for a bare
        // '/' would match literally every URL — rewriting the meta of
        // images that were never offloaded. Match the delivery base there.
        if ( $base_for_match === '' ) {
            if ( strpos( $image_src, ISXM_Settings::public_base_url_for( $info ) . '/' ) !== 0 ) {
                return $image_meta;
            }
        } elseif ( strpos( $image_src, '/' . $base_for_match ) === false ) {
            return $image_meta;
        }

        $basename = wp_basename( $image_meta['file'] );
        $image_meta['file'] = $base_for_match . ( $use_encoded ? rawurlencode( $basename ) : $basename );
        if ( $use_encoded && ! empty( $image_meta['sizes'] ) && is_array( $image_meta['sizes'] ) ) {
            foreach ( $image_meta['sizes'] as $size => $data ) {
                if ( ! empty( $data['file'] ) ) {
                    $image_meta['sizes'][ $size ]['file'] = rawurlencode( $data['file'] );
                }
            }
        }
        return $image_meta;
    }

    /**
     * Filter: wp_calculate_image_srcset.
     */
    public function rewrite_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
        if ( ! is_array( $sources ) ) {
            return $sources;
        }
        foreach ( $sources as &$source ) {
            // rawurldecode: fix_srcset_meta() feeds core %-encoded size
            // filenames, so the basename here may arrive encoded. Decoding
            // an unencoded name is a no-op (sanitize_file_name strips '%').
            $remote = $this->remote_url( $attachment_id, rawurldecode( wp_basename( $source['url'] ) ) );
            // A size not on the bucket keeps a local URL — but fix_srcset_meta()
            // may have spliced the object-version folder into its path, which
            // exists only on the bucket. Rebuild it against the real local dir.
            $source['url'] = $remote !== false ? $remote : $this->local_if_not_offloaded( $attachment_id, $source['url'] );
        }
        return $sources;
    }

    /**
     * Filter: wp_get_attachment_image_src.
     *
     * image_downsize() builds a size's URL by splicing the size filename
     * into the (already remote) full-size URL, which skips remote_url()'s
     * "only files that reached the bucket" check: a size that was never
     * uploaded points at an object that does not exist and 404s, while the
     * file itself still sits on this server. Serve such a size locally.
     *
     * @param array|false $image [ url, width, height, is_intermediate ].
     * @param int         $attachment_id
     * @return array|false
     */
    public function fix_image_src( $image, $attachment_id ) {
        if ( is_array( $image ) && ! empty( $image[0] ) ) {
            $image[0] = $this->local_if_not_offloaded( $attachment_id, $image[0] );
        }
        return $image;
    }

    /**
     * The local URL of a file of an offloaded attachment that is NOT on the
     * bucket; any other URL comes back unchanged.
     *
     * @param int    $attachment_id
     * @param string $url
     * @return string
     */
    private function local_if_not_offloaded( $attachment_id, $url ) {
        if ( ! ISXM_Settings::get( 'deliver_enabled' ) ) {
            return $url;
        }
        $info = self::get_record( $attachment_id );
        if ( ! self::has_record( $info ) ) {
            return $url;
        }
        $name = rawurldecode( wp_basename( $url ) );
        if ( in_array( $name, $info['files'], true ) ) {
            return $url;
        }
        $relative = self::relative_local_path( $attachment_id );
        $uploads  = wp_get_upload_dir();
        if ( $relative === null || empty( $uploads['baseurl'] ) ) {
            return $url;
        }
        $dir = dirname( $relative );
        return trailingslashit( $uploads['baseurl'] ) . ( $dir === '.' ? '' : $dir . '/' ) . $name;
    }

    /**
     * Filter: the_content — rewrite hard-coded local upload URLs of
     * offloaded attachments to their remote URLs.
     *
     * Shares the exact resolver the permanent one-pass DB rewrite uses
     * (resolve_local_url / local_url_map), so the rendered page and the
     * stored database agree by construction, not by accident. The only
     * difference is the delivery gate here: when delivery is switched off
     * this filter does nothing, while the permanent DB rewrite still runs
     * (its URLs must be correct even before delivery is on).
     */
    public function rewrite_content_urls( $content ) {
        // local_url_map() gates on the real uploads location itself (a custom
        // upload_url_path has no "wp-content/uploads" in it).
        if ( ! ISXM_Settings::get( 'deliver_enabled' ) ) {
            return $content;
        }
        $map = self::local_url_map( $content );
        return empty( $map ) ? $content : str_replace( array_keys( $map ), array_values( $map ), $content );
    }

    /**
     * Resolve one local upload URL (either scheme) of an offloaded
     * attachment to its remote URL, or null when the URL does not belong to
     * a file that actually reached the bucket.
     *
     * This is the ONE resolver behind both the render-time `the_content`
     * filter (rewrite_content_urls) and the permanent one-pass DB rewrite
     * (ISXM_Tools' rewrite phase), so the two can never drift apart. Unlike
     * remote_url() it deliberately does NOT gate on `deliver_enabled` — the
     * permanent rewrite must produce correct URLs even while delivery is
     * switched off — but it keeps the same in_array($filename,
     * $info['files']) guard, so a size that failed to upload (recorded in
     * `missing`) is never written into the database as a live URL.
     *
     * @param string $url Full local upload URL, e.g.
     *                    https://site/wp-content/uploads/2025/08/photo-300x200.jpg
     * @return string|null Remote URL, or null when unresolvable.
     */
    public static function resolve_local_url( $url ) {
        if ( ! is_string( $url ) || $url === '' ) {
            return null;
        }

        $uploads  = wp_get_upload_dir();
        $base_url = untrailingslashit( $uploads['baseurl'] );
        $relative = self::uploads_relative( $url );
        if ( $relative === null ) {
            return null;
        }
        $filename = wp_basename( $relative );

        $attachment_id = 0;
        foreach ( self::lookup_paths( $relative ) as $lookup ) {
            $attachment_id = self::attachment_id_for_path( $base_url, $lookup );
            if ( $attachment_id ) {
                break;
            }
        }
        if ( ! $attachment_id ) {
            return null;
        }

        $info = self::get_record( $attachment_id );
        if ( ! self::has_record( $info ) ) {
            return null;
        }
        if ( ! in_array( $filename, $info['files'], true ) ) {
            return null;
        }
        return self::build_remote_url( $info, $filename );
    }

    /**
     * Attachment ID for a path relative to uploads, memoized per request.
     *
     * @param string $base_url Uploads base URL.
     * @param string $relative Path under uploads.
     * @return int 0 when no attachment uses this file.
     */
    private static function attachment_id_for_path( $base_url, $relative ) {
        if ( ! array_key_exists( $relative, self::$url_post_cache ) ) {
            $cached = wp_cache_get( $relative, 'isxs_url2id' );
            self::$url_post_cache[ $relative ] = $cached !== false ? (int) $cached : (int) attachment_url_to_postid( $base_url . '/' . $relative );
            wp_cache_set( $relative, self::$url_post_cache[ $relative ], 'isxs_url2id', HOUR_IN_SECONDS );
        }
        return self::$url_post_cache[ $relative ];
    }

    /**
     * Path under uploads for a URL on either scheme of the uploads base.
     *
     * @param string $url
     * @return string|null
     */
    private static function uploads_relative( $url ) {
        $uploads  = wp_get_upload_dir();
        $base_url = untrailingslashit( $uploads['baseurl'] );
        $base_alt = ( strpos( $base_url, 'https://' ) === 0 )
            ? 'http://' . substr( $base_url, 8 )
            : 'https://' . substr( $base_url, 7 );
        foreach ( [ $base_url, $base_alt ] as $base ) {
            if ( strpos( $url, $base . '/' ) === 0 ) {
                return substr( $url, strlen( $base ) + 1 );
            }
        }
        return null;
    }

    /**
     * `_wp_attached_file` values a file URL may belong to, most likely first.
     *
     * Sized files (photo-300x200.jpg) map back to the original. Images over
     * the big-image threshold (WP 5.3+) are attached as photo-scaled.jpg
     * while the original and every size keep the bare name.
     * ponytail: edited images (name-e1699….ext) still miss; resolve by the wp-image-{ID} class if that shows up.
     *
     * @param string $relative Path under uploads.
     * @return string[]
     */
    public static function lookup_paths( $relative ) {
        $lookup = preg_replace( '#-\d+x\d+(\.[a-zA-Z0-9]+)$#', '$1', $relative );
        return [
            $lookup,
            preg_replace( '#(\.[a-zA-Z0-9]+)$#', '-scaled$1', $lookup ),
            // EXIF-rotated uploads are attached as name-rotated.ext; their
            // sizes keep the bare name too.
            preg_replace( '#(\.[a-zA-Z0-9]+)$#', '-rotated$1', $lookup ),
        ];
    }

    /**
     * Resolve every candidate path of a set of URLs in ONE postmeta query
     * (plus the object cache), so rendering a post with 20 images is not 20
     * unindexed `attachment_url_to_postid()` scans. Misses are cached too.
     *
     * @param string[] $urls
     */
    private static function prime_url_lookups( array $urls ) {
        $paths = [];
        foreach ( $urls as $url ) {
            $relative = self::uploads_relative( $url );
            if ( $relative === null ) {
                continue;
            }
            foreach ( self::lookup_paths( $relative ) as $path ) {
                if ( ! array_key_exists( $path, self::$url_post_cache ) ) {
                    $cached = wp_cache_get( $path, 'isxs_url2id' );
                    if ( $cached !== false ) {
                        self::$url_post_cache[ $path ] = (int) $cached;
                    } else {
                        $paths[ $path ] = true;
                    }
                }
            }
        }
        if ( ! $paths ) {
            return;
        }

        global $wpdb;
        $found = [];
        foreach ( array_chunk( array_keys( $paths ), 200 ) as $chunk ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN (" . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL -- placeholders built from a counted array
                $chunk
            ) );
            if ( $wpdb->last_error ) {
                return; // resolve_local_url() falls back to one lookup per path
            }
            foreach ( (array) $rows as $row ) {
                if ( ! isset( $found[ $row->meta_value ] ) ) {
                    $found[ $row->meta_value ] = (int) $row->post_id;
                }
            }
        }
        foreach ( array_keys( $paths ) as $path ) {
            self::$url_post_cache[ $path ] = $found[ $path ] ?? 0;
            wp_cache_set( $path, self::$url_post_cache[ $path ], 'isxs_url2id', HOUR_IN_SECONDS );
        }
    }

    /**
     * Old→new URL map for every local upload URL found inside a string
     * (post_content / meta_value / option_value / rendered content).
     *
     * Extracts the same URL forms rewrite_content_urls() always handled
     * (both http/https bases, sized and full filenames) and resolves each
     * through resolve_local_url(). Pairs are only added for URLs that
     * actually resolved, so feeding the map through
     * ISXM_DB_Rewriter::recursive_replace_pairs() is safe for serialized
     * values and never touches a URL that isn't an offloaded file.
     *
     * @param mixed $content DB or rendered value (non-strings are a no-op).
     * @return array<string,string> old → new map.
     */
    public static function local_url_map( $content ) {
        $map = [];
        if ( ! is_string( $content ) || $content === '' ) {
            return $map;
        }

        $uploads  = wp_get_upload_dir();
        $base_url = untrailingslashit( $uploads['baseurl'] );
        $base_alt = ( strpos( $base_url, 'https://' ) === 0 )
            ? 'http://' . substr( $base_url, 8 )
            : 'https://' . substr( $base_url, 7 );

        // Cheap gate on the REAL uploads location (a custom upload_url_path
        // included), plain or as escaped-slash JSON.
        $esc     = function ( $s ) {
            return str_replace( '/', '\/', $s );
        };
        $needle  = substr( $base_url, (int) strpos( $base_url, '//' ) );
        $plain   = strpos( $content, $needle ) !== false;
        $escaped = strpos( $content, $esc( $needle ) ) !== false;
        if ( ! $plain && ! $escaped ) {
            return $map;
        }

        if ( $plain ) {
            $pattern = '#(?:' . preg_quote( $base_url, '#' ) . '|' . preg_quote( $base_alt, '#' ) . ')/([^\s"\'<>\)]+)#';
            if ( preg_match_all( $pattern, $content, $matches ) ) {
                self::prime_url_lookups( $matches[0] );
                foreach ( $matches[0] as $url ) {
                    $remote = self::resolve_local_url( $url );
                    if ( $remote !== null && $remote !== $url ) {
                        $map[ $url ] = $remote;
                    }
                }
            }
        }

        // The same URLs as escaped-slash JSON (Elementor & co.). Non-ASCII
        // file names appear there as \uXXXX, so each match is decoded with
        // json_decode() before it is resolved.
        if ( $escaped ) {
            $pattern = '#(?:' . preg_quote( $esc( $base_url ), '#' ) . '|' . preg_quote( $esc( $base_alt ), '#' ) . ')\\\\/((?:[^\s"\'<>\)\\\\]|\\\\/|\\\\u[0-9a-fA-F]{4})+)#';
            if ( preg_match_all( $pattern, $content, $matches ) ) {
                self::prime_url_lookups( array_filter( array_map( function ( $u ) { return json_decode( '"' . $u . '"' ); }, $matches[0] ), 'is_string' ) );
                foreach ( $matches[0] as $escaped_url ) {
                    $url    = json_decode( '"' . $escaped_url . '"' );
                    $remote = is_string( $url ) ? self::resolve_local_url( $url ) : null;
                    if ( $remote !== null ) {
                        $map[ $escaped_url ] = $esc( $remote );
                    }
                }
            }
        }
        return $map;
    }

    /* ---------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------ */

    /**
     * Where an attachment's primary file really lives, as an uploads-
     * relative path — the one source of truth every other path in this
     * class is built from.
     *
     * `get_attached_file()` cannot be trusted on its own. WordPress hands
     * back `_wp_attached_file` verbatim whenever it already looks absolute,
     * and returns it *relative* when `wp_get_upload_dir()` reports an error
     * (an unwritable uploads dir, a broken UPLOADS constant). Both shapes
     * show up on real sites — a migration from another host leaves absolute
     * paths like `/home/oldsite/public_html/wp-content/uploads/2017/08/x.jpg`
     * in the meta — and both make `file_exists()` fail on a file that is
     * sitting right there in uploads, which surfaced as "Original file not found"
     * on attachments the Media Library displays perfectly well.
     *
     * So: normalise to a path relative to the CURRENT uploads basedir and
     * rebuild the absolute path from there, the way WP Offload Media does
     * it (see its Media_Library_Item::__construct/full_source_path). A path
     * that survives this is correct no matter which server the database was
     * moved from.
     *
     * @param int $attachment_id Attachment post ID.
     * @return string|null Uploads-relative path (e.g. "2017/08/x.jpg"),
     *                     or null when the meta holds nothing usable.
     */
    public static function relative_local_path( $attachment_id ) {
        return self::normalize_relative_path( get_post_meta( $attachment_id, '_wp_attached_file', true ) );
    }

    public static function normalize_relative_path( $meta ) {
        if ( ! is_string( $meta ) || trim( $meta ) === '' ) {
            return null;
        }

        $path    = wp_normalize_path( trim( $meta ) );
        $uploads = wp_get_upload_dir();
        $basedir = isset( $uploads['basedir'] ) ? wp_normalize_path( trailingslashit( $uploads['basedir'] ) ) : '';

        // 1. Absolute, under THIS site's uploads dir — strip the prefix.
        if ( $basedir !== '' && strpos( $path, $basedir ) === 0 ) {
            $path = substr( $path, strlen( $basedir ) );
        } elseif ( ( $pos = strpos( $path, 'wp-content/uploads/' ) ) !== false ) {
            // 2. Absolute, but from a different server (or a different
            //    directory layout) — keep only the part after the uploads
            //    dir, which is the same on every install.
            $path = substr( $path, $pos + strlen( 'wp-content/uploads/' ) );
        }
        // 3. Anything else is already relative to the uploads dir, which is
        //    what WordPress stores in the normal case.

        $path = ltrim( $path, '/' );

        // A traversal in the relative part would escape the uploads dir just
        // as effectively as an absolute path; the per-file safe_filename()
        // gate only ever sees basenames, so the directory part is checked
        // here.
        if ( $path === '' || strpos( $path, '../' ) !== false || strpos( $path, './' ) === 0 ) {
            return null;
        }

        return $path;
    }

    /**
     * Absolute path of an attachment's primary file, resolved against the
     * current uploads directory — see relative_local_path().
     *
     * @param int $attachment_id Attachment post ID.
     * @return string Absolute path, or '' when the meta holds nothing usable.
     */
    /**
     * Upload folders whose files are sold, not shown: WooCommerce and Easy
     * Digital Downloads keep them there behind their own deny rules and
     * hand them out only through a purchase check.
     */
    const PROTECTED_DIRS = [ 'woocommerce_uploads/', 'edd/' ];

    /**
     * Whether an attachment lives in a protected download folder.
     *
     * The media bucket has to be publicly readable for delivery to work, so
     * anything uploaded to it is public — an ACL on the object does not help
     * on MinIO/R2, which ignore ACLs. These files therefore stay local.
     *
     * @param int $attachment_id
     * @return bool
     */
    public static function is_protected_download( $attachment_id ) {
        $relative = self::relative_local_path( $attachment_id );
        if ( $relative === null ) {
            return false;
        }
        foreach ( self::PROTECTED_DIRS as $dir ) {
            if ( strpos( $relative, $dir ) === 0 ) {
                return true;
            }
        }
        return false;
    }

    public static function local_path( $attachment_id ) {
        $relative = self::relative_local_path( $attachment_id );
        if ( $relative === null ) {
            return '';
        }
        $uploads = wp_get_upload_dir();
        if ( empty( $uploads['basedir'] ) ) {
            return '';
        }
        return wp_normalize_path( trailingslashit( $uploads['basedir'] ) ) . $relative;
    }

    /**
     * Whether an attachment's primary file is present on this server.
     * Used wherever the plugin has to tell "no local copy" apart from
     * "the recorded path is stale", so every caller agrees.
     *
     * @param int $attachment_id Attachment post ID.
     * @return bool
     */
    public static function local_file_exists( $attachment_id ) {
        $path = self::local_path( $attachment_id );
        return $path !== '' && file_exists( $path );
    }

    /**
     * All file names belonging to an attachment (original, scaled original,
     * and every generated size), relative to the attachment's directory.
     *
     * @param string     $file     Absolute path of the attached file.
     * @param array|null $metadata Attachment metadata.
     * @return string[]
     */
    public static function collect_filenames( $file, $metadata ) {
        $filenames = [ wp_basename( $file ) ];

        if ( is_array( $metadata ) ) {
            if ( ! empty( $metadata['original_image'] ) ) {
                $filenames[] = $metadata['original_image'];
            }
            if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
                foreach ( $metadata['sizes'] as $size ) {
                    if ( ! empty( $size['file'] ) ) {
                        $filenames[] = $size['file'];
                    }
                }
            }
        }

        // Every name below becomes part of a filesystem path
        // ($local_dir . $name) for upload/download/delete, so only plain
        // basenames may pass — see safe_filename(). A traversal name in
        // attachment metadata must not be able to touch files outside the
        // uploads directory.
        $filenames = array_map( [ __CLASS__, 'safe_filename' ], $filenames );

        return array_values( array_unique( array_filter( $filenames ) ) );
    }

    /**
     * Validate one media file name before it becomes part of a filesystem
     * path or object key.
     *
     * Attachment metadata is the only source of these names, and normally
     * only admins can write it — but a compromised admin account, a bad
     * migration/import, or another plugin editing meta can smuggle in a
     * name like "../../wp-config.php". Concatenated straight onto the
     * attachment directory it would let uploads READ it, downloads WRITE
     * outside the uploads dir, and "Remove Local Media" DELETE it.
     *
     * Defense in depth: strip any directory component via wp_basename()
     * (which only treats '/' as a separator on Unix, hence the backslash
     * check too), then reject what's left if it is still suspicious.
     * Returns '' for anything invalid; callers skip or refuse on ''.
     *
     * @param mixed $filename Candidate file name (may be non-string from corrupt meta).
     * @return string Safe basename, or '' when invalid.
     */
    public static function safe_filename( $filename ) {
        if ( ! is_string( $filename ) || $filename === '' ) {
            return '';
        }

        $filename = wp_basename( $filename );
        if ( $filename === '.' || $filename === '..' ) {
            return '';
        }

        // Slashes (both kinds — wp_basename misses '\\' on Unix), control
        // characters (a newline could even forge response headers further
        // downstream), and leading dots (hidden files like .htaccess) are
        // all rejected outright.
        if ( preg_match( '#[\\\\/\x00-\x1f\x7f]|^\\.#', $filename ) ) {
            return '';
        }

        return $filename;
    }
}
