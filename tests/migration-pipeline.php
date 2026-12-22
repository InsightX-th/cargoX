<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/migrate-support.php';
function pipeline_step( $budget = 15 ) { return ISXM_Migrate_Queue::step( ISXM_Job::get( 'migrate' ), $budget ); }
function pipeline_drain() {
    for ( $i = 0; $i < 200; $i++ ) {
        $r = pipeline_step();
        if ( is_wp_error( $r ) ) throw new RuntimeException( $r->get_error_message() );
        if ( $r['done'] ) return;
    }
    throw new RuntimeException( 'Pipeline did not settle' );
}
group( 'One final migration rewrite' );
$job = migration_fixture( 3 ); $db = $GLOBALS['wpdb'];
$old = 'https://example.com/wp-content/uploads/m1.jpg';
$db->db->exec( 'INSERT INTO wp_posts VALUES(1,' . $db->db->quote( serialize( [ 'image' => $old ] ) ) . ',' . $db->db->quote( $old ) . ')' );
$local = ISXM_TEST_UPLOADS . '/m1.jpg'; file_put_contents( $local, 'existing local' );
pipeline_step();
t( 'Index built before source traversal', ISXM_Job::get( 'migrate' )->migration['stage'] === 'transfer' );
pipeline_step();
t( 'All object units committed before final rewrite', ISXM_Job::get( 'migrate' )->processed === 3 && ISXM_Job::get( 'migrate' )->migration['stage'] === 'rewrite' );
t( 'Local media retained before final rewrite', is_file( $local ) );
t( 'Content is unchanged during transfer', strpos( $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=1' ), $old ) !== false );
$db->fail_write = true; $r = pipeline_step();
t( 'Rewrite failure retains cursor and local media', is_wp_error( $r ) && is_file( $local ) && ISXM_Job::get( 'migrate' )->migration['rewrite']['after'] === 0 );
$db->fail_write = false;
pipeline_drain();
t( 'Final pass rewrites serialized content and GUID', strpos( $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=1' ), 's3.example.test' ) !== false && strpos( $db->get_var( 'SELECT guid FROM wp_posts WHERE ID=1' ), 's3.example.test' ) !== false );
t( 'Cleanup removes original local only after rewrite', ! is_file( $local ) );
pipeline_step(); t( 'Completed checkpoint cannot recount', ISXM_Job::get( 'migrate' )->processed === 3 );

group( 'Index reads only attached-file meta' );
migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
for ( $i = 1; $i <= 5; $i++ ) $db->db->exec( "INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES ($i,'_wp_attached_file','old$i.jpg'),($i,'_other','x'),($i,'_wp_attached_file','f$i.jpg')" );
$after = 0; $windows = 0;
do { $w = ISXM_Migration_Store::index_window( $after, 3 ); ISXM_Migration_Store::index_paths( $w['rows'] ); $after = $w['after']; $windows++; } while ( ! $w['done'] );
t( 'Other meta keys are skipped', $windows === 4 );
t( 'Every attachment indexed with its latest path', ISXM_Migration_Store::resolve( [ 'f1.jpg', 'f5.jpg', 'old1.jpg' ] ) === [ 'f1.jpg' => 1, 'f5.jpg' => 5 ] );

group( 'A changed mapping replaces the old one instead of stopping the run' );
migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
$old = 'https://example.com/wp-content/uploads/2025/01/x.jpg';
ISXM_Migration_Store::put( 'conflict', 'url', $old, [ 'old' => $old, 'new' => 'https://cdn.test/11111111/x.jpg' ] );
$id = $db->get_var( "SELECT id FROM wp_isxs_migration_work WHERE run_id='conflict'" );
$thrown = null;
try { ISXM_Migration_Store::put( 'conflict', 'url', $old, [ 'old' => $old, 'new' => 'https://cdn.test/22222222/x.jpg' ] ); } catch ( RuntimeException $e ) { $thrown = $e->getMessage(); }
t( 'No exception on a changed mapping', $thrown === null, (string) $thrown );
t( 'Newest mapping stored, row id kept', $db->get_var( "SELECT id FROM wp_isxs_migration_work WHERE run_id='conflict'" ) === $id
    && ISXM_Migration_Store::url_map( 'conflict', $old )[ $old ] === 'https://cdn.test/22222222/x.jpg' );

group( 'Several version folders of one file: keep the live one' );
migration_fixture( 2 ); $db = $GLOBALS['wpdb'];
$keys = [ 'v100/m1.jpg', 'v200/m1.jpg', 'v100/m2.jpg' ];
$scan = function ( array $modified = [] ) use ( &$keys ) {
    $GLOBALS['isxm_t']['http_provider'] = function () use ( $keys, $modified ) { return migration_listing( $keys, '', $modified ); };
    return ISXM_Migrate::scan_source_batch( '' );
};
$page = $scan();
t( 'No dates, no WP Offload data: both copies kept (item reports the collision, no guessing)', array_keys( $page['items'][1] ) === [ 'v100/m1.jpg', 'v200/m1.jpg' ] );
$page = $scan( [ 'v100/m1.jpg' => 1000, 'v200/m1.jpg' => 2000, 'v100/m2.jpg' => 1000 ] );
t( 'Newest LastModified wins', array_keys( $page['items'][1] ) === [ 'v200/m1.jpg' ], json_encode( $page['items'] ) );
t( 'Attachments without duplicates untouched', array_keys( $page['items'][2] ) === [ 'v100/m2.jpg' ] );
$db->db->exec( 'CREATE TABLE wp_as3cf_items (id INTEGER PRIMARY KEY, bucket TEXT, path TEXT, source_type TEXT, source_id INTEGER)' );
$db->db->exec( "INSERT INTO wp_as3cf_items(bucket,path,source_type,source_id) VALUES ('media','v100/m1.jpg','media-library',1)" );
$page = $scan( [ 'v100/m1.jpg' => 1000, 'v200/m1.jpg' => 2000 ] );
t( 'WP Offload Media\'s recorded folder beats a newer stray copy', array_keys( $page['items'][1] ) === [ 'v100/m1.jpg' ], json_encode( $page['items'] ) );
$db->db->exec( "UPDATE wp_as3cf_items SET path = 'v200/m1.jpg'" );
$keys = [ 'v100/m1.jpg', 'v100/m2.jpg' ]; // the live copy is on the NEXT page
$page = $scan();
t( 'A page holding only stale copies sends nothing for that item', ! isset( $page['items'][1] ) && isset( $page['items'][2] ) );
t( 'Dropped keys still count as scanned objects', $page['scanned_keys'] === 2 );
$db->db->exec( "UPDATE wp_as3cf_items SET bucket = 'other-bucket'" );
$page = $scan();
t( 'Rows for another bucket are ignored', isset( $page['items'][1] ) );

group( 'A failing GUID is an item error; the run still completes' );
$job = migration_fixture( 2 ); $db = $GLOBALS['wpdb'];
foreach ( [ 1, 2 ] as $i ) $db->db->exec( "INSERT INTO wp_posts VALUES($i,'','https://example.com/wp-content/uploads/m$i.jpg')" );
$db->fail_guid = true;
pipeline_drain();
$db->fail_guid = false;
$job = ISXM_Job::get( 'migrate' );
t( 'Run reaches complete despite GUID write failures', $job->migration['stage'] === 'complete' );
t( 'Each failed GUID is reported per item', $job->error_count === 2 && strpos( implode( ' ', $job->errors ), 'GUID' ) !== false, json_encode( $job->errors ) );

group( 'Only key/URL settings guard a run, and a stop names them' );
$job = migration_fixture( 3 );
$set = function ( array $over ) {
    $GLOBALS['isxm_t']['options']['isxs_settings'] = array_merge( $GLOBALS['isxm_t']['options']['isxs_settings'], $over );
    ISXM_Settings::flush_cache();
};
pipeline_step(); // index
$set( [ 'assets_enabled' => true, 'assets_cdn_domain' => 'cdn.example.test', 'offload_enabled' => true ] );
$r = pipeline_step();
t( 'Toggling Asset URLs / auto-offload mid-run does not stop it', ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : '' );
$set( [ 'cdn_domain' => 'media.example.test' ] );
$r = pipeline_step();
t( 'Changing the CDN domain stops the run and names it', is_wp_error( $r ) && strpos( $r->get_error_message(), 'cdn_domain "" -> "media.example.test"' ) !== false, is_wp_error( $r ) ? $r->get_error_message() : 'no error' );
$set( [ 'cdn_domain' => '' ] );
t( 'Restoring it lets the run continue', ! is_wp_error( pipeline_step() ) );

group( 'A run started by an older version (whole-settings hash) still resumes' );
$job = migration_fixture( 3 );
pipeline_step(); pipeline_step();
$j = ISXM_Job::get( 'migrate' );
unset( $j->migration['settings'] );
$j->migration['configuration'] = 'hash-written-by-0.2.18-before-assets-was-toggled';
$j->save();
$r = pipeline_step();
t( 'Hash mismatch from an unrelated setting is accepted when the URLs still match', ! is_wp_error( $r ) && isset( ISXM_Job::get( 'migrate' )->migration['settings'] ), is_wp_error( $r ) ? $r->get_error_message() : '' );
$j = ISXM_Job::get( 'migrate' );
unset( $j->migration['settings'] ); $j->migration['configuration'] = 'stale'; $j->save();
$GLOBALS['isxm_t']['options']['isxs_connections']['custom']['bucket'] = 'another-bucket'; ISXM_Settings::flush_cache();
$r = pipeline_step();
t( 'A changed destination bucket is still refused', is_wp_error( $r ) && $r->get_error_code() === 'isxs_migration_settings' );

group( 'Finalize shows progress and checkpoints per chunk' );
$job = migration_fixture( 3 );
$writes = 0; $seen = [];
$GLOBALS['isxm_t']['on_option_write'] = function ( $key, $value ) use ( &$writes, &$seen ) {
    if ( $key !== 'isxs_job_migrate' ) return;
    if ( in_array( $value['migration']['stage'] ?? '', [ 'guid', 'cleanup' ], true ) ) { $writes++; if ( ! empty( $value['activity']['finalize'] ) ) $seen[] = $value['activity']['finalize']; }
};
$entries = [];
for ( $i = 0; $i < 250; $i++ ) $entries[ "/nowhere/$i.jpg" ] = [ 'path' => "/nowhere/$i.jpg", 'hash' => 'x', 'covered' => true ];
ISXM_Migration_Store::put_many( ISXM_Job::get( 'migrate' )->run_id, 'cleanup', $entries );
pipeline_drain();
unset( $GLOBALS['isxm_t']['on_option_write'] );
$last = end( $seen );
t( 'Card gets done/total for the finalize stage', $last && $last['total'] >= 250 && $last['done'] >= 200 && $last['done'] <= $last['total'], json_encode( $last ) );
t( 'One checkpoint per 100-row chunk, not one per row', $writes <= 8, (string) $writes );

group( 'Sizes of big (-scaled) and EXIF-rotated images are migrated too' );
migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
$db->db->exec( "INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (1,'_wp_attached_file','big-scaled.jpg'),(2,'_wp_attached_file','rot-rotated.jpg')" );
$GLOBALS['isxm_t']['http_provider'] = function () {
    return migration_listing( [ 'big.jpg', 'big-1536x1536.jpg', 'big-300x200.jpg', 'big-scaled.jpg', 'big-scaled-800x800.jpg', 'rot.jpg', 'rot-150x150.jpg', 'rot-rotated.jpg', 'nobody-uses-this.jpg' ] );
};
$page = ISXM_Migrate::scan_source_batch( '' );
t( 'Original and every size of the -scaled image belong to it', array_keys( $page['items'][1] ?? [] ) === [ 'big.jpg', 'big-1536x1536.jpg', 'big-300x200.jpg', 'big-scaled.jpg', 'big-scaled-800x800.jpg' ], json_encode( $page['items'] ) );
t( 'Same for -rotated', array_keys( $page['items'][2] ?? [] ) === [ 'rot.jpg', 'rot-150x150.jpg', 'rot-rotated.jpg' ] );
t( 'Objects no attachment uses are reported, not silently dropped', $page['unmatched'] === [ 'nobody-uses-this.jpg' ] );
$job = migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
$db->db->exec( "INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (1,'_wp_attached_file','m1.jpg')" );
$GLOBALS['isxm_t']['http_provider'] = function () { return migration_listing( [ 'm1.jpg', 'stray-1.jpg', 'stray-2.jpg' ] ); };
pipeline_drain();
$sk = ISXM_Job::get( 'migrate' )->migration['skipped'] ?? [];
t( 'The run keeps a count and sample of unmatched objects', ( $sk['count'] ?? 0 ) === 2 && $sk['sample'] === [ 'stray-1.jpg', 'stray-2.jpg' ], json_encode( $sk ) );

group( 'Re-run: one listing per migrated item, only missing sizes move' );
$job = migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
list( $s3port ) = isxm_start_fake_s3(); // uploads stream through real cURL
$GLOBALS['isxm_t']['options']['isxs_connections']['custom']['endpoint'] = "http://127.0.0.1:$s3port"; ISXM_Settings::flush_cache();
$db->db->exec( "INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (1,'_wp_attached_file','p-scaled.jpg')" );
isxm_test_add_post( 1, [] ); update_post_meta( 1, '_wp_attached_file', 'p-scaled.jpg' );
ISXM_Offload::set_record( 1, [ 'bucket' => 'media', 'endpoint' => "http://127.0.0.1:$s3port", 'base_key' => '19000009/', 'version' => '19000009', 'files' => [ 'p-scaled.jpg', 'p-scaled-800x800.jpg' ] ] );
$lists = 0; $gets = [];
$GLOBALS['isxm_t']['http_provider'] = function ( $url, $args ) use ( &$lists, &$gets ) {
    parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $q );
    if ( isset( $q['list-type'] ) && ( $q['prefix'] ?? '' ) === '19000009/' ) { $lists++; return migration_listing( [ '19000009/p-scaled.jpg', '19000009/p-scaled-800x800.jpg' ] ); }
    if ( isset( $q['list-type'] ) && ! empty( $q['prefix'] ) ) return migration_listing( [ $q['prefix'] ] );
    if ( isset( $q['list-type'] ) ) return migration_listing( [ 'p.jpg', 'p-1536x1536.jpg', 'p-scaled.jpg', 'p-scaled-800x800.jpg' ] );
    if ( ( $args['method'] ?? 'GET' ) === 'GET' ) { $gets[] = basename( parse_url( $url, PHP_URL_PATH ) ); if ( ! empty( $args['filename'] ) ) file_put_contents( $args['filename'], 'x' ); }
    return [ 'response' => [ 'code' => 200 ], 'body' => '' ];
};
pipeline_step(); pipeline_step();
ISXM_Items::flush_cache();
$rec = ISXM_Offload::get_record( 1 );
t( 'Already-present size verified with one listing, not one per file', $lists === 1, (string) $lists );
t( 'Sizes already on the destination are not fetched again', ! in_array( 'p-scaled-800x800.jpg', $gets, true ) && in_array( 'p-1536x1536.jpg', $gets, true ) && in_array( 'p.jpg', $gets, true ), json_encode( $gets ) );
t( 'Record keeps its version folder, keeps present files and gains the missing ones', ( $rec['base_key'] ?? '' ) === '19000009/' && ! array_diff( [ 'p.jpg', 'p-1536x1536.jpg', 'p-scaled.jpg', 'p-scaled-800x800.jpg' ], $rec['files'] ?? [] ), json_encode( $rec ) . ' ' . json_encode( ISXM_Job::get( 'migrate' )->errors ) );

group( 'Indexed URL lookup forms' );
foreach ( [ 'image.jpg', 'photo(1).jpg', 'my image.jpg', 'ภาพ.jpg' ] as $name ) {
    $old = 'https://source.test/version/' . $name; $new = 'https://dest.test/' . rawurlencode( $name );
    ISXM_Migration_Store::put( 'forms', 'url', $old, [ 'old' => $old, 'new' => $new ] );
    foreach ( [ $old, '<img src="' . $old . '?v=1">', serialize( [ $old ] ), wp_json_encode( [ $old ] ), 'url(' . $old . ')' ] as $value ) {
        $map = ISXM_Migration_Store::url_map( 'forms', $value );
        $out = ISXM_DB_Rewriter::recursive_replace_pairs( $value, $map );
        t( 'URL form preserved: ' . $name . ' ' . substr( $value, 0, 9 ), $out !== $value && strpos( $out, 'source.test' ) === false, $out );
    }
}
$before = count( $GLOBALS['isxm_t']['purged_posts'] ?? [] );
$db->db->exec( "INSERT INTO wp_posts VALUES (5,'unrelated','')" );
ISXM_DB_Rewriter::replace_urls_window( [], [ 'table' => 0, 'after' => 4 ], 0, function ( $v ) { return ISXM_Migration_Store::url_map( 'forms', $v ); } );
t( 'Unrelated content does not purge caches', count( $GLOBALS['isxm_t']['purged_posts'] ?? [] ) === $before );

group( 'Extra source folders are copied key-for-key and their links rewritten' );
t( 'Sanitize: comma (or newline) separated, blanks dropped, inside-Source-Prefix dropped, duplicates merged',
    ISXM_Tools::sanitize_extra_prefixes( "download/, , /x/y ,wp-content/uploads/2024/\ndownload", 'wp-content/uploads/' ) === 'download/, x/y/' );
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_pipe_' . getmypid() . '.jsonl';
$fake_port = 19000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
$job = migration_fixture( 1 ); $db = $GLOBALS['wpdb'];
$conn = get_option( 'isxs_connections' );
$conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port";
$conn['minio'] = $conn['custom']; $conn['minio']['bucket'] = 'source';
update_option( 'isxs_connections', $conn );
$GLOBALS['isxm_t']['options']['isxs_settings'] = array_merge( get_option( 'isxs_settings' ), [
    'source_provider' => 'minio', 'source_extra_prefixes' => "download/", 'source_public_base_url' => 'https://src.example.com' ] );
ISXM_Settings::flush_cache();
$GLOBALS['isxm_t']['http_provider'] = function ( $url, $args ) {
    parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $q );
    if ( isset( $q['list-type'] ) ) {
        $prefix = $q['prefix'] ?? '';
        if ( $prefix === 'download/' ) return migration_listing( [ 'download/', 'download/Specification/a.pdf', 'download/Specification/Spec Sheet.pdf', 'download/Specification/broken.pdf' ] );
        return migration_listing( $prefix !== '' ? [ $prefix ] : [ 'm1.jpg' ] );
    }
    if ( strpos( $url, 'broken' ) !== false ) return [ 'response' => [ 'code' => 403 ], 'body' => '<Error><Code>AccessDenied</Code></Error>' ];
    $body = 'bytes of ' . rawurldecode( basename( parse_url( $url, PHP_URL_PATH ) ) );
    if ( ! empty( $args['filename'] ) ) file_put_contents( $args['filename'], $body );
    return [ 'response' => [ 'code' => 200 ], 'body' => $body ];
};
$src = 'https://src.example.com/download/Specification/';
$db->db->exec( 'INSERT INTO wp_posts VALUES(50,' . $db->db->quote( '<a href="' . $src . 'a.pdf">A</a> <a href="' . $src . 'Spec%20Sheet.pdf">B</a>' ) . ",'')" );
pipeline_drain();
$puts = [];
foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { $r = json_decode( $line, true ); if ( $r['method'] === 'PUT' ) $puts[] = rawurldecode( $r['uri'] ); }
proc_terminate( $fake ); @unlink( $fake_log );
$done = ISXM_Job::get( 'migrate' );
t( 'Both files PUT under their original key', in_array( '/media/download/Specification/a.pdf', $puts, true ) && in_array( '/media/download/Specification/Spec Sheet.pdf', $puts, true ), json_encode( $puts ) );
t( 'Folder marker and failed download are not uploaded', ! preg_grep( '~/media/download/$|broken~', $puts ) );
t( 'A failed file is an item error; the run still completes', $done->migration['stage'] === 'complete' && $done->error_count === 1 && strpos( implode( ' ', $done->errors ), 'broken.pdf' ) !== false, json_encode( [ $done->migration['stage'], $done->error_count, $done->errors ] ) );
t( 'Copied count reported to the card', ( $done->activity['extras_copied'] ?? null ) === 2 );
$content = $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=50' );
$base = ISXM_Settings::public_base_url() . '/download/Specification/';
t( 'Raw and percent-encoded links rewritten to the destination', strpos( $content, 'src.example.com' ) === false && strpos( $content, $base . 'a.pdf' ) !== false && strpos( $content, $base . 'Spec%20Sheet.pdf' ) !== false, $content );

group( 'Upload missing sizes of a partial item' );
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_partial_' . getmypid() . '.jsonl';
$fake_port = 20000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
// The ledger/legacy queries filter on post_type/post_status.
$db->db->exec( 'DROP TABLE wp_posts' );
$db->db->exec( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_content TEXT, guid TEXT, post_type TEXT DEFAULT 'attachment', post_status TEXT DEFAULT 'inherit')" );
isxm_items_table( $db );
$conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn );
ISXM_Settings::flush_cache();
$dest = [ 'bucket' => 'media', 'endpoint' => "http://127.0.0.1:$fake_port", 'path_style' => true, 'base_key' => 'p/', 'version' => '' ];
foreach ( [ 1, 2, 3, 4, 5 ] as $id ) {
    isxm_test_add_post( $id, [] ); update_post_meta( $id, '_wp_attached_file', "p$id.jpg" );
    $db->db->exec( "INSERT INTO wp_posts(ID) VALUES ($id)" );
}
ISXM_Offload::set_record( 1, $dest + [ 'files' => [ 'p1.jpg' ], 'missing' => [ 'p1-150x150.jpg', 'p1-300x300.jpg' ] ] );
ISXM_Offload::set_record( 2, $dest + [ 'files' => [ 'p2.jpg' ], 'missing' => [ 'p2-150x150.jpg' ] ] );
ISXM_Offload::set_record( 3, $dest + [ 'files' => [ 'p3.jpg' ], 'missing' => [ 'p3-150x150.jpg' ] ] );
ISXM_Offload::set_record( 4, [ 'bucket' => 'old', 'endpoint' => 'https://old.example' ] + $dest + [ 'files' => [ 'p4.jpg' ], 'missing' => [ 'p4-150x150.jpg' ] ] );
ISXM_Offload::set_record( 5, $dest + [ 'files' => [ 'p5.jpg' ] ] );
@unlink( ISXM_TEST_UPLOADS . '/p1.jpg' ); // original already removed by "Remove Local Media"
@unlink( ISXM_TEST_UPLOADS . '/p1-300x300.jpg' ); // leftover from a previous run must not change this fixture
file_put_contents( ISXM_TEST_UPLOADS . '/p1-150x150.jpg', 'small' );
$r = ISXM_Offload::complete_missing_sizes( 1, false );
$puts = [];
foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { $row = json_decode( $line, true ); if ( $row['method'] === 'PUT' ) $puts[] = $row['uri']; }
$rec = ISXM_Offload::get_record( 1 );
t( 'Only the missing size found locally is uploaded, into the record folder', $r === true && $puts === [ '/media/p/p1-150x150.jpg' ], json_encode( [ $r, $puts ] ) );
t( 'Record: uploaded size moves to files, the absent one stays missing', $rec['files'] === [ 'p1.jpg', 'p1-150x150.jpg' ] && $rec['missing'] === [ 'p1-300x300.jpg' ] && ISXM_Offload::status_for( 1 )['status'] === 'partial' );
t( 'Uploaded local copy removed (Remove Local Media + persist)', ! is_file( ISXM_TEST_UPLOADS . '/p1-150x150.jpg' ) );
file_put_contents( ISXM_TEST_UPLOADS . '/p1-300x300.jpg', 'medium' );
ISXM_Offload::complete_missing_sizes( 1, false );
t( 'Last missing size uploaded: item is complete', ! isset( ISXM_Offload::get_record( 1 )['missing'] ) && ISXM_Offload::status_for( 1 )['status'] === 'offloaded' );
$r = ISXM_Offload::complete_missing_sizes( 2 );
t( 'Nothing on the server: error names the size, record unchanged', is_wp_error( $r ) && strpos( $r->get_error_message(), 'p2-150x150.jpg' ) !== false && ISXM_Offload::get_record( 2 )['missing'] === [ 'p2-150x150.jpg' ] );
file_put_contents( ISXM_TEST_UPLOADS . '/p3-150x150.jpg', 'small' );
$cb = new ReflectionMethod( 'ISXM_Tools', 'offload_one_callback' );
if ( PHP_VERSION_ID < 80100 ) $cb->setAccessible( true ); // no-op (deprecated) on 8.1+
$pairs = call_user_func( $cb->invoke( new ISXM_Tools() ), 3 );
t( 'Offload Now on a partial item fills it in instead of failing on the removed original', ! is_wp_error( $pairs ) && ISXM_Offload::status_for( 3 )['status'] === 'offloaded', is_wp_error( $pairs ) ? $pairs->get_error_message() : '' );
@unlink( ISXM_TEST_UPLOADS . '/p5.jpg' ); // original offloaded first and removed locally
file_put_contents( ISXM_TEST_UPLOADS . '/p5-800x420.jpg', 'sideloaded' );
file_put_contents( ISXM_TEST_UPLOADS . '/p5-800x420-1.jpg', 'sideloaded' );
$r = ISXM_Offload::upload_sideloaded_sizes( 5, [ 'file' => 'p5.jpg', 'sizes' => [ 'medium' => [ 'file' => 'p5-800x420.jpg' ], 'woocommerce_single' => [ 'file' => 'p5-800x420-1.jpg' ] ] ] );
$rec = ISXM_Offload::get_record( 5 );
t( 'Client-side sideloaded sizes go up after the original was offloaded (WP 7.1 /finalize)', $r === true && $rec['files'] === [ 'p5.jpg', 'p5-800x420.jpg', 'p5-800x420-1.jpg' ] && empty( $rec['missing'] ), json_encode( [ is_wp_error( $r ) ? $r->get_error_message() : $r, $rec ] ) );
t( '...and a second finalize with nothing new is a no-op', ISXM_Offload::upload_sideloaded_sizes( 5, [ 'file' => 'p5.jpg', 'sizes' => [ 'medium' => [ 'file' => 'p5-800x420.jpg' ] ] ] ) === true );
file_put_contents( ISXM_TEST_UPLOADS . '/p5.jpg', 'local original' );
t( '...but an original still on the server takes the normal full offload', ISXM_Offload::upload_sideloaded_sizes( 5, [] ) === null );
// Before 1.1.22 the /finalize offload failed (isxs_local_removed) and left the
// sideloaded size out of the record: Retry must fill it in, not fail again.
isxm_test_add_post( 6, [] ); update_post_meta( 6, '_wp_attached_file', 'p6.jpg' ); $db->db->exec( 'INSERT INTO wp_posts(ID) VALUES (6)' );
update_post_meta( 6, '_wp_attachment_metadata', [ 'file' => 'p6.jpg', 'sizes' => [ 'medium' => [ 'file' => 'p6-800x420.jpg' ] ] ] );
ISXM_Offload::set_record( 6, $dest + [ 'files' => [ 'p6.jpg' ] ] );
ISXM_Offload::record_error( 6, new WP_Error( 'isxs_local_removed', 'gone' ) );
@unlink( ISXM_TEST_UPLOADS . '/p6.jpg' );
file_put_contents( ISXM_TEST_UPLOADS . '/p6-800x420.jpg', 'sideloaded' );
$pairs = call_user_func( $cb->invoke( new ISXM_Tools() ), 6 );
t( 'Retry / Offload Now uploads a size the record never had, and clears the error', ! is_wp_error( $pairs ) && in_array( 'p6-800x420.jpg', ISXM_Offload::get_record( 6 )['files'], true ) && ISXM_Offload::status_for( 6 )['status'] === 'offloaded' && ! get_post_meta( 6, ISXM_Offload::ERROR_META_KEY, true ), is_wp_error( $pairs ) ? $pairs->get_error_message() : '' );
@unlink( ISXM_TEST_UPLOADS . '/p5.jpg' );
ISXM_Offload::clear_pending_deletions();
update_option( ISXM_Items::BACKFILLED_OPTION, '1' );
t( 'Ledger: partial ids on the current bucket only', ISXM_Tools::get_partial_ids( 10 )['ids'] === [ 2 ], json_encode( ISXM_Tools::get_partial_ids( 10 ) ) );
delete_option( ISXM_Items::BACKFILLED_OPTION );
// The meta stub is in-memory; mirror the records into the SQL table the legacy query reads.
foreach ( [ 1, 2, 3, 4, 5 ] as $id ) {
    $db->db->exec( 'INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (' . $id . ',' . $db->db->quote( ISXM_Offload::META_KEY ) . ',' . $db->db->quote( serialize( ISXM_Offload::get_record( $id ) ) ) . ')' );
}
t( 'Legacy postmeta: same answer', ISXM_Tools::get_partial_ids( 10 )['ids'] === [ 2 ], json_encode( ISXM_Tools::get_partial_ids( 10 ) ) );
proc_terminate( $fake ); @unlink( $fake_log );

group( 'Missing sizes that never existed are built from the original' );
if ( ! function_exists( 'imagecreatetruecolor' ) ) {
    t( 'SKIPPED: GD not available', true );
} else {
    // Minimal stand-ins for WordPress' image editor API, backed by GD.
    if ( ! class_exists( 'ISXM_Test_Editor' ) ) {
        class ISXM_Test_Editor {
            private $im;
            public function __construct( $file ) { $this->im = imagecreatefromjpeg( $file ); }
            public function resize( $w, $h, $crop ) { $this->im = imagescale( $this->im, $w, $h ); return true; }
            public function save( $path ) { imagejpeg( $this->im, $path ); return [ 'path' => $path ]; }
        }
    }
    if ( ! function_exists( 'wp_get_image_editor' ) ) {
        function wp_get_image_editor( $file ) { return is_file( $file ) && @getimagesize( $file ) ? new ISXM_Test_Editor( $file ) : new WP_Error( 'image_no_editor', 'no editor' ); }
        function wp_attachment_is_image( $id ) { return true; }
        function wp_get_registered_image_subsizes() { return [ 'thumbnail' => [ 'width' => 150, 'height' => 150, 'crop' => true ] ]; }
    }
    $fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_gen_' . getmypid() . '.jsonl';
    $fake_port = 23000 + ( getmypid() % 1000 );
    @unlink( $fake_log );
    $fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
        [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
    for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
    migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
    $db->db->exec( 'DROP TABLE wp_posts' );
    $db->db->exec( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_content TEXT, guid TEXT, post_type TEXT DEFAULT 'attachment', post_status TEXT DEFAULT 'inherit')" );
    isxm_items_table( $db );
    $conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn );
    ISXM_Settings::flush_cache();
    $jpeg = function ( $path ) { $im = imagecreatetruecolor( 400, 300 ); imagejpeg( $im, $path ); };
    $dest = [ 'bucket' => 'media', 'endpoint' => "http://127.0.0.1:$fake_port", 'path_style' => true, 'base_key' => 'g/', 'version' => '' ];
    foreach ( [ 1, 2, 3 ] as $id ) {
        isxm_test_add_post( $id, [] ); update_post_meta( $id, '_wp_attached_file', "g$id.jpg" );
        update_post_meta( $id, '_wp_attachment_metadata', [ 'width' => 400, 'height' => 300, 'file' => "g$id.jpg", 'sizes' => [ 'thumbnail' => [ 'file' => "g$id-150x150.jpg", 'width' => 150, 'height' => 150 ] ] ] );
        $db->db->exec( "INSERT INTO wp_posts(ID) VALUES ($id)" );
        ISXM_Offload::set_record( $id, $dest + [ 'files' => [ "g$id.jpg" ], 'missing' => [ "g$id-150x150.jpg" ] ] );
        @unlink( ISXM_TEST_UPLOADS . "/g$id-150x150.jpg" );
    }
    $jpeg( ISXM_TEST_UPLOADS . '/g1.jpg' );                 // original still on the server
    @unlink( ISXM_TEST_UPLOADS . '/g2.jpg' );               // original only on the bucket
    $tmp = tempnam( sys_get_temp_dir(), 'g2' ); $jpeg( $tmp ); $g2 = file_get_contents( $tmp ); unlink( $tmp );
    $GLOBALS['isxm_t']['http_provider'] = function ( $url, $args ) use ( $g2 ) {
        if ( strpos( $url, 'g2.jpg' ) === false ) return [ 'response' => [ 'code' => 404 ], 'body' => '' ];
        if ( ! empty( $args['filename'] ) ) file_put_contents( $args['filename'], $g2 );
        return [ 'response' => [ 'code' => 200 ], 'body' => $g2 ];
    };
    $puts = function () use ( $fake_log ) { $o = []; foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { $row = json_decode( $line, true ); if ( $row['method'] === 'PUT' ) $o[] = $row['uri']; } return $o; };
    $r = ISXM_Offload::complete_missing_sizes( 1, false );
    t( 'Built from the local original and uploaded; nothing left behind', $r === true && $puts() === [ '/media/g/g1-150x150.jpg' ] && ISXM_Offload::status_for( 1 )['status'] === 'offloaded' && ! is_file( ISXM_TEST_UPLOADS . '/g1-150x150.jpg' ), json_encode( [ is_wp_error( $r ) ? $r->get_error_message() : $r, $puts() ] ) );
    $r = ISXM_Offload::complete_missing_sizes( 2, false );
    t( 'Original only on the bucket: downloaded to a temp file, size built and uploaded', $r === true && in_array( '/media/g/g2-150x150.jpg', $puts(), true ) && ISXM_Offload::status_for( 2 )['status'] === 'offloaded', is_wp_error( $r ) ? $r->get_error_message() : '' );
    @unlink( ISXM_TEST_UPLOADS . '/g3.jpg' );
    $r = ISXM_Offload::complete_missing_sizes( 3, false );
    t( 'Nothing to build from: the error names the folder that was checked', is_wp_error( $r ) && strpos( $r->get_error_message(), 'wp-content/uploads/' ) !== false && strpos( $r->get_error_message(), 'g3-150x150.jpg' ) !== false && strpos( $r->get_error_message(), sys_get_temp_dir() ) === false, is_wp_error( $r ) ? $r->get_error_message() : '' );
    // Offload's second pass: no new uploads left → missing sizes → rewrite.
    update_option( ISXM_Items::BACKFILLED_OPTION, '1' );
    $off = new ReflectionMethod( 'ISXM_Tools', 'batch_offload' );
    if ( PHP_VERSION_ID < 80100 ) $off->setAccessible( true );
    $step = $off->invoke( new ISXM_Tools(), 'upload|0' );
    t( 'Offload looks for never-uploaded sizes once uploads are done', $step['cursor'] === 'sizes|0' && $step['phase'] === 'sizes' && ! $step['done'], json_encode( $step ) );
    // A pre-1.1.22 record: sizes sideloaded by WP 7.1 are in the metadata
    // and on disk but not in the record, so status says "offloaded".
    isxm_test_add_post( 4, [] ); update_post_meta( 4, '_wp_attached_file', 'g4.jpg' ); $db->db->exec( 'INSERT INTO wp_posts(ID) VALUES (4)' );
    @unlink( ISXM_TEST_UPLOADS . '/g4.jpg' );
    ISXM_Offload::set_record( 4, [ 'bucket' => 'media', 'endpoint' => "http://127.0.0.1:$fake_port", 'path_style' => true, 'base_key' => 'g/', 'version' => '', 'files' => [ 'g4.jpg' ] ] );
    update_post_meta( 4, '_wp_attachment_metadata', [ 'file' => 'g4.jpg', 'sizes' => [ 'medium' => [ 'file' => 'g4-800x420.jpg' ] ] ] );
    file_put_contents( ISXM_TEST_UPLOADS . '/g4-800x420.jpg', 'sideloaded' );
    $step = $off->invoke( new ISXM_Tools(), 'sizes|0' );
    t( 'Sizes step marks the unrecorded size missing, grows the total, then hands over to the missing-sizes pass', $step['cursor'] === 'partial|0' && ! $step['done'] && $step['total_delta'] === 1 && ISXM_Offload::get_record( 4 )['missing'] === [ 'g4-800x420.jpg' ], json_encode( [ $step, ISXM_Offload::get_record( 4 ) ] ) );
    t( '...and a second scan marks nothing again', ISXM_Offload::mark_missing_sizes( 4 ) === false );
    // Original not on the bucket (lost before any of this): a stale record,
    // not missing sizes — and the original itself is never listed.
    isxm_test_add_post( 5, [] ); update_post_meta( 5, '_wp_attached_file', 'g5.jpg' ); $db->db->exec( 'INSERT INTO wp_posts(ID) VALUES (5)' );
    update_post_meta( 5, '_wp_attachment_metadata', [ 'file' => 'g5.jpg', 'sizes' => [ 'thumbnail' => [ 'file' => 'g5-100x100.jpg' ] ] ] );
    ISXM_Offload::set_record( 5, $dest + [ 'files' => [ 'g5-300x300.jpg' ] ] );
    t( 'Original not on the bucket: nothing marked', ISXM_Offload::mark_missing_sizes( 5 ) === false && ! isset( ISXM_Offload::get_record( 5 )['missing'] ) );
    ISXM_Offload::set_record( 5, $dest + [ 'files' => [ 'g5-300x300.jpg' ], 'missing' => [ 'g5.jpg', 'g5-100x100.jpg' ] ] ); // what 1.1.23 wrote
    t( '1.1.23 marking with the original in "missing" is undone', ISXM_Offload::mark_missing_sizes( 5 ) === false && ! isset( ISXM_Offload::get_record( 5 )['missing'] ) && ISXM_Offload::status_for( 5 )['status'] === 'offloaded' );
    ISXM_Offload::delete_record( 5 );
    $step = $off->invoke( new ISXM_Tools(), 'partial|0' );
    t( 'Missing-sizes pass uploads it and hands over to the rewrite', $step['cursor'] === 'rewrite|posts:0' && ! $step['done'] && in_array( '/media/g/g4-800x420.jpg', $puts(), true ) && ISXM_Offload::status_for( 4 )['status'] === 'offloaded', json_encode( [ $step, $puts() ] ) );
    delete_option( ISXM_Items::BACKFILLED_OPTION );
    proc_terminate( $fake ); @unlink( $fake_log );
}

group( 'Upload server folders' );
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_server_' . getmypid() . '.jsonl';
$fake_port = 22000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
$conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn );
ISXM_Settings::flush_cache();
$spec = ABSPATH . 'download/Specification/';
@unlink( $spec . 'new.pdf' ); // left by a previous run of this suite
foreach ( [ 'a.pdf', 'sub/b.pdf', 'Spec Sheet.pdf', '.hidden', '.git/config' ] as $f ) { wp_mkdir_p( dirname( $spec . $f ) ); file_put_contents( $spec . $f, 'x' ); }
foreach ( [ 'wp-admin', 'wp-content/plugins/p', 'wp-content/themes/t', 'wp-content/keep' ] as $d ) { wp_mkdir_p( ABSPATH . $d ); file_put_contents( ABSPATH . $d . '/f.txt', 'x' ); }
$s = ISXM_Tools::sanitize_server_folders( "download/Specification/, ../etc/, wp-admin/, wp-content/plugins/, missing/, , download/Specification" );
t( 'Sanitize: inside-the-site folders only, core code and traversal dropped', $s['value'] === 'download/Specification/' && $s['rejected'] === [ '../etc/', 'wp-admin/', 'wp-content/plugins/', 'missing/' ], json_encode( $s ) );
t( 'wp-content itself may be picked, but its walk skips plugins/ and themes/', ISXM_Tools::server_folder_path( 'wp-content/' ) !== '' && ISXM_Tools::server_folder_files( 'wp-content/' ) === array_values( array_filter( ISXM_Tools::server_folder_files( 'wp-content/' ), function ( $f ) { return strpos( $f, 'wp-content/plugins/' ) !== 0 && strpos( $f, 'wp-content/themes/' ) !== 0; } ) ) && in_array( 'wp-content/keep/f.txt', ISXM_Tools::server_folder_files( 'wp-content/' ), true ) );
t( 'Files listed sorted, relative to the site root, hidden ones skipped', ISXM_Tools::server_folder_files( 'download/Specification/' ) === [ 'download/Specification/Spec Sheet.pdf', 'download/Specification/a.pdf', 'download/Specification/sub/b.pdf' ] );
$GLOBALS['isxm_t']['options']['isxs_settings']['offload_server_folders'] = 'download/Specification/'; ISXM_Settings::flush_cache();
$db->db->exec( 'INSERT INTO wp_posts VALUES(70,' . $db->db->quote( '<a href="https://example.com/download/Specification/a.pdf">A</a> <a href="http://example.com/download/Specification/Spec%20Sheet.pdf">B</a> <a href="/download/Specification/a.pdf">rel</a>' ) . ",'')" );
$batch = new ReflectionMethod( 'ISXM_Tools', 'batch_offload_folders' );
if ( PHP_VERSION_ID < 80100 ) $batch->setAccessible( true );
delete_option( ISXM_Tools::SERVER_MANIFEST ); delete_transient( ISXM_Tools::SERVER_STATS );
$puts = function () use ( $fake_log ) { $o = []; foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { $row = json_decode( $line, true ); if ( $row['method'] === 'PUT' ) $o[] = rawurldecode( $row['uri'] ); } return $o; };
$drain = function ( $cursor ) use ( $batch ) { for ( $i = 0; $i < 20; $i++ ) { $r = $batch->invoke( new ISXM_Tools(), $cursor ); if ( is_wp_error( $r ) || $r['done'] ) return $r; $cursor = $r['cursor']; } return null; };
t( 'Total counts the files still to upload', ISXM_Tools::tool_total( 'offload_folders' ) === 3 );
$r = $batch->invoke( new ISXM_Tools(), '0|download/Specification/Spec Sheet.pdf' );
t( 'Resume from the cursor: only the files after it are uploaded', $r['processed'] === 2 && $puts() === [ '/media/download/Specification/a.pdf', '/media/download/Specification/sub/b.pdf' ], json_encode( [ $r, $puts() ] ) );
t( 'Uploads done → links are rewritten in a separate final pass, not per batch', $r['cursor'] === 'rewrite|posts:0' && ! $r['done'] && $r['phase'] === 'rewriting' && strpos( $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=70' ), 'example.com/download' ) !== false );
$stats = ISXM_Tools::server_folder_stats();
t( 'Status panel: 2 on the bucket, 1 left', $stats === [ [ 'path' => 'download/Specification/', 'offloaded' => 2, 'remaining' => 1 ] ], json_encode( $stats ) );
@unlink( $fake_log );
$r = $drain( 0 );
t( 'Next run uploads only what is left, then finishes the rewrite pass', $r && $r['done'] && $puts() === [ '/media/download/Specification/Spec Sheet.pdf' ], json_encode( $puts() ) );
t( 'Server copies are kept', is_file( $spec . 'a.pdf' ) && is_file( $spec . 'Spec Sheet.pdf' ) );
$content = $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=70' );
$base = ISXM_Settings::public_base_url() . '/download/Specification/';
t( 'Site links (http and https, raw and encoded) now point at the bucket; relative link untouched', strpos( $content, 'href="' . $base . 'a.pdf"' ) !== false && strpos( $content, 'href="' . $base . 'Spec%20Sheet.pdf"' ) !== false && strpos( $content, 'href="/download/Specification/a.pdf"' ) !== false && strpos( $content, 'example.com/download' ) === false, $content );
@unlink( $fake_log );
$r = $drain( 0 );
t( 'Nothing changed: a new run uploads nothing and the total is 0', $r && $r['done'] && $puts() === [] && ISXM_Tools::tool_total( 'offload_folders' ) === 0 && ISXM_Tools::server_folder_stats()[0]['remaining'] === 0 );
touch( $spec . 'a.pdf', time() + 120 ); clearstatcache();
file_put_contents( $spec . 'new.pdf', 'n' );
delete_transient( ISXM_Tools::SERVER_STATS );
t( 'Changed and new files count as left', ISXM_Tools::server_folder_stats()[0]['remaining'] === 2 && ISXM_Tools::tool_total( 'offload_folders' ) === 2 );
@unlink( $fake_log );
$r = $drain( 0 );
t( '…and only they go up again', $r && $r['done'] && $puts() === [ '/media/download/Specification/a.pdf', '/media/download/Specification/new.pdf' ], json_encode( $puts() ) );
$bucket_a = ISXM_Settings::public_base_url() . '/download/Specification/Spec%20Sheet.pdf';
$sc = '[button text="Spec" link="https://www.example.com/download/Specification/Spec%20Sheet.pdf" target="_blank"]';
t( 'www. link matched although the Site Address has none (shortcode attribute, %20)', ( ISXM_Tools::server_url_map( $sc )['https://www.example.com/download/Specification/Spec%20Sheet.pdf'] ?? '' ) === $bucket_a );
$GLOBALS['isxm_t']['home'] = 'https://www.example.com';
t( '…and the other way round', ( ISXM_Tools::server_url_map( 'see https://example.com/download/Specification/Spec%20Sheet.pdf' )['https://example.com/download/Specification/Spec%20Sheet.pdf'] ?? '' ) === $bucket_a );
$GLOBALS['isxm_t']['home'] = 'https://example.com';
t( 'Another domain is never touched', ISXM_Tools::server_url_map( '<a href="https://other.com/download/Specification/a.pdf">x</a> https://wwwexample.com/download/Specification/a.pdf' ) === [] );
proc_terminate( $fake ); @unlink( $fake_log );

group( 'Delete server copies already in the bucket' );
migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
$db->db->exec( 'DROP TABLE wp_posts' );
$db->db->exec( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_content TEXT, guid TEXT, post_type TEXT DEFAULT 'attachment', post_status TEXT DEFAULT 'inherit')" );
isxm_items_table( $db ); update_option( ISXM_Items::BACKFILLED_OPTION, '1' );
$rec = [ 'bucket' => 'media', 'endpoint' => 'https://s3.example.test', 'path_style' => true, 'base_key' => 'c/', 'version' => '' ];
foreach ( [ 1 => 'c1.jpg', 2 => 'woocommerce_uploads/d.zip' ] as $id => $file ) {
    isxm_test_add_post( $id, [] ); update_post_meta( $id, '_wp_attached_file', $file );
    $db->db->exec( "INSERT INTO wp_posts(ID) VALUES ($id)" );
}
ISXM_Offload::set_record( 1, $rec + [ 'files' => [ 'c1.jpg', 'c1-150x150.jpg' ] ] );
ISXM_Offload::set_record( 2, $rec + [ 'files' => [ 'd.zip' ] ] );
wp_mkdir_p( ISXM_TEST_UPLOADS . '/woocommerce_uploads' );
foreach ( [ 'c1.jpg', 'c1-150x150.jpg', 'c1-extra.jpg', 'woocommerce_uploads/d.zip' ] as $f ) file_put_contents( ISXM_TEST_UPLOADS . '/' . $f, 'x' );
$GLOBALS['isxm_t']['http_provider'] = function ( $url ) { return migration_listing( [ 'c/c1.jpg', 'c/d.zip' ] ); };
$clean = new ReflectionMethod( 'ISXM_Tools', 'batch_clean_local' );
if ( PHP_VERSION_ID < 80100 ) $clean->setAccessible( true );
$r = $clean->invoke( new ISXM_Tools(), 0 );
t( 'Only the copy confirmed in the bucket is deleted', ! is_file( ISXM_TEST_UPLOADS . '/c1.jpg' ) && is_file( ISXM_TEST_UPLOADS . '/c1-150x150.jpg' ), json_encode( $r ) );
t( 'A recorded size the bucket lacks is kept and reported', count( $r['errors'] ) === 1 && strpos( $r['errors'][0], 'c1-150x150.jpg' ) !== false, json_encode( $r['errors'] ) );
t( 'Files that are not the record\'s, and protected downloads, are never touched', is_file( ISXM_TEST_UPLOADS . '/c1-extra.jpg' ) && is_file( ISXM_TEST_UPLOADS . '/woocommerce_uploads/d.zip' ) );
$r2 = $clean->invoke( new ISXM_Tools(), 0 );
t( 'Running again changes nothing', is_file( ISXM_TEST_UPLOADS . '/c1-150x150.jpg' ) && is_file( ISXM_TEST_UPLOADS . '/c1-extra.jpg' ) && count( $r2['errors'] ) === 1 );
$GLOBALS['isxm_t']['options']['isxs_settings'] = array_merge( get_option( 'isxs_settings' ), [ 'persist_urls' => false, 'deliver_enabled' => false ] ); ISXM_Settings::flush_cache();
$pre = ISXM_Tools::precheck_tool( 'clean_local' );
t( 'Refused while pages could still point at the server copies', is_wp_error( $pre ) && $pre->get_error_code() === 'isxs_clean_local_unsafe' );
delete_option( ISXM_Items::BACKFILLED_OPTION );
foreach ( [ 'c1-150x150.jpg', 'c1-extra.jpg', 'woocommerce_uploads/d.zip' ] as $f ) @unlink( ISXM_TEST_UPLOADS . '/' . $f );

group( 'One Offload card: Media Library chip + server folders' );
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_combined_' . getmypid() . '.jsonl';
$fake_port = 24000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
$db->db->exec( 'DROP TABLE wp_posts' );
$db->db->exec( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_content TEXT, guid TEXT, post_type TEXT DEFAULT 'attachment', post_status TEXT DEFAULT 'inherit')" );
isxm_items_table( $db ); update_option( ISXM_Items::BACKFILLED_OPTION, '1' );
delete_option( ISXM_Tools::SERVER_MANIFEST ); delete_transient( ISXM_Tools::SERVER_STATS );
$conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn );
ISXM_Settings::flush_cache();
$combo = ABSPATH . 'download/Combined/';
wp_mkdir_p( $combo ); file_put_contents( $combo . 'one.pdf', '1' ); file_put_contents( $combo . 'two.pdf', '2' );
wp_mkdir_p( ISXM_TEST_UPLOADS . '/2021' ); file_put_contents( ISXM_TEST_UPLOADS . '/2021/stray.jpg', 's' );
$set = function ( array $over ) { $GLOBALS['isxm_t']['options']['isxs_settings'] = array_merge( get_option( 'isxs_settings' ), $over ); ISXM_Settings::flush_cache(); delete_transient( ISXM_Tools::SERVER_STATS ); };

$split = ISXM_Tools::split_offload_folders( 'wp-content/uploads/, download/Combined/, wp-content/uploads/2021/, ../etc/, wp-admin/' );
t( 'Field split: uploads chip turns the Media Library on, other folders stay, uploads subfolders and unsafe ones are dropped', $split['media'] === true && $split['folders'] === 'download/Combined/' && $split['inside_uploads'] === [ 'wp-content/uploads/2021/' ] && $split['rejected'] === [ '../etc/', 'wp-admin/' ], json_encode( $split ) );
t( 'Without the uploads chip the Media Library is off', ISXM_Tools::split_offload_folders( 'download/Combined/' )['media'] === false );
t( 'Uploads and anything inside it is never a raw server folder', ISXM_Tools::server_folder_path( 'wp-content/uploads/' ) === '' && ISXM_Tools::server_folder_path( 'wp-content/uploads/2021/' ) === '' );
t( 'Picking wp-content/ walks past uploads (no raw copy of the Media Library)', ! preg_grep( '#^wp-content/uploads/#', ISXM_Tools::server_folder_files( 'wp-content/' ) ) );
foreach ( [ 'insightx-backup/backups/site-x.wpress', 'insightx-backup/isx_abc/state.json', 'updraft/db.gz', 'ai1wm-backups/a.wpress', 'keep/backup-guide.pdf' ] as $f ) {
	wp_mkdir_p( dirname( ABSPATH . 'wp-content/' . $f ) );
	file_put_contents( ABSPATH . 'wp-content/' . $f, 'x' );
}
$wc_files = ISXM_Tools::server_folder_files( 'wp-content/' );
t( 'Picking wp-content/ never uploads backups (storage, job state, other backup plugins)', ! preg_grep( '#^wp-content/(insightx-backup|updraft|ai1wm-backups)/#', $wc_files ), json_encode( array_values( preg_grep( '#backup|updraft#', $wc_files ) ) ) );
t( '…but a file merely named like a backup is still uploaded', in_array( 'wp-content/keep/backup-guide.pdf', $wc_files, true ) );
$set( [ 'offload_media_library' => true, 'offload_server_folders' => 'download/Combined/' ] );
t( 'Field value: uploads chip first, then the server folders', ISXM_Settings::offload_folders() === 'wp-content/uploads/, download/Combined/' && ISXM_Settings::uploads_relative() === 'wp-content/uploads/' );

$off = new ReflectionMethod( 'ISXM_Tools', 'batch_offload' );
if ( PHP_VERSION_ID < 80100 ) $off->setAccessible( true );
$run = function ( $cursor ) use ( $off ) {
    $trail = [];
    for ( $i = 0; $i < 30; $i++ ) {
        $r = $off->invoke( new ISXM_Tools(), $cursor );
        if ( is_wp_error( $r ) ) return [ $trail, $r ];
        $trail[] = explode( '|', (string) $r['cursor'] )[0];
        if ( ! empty( $r['done'] ) ) return [ $trail, $r ];
        $cursor = $r['cursor'];
    }
    return [ $trail, null ];
};
$puts = function () use ( $fake_log ) { $o = []; foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { $row = json_decode( $line, true ); if ( $row['method'] === 'PUT' ) $o[] = rawurldecode( $row['uri'] ); } return $o; };
$db->db->exec( 'INSERT INTO wp_posts VALUES(90,' . $db->db->quote( '<a href="https://www.example.com/download/Combined/one.pdf">1</a>' ) . ",'','page','publish')" );
list( $trail, $r ) = $run( 0 );
$steps = array_values( array_filter( array_unique( $trail ), function ( $p ) { return ! is_numeric( $p ) && $p !== ''; } ) );
t( 'Both selected: Media Library → find sizes → missing sizes → folders → media rewrite → folder rewrite → done', $r && $r['done'] && $steps === [ 'sizes', 'partial', 'folders', 'rewrite', 'frewrite' ], json_encode( $trail ) );
t( 'Folder files went up under their own path', in_array( '/media/download/Combined/one.pdf', $puts(), true ) && in_array( '/media/download/Combined/two.pdf', $puts(), true ), json_encode( $puts() ) );
t( 'Links to the folder files are rewritten in the final pass', strpos( $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=90' ), ISXM_Settings::public_base_url() . '/download/Combined/one.pdf' ) !== false );
t( 'No raw copy of the Media Library folder was uploaded', ! preg_grep( '#/media/wp-content/uploads/#', $puts() ) );

@unlink( $fake_log ); delete_option( ISXM_Tools::SERVER_MANIFEST );
$set( [ 'offload_media_library' => false ] );
list( $trail, $r ) = $run( 0 );
t( 'Media Library off: only the folders are uploaded, then their links — no attachment steps', $r && $r['done'] && ! in_array( 'partial', $trail, true ) && ! in_array( 'rewrite', $trail, true ) && in_array( 'frewrite', $trail, true )
    && in_array( '/media/download/Combined/one.pdf', $puts(), true ), json_encode( [ $trail, $puts() ] ) );
t( 'Total counts only the folder files', ISXM_Tools::tool_total( 'offload' ) === 0 );
delete_option( ISXM_Tools::SERVER_MANIFEST );
t( '…and every one of them once the manifest is empty', ISXM_Tools::tool_total( 'offload' ) === 2 );

$set( [ 'offload_media_library' => true, 'offload_server_folders' => '' ] );
list( $trail, $r ) = $run( 0 );
t( 'No folders: the Offload run is the same as before (no folder steps)', $r && $r['done'] && ! in_array( 'folders', $trail, true ) && ! in_array( 'frewrite', $trail, true ) && in_array( 'partial', $trail, true ), json_encode( $trail ) );
list( $trail, $r ) = $run( 'rewrite|posts:0' );
t( 'A cursor from an older version (rewrite|…) still resumes and finishes', $r && $r['done'] );

$set( [ 'offload_media_library' => false, 'offload_server_folders' => '' ] );
$pre = ISXM_Tools::precheck_tool( 'offload' );
t( 'Nothing selected: Offload refuses to start', is_wp_error( $pre ) && $pre->get_error_code() === 'isxs_offload_nothing' );
$set( [ 'offload_media_library' => true ] );
delete_option( ISXM_Items::BACKFILLED_OPTION );
proc_terminate( $fake ); @unlink( $fake_log );

group( 'Hourly watch: new files in chosen folders go up on their own' );
if ( ! function_exists( 'wp_create_nonce' ) ) { function wp_create_nonce( $action = -1 ) { return 'test-nonce'; } }
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_watch_' . getmypid() . '.jsonl';
$fake_port = 25000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
$db->db->exec( 'DROP TABLE wp_posts' );
$db->db->exec( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_content TEXT, guid TEXT, post_type TEXT DEFAULT 'page', post_status TEXT DEFAULT 'publish')" );
$clear_jobs = function () { foreach ( array_keys( ISXM_Tools::tools() ) as $tool ) { delete_option( ISXM_Job::OPTION_PREFIX . $tool ); ISXM_Job::clear_signal( $tool ); } };
$clear_jobs();
delete_option( ISXM_Tools::SERVER_MANIFEST ); delete_transient( ISXM_Tools::SERVER_STATS );
$conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn );
$watch = ABSPATH . 'download/Watch/';
wp_mkdir_p( $watch ); foreach ( glob( $watch . '*' ) as $f ) @unlink( $f );
file_put_contents( $watch . 'w1.pdf', '1' );
$set = function ( array $over ) { $GLOBALS['isxm_t']['options']['isxs_settings'] = array_merge( get_option( 'isxs_settings' ), $over ); ISXM_Settings::flush_cache(); delete_transient( ISXM_Tools::SERVER_STATS ); };
$set( [ 'offload_enabled' => true, 'offload_media_library' => false, 'offload_server_folders' => 'download/Watch/' ] );
$GLOBALS['isxm_t']['cron'] = [];
ISXM_Tools::sync_watch_schedule();
t( '"Offload Media" on + a folder chosen → the hourly watch is scheduled', (bool) wp_next_scheduled( ISXM_Tools::WATCH_HOOK ) );
$set( [ 'offload_enabled' => false ] );
ISXM_Tools::sync_watch_schedule();
t( '"Offload Media" off → the watch is removed, and the handler does nothing', ! wp_next_scheduled( ISXM_Tools::WATCH_HOOK ) && ISXM_Tools::watch_server_folders() === false );
$set( [ 'offload_enabled' => true ] );
$other = ISXM_Job::start( 'download', 1 );
t( 'Another job running → the watch waits for the next hour', ISXM_Tools::watch_server_folders() === false && ! ISXM_Job::get( 'offload_folders' ) );
$clear_jobs();
t( 'A new file is waiting → the watch starts an "Upload server folders" run', ISXM_Tools::watch_server_folders() === true && ( ISXM_Job::get( 'offload_folders' )->state ?? '' ) === ISXM_Job::STATE_RUNNING );
$batch = new ReflectionMethod( 'ISXM_Tools', 'batch_offload_folders' );
if ( PHP_VERSION_ID < 80100 ) $batch->setAccessible( true );
$drain = function ( $cursor ) use ( $batch ) { for ( $i = 0; $i < 20; $i++ ) { $r = $batch->invoke( new ISXM_Tools(), $cursor ); if ( is_wp_error( $r ) || $r['done'] ) return $r; $cursor = $r['cursor']; } return null; };
$drain( 0 ); $clear_jobs();
t( 'Everything up and no links left → nothing to do, no run', ISXM_Tools::watch_server_folders() === false );
$db->db->exec( 'INSERT INTO wp_posts(ID,post_content) VALUES (91,' . $db->db->quote( '[button link="https://www.example.com/download/Watch/w1.pdf"]' ) . ')' );
t( 'A link added later to an uploaded file is noticed', ISXM_Tools::server_links_left() === true );
$db->db->exec( 'INSERT INTO wp_posts(ID,post_content) VALUES (92,' . $db->db->quote( '<a href="https://example.com/download/Watch/never-uploaded.pdf">x</a>' ) . ')' );
$drain( 0 );
$content = $db->get_var( 'SELECT post_content FROM wp_posts WHERE ID=91' );
t( '…and the next run rewrites it to the bucket', strpos( $content, ISXM_Settings::public_base_url() . '/download/Watch/w1.pdf' ) !== false, $content );
$clear_jobs();
t( 'A link to a file that was never uploaded does not start a run every hour', ISXM_Tools::server_links_left() === false && ISXM_Tools::watch_server_folders() === false );
$probes = ISXM_Tools::server_link_probes();
$hits = $db->db->query( "SELECT COUNT(*) FROM wp_posts WHERE " . implode( ' OR ', array_map( function ( $p ) use ( $db ) { return 'post_content LIKE ' . $db->db->quote( $p ) . " ESCAPE '\\'"; }, $probes ) ) )->fetchColumn();
t( 'Rewrite probes are host-specific: rows already pointing at the bucket are not read again', (int) $hits === 1 && strpos( implode( ' ', $probes ), 'www.example.com' ) !== false );
file_put_contents( $watch . 'w2.pdf', '2' ); delete_transient( ISXM_Tools::SERVER_STATS );
t( 'Another new file later → the watch starts a run again', ISXM_Tools::watch_server_folders() === true );
$clear_jobs(); $GLOBALS['isxm_t']['cron'] = [];
foreach ( glob( $watch . '*' ) as $f ) @unlink( $f );
proc_terminate( $fake ); @unlink( $fake_log );

group( 'File Manager writes go up at once' );
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_fm_' . getmypid() . '.jsonl';
$fake_port = 26000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
migration_fixture( 0 );
$conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn );
$fm_puts = function () use ( $fake_log ) { $o = []; foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { $row = json_decode( $line, true ); if ( $row['method'] === 'PUT' ) $o[] = rawurldecode( $row['uri'] ); } return $o; };
delete_option( ISXM_Tools::SERVER_MANIFEST );
$fm_dir = ABSPATH . 'download/FM Spec/';
wp_mkdir_p( $fm_dir ); file_put_contents( $fm_dir . 'JBL PartyBox.pdf', 'pdf' );
wp_mkdir_p( ABSPATH . 'download/Other/' ); file_put_contents( ABSPATH . 'download/Other/o.pdf', 'o' );
file_put_contents( ISXM_TEST_UPLOADS . '/fm.jpg', 'j' );
$set( [ 'offload_enabled' => true, 'offload_server_folders' => 'download/FM Spec/' ] );
set_transient( ISXM_Tools::SERVER_STATS, [ 'stale' ], 300 );
$up_note = 'Uploaded to ' . ISXM_Tools::destination_label();
$notes = ISXM_Tools::offload_server_file( [], 'download/FM Spec/JBL PartyBox.pdf' );
t( 'A file in a chosen folder is uploaded under its own path', count( $fm_puts() ) === 1 && substr( $fm_puts()[0], -strlen( 'download/FM Spec/JBL PartyBox.pdf' ) ) === 'download/FM Spec/JBL PartyBox.pdf', json_encode( $fm_puts() ) );
t( '…recorded in the manifest with its mtime, stats cache dropped', ( ISXM_Tools::server_manifest()['download/FM Spec/JBL PartyBox.pdf'] ?? 0 ) === filemtime( $fm_dir . 'JBL PartyBox.pdf' ) && get_transient( ISXM_Tools::SERVER_STATS ) === false );
t( '…and the toast names where it went (provider · bucket)', $notes === [ $up_note ] && strpos( $up_note, ' · bucket ' ) !== false, json_encode( $notes ) );
$heads = [];
$prev_provider = $GLOBALS['isxm_t']['http_provider'] ?? null;
$GLOBALS['isxm_t']['http_provider'] = function ( $url, $args ) use ( &$heads ) {
    $heads[] = [ 'url' => $url, 'args' => $args ];
    return [ 'response' => [ 'code' => strpos( $url, 'never-sent' ) !== false ? 404 : 200 ], 'body' => '' ];
};
$st = ISXM_Tools::server_file_status( 'download/FM Spec/JBL PartyBox.pdf' );
$head = end( $heads );
t( '"Check on the bucket" asks the bucket with HEAD for that key', $head && $head['args']['method'] === 'HEAD' && strpos( $head['url'], '/download/FM%20Spec/JBL%20PartyBox.pdf' ) !== false, json_encode( $head ) );
t( '…finds it, with its key and bucket URL', ! is_wp_error( $st ) && $st['exists'] === true && $st['key'] === 'download/FM Spec/JBL PartyBox.pdf' && substr( $st['url'], -strlen( 'download/FM%20Spec/JBL%20PartyBox.pdf' ) ) === 'download/FM%20Spec/JBL%20PartyBox.pdf', json_encode( $st ) );
$st = ISXM_Tools::server_file_status( 'download/never-sent.pdf' );
t( '…and says so when a file is not there', ! is_wp_error( $st ) && $st['exists'] === false && $st['destination'] === ISXM_Tools::destination_label(), json_encode( $st ) );
$GLOBALS['isxm_t']['http_provider'] = $prev_provider;
if ( $prev_provider === null ) unset( $GLOBALS['isxm_t']['http_provider'] );
t( 'So the hourly watch has nothing left for it', ISXM_Tools::server_pending_files( 'download/FM Spec/' ) === [] );
$GLOBALS['isxm_t']['cron'] = [];
$notes = ISXM_Tools::offload_server_file( [], 'download/Other/o.pdf' );
t( 'A file outside the chosen folders goes up too…', count( $fm_puts() ) === 2 && isset( ISXM_Tools::server_manifest()['download/Other/o.pdf'] ) );
t( '…and its top folder replaces the chosen sub-folder on the Offload card', ISXM_Settings::server_folders() === [ 'download/' ], json_encode( ISXM_Settings::server_folders() ) );
t( '…which the toast says', $notes === [ $up_note, 'added download/ to the Offload media card' ], json_encode( $notes ) );
t( '…and the hourly watch is now scheduled', (bool) wp_next_scheduled( ISXM_Tools::WATCH_HOOK ) );
t( 'A second file there adds nothing more', ISXM_Tools::offload_server_file( [], 'download/FM Spec/JBL PartyBox.pdf' ) === [ $up_note ] && ISXM_Settings::server_folders() === [ 'download/' ] );
wp_mkdir_p( ABSPATH . 'wp-content/files/' ); file_put_contents( ABSPATH . 'wp-content/files/w.pdf', 'w' );
ISXM_Tools::offload_server_file( [], 'wp-content/files/w.pdf' );
t( 'Under wp-content/ the folder below it is added, not wp-content/ itself', ISXM_Settings::server_folders() === [ 'download/', 'wp-content/files/' ], json_encode( ISXM_Settings::server_folders() ) );
file_put_contents( ABSPATH . 'robots-fm.txt', 'r' );
$puts_before = count( $fm_puts() );
t( 'A file at the site root goes up but adds no folder (its links stay on the site)', ISXM_Tools::offload_server_file( [], 'robots-fm.txt' ) === [ $up_note ] && count( $fm_puts() ) === $puts_before + 1 && count( ISXM_Settings::server_folders() ) === 2 );
t( 'A Media Library file is left alone (it goes up as an attachment)', ISXM_Tools::offload_server_file( [], ISXM_Settings::uploads_relative() . 'fm.jpg' ) === [] && count( $fm_puts() ) === $puts_before + 1 );
wp_mkdir_p( ABSPATH . 'wp-content/plugins/zz/' ); file_put_contents( ABSPATH . 'wp-content/plugins/zz/a.txt', 'a' );
t( 'Site code is left alone', ISXM_Tools::offload_server_file( [], 'wp-content/plugins/zz/a.txt' ) === [] && count( ISXM_Settings::server_folders() ) === 2 );
$set( [ 'offload_enabled' => false ] );
wp_mkdir_p( ABSPATH . 'newtop/' ); file_put_contents( ABSPATH . 'newtop/n.pdf', 'n' );
t( '"Offload Media" off → nothing goes up, no folder added', ISXM_Tools::offload_server_file( [ 'kept' ], 'newtop/n.pdf' ) === [ 'kept' ] && count( $fm_puts() ) === $puts_before + 1 && count( ISXM_Settings::server_folders() ) === 2 );
$set( [ 'offload_enabled' => true ] );
delete_option( ISXM_Tools::SERVER_MANIFEST );
$conn['custom']['endpoint'] = 'http://127.0.0.1:1'; update_option( 'isxs_connections', $conn );
$notes = ISXM_Tools::offload_server_file( [], 'newtop/n.pdf' );
t( 'Storage down → not in the manifest, the toast says the hourly check retries…', ISXM_Tools::server_manifest() === [] && strpos( $notes[0], 'retried on the next hourly check' ) !== false, json_encode( $notes ) );
t( '…and the folder is on the card already, so the hourly check knows the file', in_array( 'newtop/', ISXM_Settings::server_folders(), true ) && ISXM_Tools::server_pending_files( 'newtop/' ) === [ 'newtop/n.pdf' ] );
$conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn );
@unlink( $fm_dir . 'JBL PartyBox.pdf' ); @rmdir( $fm_dir ); @unlink( ABSPATH . 'download/Other/o.pdf' ); @rmdir( ABSPATH . 'download/Other' ); @unlink( ISXM_TEST_UPLOADS . '/fm.jpg' );
@unlink( ABSPATH . 'wp-content/files/w.pdf' ); @rmdir( ABSPATH . 'wp-content/files' ); @unlink( ABSPATH . 'robots-fm.txt' );
@unlink( ABSPATH . 'wp-content/plugins/zz/a.txt' ); @rmdir( ABSPATH . 'wp-content/plugins/zz' ); @unlink( ABSPATH . 'newtop/n.pdf' ); @rmdir( ABSPATH . 'newtop' );
$GLOBALS['isxm_t']['cron'] = [];
delete_option( ISXM_Tools::SERVER_MANIFEST );
proc_terminate( $fake ); @unlink( $fake_log );

