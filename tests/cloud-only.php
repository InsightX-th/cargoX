<?php
/** php tests/cloud-only.php
 * "Remove Local Media" for server folders: a server folder file leaves this
 * server only once the bucket (a local fake S3) has the same bytes, stays
 * listed for File Manager as a cloud-only row, can be brought back, and
 * Media Library files whose server copy was removed are listed too.
 */
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/migrate-support.php';
require_once ISXM_PLUGIN_DIR . 'includes/class-isxm-file-manager.php';

list( $port, $log ) = isxm_start_fake_s3();
$folder = 'download/Specification/ADAM AUDIO/';

if ( ! function_exists( 'get_post_time' ) ) {
    function get_post_time( $format, $gmt, $id ) { return strtotime( $GLOBALS['isxm_t']['posts'][ $id ]->post_date_gmt ?? '2000-01-01' ); }
}

/**
 * Uploads stream to the fake S3 over cURL; HEAD / GET / DELETE go through
 * wp_remote_request(), answered here from what the fake S3 received.
 */
function cloud_http( $url, $args ) {
    global $log;
    $uri    = (string) parse_url( $url, PHP_URL_PATH );
    $method = $args['method'] ?? 'GET';
    $GLOBALS['isxm_t']['http'][] = [ 'method' => $method, 'uri' => $uri, 'url' => $url ];
    $size = null;
    foreach ( fake_log( $log ) as $row ) {
        if ( $row['method'] === 'PUT' && $row['uri'] === $uri ) $size = $row['size'];
    }
    if ( $method === 'GET' && ! empty( $args['filename'] ) ) file_put_contents( $args['filename'], 'restored' );
    if ( $method === 'HEAD' ) return [ 'response' => [ 'code' => $size === null ? 404 : 200 ], 'headers' => [ 'content-length' => (string) $size ], 'body' => '' ];
    return [ 'response' => [ 'code' => $method === 'DELETE' ? 204 : 200 ], 'headers' => [], 'body' => '' ];
}

/**
 * ListObjectsV2 for an in-memory bucket ('/media/<key>' => bytes): keys
 * in byte order, prefix, start-after and max-keys like S3. $etags
 * overrides a key's ETag (e.g. a multipart "…-2").
 */
function fake_list_response( array $objects, $url, array $etags = [] ) {
    parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
    $prefix = $q['prefix'] ?? '';
    $after  = $q['start-after'] ?? '';
    $max    = (int) ( $q['max-keys'] ?? 1000 );
    $keys   = [];
    foreach ( $objects as $path => $bytes ) {
        $key = substr( $path, strlen( '/media/' ) );
        if ( strpos( $key, $prefix ) === 0 && strcmp( $key, $after ) > 0 ) $keys[ $key ] = $bytes;
    }
    uksort( $keys, 'strcmp' );
    $more = count( $keys ) > $max;
    $xml  = '<?xml version="1.0"?><ListBucketResult><IsTruncated>' . ( $more ? 'true' : 'false' ) . '</IsTruncated>';
    foreach ( array_slice( $keys, 0, $max, true ) as $key => $bytes ) {
        $xml .= '<Contents><Key>' . htmlspecialchars( (string) $key, ENT_XML1 ) . '</Key><Size>' . strlen( $bytes ) . '</Size><ETag>&quot;' . ( $etags[ $key ] ?? md5( $bytes ) ) . '&quot;</ETag></Contents>';
    }
    if ( $more ) $xml .= '<NextContinuationToken>next</NextContinuationToken>';
    return [ 'response' => [ 'code' => 200 ], 'headers' => [], 'body' => $xml . '</ListBucketResult>' ];
}

