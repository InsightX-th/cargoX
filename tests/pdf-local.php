<?php
/** Focused offline PDF checks; no Storage server needed. */
require __DIR__ . '/bootstrap.php';

group( 'PDF folders and offline compression' );
$relative = 'wp-content/uploads/pdf-test-' . getmypid() . '/';
$directory = ABSPATH . $relative;
mkdir( $directory, 0777, true );
$pdf = $directory . 'new.pdf';
file_put_contents( $pdf, '%PDF-' . str_repeat( 'x', 995 ) );

$accepted = ISXM_Tools::sanitize_server_folders( $relative, true );
t( 'PDF picker accepts the uploads folder', $accepted['value'] === $relative && $accepted['rejected'] === [] );
t( 'Offload picker still rejects uploads', ISXM_Tools::sanitize_server_folders( $relative )['value'] === '' );
t( 'PDF picker still rejects traversal and WordPress code folders', count( ISXM_Tools::sanitize_server_folders( '../, wp-admin/', true )['rejected'] ) === 2 );
$escape = $directory . 'outside';
symlink( sys_get_temp_dir(), $escape );
t( 'PDF picker rejects a symlink outside the site', ISXM_Tools::server_folder_path( $relative . 'outside/', true ) === '' );
unlink( $escape );
t( 'PDF scan sees a file copied directly to uploads', in_array( $relative . 'new.pdf', ISXM_Tools::server_folder_files( $relative, true ), true ) );

ISXM_Settings::save( [ 'pdf_folders' => $relative, 'pdf_auto' => true ] );
$GLOBALS['isxm_t']['filters']['isxs_pdf_runner'] = function () {
    return function ( $in, $out ) {
        if ( strpos( $in, 'broken.pdf' ) !== false ) return false;
        file_put_contents( $out, '%PDF-' . str_repeat( 's', 395 ) );
        return true;
    };
};
t( 'No Storage credentials are required to start', ! ISXM_Settings::is_configured() && ISXM_Tools::precheck_tool( 'compress_pdf' ) === true );
t( 'New PDF is queued for compression', ISXM_Tools::pdf_pending_files() === [ $relative . 'new.pdf' ] );
ISXM_Tools::sync_pdf_watch_schedule();
t( 'Automatic mode schedules a folder scan', (bool) wp_next_scheduled( ISXM_Tools::PDF_WATCH_HOOK ) );

$batch = new ReflectionMethod( 'ISXM_Tools', 'batch_compress_pdf' );
if ( PHP_VERSION_ID < 80100 ) $batch->setAccessible( true );
$result = $batch->invoke( new ISXM_Tools(), '' );
t( 'Background batch shrinks the copied PDF locally', $result['done'] && filesize( $pdf ) === 400 && ISXM_Tools::pdf_pending_files() === [], json_encode( [ $result, filesize( $pdf ), ISXM_Tools::pdf_pending_files() ] ) );
t( 'No temporary PDF remains', glob( $directory . '.isxs-*' ) === [] );

$broken = $directory . 'broken.pdf';
file_put_contents( $broken, '%PDF-' . str_repeat( 'b', 195 ) );
$failed_batch = $batch->invoke( new ISXM_Tools(), '' );
t( 'A failed PDF is recorded for automatic scans', count( $failed_batch['errors'] ) === 1 && isset( get_option( ISXM_Tools::PDF_FAILED )[ $relative . 'broken.pdf' ] ) );
t( 'Automatic scan does not retry an unchanged bad PDF every five minutes', ISXM_Tools::watch_pdf_folders() === false );
t( 'Manual batch can still retry the failed PDF', count( $batch->invoke( new ISXM_Tools(), '' )['errors'] ) === 1 );

ISXM_Settings::save( [ 'pdf_folders' => $relative, 'pdf_auto' => false ] );
ISXM_Tools::sync_pdf_watch_schedule();
t( 'Turning automatic mode off removes its schedule', wp_next_scheduled( ISXM_Tools::PDF_WATCH_HOOK ) === false );