group( 'File Manager deletes reach the bucket' );
if ( ! function_exists( 'site_url' ) ) { function site_url( $path = '' ) { return home_url( $path ); } }
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_rm_' . getmypid() . '.jsonl';
$fake_port = 27000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
migration_fixture( 0 );
$conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn ); ISXM_Settings::flush_cache();
$rm_puts = function () use ( $fake_log ) { $o = []; foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { $row = json_decode( $line, true ); if ( $row['method'] === 'PUT' ) $o[] = rawurldecode( $row['uri'] ); } return $o; };
$calls = [];
$prev_provider = $GLOBALS['isxm_t']['http_provider'] ?? null;
$delete_code = 204;
$GLOBALS['isxm_t']['http_provider'] = function ( $url, $args ) use ( &$calls, &$delete_code ) {
    $calls[] = [ 'method' => $args['method'] ?? 'GET', 'url' => rawurldecode( $url ) ];
    return [ 'response' => [ 'code' => ( $args['method'] ?? '' ) === 'DELETE' ? $delete_code : 200 ], 'body' => '' ];
};
$deletes = function () use ( &$calls ) { return array_values( array_map( function ( $c ) { return $c['url']; }, array_filter( $calls, function ( $c ) { return $c['method'] === 'DELETE'; } ) ) ); };
delete_option( ISXM_Tools::SERVER_MANIFEST );
$rm_dir = ABSPATH . 'download/RM/';
wp_mkdir_p( $rm_dir );
$set( [ 'offload_enabled' => true, 'offload_server_folders' => 'download/RM/', 'remove_local' => false, 'persist_urls' => true, 'deliver_enabled' => false ] );
$label = ISXM_Tools::destination_label();