function cloud_fixture( array $settings = [] ) {
    global $port, $folder, $log;
    file_put_contents( $log, '' ); // a fresh bucket for every case
    isxm_test_reset();
    $GLOBALS['wpdb'] = new ISXM_Migration_Test_DB();
    isxm_test_configure( [ 'endpoint' => "http://127.0.0.1:$port" ], array_merge( [ 'offload_enabled' => true, 'offload_server_folders' => 'download/',
        'remove_local' => true, 'persist_urls' => true, 'deliver_enabled' => true, 'use_prefix' => false, 'use_year_month' => true, 'use_object_version' => false ], $settings ) );
    set_transient( ISXM_Tools::DESTINATION_PROBE_TRANSIENT, 'yes' );
    $GLOBALS['isxm_t']['http_provider'] = 'cloud_http';
    $GLOBALS['isxm_t']['filters']['isxfm_cloud_exists'] = [ ISXM_Tools::class, 'cloud_target_exists' ];
    $GLOBALS['isxm_t']['filters']['isxfm_cloud_folder_guard'] = [ ISXM_Tools::class, 'cloud_folder_guard' ];
    if ( is_dir( ABSPATH . 'download' ) ) exec( 'rm -rf ' . escapeshellarg( ABSPATH . 'download' ) );
    mkdir( ABSPATH . $folder, 0777, true );
    file_put_contents( ABSPATH . $folder . 'A5X_Spec.pdf', 'pdf-a5x' );
    file_put_contents( ABSPATH . $folder . 'A7X_Spec.pdf', 'pdf-a7x' );
}

function run_folders() {
    $cursor = '0|';
    for ( $i = 0; $i < 20; $i++ ) {
        $r = ISXM_Tools::execute_batch( 'offload_folders', $cursor );
        if ( is_wp_error( $r ) || ! empty( $r['done'] ) ) return $r;
        $cursor = $r['cursor'];
    }
    return $r;
}

group( 'Server folders: upload then remove the server copy' );
cloud_fixture();
$notes = ISXM_Tools::offload_server_file( [], $folder . 'A5X_Spec.pdf' );
t( 'S1 a File Manager upload goes up and its server copy goes', ! is_file( ABSPATH . $folder . 'A5X_Spec.pdf' ) && isset( ISXM_Tools::server_manifest()[ $folder . 'A5X_Spec.pdf' ] ), json_encode( $notes ) );
t( 'S2 recorded as cloud-only with its size', ( ISXM_Tools::cloud_only()[ $folder . 'A5X_Spec.pdf' ]['size'] ?? 0 ) === 7 );
$r = run_folders();
t( 'S3 the folder run removes copies already uploaded too', ! is_file( ABSPATH . $folder . 'A7X_Spec.pdf' ) && count( ISXM_Tools::cloud_only() ) === 2, json_encode( $r ) );
$rows = ISXM_Tools::cloud_rows( rtrim( $folder, '/' ) );
t( 'S4 both are still listed, with a bucket URL', count( $rows ) === 2 && $rows[0]['cloud'] === 'server' && $rows[0]['bucket'] && strpos( $rows[0]['url'], "http://127.0.0.1:$port/media/download/Specification/ADAM%20AUDIO/" ) === 0, json_encode( $rows ) );
t( 'S5 the parent folder lists no grandchildren', ISXM_Tools::cloud_rows( 'download/Specification' ) === [] );
$found = ISXM_Tools::cloud_rows( 'download', 'a7x' );
t( 'S6 a search below finds them by name', count( $found ) === 1 && $found[0]['name'] === 'A7X_Spec.pdf' );
t( 'S7 the Offload status counts them as offloaded', ISXM_Tools::server_folder_stats()[0]['offloaded'] === 2 );
t( 'S8 a folder knows the cloud-only files at any depth below it', count( ISXM_Tools::cloud_only_under( 'download' ) ) === 2 && count( ISXM_Tools::cloud_only_under( '' ) ) === 2 );
t( 'S9 …and a file path or another folder has none', ISXM_Tools::cloud_only_under( $folder . 'A5X_Spec.pdf' ) === [] && ISXM_Tools::cloud_only_under( 'download/Spec' ) === [] );

