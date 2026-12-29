<?php
/**
 * Shrinks PDFs by scaling down the JPEG images inside them, with PHP's own GD
 * extension: no program on the server and no exec(). See ISXM_Pdf_File.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-isxm-pdf-file.php';

class ISXM_Pdf {

    /** dpi => JPEG quality. */
    const QUALITY = [ 72 => 60, 150 => 75, 300 => 85 ];

    /** A result must be at least this much smaller to replace the original. */
    const MIN_SAVING = 0.10;

    /** Seconds one PDF may take; images left over are done on the next run. */
    const TIMEOUT = 60;

    /** Can this server shrink PDFs? */
    public static function available() {
        return function_exists( 'imagecreatefromstring' ) && function_exists( 'imagejpeg' ) && function_exists( 'gzuncompress' );
    }

    /**
     * Writes $in with smaller images to $out.
     *
     * @return array { ok: bool, partial: bool }
     */
    private static function shrink( $in, $out, $dpi ) {
        $started = microtime( true );
        $limit   = (int) ini_get( 'max_execution_time' );
        $seconds = ( function_exists( 'set_time_limit' ) && @set_time_limit( self::TIMEOUT * 2 ) ) || $limit <= 0 ? self::TIMEOUT : min( self::TIMEOUT, $limit / 2 );
        try {
            $pdf = new ISXM_Pdf_File( (string) @file_get_contents( $in ) );
            if ( $pdf->is_locked() ) return [ 'ok' => @copy( $in, $out ), 'partial' => false ];
            $pdf->write_shrunk( $out, $dpi, self::QUALITY[ $dpi ] ?? self::QUALITY[150], $started + $seconds );
            $partial = $pdf->partial;
            unset( $pdf );
            new ISXM_Pdf_File( (string) @file_get_contents( $out ) ); // the result must read back
            return [ 'ok' => true, 'partial' => $partial ];
        } catch ( Throwable $e ) {
            return [ 'ok' => false, 'partial' => false ];
        }
    }

    /**
     * Shrinks one PDF in place. The original is only replaced by a valid
     * PDF at least MIN_SAVING smaller; otherwise it is left as it was.
     *
     * @param callable|null $runner fn(string $in, string $out, int $dpi): bool, instead of shrink() in tests.
     * @return array|WP_Error {replaced: bool, before: int, after: int, partial: bool}
     */
    public static function compress( $path, $dpi = 150, $runner = null ) {
        if ( ! $runner && ! self::available() ) return new WP_Error( 'isxs_no_gd', __( 'The PHP GD extension is missing on this server — ask your host to turn it on', 'cargo' ) );
        $before = (int) @filesize( $path );
        if ( $before <= 0 ) return new WP_Error( 'isxs_pdf_missing', __( 'File not found', 'cargo' ) );
        if ( ! $runner && function_exists( 'wp_raise_memory_limit' ) ) wp_raise_memory_limit( 'image' );
        // The whole file is held in memory; too big means a fatal error, not an exception.
        if ( ! $runner && ! ISXM_Pdf_File::fits_in_memory( $before * 2 ) ) return new WP_Error( 'isxs_pdf_too_big', __( 'This PDF is too big for the PHP memory limit on this server', 'cargo' ) );
        // Hidden name next to the original (same disk, so rename() works);
        // the folder scans skip dot-files, so a half-written one never goes up.
        // A unique name prevents a scheduled run and a manual request from
        // writing to each other's output file at the same time.
        $tmp = @tempnam( dirname( $path ), '.isxs-' );
        if ( $tmp === false || realpath( dirname( $tmp ) ) !== realpath( dirname( $path ) ) ) {
            if ( $tmp !== false ) @unlink( $tmp );
            return new WP_Error( 'isxs_pdf_failed', __( 'Could not create a temporary file — check folder permissions', 'cargo' ) );
        }
        $result = $runner ? [ 'ok' => $runner( $path, $tmp, (int) $dpi ), 'partial' => false ] : self::shrink( $path, $tmp, (int) $dpi );
        clearstatcache( true, $tmp );
        $after = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
        $head  = $after > 0 ? (string) @file_get_contents( $tmp, false, null, 0, 5 ) : '';
        if ( ! $result['ok'] || $head !== '%PDF-' ) {
            @unlink( $tmp );
            return new WP_Error( 'isxs_pdf_failed', __( 'This PDF could not be read', 'cargo' ) );
        }
        if ( $after > $before * ( 1 - self::MIN_SAVING ) ) {
            @unlink( $tmp );
            return [ 'replaced' => false, 'before' => $before, 'after' => $before, 'partial' => false ];
        }
        if ( ! @rename( $tmp, $path ) ) {
            @unlink( $tmp );
            return new WP_Error( 'isxs_pdf_failed', __( 'Could not replace the file — check folder permissions', 'cargo' ) );
        }
        @chmod( $path, 0644 );
        clearstatcache( true, $path );
        return [ 'replaced' => true, 'before' => $before, 'after' => $after, 'partial' => $result['partial'] ];
    }
}