update_option( ISXM_Tools::SERVER_MANIFEST, [ 'download/RM/up.pdf' => 1 ] );
$notes = ISXM_Tools::forget_server_file( [], 'download/RM/up.pdf' );
t( 'Deleting a file this plugin uploaded deletes its bucket copy', count( $deletes() ) === 1 && substr( $deletes()[0], -strlen( '/download/RM/up.pdf' ) ) === '/download/RM/up.pdf', json_encode( $calls ) );
t( '…forgets it, and says where', ! isset( ISXM_Tools::server_manifest()['download/RM/up.pdf'] ) && $notes === [ 'removed from ' . $label ], json_encode( $notes ) );
$calls = [];
t( 'A file it never uploaded is not touched on the bucket', ISXM_Tools::forget_server_file( [ 'x' ], 'download/RM/other.pdf' ) === [ 'x' ] && $deletes() === [] );
update_option( ISXM_Tools::SERVER_MANIFEST, [ 'download/RM/up.pdf' => 1 ] );
$delete_code = 403;
$notes = ISXM_Tools::forget_server_file( [], 'download/RM/up.pdf' );
t( 'Bucket delete failing: still remembered, and the toast says it is still there', isset( ISXM_Tools::server_manifest()['download/RM/up.pdf'] ) && strpos( $notes[0] ?? '', 'still on ' . $label ) === 0, json_encode( $notes ) );
$delete_code = 204;