group( 'Server folders: nothing is removed unless the bucket has it' );
cloud_fixture();
t( 'K1 HEAD 404 (never uploaded) keeps the file', ! ISXM_Tools::drop_local_copy( $folder . 'A5X_Spec.pdf' ) && is_file( ABSPATH . $folder . 'A5X_Spec.pdf' ) );
ISXM_Tools::offload_server_file( [], $folder . 'A7X_Spec.pdf' );
file_put_contents( ABSPATH . $folder . 'A7X_Spec.pdf', 'changed and longer' );
t( 'K2 a different size on the bucket keeps the file', ! ISXM_Tools::drop_local_copy( $folder . 'A7X_Spec.pdf' ) && is_file( ABSPATH . $folder . 'A7X_Spec.pdf' ) );
cloud_fixture();
ISXM_Tools::offload_server_file( [], $folder . 'A5X_Spec.pdf' ); // uploaded and removed
$GLOBALS['isxm_t']['http_provider'] = function ( $url, $args ) { return [ 'response' => [ 'code' => 403 ], 'headers' => [], 'body' => '' ]; };
ISXM_Tools::offload_server_file( [], $folder . 'A7X_Spec.pdf' ); // uploaded, HEAD cannot confirm
t( 'K5 a copy the bucket cannot confirm stays, and does not keep the hourly watch busy', is_file( ABSPATH . $folder . 'A7X_Spec.pdf' ) && ISXM_Tools::tool_total( 'offload_folders' ) === 0 );
cloud_fixture( [ 'remove_local' => false ] );
run_folders();
t( 'K3 toggle off: uploaded, kept here', is_file( ABSPATH . $folder . 'A5X_Spec.pdf' ) && count( ISXM_Tools::server_manifest() ) === 2 && ISXM_Tools::cloud_only() === [] );
cloud_fixture( [ 'persist_urls' => false, 'deliver_enabled' => false ] );
run_folders();
t( 'K4 links would break (no rewrite, no delivery): kept here', is_file( ABSPATH . $folder . 'A5X_Spec.pdf' ) && ISXM_Tools::cloud_only() === [] );

group( 'Server folders: bring back and delete' );
cloud_fixture();
run_folders();
$back = ISXM_Tools::restore_server_file( $folder . 'A5X_Spec.pdf' );
t( 'B1 brought back to where it was', $back === true && is_file( ABSPATH . $folder . 'A5X_Spec.pdf' ) && ! isset( ISXM_Tools::cloud_only()[ $folder . 'A5X_Spec.pdf' ] ), is_wp_error( $back ) ? $back->get_error_message() : '' );
run_folders();
t( 'B2 the next run keeps the brought-back file', is_file( ABSPATH . $folder . 'A5X_Spec.pdf' ) );
t( 'B3 bringing back a file that is not cloud-only is refused', is_wp_error( ISXM_Tools::restore_server_file( $folder . 'nope.pdf' ) ) );
ISXM_Tools::forget_server_file( [], $folder . 'A7X_Spec.pdf' );
$deletes = array_filter( $GLOBALS['isxm_t']['http'], function ( $r ) { return ( $r['method'] ?? '' ) === 'DELETE'; } );
t( 'B4 deleting a cloud-only file removes it from the bucket and the listing', count( $deletes ) === 1 && ISXM_Tools::cloud_rows( rtrim( $folder, '/' ) ) === [] );

group( 'Media Library files without a server copy' );
cloud_fixture();
$db = $GLOBALS['wpdb'];
isxm_test_add_post( 7, [ 'post_date_gmt' => '2025-12-01 10:00:00' ] );
update_post_meta( 7, '_wp_attached_file', '2025/12/photo.jpg' );
$db->db->exec( "INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (7,'_wp_attached_file','2025/12/photo.jpg')" );
update_post_meta( 7, '_wp_attachment_metadata', [ 'file' => '2025/12/photo.jpg', 'filesize' => 900, 'sizes' => [ 'medium' => [ 'file' => 'photo-300x200.jpg', 'filesize' => 120 ] ] ] );
update_post_meta( 7, ISXM_Offload::META_KEY, [ 'bucket' => 'media', 'endpoint' => "http://127.0.0.1:$port", 'base_key' => 'wp-content/uploads/2025/12/', 'files' => [ 'photo.jpg', 'photo-300x200.jpg' ] ] );
@mkdir( ISXM_TEST_UPLOADS . '/2025/12', 0777, true );
@unlink( ISXM_TEST_UPLOADS . '/2025/12/photo.jpg' );
file_put_contents( ISXM_TEST_UPLOADS . '/2025/12/photo-300x200.jpg', 'still here' );
$rows = ISXM_Tools::cloud_rows( 'wp-content/uploads/2025/12' );
t( 'M1 the removed file is listed, the one still here is not', count( $rows ) === 1 && $rows[0]['name'] === 'photo.jpg' && $rows[0]['cloud'] === 'media' && $rows[0]['id'] === 7, json_encode( $rows ) );
t( 'M2 with its size from the metadata and its bucket URL', $rows && $rows[0]['size'] === 900 && substr( $rows[0]['url'], -strlen( '2025/12/photo.jpg' ) ) === '2025/12/photo.jpg' );
t( 'M3 not listed in the year folder', ISXM_Tools::cloud_rows( 'wp-content/uploads/2025' ) === [] );
t( 'M4 found by a search from the site root', count( ISXM_Tools::cloud_rows( '', 'photo' ) ) === 1 );
t( 'M5 bring back refuses a file of another attachment', is_wp_error( ISXM_Tools::restore_media_file( 'wp-content/uploads/2025/12/photo.jpg', 8 ) ) );
@unlink( ISXM_TEST_UPLOADS . '/2025/12/photo-300x200.jpg' );