// The real engine, on PDFs built here (Ubuntu's CLI PHP may lack GD).
unset( $GLOBALS['isxm_t']['filters']['isxs_pdf_runner'] );
if ( ISXM_Pdf::available() ) {
    group( 'Shrinking the images inside a PDF' );
    $jpeg = function () {
        $image = imagecreatetruecolor( 1800, 2400 );
        mt_srand( 7 );
        for ( $i = 0; $i < 4000; $i++ ) {
            imagefilledellipse( $image, mt_rand( 0, 1800 ), mt_rand( 0, 2400 ), 60, 60, imagecolorallocate( $image, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) );
        }
        ob_start(); imagejpeg( $image, null, 95 ); return ob_get_clean();
    };
    // $packed: the page objects sit in an object stream and the file ends in a cross-reference stream.
    $build = function ( $jpeg, $packed, $extra = '' ) {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /XObject << /I 5 0 R >> >> >>',
            7 => '/DeviceRGB',
        ];
        $page = 'q 612 0 0 792 0 0 cm /I Do Q (a \) endobj) pop';
        $s    = "%PDF-1.5\n";
        $at   = [];
        $put  = function ( $n, $body ) use ( &$s, &$at ) { $at[ $n ] = strlen( $s ); $s .= "$n 0 obj\n$body\nendobj\n"; };
        $put( 5, '<< /Type /XObject /Subtype /Image /Width 1800 /Height 2400 /BitsPerComponent 8 /ColorSpace 7 0 R /Filter [/DCTDecode] /Length 6 0 R >>' . "\nstream\n$jpeg\nendstream" );
        $put( 6, strlen( $jpeg ) );
        $put( 4, '<< /Length ' . strlen( $page ) . " >>\nstream\n$page\nendstream" );
        if ( ! $packed ) {
            foreach ( $objects as $n => $body ) $put( $n, $body );
            $xref = strlen( $s );
            $s   .= "xref\n0 8\n0000000000 65535 f \n";
            for ( $n = 1; $n < 8; $n++ ) $s .= sprintf( "%010d 00000 n \n", $at[ $n ] );
            return $s . "trailer\n<< /Size 8 /Root 1 0 R $extra >>\nstartxref\n$xref\n%%EOF\n";
        }
        $head = ''; $body = '';
        foreach ( $objects as $n => $text ) { $head .= "$n " . strlen( $body ) . ' '; $body .= "$text "; }
        $data = gzcompress( $head . $body );
        $put( 8, '<< /Type /ObjStm /N 4 /First ' . strlen( $head ) . ' /Filter /FlateDecode /Length ' . strlen( $data ) . " >>\nstream\n$data\nendstream" );
        $xref = strlen( $s );
        $rows = pack( 'CNC', 0, 0, 0 );
        $slot = array_flip( array_keys( $objects ) );
        for ( $n = 1; $n < 10; $n++ ) $rows .= isset( $slot[ $n ] ) ? pack( 'CNC', 2, 8, $slot[ $n ] ) : pack( 'CNC', 1, $n === 9 ? $xref : $at[ $n ], 0 );
        // PNG "up" predictor, as most programs write it.
        $lines = ''; $above = str_repeat( "\0", 6 );
        foreach ( str_split( $rows, 6 ) as $row ) {
            $lines .= "\2";
            for ( $i = 0; $i < 6; $i++ ) $lines .= chr( ( ord( $row[ $i ] ) - ord( $above[ $i ] ) ) & 255 );
            $above = $row;
        }
        $data = gzcompress( $lines );
        return $s . "9 0 obj\n<< /Type /XRef /Size 10 /W [1 4 1] /Root 1 0 R $extra /Filter /FlateDecode /DecodeParms << /Predictor 12 /Columns 6 >> /Length " . strlen( $data ) . " >>\nstream\n$data\nendstream\nendobj\nstartxref\n$xref\n%%EOF\n";
    };
    $photo = $jpeg();
    foreach ( [ 'plain' => false, 'packed' => true ] as $kind => $packed ) {
        $file = $directory . "$kind.pdf";
        file_put_contents( $file, $build( $photo, $packed ) );
        $r = ISXM_Pdf::compress( $file, 72 );
        $s = (string) file_get_contents( $file );
        t( "$kind file: replaced and at least half as big", ! is_wp_error( $r ) && $r['replaced'] && $r['after'] < $r['before'] / 2, json_encode( $r ) );
        t( "$kind file: the image is scaled to the page at 72 dpi", strpos( $s, '/Width 594 /Height 792' ) !== false );
        t( "$kind file: the rest is copied as it was", strpos( $s, '/I Do Q (a \) endobj) pop' ) !== false );
        $again = ISXM_Pdf::compress( $file, 72 );
        t( "$kind file: the result reads back, and a second pass leaves it alone", ! is_wp_error( $again ) && ! $again['replaced'], json_encode( $again ) );
    }
    $file = $directory . 'plain.pdf';
    $keep = [
        'A password-protected file' => $build( $photo, false, '/Encrypt << /Filter /Standard >>' ),
        'A digitally signed file'   => $build( $photo, false, '/Perms << /ByteRange [0 1 2 3] >>' ),
    ];
    foreach ( $keep as $what => $bytes ) {
        file_put_contents( $file, $bytes );
        $r = ISXM_Pdf::compress( $file, 72 );
        t( "$what is not changed", ! is_wp_error( $r ) && ! $r['replaced'] && file_get_contents( $file ) === $bytes, json_encode( $r ) );
    }
    foreach ( [ 'cut short' => substr( $build( $photo, false ), 0, -400 ), 'with wrong offsets' => str_replace( "%PDF-1.5\n", "%PDF-1.5\nxx", $build( $photo, false ) ) ] as $what => $bytes ) {
        file_put_contents( $file, $bytes );
        t( "A file $what is reported and not changed", is_wp_error( ISXM_Pdf::compress( $file, 72 ) ) && file_get_contents( $file ) === $bytes );
    }
    unlink( $directory . 'packed.pdf' );
    unlink( $directory . 'plain.pdf' );
    t( 'No temporary PDF remains after the real engine', glob( $directory . '.isxs-*' ) === [] );
}

unlink( $pdf );
unlink( $broken );
rmdir( $directory );
echo "\nTOTAL: {$GLOBALS['isxm_pass']} passed, {$GLOBALS['isxm_fail']} failed\n";
exit( $GLOBALS['isxm_fail'] === 0 ? 0 : 1 );