file_put_contents( $rm_dir . 'kept.pdf', 'k' );
$set( [ 'remove_local' => true, 'persist_urls' => true ] );
ISXM_Tools::offload_server_file( [], 'download/RM/kept.pdf' );
t( 'Remove Local Media does not touch files outside the Media Library', is_file( $rm_dir . 'kept.pdf' ) && isset( ISXM_Tools::server_manifest()['download/RM/kept.pdf'] ) );

$GLOBALS['isxm_t']['http_provider'] = $prev_provider;
if ( $prev_provider === null ) unset( $GLOBALS['isxm_t']['http_provider'] );
foreach ( glob( $rm_dir . '*' ) as $f ) @unlink( $f ); @rmdir( $rm_dir );
delete_option( ISXM_Tools::SERVER_MANIFEST );
$set( [ 'remove_local' => false ] );
proc_terminate( $fake ); @unlink( $fake_log );

group( 'Shrink PDFs' );
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_pdf_' . getmypid() . '.jsonl';
$fake_port = 28000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
migration_fixture( 0 );
$conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn ); ISXM_Settings::flush_cache();
$pdf_puts = function () use ( $fake_log ) { $o = []; foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { $row = json_decode( $line, true ); if ( $row['method'] === 'PUT' ) $o[] = rawurldecode( substr( $row['uri'], strpos( $row['uri'], 'download/' ) ) ); } return $o; };
delete_option( ISXM_Tools::SERVER_MANIFEST ); delete_option( ISXM_Tools::PDF_DONE ); delete_option( ISXM_Tools::PDF_SAVED );
$pdf_dir = ABSPATH . 'download/PDF Spec/';
wp_mkdir_p( $pdf_dir );
file_put_contents( $pdf_dir . 'big one.pdf', '%PDF-' . str_repeat( 'x', 995 ) );   // 1000 B → shrinks to 400
file_put_contents( $pdf_dir . 'small.pdf', '%PDF-' . str_repeat( 'y', 95 ) );      // 100 B → only 5% smaller
file_put_contents( $pdf_dir . 'broken.pdf', '%PDF-' . str_repeat( 'z', 195 ) );    // runner fails on it
file_put_contents( $pdf_dir . 'notes.txt', 'not a pdf' );
$commands = [];
// Fake Ghostscript: reads -sOutputFile, writes a shrunk copy (or fails / barely shrinks).
$GLOBALS['isxm_t']['filters']['isxs_pdf_runner'] = function () use ( &$commands ) {
    return function ( $cmd ) use ( &$commands ) {
        $commands[] = $cmd;
        preg_match( "#-sOutputFile='([^']+)' '([^']+)'#", $cmd, $m );
        if ( strpos( $m[2], 'broken' ) !== false ) return 1;
        $in = (int) filesize( $m[2] );
        file_put_contents( $m[1], '%PDF-' . str_repeat( 's', (int) ( $in * ( strpos( $m[2], 'small' ) !== false ? 0.95 : 0.4 ) ) - 5 ) );
        return 0;
    };
};
$set( [ 'offload_server_folders' => 'download/PDF Spec/', 'pdf_folders' => '', 'pdf_dpi' => 150, 'pdf_backup' => '' ] );
update_option( ISXM_Tools::SERVER_MANIFEST, [ 'download/PDF Spec/big one.pdf' => 123 ] );
t( 'Without its own pick it goes through the Offload card\'s folders', ISXM_Settings::pdf_folders() === [ 'download/PDF Spec/' ] );
t( 'Only PDFs are counted', ISXM_Tools::tool_total( 'compress_pdf' ) === 3 && ! in_array( 'download/PDF Spec/notes.txt', ISXM_Tools::pdf_pending_files(), true ) );
t( 'A run can start (a runner stands in for Ghostscript)', ISXM_Tools::precheck_tool( 'compress_pdf' ) === true || ! is_wp_error( ISXM_Tools::precheck_tool( 'compress_pdf' ) ) || ISXM_Tools::precheck_tool( 'compress_pdf' )->get_error_code() !== 'isxs_no_ghostscript' );
$batch = new ReflectionMethod( 'ISXM_Tools', 'batch_compress_pdf' );
if ( PHP_VERSION_ID < 80100 ) $batch->setAccessible( true );
$r = $batch->invoke( new ISXM_Tools(), '' );
t( 'The command asks for /ebook and quotes paths with spaces', strpos( $commands[0], '-dPDFSETTINGS=/ebook' ) !== false && strpos( $commands[0], "'" . $pdf_dir . "big one.pdf'" ) !== false, $commands[0] ?? '' );
t( 'A PDF that shrinks is replaced under the same name', filesize( $pdf_dir . 'big one.pdf' ) === 400 );
t( 'Shrinking does not call Storage', $pdf_puts() === [], json_encode( $pdf_puts() ) );
t( 'The manifest stays stale for a separate Offload run', ISXM_Tools::server_manifest()['download/PDF Spec/big one.pdf'] === 123 && in_array( 'download/PDF Spec/big one.pdf', ISXM_Tools::server_pending_files( 'download/PDF Spec/' ), true ) );
t( 'A PDF that shrinks by under 10% is left as it is', filesize( $pdf_dir . 'small.pdf' ) === 100 );
t( 'Ghostscript failing: the file is untouched and the error is reported', filesize( $pdf_dir . 'broken.pdf' ) === 200 && count( $r['errors'] ) === 1 && strpos( $r['errors'][0], 'broken.pdf' ) !== false, json_encode( $r ) );
t( 'No temporary files are left behind', glob( $pdf_dir . '.isxs-*' ) === [] );
t( 'Bytes saved are counted', (int) get_option( ISXM_Tools::PDF_SAVED ) === 600 );
t( 'A second run has only the failed file left', ISXM_Tools::pdf_pending_files() === [ 'download/PDF Spec/broken.pdf' ] );
$set( [ 'pdf_dpi' => 72 ] );
t( 'A lower resolution makes the done files work again', count( ISXM_Tools::pdf_pending_files() ) === 3 );
$set( [ 'pdf_dpi' => 300 ] );
t( 'A higher one does not', ISXM_Tools::pdf_pending_files() === [ 'download/PDF Spec/broken.pdf' ] );