group( 'File Manager conflicts, access and folder operations' );
cloud_fixture();
run_folders();
$fs = new ISXM_File_Manager( ABSPATH, false, 'download', false, false );
$dir = rtrim( $folder, '/' );
$copy = static function ( $from, $to ) { return copy( $from, $to ); };
$upload = tempnam( sys_get_temp_dir(), 'isxs-upload-' );
file_put_contents( $upload, 'replacement' );
file_put_contents( ABSPATH . $folder . 'local.pdf', 'local' );
$target = $folder . 'A5X_Spec.pdf';
$exists = static function ( $result ) { return is_wp_error( $result ) && $result->get_error_code() === 'isxfm_exists'; };
$puts = count( fake_log( $log ) );
t( 'Uploading without confirmation sees the bucket-only name as taken', $exists( $fs->upload( $dir, 'A5X_Spec.pdf', $upload, false, $copy ) ) && ! is_file( ABSPATH . $target ) && count( fake_log( $log ) ) === $puts );
t( 'Renaming onto a bucket-only file is refused', $exists( $fs->rename( $folder . 'local.pdf', 'A5X_Spec.pdf' ) ) && is_file( ABSPATH . $folder . 'local.pdf' ) );
t( 'An explicitly confirmed upload can replace a bucket-only server file', ! is_wp_error( $fs->upload( $dir, 'A5X_Spec.pdf', $upload, true, $copy ) ) && file_get_contents( ABSPATH . $target ) === 'replacement' );
unlink( ABSPATH . $target );
unlink( $upload );
$secret = [ 'db.sql', 'debug.log', 'wp-config-old.txt' ];
foreach ( $secret as $name ) ISXM_Tools::cloud_only_merge( [ $folder . $name => [ 'size' => 1, 'mtime' => 1 ] ] );
$visible = array_column( ISXM_Tools::cloud_rows( $dir, '', 500, $fs ), 'name' );
t( 'Both listing and search respect each cloud file’s read rules',
    ! array_intersect( $secret, $visible ) && in_array( 'A5X_Spec.pdf', $visible, true )
    && ISXM_Tools::cloud_rows( 'download', 'debug', 500, $fs ) === [] );
$before = count( $GLOBALS['isxm_t']['http'] );
t( 'Cloud delete and restore check changeable on the file', is_wp_error( ISXM_Tools::delete_cloud_file( $fs, $folder . 'db.sql' ) )
    && is_wp_error( ISXM_Tools::restore_cloud_file( $fs, $folder . 'wp-config-old.txt' ) ) && count( $GLOBALS['isxm_t']['http'] ) === $before );
$read_only = new ISXM_File_Manager( ABSPATH, true, 'download', false, false );
$deny_delete = ISXM_Tools::delete_cloud_file( $read_only, $target );
$deny_restore = ISXM_Tools::restore_cloud_file( $read_only, $target );
t( 'Cloud files can be readable while both mutations require write access', in_array( 'A5X_Spec.pdf', array_column( ISXM_Tools::cloud_rows( $dir, '', 500, $read_only ), 'name' ), true )
    && is_wp_error( $deny_delete ) && $deny_delete->get_error_code() === 'isxfm_read_only'
    && is_wp_error( $deny_restore ) && $deny_restore->get_error_code() === 'isxfm_read_only'
    && count( $GLOBALS['isxm_t']['http'] ) === $before );
t( 'Folder deletion cannot bypass changeable on cloud children', is_wp_error( ISXM_Tools::cloud_delete_children( $fs, $dir ) ) );
$blocked = static function ( $result ) { return is_wp_error( $result ) && $result->get_error_code() === 'isxfm_cloud_inside'; };
t( 'Folder copy, duplicate, rename and move all guard cloud children', $blocked( $fs->copy( $dir, 'download' ) )
    && $blocked( $fs->duplicate( $dir ) ) && $blocked( $fs->rename( $dir, 'another' ) ) && $blocked( $fs->move( $dir, 'download' ) )
    && ! is_dir( ABSPATH . 'download/ADAM AUDIO' ) && ! is_dir( ABSPATH . $dir . ' copy' ) );
