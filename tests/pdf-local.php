<?php
/** Focused offline PDF checks; no Storage server or Ghostscript binary needed. */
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
    return function ( $command ) {
        if ( ! preg_match( "#-sOutputFile='([^']+)' '([^']+)'#", $command, $paths ) ) return 1;
        if ( strpos( $paths[2], 'broken.pdf' ) !== false ) return 1;
        file_put_contents( $paths[1], '%PDF-' . str_repeat( 's', 395 ) );
        return 0;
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

unlink( $pdf );
unlink( $broken );
rmdir( $directory );
echo "\nTOTAL: {$GLOBALS['isxm_pass']} passed, {$GLOBALS['isxm_fail']} failed\n";
exit( $GLOBALS['isxm_fail'] === 0 ? 0 : 1 );