// Originals folder
$set( [ 'pdf_dpi' => 150, 'pdf_backup' => 'pdf-originals/' ] );
delete_option( ISXM_Tools::PDF_DONE );
file_put_contents( $pdf_dir . 'big one.pdf', '%PDF-' . str_repeat( 'o', 995 ) );
$orig = file_get_contents( $pdf_dir . 'big one.pdf' );
ISXM_Tools::compress_pdf_file( 'download/PDF Spec/big one.pdf' );
t( 'With an originals folder, the original is copied there under its own path first', file_get_contents( ABSPATH . 'pdf-originals/download/PDF Spec/big one.pdf' ) === $orig && filesize( $pdf_dir . 'big one.pdf' ) === 400 );
file_put_contents( $pdf_dir . 'big one.pdf', '%PDF-' . str_repeat( 'n', 995 ) );
ISXM_Tools::compress_pdf_file( 'download/PDF Spec/big one.pdf' );
t( '…and the first original kept there is never overwritten', file_get_contents( ABSPATH . 'pdf-originals/download/PDF Spec/big one.pdf' ) === $orig );
t( 'The originals folder is never shrunk itself', ! array_filter( ISXM_Tools::pdf_pending_files(), function ( $f ) { return strpos( $f, 'pdf-originals/' ) === 0; } ) );
t( 'An originals folder inside a folder being shrunk is refused', is_wp_error( ISXM_Tools::check_pdf_backup( 'download/PDF Spec/orig', 'download/PDF Spec/', '' ) ) );
t( 'An originals folder inside an Offload folder is refused (it would go up)', is_wp_error( ISXM_Tools::check_pdf_backup( 'download/orig', 'other/', 'download/' ) ) );
t( 'Site code is refused', is_wp_error( ISXM_Tools::check_pdf_backup( 'wp-content/plugins/x', '', '' ) ) );
t( 'A folder elsewhere is fine; empty means no originals', ISXM_Tools::check_pdf_backup( 'pdf-originals', 'download/', 'download/' ) === 'pdf-originals/' && ISXM_Tools::check_pdf_backup( '', '', '' ) === '' );