unlink( ABSPATH . $folder . 'local.pdf' );
rmdir( ABSPATH . $dir );
t( 'Search still shows cloud files after FTP removes their parent', count( ISXM_Tools::cloud_rows( 'download', 'a5x', 500, $fs ) ) === 1 );
$outside = new ISXM_File_Manager( ABSPATH, false, 'wp-content', false, false );
t( 'A missing parent does not let cloud files escape the jail', is_wp_error( ISXM_Tools::restore_cloud_file( $outside, $target ) ) );
t( 'Restore recreates the missing parent inside the jail', ISXM_Tools::restore_cloud_file( $fs, $target ) === [ 'path' => $target ] && is_file( ABSPATH . $target ) );
t( 'Delete of a permitted cloud file goes through', ISXM_Tools::delete_cloud_file( $fs, $folder . 'A7X_Spec.pdf' ) !== null
    && ! isset( ISXM_Tools::cloud_only()[ $folder . 'A7X_Spec.pdf' ] ) );

group( 'Persist-only server copies wait for the database rewrite' );
foreach ( [ 'offload_folders' => '0|', 'offload' => 'upload|0' ] as $tool => $start ) {
    cloud_fixture( [ 'deliver_enabled' => false, 'offload_media_library' => false ] );
    $db = $GLOBALS['wpdb'];
    $url = home_url( '/' ) . str_replace( ' ', '%20', $folder . 'A5X_Spec.pdf' );
    $db->insert( $db->posts, [ 'ID' => 1, 'post_content' => $url ] );
    ISXM_Tools::offload_server_file( [], $folder . 'A5X_Spec.pdf' );
    $next = ISXM_Tools::execute_batch( $tool, $start );
    t( "$tool keeps both copies local during upload", ! is_wp_error( $next ) && ! $next['done'] && is_file( ABSPATH . $folder . 'A5X_Spec.pdf' )
        && is_file( ABSPATH . $folder . 'A7X_Spec.pdf' ) && $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=1' ) === $url );
    $db->fail_write = true;
    $failure = ISXM_Tools::execute_batch( $tool, $next['cursor'] );
    t( "$tool keeps the local files when the rewrite fails", is_wp_error( $failure ) && is_file( ABSPATH . $folder . 'A5X_Spec.pdf' ) );
    $db->fail_write = false;
    $next = ISXM_Tools::execute_batch( $tool, $next['cursor'] );
    t( "$tool commits the bucket URL before local cleanup",
        ! is_wp_error( $next ) && ! $next['done'] && strpos( $next['cursor'], 'cleanup|' ) !== false
        && is_file( ABSPATH . $folder . 'A5X_Spec.pdf' ) && $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=1' ) !== $url );
    file_put_contents( ABSPATH . $folder . 'late.pdf', 'arrived after rewrite' );
    ISXM_Tools::offload_server_file( [], $folder . 'late.pdf' );
    $next = ISXM_Tools::execute_batch( $tool, $next['cursor'] );
    t( "$tool removes eligible local copies and keeps files uploaded after the rewrite began", ! is_wp_error( $next ) && $next['done']
        && ! file_exists( ABSPATH . $folder . 'A5X_Spec.pdf' ) && ! file_exists( ABSPATH . $folder . 'A7X_Spec.pdf' ) && is_file( ABSPATH . $folder . 'late.pdf' ) );
}

group( 'Server cloud files retain their bucket and endpoint' );
cloud_fixture();
run_folders();
$legacy = $folder . 'legacy.pdf';
ISXM_Tools::cloud_only_merge( [ $legacy => [ 'size' => 1, 'mtime' => 1 ] ] );
ISXM_Tools::pin_legacy_cloud_destination( [] );
isxm_test_configure( [ 'endpoint' => 'https://new.example.test', 'bucket' => 'replacement' ], ISXM_Settings::all() );
$rows = array_column( ISXM_Tools::cloud_rows( $dir ), 'url', 'name' );
$original = "http://127.0.0.1:$port/media/download/";
$site_link = home_url( '/' ) . str_replace( ' ', '%20', $folder . 'A5X_Spec.pdf' );
t( 'Cloud rows and links use their original endpoint and bucket after a switch',
    strpos( $rows['A5X_Spec.pdf'] ?? '', $original ) === 0 && strpos( $rows['legacy.pdf'] ?? '', $original ) === 0
    && ( ISXM_Tools::server_url_map( $site_link )[ $site_link ] ?? null ) === $rows['A5X_Spec.pdf'] );
$back = ISXM_Tools::restore_server_file( $folder . 'A5X_Spec.pdf' );
ISXM_Tools::forget_server_file( [], $folder . 'A7X_Spec.pdf' );
$http = array_column( $GLOBALS['isxm_t']['http'], 'url', 'method' );
t( 'Restore and delete both address the original bucket over its original endpoint',
    $back === true && strpos( $http['GET'] ?? '', $original ) === 0 && strpos( $http['DELETE'] ?? '', $original ) === 0 );

group( 'Large Media Library folder listing' );
cloud_fixture();
$upload_dir = 'wp-content/uploads/cloud-list';
wp_mkdir_p( ABSPATH . $upload_dir );
$db = $GLOBALS['wpdb'];
for ( $id = 1; $id <= 505; $id++ ) {
    $name = "photo-$id.jpg";
    $file = 'cloud-list/' . $name;
    isxm_test_add_post( $id, [] );
    update_post_meta( $id, '_wp_attached_file', $file );
    update_post_meta( $id, ISXM_Offload::META_KEY, [ 'bucket' => 'media', 'endpoint' => "http://127.0.0.1:$port", 'base_key' => 'cloud-list/', 'files' => [ $name ] ] );
    $db->insert( $db->postmeta, [ 'post_id' => $id, 'meta_key' => '_wp_attached_file', 'meta_value' => $file ] );
}
$rows = ISXM_Tools::cloud_rows( $upload_dir );
t( 'Listing includes attachment files after the 500th row', count( $rows ) === 505 && end( $rows )['name'] === 'photo-505.jpg' );
t( 'Search still limits candidates', count( ISXM_Tools::cloud_rows( $upload_dir, 'photo' ) ) === 500 );
t( 'An attachment beyond the search cap reserves its name and blocks a folder copy',
    ISXM_Tools::cloud_target_exists( false, $upload_dir . '/photo-505.jpg', false )
    && $blocked( ISXM_Tools::cloud_folder_guard( null, $upload_dir ) ) );
@rmdir( ABSPATH . $upload_dir );

group( 'Manual server-folder cleanup' );
cloud_fixture( [ 'deliver_enabled' => false, 'persist_urls' => true, 'remove_local' => false ] );
$db = $GLOBALS['wpdb'];
$first = $folder . 'A5X_Spec.pdf';
$second = $folder . 'A7X_Spec.pdf';
$missing = $folder . 'missing.pdf';
$late = $folder . 'changed.pdf';
$neighbor = 'download/Specification/neighbor.pdf';
foreach ( [ $missing, $late, $neighbor ] as $path ) file_put_contents( ABSPATH . $path, 'verified' );
$objects = [ '/media/' . $first => 'pdf-a5x', '/media/' . $second => 'wrong!!',
    '/media/' . $late => 'verified', '/media/' . $neighbor => 'verified' ];
$remote_methods = [];
$listings = 0;
$GLOBALS['isxm_t']['http_provider'] = static function ( $url, $args ) use ( &$objects, &$remote_methods, &$listings ) {
    $key = rawurldecode( (string) parse_url( $url, PHP_URL_PATH ) );
    $method = $args['method'] ?? 'GET';
    if ( strpos( $url, 'list-type=2' ) !== false ) { $listings++; return fake_list_response( $objects, $url ); }
    $remote_methods[] = $method;
    if ( ! isset( $objects[ $key ] ) ) return [ 'response' => [ 'code' => 404 ], 'headers' => [], 'body' => '' ];
    $content = $objects[ $key ];
    if ( $method === 'GET' && isset( $args['filename'] ) ) file_put_contents( $args['filename'], $content );
    return [ 'response' => [ 'code' => 200 ],
        'headers' => [ 'content-length' => (string) strlen( $content ), 'etag' => '"' . md5( $content ) . '"' ], 'body' => '' ];
};
$is_site_url = static function ( $path ) { return home_url( '/' ) . str_replace( ' ', '%20', $path ); };
$original_links = $is_site_url( $first ) . ' ' . $is_site_url( $second ) . ' ' . $is_site_url( $neighbor );
$db->insert( $db->posts, [ 'ID' => 1, 'post_content' => $original_links ] );
t( 'Manual cleanup rejects unconfigured, parent and traversal paths', is_wp_error( ISXM_Tools::server_cleanup_cursor( 'wp-content' ) )
    && is_wp_error( ISXM_Tools::server_cleanup_cursor( 'download/../wp-content' ) ) && is_wp_error( ISXM_Tools::server_cleanup_cursor( '' ) ) );
$file_count = count( ISXM_Tools::server_folder_files( $folder ) );
$job = ISXM_Job::start( 'clean_server_local', $file_count, ISXM_Tools::server_cleanup_cursor( $folder ) );
$batch = ISXM_Tools::execute_batch( $job->tool, $job->cursor );
$job->record_batch( $batch['processed'], $batch['cursor'], $batch['errors'] );
t( 'Manual cleanup works with automatic removal off and skips missing and same-size different bytes',
    $job->cursor['phase'] === 'rewriting' && $job->error_count === 2 && isset( $job->cursor['files'][ $first ] )
    && ! isset( $job->cursor['files'][ $second ] ) && is_file( ABSPATH . $first ) );
$db->fail_write = true;
t( 'Manual cleanup keeps all local files if rewriting fails', is_wp_error( ISXM_Tools::execute_batch( $job->tool, $job->cursor ) )
    && is_file( ABSPATH . $first ) && is_file( ABSPATH . $late ) );
$db->fail_write = false;
$batch = ISXM_Tools::execute_batch( $job->tool, $job->cursor );
$job->record_batch( $batch['processed'], $batch['cursor'], $batch['errors'] );
$links = $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=1' );
t( 'Manual rewrite covers encoded folder names and leaves skipped and neighboring links alone',
    $job->cursor['phase'] === 'cleanup' && $links !== $original_links && strpos( $links, $is_site_url( $first ) ) === false
    && strpos( $links, '/media/download/Specification/ADAM%20AUDIO/A5X_Spec.pdf' ) !== false
    && strpos( $links, $is_site_url( $second ) ) !== false && strpos( $links, $is_site_url( $neighbor ) ) !== false );
$objects[ '/media/' . $late ] = 'modified';
$cleanup_checkpoint = $job->cursor;
$batch = ISXM_Tools::execute_batch( $job->tool, $job->cursor );
$job->record_batch( $batch['processed'], $batch['cursor'], $batch['errors'] );
t( 'Manual cleanup keeps intervening changes and never writes to or deletes objects from the bucket',
    $batch['done'] && ! is_file( ABSPATH . $first ) && is_file( ABSPATH . $second ) && is_file( ABSPATH . $missing )
    && is_file( ABSPATH . $late ) && is_file( ABSPATH . $neighbor )
    && array_diff( $remote_methods, [ 'GET', 'HEAD' ] ) === []
    && isset( ISXM_Tools::cloud_only()[ $first ] ) && $objects[ '/media/' . $first ] === 'pdf-a5x' );
t( 'Manual cleanup reports the selected folder, actual deletions, bytes and skips',
    $job->cursor['bytes'] === 7 && $job->cursor['deleted'] === 1 && $job->error_count === 3 && $job->to_payload()['server_cleanup']['folder'] === $folder );
$replayed = ISXM_Tools::execute_batch( $job->tool, $cleanup_checkpoint );
t( 'Replaying cleanup from before the unlink recovers the deletion count', $replayed['done'] && $replayed['cursor']['deleted'] === 1 );
cloud_fixture( [ 'deliver_enabled' => false, 'persist_urls' => false, 'remove_local' => false ] );
t( 'Manual cleanup requires a URL delivery mode', is_wp_error( ISXM_Tools::precheck_tool( 'clean_server_local' ) ) );

group( 'Manual cleanup verifies from listings, not downloads' );
cloud_fixture( [ 'deliver_enabled' => true, 'persist_urls' => false, 'remove_local' => false ] );
$big = 'download/Big/';
@mkdir( ABSPATH . $big, 0777, true );
$objects = [];
for ( $n = 1; $n <= 2300; $n++ ) {
    $path = $big . sprintf( 'f%04d.pdf', $n );
    file_put_contents( ABSPATH . $path, "pdf-$n" );
    $objects[ '/media/' . $path ] = "pdf-$n";
}
$same_size = $big . 'f0500.pdf';
$objects[ '/media/' . $same_size ] = 'pdf-5x0';   // same size, other bytes
$multipart = $big . 'f1000.pdf';                 // ETag that is not an MD5
$vanishes  = $big . 'f2000.pdf';                 // gone before the cleanup phase
$calls = [];
$GLOBALS['isxm_t']['http_provider'] = static function ( $url, $args ) use ( &$objects, &$calls, $multipart ) {
    $method = $args['method'] ?? 'GET';
    if ( strpos( $url, 'list-type=2' ) !== false ) { $calls[] = 'LIST'; return fake_list_response( $objects, $url, [ $multipart => md5( 'x' ) . '-2' ] ); }
    $calls[] = $method;
    $key = rawurldecode( (string) parse_url( $url, PHP_URL_PATH ) );
    if ( ! isset( $objects[ $key ] ) ) return [ 'response' => [ 'code' => 404 ], 'headers' => [], 'body' => '' ];
    if ( $method === 'GET' && isset( $args['filename'] ) ) file_put_contents( $args['filename'], $objects[ $key ] );
    return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-length' => (string) strlen( $objects[ $key ] ), 'etag' => '"' . md5( 'x' ) . '-2"' ], 'body' => '' ];
};
$job = ISXM_Job::start( 'clean_server_local', 2300, ISXM_Tools::server_cleanup_cursor( $big ) );
$verified_seen = 0;
for ( $round = 0; $round < 50 && $job->cursor['phase'] === 'verifying'; $round++ ) {
    $batch = ISXM_Tools::execute_batch( $job->tool, $job->cursor );
    if ( is_wp_error( $batch ) ) break;
    $verified_seen += $batch['processed'];
    $job->record_batch( $batch['processed'], $batch['cursor'], $batch['errors'] );
}
t( 'L1 every file is counted while verifying, so the bar moves', $verified_seen === 2300, (string) $verified_seen );
t( 'L2 2,300 files are verified with 3 listing pages and no per-file request but the multipart one',
    count( array_keys( $calls, 'LIST', true ) ) === 3 && count( array_keys( $calls, 'GET', true ) ) === 1 && count( array_keys( $calls, 'HEAD', true ) ) === 2, json_encode( array_count_values( $calls ) ) );
t( 'L3 same size but other bytes is not approved; the multipart one is, by its bytes',
    ! isset( $job->cursor['files'][ $same_size ] ) && isset( $job->cursor['files'][ $multipart ] ) && count( $job->cursor['files'] ) === 2299 );
unset( $objects[ '/media/' . $vanishes ] );
$calls = [];
for ( $round = 0; $round < 50; $round++ ) {
    $batch = ISXM_Tools::execute_batch( $job->tool, $job->cursor );
    if ( is_wp_error( $batch ) ) break;
    $job->record_batch( $batch['processed'], $batch['cursor'], $batch['errors'] );
    if ( ! empty( $batch['done'] ) ) break;
}
$left = array_values( array_filter( glob( ABSPATH . $big . '*.pdf' ), 'is_file' ) );
t( 'L4 the cleanup lists again instead of a HEAD per file', count( array_keys( $calls, 'HEAD', true ) ) === 0 && count( array_keys( $calls, 'LIST', true ) ) === 3, json_encode( array_count_values( $calls ) ) );
t( 'L5 everything confirmed goes; the mismatch and the vanished object stay', count( $left ) === 2
    && is_file( ABSPATH . $same_size ) && is_file( ABSPATH . $vanishes ) && $job->cursor['deleted'] === 2298, count( $left ) . ' left, ' . $job->cursor['deleted'] . ' deleted' );
exec( 'rm -rf ' . escapeshellarg( ABSPATH . $big ) );

function fake_log( $log ) {
    return array_map( function ( $l ) { return json_decode( $l, true ); }, is_file( $log ) ? file( $log ) : [] );
}

// Shared temp site root: other suites build their own download/ tree.
exec( 'rm -rf ' . escapeshellarg( ABSPATH . 'download' ) );

echo "\n========================================\n";
echo "TOTAL: {$GLOBALS['isxm_pass']} passed, {$GLOBALS['isxm_fail']} failed\n";
exit( $GLOBALS['isxm_fail'] === 0 ? 0 : 1 );