// PDF shrinking must work with no destination credentials and make no upload request.
$set( [ 'pdf_backup' => '', 'pdf_auto' => true, 'offload_enabled' => true ] );
$offline = 'download/PDF Spec/offline.pdf';
file_put_contents( ABSPATH . $offline, '%PDF-' . str_repeat( 'l', 995 ) );
ISXM_Tools::manifest_merge( [ $offline => 123 ] );
$disconnected = $conn;
$disconnected['custom']['bucket'] = '';
update_option( 'isxs_connections', $disconnected ); ISXM_Settings::flush_cache();
@unlink( $fake_log );
t( 'PDF run can start without Storage credentials', ! ISXM_Settings::is_configured() && ISXM_Tools::precheck_tool( 'compress_pdf' ) === true );
$local_result = ISXM_Tools::compress_pdf_file( $offline );
t( 'PDF shrinks in place without uploading', ! is_wp_error( $local_result ) && $local_result['replaced'] && ! $local_result['uploaded'] && filesize( ABSPATH . $offline ) === 400 && $pdf_puts() === [] );
t( 'PDF keeps the old manifest entry until a later upload', ISXM_Tools::server_manifest()[ $offline ] === 123 );
t( 'PDF remains eligible for a later Offload run', in_array( $offline, ISXM_Tools::server_pending_files( 'download/PDF Spec/' ), true ) );
$auto_local = 'download/PDF Spec/offline-auto.pdf';
file_put_contents( ABSPATH . $auto_local, '%PDF-' . str_repeat( 'a', 995 ) );
$local_notes = ISXM_Tools::offload_server_file( ISXM_Tools::auto_compress_pdf( [], $auto_local ), $auto_local );
t( 'File Manager auto-shrink also stays local', filesize( ABSPATH . $auto_local ) === 400 && count( $local_notes ) === 1 && $pdf_puts() === [] );
$set( [ 'pdf_auto' => false ] );
t( 'PDF compression never requires Storage credentials', ISXM_Tools::precheck_tool( 'compress_pdf' ) === true );
update_option( 'isxs_connections', $conn ); ISXM_Settings::flush_cache();

// Shrink automatically on File Manager writes (auto at priority 5, then offload at 10).
$write = function ( $rel ) { return ISXM_Tools::offload_server_file( ISXM_Tools::auto_compress_pdf( [], $rel ), $rel ); };
$set( [ 'pdf_backup' => '', 'pdf_auto' => false, 'offload_enabled' => true ] );
@unlink( $fake_log );
file_put_contents( $pdf_dir . 'auto.pdf', '%PDF-' . str_repeat( 'a', 995 ) );
$write( 'download/PDF Spec/auto.pdf' );
t( 'Shrink automatically off: a written PDF goes up as it is', filesize( $pdf_dir . 'auto.pdf' ) === 1000 );
$set( [ 'pdf_auto' => true ] );
@unlink( $fake_log );
file_put_contents( $pdf_dir . 'auto2.pdf', '%PDF-' . str_repeat( 'b', 995 ) );
$notes = $write( 'download/PDF Spec/auto2.pdf' );
$sizes = []; foreach ( file( $fake_log ) as $line ) { $row = json_decode( $line, true ); if ( $row['method'] === 'PUT' ) $sizes[] = $row['size']; }
t( 'On: shrunk first, then uploaded once — the small file', filesize( $pdf_dir . 'auto2.pdf' ) === 400 && $sizes === [ 400 ], json_encode( $sizes ) );
t( '…and the toast says both', count( $notes ) === 2 && strpos( $notes[0], 'Uploaded to' ) === 0 && strpos( $notes[1], 'shrunk from' ) === 0, json_encode( $notes ) );
wp_mkdir_p( ABSPATH . 'download/Elsewhere/' );
file_put_contents( ABSPATH . 'download/Elsewhere/e.pdf', '%PDF-' . str_repeat( 'e', 995 ) );
ISXM_Tools::auto_compress_pdf( [], 'download/Elsewhere/e.pdf' );
t( 'A PDF outside the chosen folders is not shrunk', filesize( ABSPATH . 'download/Elsewhere/e.pdf' ) === 1000 );
@unlink( ABSPATH . 'download/Elsewhere/e.pdf' ); @rmdir( ABSPATH . 'download/Elsewhere' );
file_put_contents( $pdf_dir . 'a.txt', str_repeat( 't', 1000 ) );
t( 'Other files are not touched', ISXM_Tools::auto_compress_pdf( [ 'x' ], 'download/PDF Spec/a.txt' ) === [ 'x' ] && filesize( $pdf_dir . 'a.txt' ) === 1000 );
$set( [ 'pdf_backup' => 'download/PDF Spec/orig/' ] );
wp_mkdir_p( $pdf_dir . 'orig/' );
file_put_contents( $pdf_dir . 'orig/o.pdf', '%PDF-' . str_repeat( 'o', 995 ) );
ISXM_Tools::auto_compress_pdf( [], 'download/PDF Spec/orig/o.pdf' );
t( 'Files in the originals folder are never shrunk', filesize( $pdf_dir . 'orig/o.pdf' ) === 1000 );
exec( 'rm -rf ' . escapeshellarg( $pdf_dir . 'orig' ) );
$set( [ 'pdf_backup' => '' ] );
@unlink( $fake_log );
file_put_contents( $pdf_dir . 'broken2.pdf', '%PDF-' . str_repeat( 'z', 195 ) );
$notes = $write( 'download/PDF Spec/broken2.pdf' );
$puts = 0; foreach ( file( $fake_log ) as $line ) { if ( json_decode( $line, true )['method'] === 'PUT' ) $puts++; }
t( 'Ghostscript failing: the file still goes up as it is, and the toast says why', $puts === 1 && filesize( $pdf_dir . 'broken2.pdf' ) === 200 && strpos( implode( ' ', $notes ), 'not shrunk:' ) !== false, json_encode( $notes ) );
$set( [ 'pdf_auto' => false ] );

unset( $GLOBALS['isxm_t']['filters']['isxs_pdf_runner'] );
t( 'No Ghostscript: a run cannot start, and says to ask the host', ISXM_Pdf::ghostscript() !== '' || ( is_wp_error( ISXM_Tools::precheck_tool( 'compress_pdf' ) ) && ISXM_Tools::precheck_tool( 'compress_pdf' )->get_error_code() === 'isxs_no_ghostscript' ) );
foreach ( glob( $pdf_dir . '*' ) as $f ) @unlink( $f ); @rmdir( $pdf_dir );
exec( 'rm -rf ' . escapeshellarg( ABSPATH . 'pdf-originals' ) );
delete_option( ISXM_Tools::SERVER_MANIFEST ); delete_option( ISXM_Tools::PDF_DONE ); delete_option( ISXM_Tools::PDF_SAVED );
$set( [ 'pdf_backup' => '' ] );
proc_terminate( $fake ); @unlink( $fake_log );

group( 'Manifest: no lost entries, and "Check on the bucket" repairs them' );
migration_fixture( 0 );
delete_option( ISXM_Tools::SERVER_MANIFEST );
update_option( ISXM_Tools::SERVER_MANIFEST, [ 'a/1.pdf' => 1, 'a/2.pdf' => 2 ] );
ISXM_Tools::manifest_merge( [ 'a/3.pdf' => 3, 'a/1.pdf' => 10 ], [ 'a/2.pdf' ] );
t( 'manifest_merge adds, updates and removes only what it is given', ISXM_Tools::server_manifest() === [ 'a/1.pdf' => 10, 'a/3.pdf' => 3 ], json_encode( ISXM_Tools::server_manifest() ) );

// A batch that started before File Manager recorded a file must not drop it.
$mf_dir = ABSPATH . 'download/MF/';
wp_mkdir_p( $mf_dir );
file_put_contents( $mf_dir . 'batch.pdf', 'b' );
$set( [ 'offload_server_folders' => 'download/MF/', 'offload_enabled' => true ] );
delete_option( ISXM_Tools::SERVER_MANIFEST );
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_mf_' . getmypid() . '.jsonl';
$fake_port = 29000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
$conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn ); ISXM_Settings::flush_cache();
// The batch checks its stop signal before each upload — after it has read the
// manifest. That is when another request (File Manager) records its file.
$GLOBALS['isxm_t']['on_get_option'][ ISXM_Job::SIGNAL_PREFIX . 'offload_folders' ] = function () {
    ISXM_Tools::manifest_merge( [ 'download/MF/from-file-manager.pdf' => 123 ] );
};
$batch = new ReflectionMethod( 'ISXM_Tools', 'batch_offload_folders' );
if ( PHP_VERSION_ID < 80100 ) $batch->setAccessible( true );
$batch->invoke( new ISXM_Tools(), '0|', false );
t( 'A folder batch keeps an entry another request recorded meanwhile, and adds its own', ( ISXM_Tools::server_manifest()['download/MF/from-file-manager.pdf'] ?? 0 ) === 123 && isset( ISXM_Tools::server_manifest()['download/MF/batch.pdf'] ), json_encode( ISXM_Tools::server_manifest() ) );
$prev_provider = $GLOBALS['isxm_t']['http_provider'] ?? null;

// Heal: on the bucket with the same size, but missing from the manifest.
file_put_contents( $mf_dir . 'lost.pdf', str_repeat( 'l', 1234 ) );
$GLOBALS['isxm_t']['http_provider'] = function ( $url, $args ) {
    if ( strpos( $url, 'missing.pdf' ) !== false ) return [ 'response' => [ 'code' => 404 ], 'body' => '' ];
    return [ 'response' => [ 'code' => 200 ], 'body' => '', 'headers' => [ 'content-length' => strpos( $url, 'other-size' ) !== false ? '99' : '1234' ] ];
};
$st = ISXM_Tools::server_file_status( 'download/MF/lost.pdf', true );
t( '"Check on the bucket" records a file it finds there with the same size', $st['exists'] && $st['healed'] === true && ISXM_Tools::server_manifest()['download/MF/lost.pdf'] === filemtime( $mf_dir . 'lost.pdf' ), json_encode( $st ) );
t( '…once (a second check changes nothing)', ISXM_Tools::server_file_status( 'download/MF/lost.pdf', true )['healed'] === false );
file_put_contents( $mf_dir . 'other-size.pdf', str_repeat( 'o', 1234 ) );
t( 'A different size on the bucket is not recorded', ISXM_Tools::server_file_status( 'download/MF/other-size.pdf', true )['healed'] === false && ! isset( ISXM_Tools::server_manifest()['download/MF/other-size.pdf'] ) );
file_put_contents( $mf_dir . 'missing.pdf', 'm' );
t( 'Not on the bucket: nothing recorded', ISXM_Tools::server_file_status( 'download/MF/missing.pdf', true )['exists'] === false && ! isset( ISXM_Tools::server_manifest()['download/MF/missing.pdf'] ) );
t( 'Without heal it only looks', ( function () use ( $mf_dir ) { file_put_contents( $mf_dir . 'look.pdf', str_repeat( 'k', 1234 ) ); $r = ISXM_Tools::server_file_status( 'download/MF/look.pdf' ); return $r['healed'] === false && ! isset( ISXM_Tools::server_manifest()['download/MF/look.pdf'] ); } )() );

$GLOBALS['isxm_t']['http_provider'] = $prev_provider;
if ( $prev_provider === null ) unset( $GLOBALS['isxm_t']['http_provider'] );
foreach ( glob( $mf_dir . '*' ) as $f ) @unlink( $f ); @rmdir( $mf_dir );
delete_option( ISXM_Tools::SERVER_MANIFEST );
proc_terminate( $fake ); @unlink( $fake_log );

group( 'Only administrators widen the Offload card or shrink PDFs automatically' );
migration_fixture( 0 );
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_sec_' . getmypid() . '.jsonl';
$fake_port = 30000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
$conn = get_option( 'isxs_connections' ); $conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port"; update_option( 'isxs_connections', $conn ); ISXM_Settings::flush_cache();
$sec_puts = function () use ( $fake_log ) { $n = 0; foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { if ( json_decode( $line, true )['method'] === 'PUT' ) $n++; } return $n; };
delete_option( ISXM_Tools::SERVER_MANIFEST );
$set( [ 'offload_enabled' => true, 'offload_server_folders' => 'download/Chosen/', 'pdf_auto' => true, 'pdf_folders' => 'download/Chosen/' ] );
wp_mkdir_p( ABSPATH . 'download/Chosen/' ); wp_mkdir_p( ABSPATH . 'download/Other/' ); wp_mkdir_p( ABSPATH . 'wp-content/updraft/' );
file_put_contents( ABSPATH . 'download/Other/x.pdf', 'x' );
file_put_contents( ABSPATH . 'download/Chosen/c.pdf', '%PDF-' . str_repeat( 'c', 995 ) );
file_put_contents( ABSPATH . 'wp-content/updraft/backup-db.gz', 'db' );
$GLOBALS['isxm_t']['not_admin'] = true;
t( 'Not an administrator: a file outside the chosen folders does not go up…', ISXM_Tools::offload_server_file( [], 'download/Other/x.pdf' ) === [] && $sec_puts() === 0 );
t( '…and the Offload card is not changed', ISXM_Settings::server_folders() === [ 'download/Chosen/' ] );
$GLOBALS['isxm_t']['filters']['isxs_pdf_runner'] = function () { return function () { return 0; }; };
t( 'Not an administrator: PDFs are not shrunk automatically', ISXM_Tools::auto_compress_pdf( [], 'download/Chosen/c.pdf' ) === [] && filesize( ABSPATH . 'download/Chosen/c.pdf' ) === 1000 );
t( '…but a file inside a chosen folder still goes up', count( ISXM_Tools::offload_server_file( [], 'download/Chosen/c.pdf' ) ) === 1 && $sec_puts() === 1 );
unset( $GLOBALS['isxm_t']['not_admin'], $GLOBALS['isxm_t']['filters']['isxs_pdf_runner'] );
t( 'Administrator: a backup folder is never added (and its files do not go up)', ISXM_Tools::offload_server_file( [], 'wp-content/updraft/backup-db.gz' ) === [] && ISXM_Settings::server_folders() === [ 'download/Chosen/' ] && $sec_puts() === 1 );
t( 'Ghostscript is stopped after a time limit when `timeout` exists', strpos( ISXM_Pdf::command( 'gs', 'in.pdf', 'out.pdf', 150, '/usr/bin/timeout' ), "'/usr/bin/timeout' -k 5 60 'gs'" ) === 0 && strpos( ISXM_Pdf::command( 'gs', 'in.pdf', 'out.pdf', 150, '' ), "'gs'" ) === 0 );
foreach ( [ 'download/Chosen/c.pdf', 'download/Other/x.pdf', 'wp-content/updraft/backup-db.gz' ] as $f ) @unlink( ABSPATH . $f );
@rmdir( ABSPATH . 'download/Chosen' ); @rmdir( ABSPATH . 'download/Other' ); @rmdir( ABSPATH . 'wp-content/updraft' );
$set( [ 'pdf_auto' => false, 'pdf_folders' => '' ] );
delete_option( ISXM_Tools::SERVER_MANIFEST );
proc_terminate( $fake ); @unlink( $fake_log );

group( 'Source folder picker' );
migration_fixture( 2 );
$seen = [];
$GLOBALS['isxm_t']['http_provider'] = function ( $url ) use ( &$seen ) {
    parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $q ); $seen[] = $q;
    if ( isset( $q['delimiter'] ) ) {
        return [ 'response' => [ 'code' => 200 ], 'body' => '<ListBucketResult><IsTruncated>false</IsTruncated>'
            . '<CommonPrefixes><Prefix>wp-content/uploads/</Prefix></CommonPrefixes><CommonPrefixes><Prefix>wp-content/a&amp;b/</Prefix></CommonPrefixes></ListBucketResult>' ];
    }
    $prefix = $q['prefix'] ?? '';
    if ( $prefix === 'wp-content/uploads/' ) return migration_listing( [ 'wp-content/uploads/', 'wp-content/uploads/m1.jpg', 'wp-content/uploads/m2-300x300.jpg', 'wp-content/uploads/stray.jpg' ] );
    return migration_listing( [ $prefix . 'spec.pdf' ] );
};
$folders = ISXM_Migrate::list_source_folders( 'wp-content/' );
t( 'Lists one level via delimiter=/ and decodes entities', $folders['folders'] === [ 'wp-content/uploads/', 'wp-content/a&b/' ] && ! $folders['truncated'] && end( $seen )['prefix'] === 'wp-content/' && end( $seen )['delimiter'] === '/', json_encode( $folders ) );
t( 'Uploads folder: originals and sizes resolve to attachments, strays and markers do not', ISXM_Migrate::count_attachment_matches( 'wp-content/uploads/' ) === 2 );
t( 'Non-media folder scores 0', ISXM_Migrate::count_attachment_matches( 'download/' ) === 0 );
$roles = ISXM_Tools::assign_source_folders( [ 'download/', 'wp-content/uploads/' ], 'old/' );
t( 'The folder with attachments becomes the Source Prefix, the rest copied as-is', $roles['prefix'] === 'wp-content/uploads/' && $roles['media'] && $roles['extras'] === 'download/' && $roles['warning'] === '' && $roles['notice'] === '', json_encode( $roles ) );
$calls = 0;
$roles = ISXM_Tools::assign_source_folders( [ 'download/Specification/' ], 'wp-content/uploads/', function () use ( &$calls ) { $calls++; return 0; } );
t( 'A single non-media folder is sampled and copied as-is: no Media Library in this run', $calls === 1 && ! $roles['media'] && $roles['extras'] === 'download/Specification/' && $roles['prefix'] === 'wp-content/uploads/' && $roles['notice'] !== '' && $roles['warning'] === '', json_encode( $roles ) );
$roles = ISXM_Tools::assign_source_folders( [ 'wp-content/uploads/' ], '', function () { return 7; } );
t( 'A single uploads folder is the Media Library', $roles['media'] && $roles['prefix'] === 'wp-content/uploads/' && $roles['extras'] === '' );
$roles = ISXM_Tools::assign_source_folders( [ 'a/', 'old/' ], 'old/', function () { return 0; } );
t( 'No matches anywhere: every folder copied as-is, previous prefix kept but unused', ! $roles['media'] && $roles['prefix'] === 'old/' && $roles['extras'] === 'a/, old/' );
$roles = ISXM_Tools::assign_source_folders( [ 'a/', 'b/' ], 'old/', function () { return new WP_Error( 'x', 'down' ); } );
t( 'Source unreachable: previous setting kept, connection warning', ! $roles['media'] && $roles['extras'] === 'a/, b/' && strpos( $roles['warning'], 'source connection' ) !== false );
$roles = ISXM_Tools::assign_source_folders( [ 'wp-content/uploads/', 'wp-content/uploads/2024/', 'download/' ], '', function ( $f ) { return $f === 'wp-content/uploads/' ? 5 : 1; } );
t( 'A folder inside the chosen root is not copied twice', $roles['extras'] === 'download/', json_encode( $roles ) );
$GLOBALS['isxm_t']['options']['isxs_settings'] = array_merge( get_option( 'isxs_settings' ), [ 'source_prefix' => 'wp-content/uploads/', 'source_extra_prefixes' => "download/\nfiles/" ] );
ISXM_Settings::flush_cache();
t( 'Picker value derives from the two settings, root first', ISXM_Settings::source_folders() === 'wp-content/uploads/, download/, files/' );
$GLOBALS['isxm_t']['options']['isxs_settings']['source_media'] = false; ISXM_Settings::flush_cache();
t( 'Without a Media Library the unused root is not shown', ISXM_Settings::source_folders() === 'download/, files/' );
$GLOBALS['isxm_t']['options']['isxs_settings']['cdn_domain'] = 'cdn.example.test'; ISXM_Settings::flush_cache();

group( 'Migrate only the picked folders (no Media Library)' );
$fake_log  = sys_get_temp_dir() . '/isxm_fake_s3_extras_only_' . getmypid() . '.jsonl';
$fake_port = 21000 + ( getmypid() % 1000 );
@unlink( $fake_log );
$fake = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$fake_port", __DIR__ . '/fake-s3.php' ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'ISXM_FAKE_S3_LOG' => $fake_log ] );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $fake_port ); $i++ ) usleep( 100000 );
$job = migration_fixture( 2 ); $db = $GLOBALS['wpdb'];
$job->total = 0; $job->save(); // a real migrate starts at 0 (tool_total('migrate'))
$conn = get_option( 'isxs_connections' );
$conn['custom']['endpoint'] = "http://127.0.0.1:$fake_port";
$conn['minio'] = $conn['custom']; $conn['minio']['bucket'] = 'source';
update_option( 'isxs_connections', $conn );
$GLOBALS['isxm_t']['options']['isxs_settings'] = array_merge( get_option( 'isxs_settings' ), [
    'source_provider' => 'minio', 'source_media' => false, 'source_extra_prefixes' => 'download/Specification/', 'source_public_base_url' => 'https://src.example.com' ] );
ISXM_Settings::flush_cache();
$listed = [];
$GLOBALS['isxm_t']['http_provider'] = function ( $url, $args ) use ( &$listed ) {
    parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $q );
    if ( isset( $q['list-type'] ) ) {
        $listed[] = $q['prefix'] ?? '';
        $pfx = $q['prefix'] ?? '';
        return migration_listing( $pfx === 'download/Specification/' ? [ 'download/Specification/x.pdf', 'download/Specification/y.pdf' ] : ( $pfx === 'download/Manual/' ? [ 'download/Manual/m.pdf', 'download/Manual/n.pdf' ] : [ 'm1.jpg', 'm2.jpg' ] ) );
    }
    if ( ! empty( $args['filename'] ) ) file_put_contents( $args['filename'], 'pdf' );
    return [ 'response' => [ 'code' => 200 ], 'body' => 'pdf' ];
};
$count = ( new ReflectionMethod( 'ISXM_Tools', 'batch_migrate' ) );
if ( PHP_VERSION_ID < 80100 ) $count->setAccessible( true );
$counted = $count->invoke( new ISXM_Tools(), 'count|' );
t( 'Counting phase counts only the picked folder, exactly', $counted['cursor'] === 'run|' && $counted['total_delta'] === 2 && $counted['total_complete'] === true && $listed === [ 'download/Specification/' ], json_encode( [ $counted, $listed ] ) );
// What the runner does with a counting result.
$job = ISXM_Job::get( 'migrate' ); $job->total += $counted['total_delta']; $job->total_complete = true; $job->save();
$listed = [];
pipeline_drain();
$puts = [];
foreach ( is_file( $fake_log ) ? file( $fake_log ) : [] as $line ) { $row = json_decode( $line, true ); if ( $row['method'] === 'PUT' ) $puts[] = $row['uri']; }
proc_terminate( $fake ); @unlink( $fake_log );
$done = ISXM_Job::get( 'migrate' );
t( 'Media Library untouched: only the picked folder is listed', $listed === [ 'download/Specification/' ], json_encode( $listed ) );
t( 'Picked files copied under their own keys', $puts === [ '/media/download/Specification/x.pdf', '/media/download/Specification/y.pdf' ], json_encode( $puts ) );
t( 'Total fixed from the start; progress ends at total/total', $done->processed === 2 && $done->total === 2 && $done->total_complete && $done->migration['stage'] === 'complete', json_encode( [ $done->processed, $done->total, $done->total_complete, $done->migration['stage'] ] ) );
$GLOBALS['isxm_t']['options']['isxs_settings']['source_extra_prefixes'] = 'download/Specification/, download/Manual/'; ISXM_Settings::flush_cache();
$listed = [];
$first  = $count->invoke( new ISXM_Tools(), 'count|' );
$second = $count->invoke( new ISXM_Tools(), $first['cursor'] );
t( 'Several folders: counted one after the other, complete only after the last', $first['cursor'] === 'count|1:' && ! $first['total_complete'] && $first['phase'] === 'counting' && $second['cursor'] === 'run|' && $second['total_complete'] && $first['total_delta'] + $second['total_delta'] === 4 && $listed === [ 'download/Specification/', 'download/Manual/' ], json_encode( [ $first, $second, $listed ] ) );

group( 'Work rows of finished or abandoned runs are purged' );
$job = migration_fixture( 0 ); $db = $GLOBALS['wpdb'];
t( 'Starting a migrate run queues a purge', isset( $GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] ) );
$fill = function ( $run, $n ) {
    $db = $GLOBALS['wpdb'];
    for ( $i = 0; $i < $n; $i++ ) $db->db->exec( 'INSERT INTO wp_isxs_migration_work(run_id,kind,item_hash,payload) VALUES (' . $db->db->quote( $run ) . ",'url'," . $db->db->quote( hash( 'sha256', $run . $i ) ) . ",'{}')" );
};
$rows = function ( $run = null ) {
    $db = $GLOBALS['wpdb'];
    return (int) $db->get_var( 'SELECT COUNT(*) FROM wp_isxs_migration_work' . ( $run === null ? '' : ' WHERE run_id=' . $db->db->quote( $run ) ) );
};
$fill( 'rOLD1', 7 ); $fill( 'rOLD2', 5 ); $fill( $job->run_id, 4 );
unset( $GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] );
t( 'Purge drops every old run and keeps the live one', ISXM_Migration_Store::purge() === true && $rows() === 4 && $rows( $job->run_id ) === 4 );
t( 'Nothing left: no follow-up purge scheduled', ! isset( $GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] ) );
$job->finish( ISXM_Job::STATE_PAUSED );
ISXM_Migration_Store::purge();
t( 'A paused run keeps its rows (Resume still needs them)', $rows( $job->run_id ) === 4 );
$job = ISXM_Job::get( 'migrate' ); $job->state = ISXM_Job::STATE_RUNNING; $job->save();
$job->finish( ISXM_Job::STATE_DONE );
t( 'Finishing a run queues a purge', isset( $GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] ) );
ISXM_Migration_Store::purge();
t( 'A finished run leaves no rows behind', $rows() === 0 );
$job = migration_fixture( 0 ); $db = $GLOBALS['wpdb']; $fill( $job->run_id, 3 );
$job->finish( ISXM_Job::STATE_PAUSED ); // nothing driving it: cancel settles it on the spot
unset( $GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] );
ISXM_Background::cancel_job( 'migrate' );
t( 'Cancel queues a purge', isset( $GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] ) );
ISXM_Migration_Store::purge();
t( 'A cancelled run leaves no rows behind', $rows() === 0 );
$fill( 'rBIG', ISXM_Migration_Store::PURGE_CHUNK + 10 );
unset( $GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] );
t( 'Out of time: stops after one chunk and reschedules itself', ISXM_Migration_Store::purge( 0 ) === false && $rows() === 10 && isset( $GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] ) );
t( 'The next cron finishes the job', ISXM_Migration_Store::purge() === true && $rows() === 0 );
$fill( 'rOLD3', 3 );
$live = ISXM_Job::start( 'migrate', 0, 'run|' ); $fill( $live->run_id, 2 );
ISXM_Migration_Store::purge();
t( 'A run started before the purge runs keeps its rows', $rows( $live->run_id ) === 2 && $rows() === 2 );

group( 'Clear old migration data button' );
$job = migration_fixture( 0 ); $job->finish( ISXM_Job::STATE_DONE );
$fill( 'rOLD1', 6 ); $fill( 'rOLD2', 4 );
t( 'Card shows the table size', ISXM_Migration_Store::stats() === [ 'rows' => 10, 'bytes' => 1000 ] && ISXM_Migration_Store::size_label( ISXM_Migration_Store::stats() ) === '≈ 10 rows · 1.0 KB' );
$GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] = time();
$r = ISXM_Migration_Store::clear_now();
t( 'No run to resume: whole table truncated at once', $r['mode'] === 'truncate' && $r['done'] && $rows() === 0 && $r['rows'] === 0, json_encode( $r ) );
t( '...and the background purge is no longer queued', ! isset( $GLOBALS['isxm_t']['cron'][ ISXM_Migration_Store::PURGE_HOOK ] ) );
$live = ISXM_Job::start( 'migrate', 0, 'run|' ); $fill( $live->run_id, 3 ); $fill( 'rOLD3', 5 ); $live->finish( ISXM_Job::STATE_PAUSED );
$r = ISXM_Migration_Store::clear_now();
t( 'A paused run keeps its rows; only older runs go', $r['mode'] === 'chunked' && $r['done'] && $rows( $live->run_id ) === 3 && $rows() === 3 && ISXM_Migration_Store::has_live_run(), json_encode( $r ) );
$db = $GLOBALS['wpdb']; $db->fail_query = '/^TRUNCATE/'; ISXM_Job::get( 'migrate' )->delete();
$threw = false; try { ISXM_Migration_Store::clear_now(); } catch ( RuntimeException $e ) { $threw = true; }
t( 'A failed TRUNCATE is reported, not silently "done"', $threw && $rows() === 3 );
$db->fail_query = '';

group( 'Clear progress (percentage)' );
$job = migration_fixture( 0 ); $fill( $job->run_id, 4 ); $job->finish( ISXM_Job::STATE_PAUSED );
$fill( 'rOLDA', ISXM_Migration_Store::PURGE_CHUNK + 7 ); $fill( 'rOLDB', 3 );
$expect = ISXM_Migration_Store::PURGE_CHUNK + 10;
t( 'Target = all rows minus the kept run', ISXM_Migration_Store::clear_target() === $expect );
$step = ISXM_Migration_Store::purge_step( 0 );
t( 'A step reports how many rows it deleted', $step === [ 'done' => false, 'deleted' => ISXM_Migration_Store::PURGE_CHUNK ] );
$fill( 'rOLDA2', ISXM_Migration_Store::PURGE_CHUNK );
$first = ISXM_Migration_Store::clear_now( true );
$sum = $first['deleted']; $calls = 1;
while ( empty( $last ) || ! $last['done'] ) { $last = ISXM_Migration_Store::clear_now( false ); $sum += $last['deleted']; if ( ++$calls > 20 ) break; }
t( 'First call carries the target, later calls do not', isset( $first['target'] ) && $first['target'] === ISXM_Migration_Store::PURGE_CHUNK + 10 && ! isset( $last['target'] ) );
t( 'Steps add up to every old row; the kept run stays', $sum === ISXM_Migration_Store::PURGE_CHUNK + 10 && $rows() === 4 && $rows( $job->run_id ) === 4, (string) $sum );
unset( $last );
$job->delete(); $fill( 'rX', 9 );
$r = ISXM_Migration_Store::clear_now( true );
t( 'TRUNCATE: one call, deleted equals target (the dropped run\'s 4 rows count too)', $r['mode'] === 'truncate' && $r['done'] && $r['target'] === 13 && $r['deleted'] === 13 && $rows() === 0, json_encode( $r ) );
t( 'Empty table reads "empty", not the 48 KB InnoDB keeps for an empty table', ISXM_Migration_Store::size_label( [ 'rows' => 0, 'bytes' => 49152 ] ) === 'Empty — no leftover migration data' );

group( 'View details of the leftover migration data' );
if ( ! function_exists( 'get_the_title' ) ) { function get_the_title( $id ) { return 'Photo ' . $id; } }
if ( ! function_exists( 'get_edit_post_link' ) ) { function get_edit_post_link( $id ) { return 'https://example.com/wp-admin/post.php?post=' . $id . '&action=edit'; } }
$job = migration_fixture( 0 ); $job->finish( ISXM_Job::STATE_PAUSED );
$old = 'r' . base_convert( '1764000000', 10, 36 ) . 'AbCd1234';
t( 'Run start time read back from its id', ISXM_Migration_Store::run_started( $old ) === 1764000000 && ISXM_Migration_Store::run_started( 'legacy-run' ) === 0 );
$put = function ( $run, $kind, $key, $data ) { ISXM_Migration_Store::put( $run, $kind, $key, $data ); };
for ( $i = 1; $i <= 25; $i++ ) $put( $old, 'url', "u$i", [ 'old' => "https://example.com/wp-content/uploads/p$i.jpg", 'new' => "https://cdn.test/p$i.jpg" ] );
$put( $old, 'replay', 'https://cdn.test/p1.jpg', [ 'old' => 'https://cdn.test/p1.jpg', 'new' => 'https://cdn.test/p1.jpg' ] );
$put( $old, 'guid', 7, [ 'id' => 7 ] );
@mkdir( ABSPATH . 'wp-content/uploads', 0777, true ); $kept = ABSPATH . 'wp-content/uploads/kept.jpg'; file_put_contents( $kept, 'x' );
$put( $old, 'cleanup', $kept, [ 'path' => $kept, 'hash' => 'h', 'covered' => true ] );
$put( $old, 'cleanup', ABSPATH . 'wp-content/uploads/gone.jpg', [ 'path' => ABSPATH . 'wp-content/uploads/gone.jpg', 'hash' => 'h', 'covered' => true ] );
$put( $job->run_id, 'url', 'x', [ 'old' => 'a', 'new' => 'b' ] );
$runs = ISXM_Migration_Store::breakdown();
$byId = array_column( $runs, null, 'run_id' );
t( 'Counts per run and kind', count( $runs ) === 2 && $byId[ $old ]['counts'] === [ 'url' => 25, 'replay' => 1, 'guid' => 1, 'cleanup' => 2 ] && $byId[ $old ]['total'] === 29, json_encode( $runs ) );
t( 'The paused run is marked live (kept), the older one is not', $byId[ $job->run_id ]['live'] === true && $byId[ $old ]['live'] === false );
t( 'Newest run first', $runs[0]['run_id'] === $job->run_id );
$p1 = ISXM_Migration_Store::sample( $old, 'url', 0 );
$p2 = ISXM_Migration_Store::sample( $old, 'url', $p1['next_after'] );
t( 'url rows: old → new, 20 per page, then the rest', count( $p1['items'] ) === 20 && $p1['more'] && $p1['items'][0]['old'] === 'https://example.com/wp-content/uploads/p1.jpg' && $p1['items'][0]['new'] === 'https://cdn.test/p1.jpg' && count( $p2['items'] ) === 5 && ! $p2['more'] );
t( 'Pages never repeat a row', ! array_intersect( array_column( $p1['items'], 'id' ), array_column( $p2['items'], 'id' ) ) );
t( 'replay rows show the URL', ISXM_Migration_Store::sample( $old, 'replay' )['items'][0]['url'] === 'https://cdn.test/p1.jpg' );
$g = ISXM_Migration_Store::sample( $old, 'guid' )['items'][0]['attachment'];
t( 'guid rows show the media item with an edit link', $g['id'] === 7 && $g['title'] === 'Photo 7' && strpos( $g['edit'], 'post=7' ) !== false );
$c = ISXM_Migration_Store::sample( $old, 'cleanup' )['items'];
t( 'cleanup rows: path relative to the site, and whether the file is still there', $c[0]['path'] === 'wp-content/uploads/kept.jpg' && $c[0]['exists'] === true && $c[1]['exists'] === false );
$bad = false; try { ISXM_Migration_Store::sample( $old, 'payload; DROP' ); } catch ( InvalidArgumentException $e ) { $bad = true; }
t( 'Unknown kind refused', $bad );
@unlink( $kept );

echo "\n{$GLOBALS['isxm_pass']} passed; {$GLOBALS['isxm_fail']} failed\n";
exit( $GLOBALS['isxm_fail'] ? 1 : 0 );
