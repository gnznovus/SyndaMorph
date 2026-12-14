<?php
/** Site-local original-file identity for reusable media. No remote reads. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function syndamorph_storage_original_digest( int $id, ?int $expected_size=null ): ?string {
    $path = wp_attachment_is_image( $id ) ? wp_get_original_image_path( $id, true ) : get_attached_file( $id, true );
    $base = wp_get_upload_dir()['basedir'] ?? '';
    $root = $base !== '' ? realpath( $base ) : false;
    $file = is_string( $path ) && $path !== '' ? realpath( $path ) : false;
    if ( !$root || !$file || !str_starts_with( $file, rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ||
        !is_file( $file ) || !is_readable( $file ) ) { return null; }
    clearstatcache( true, $file );
    $size = filesize( $file );
    if ( !$size || $size > 25 * 1024 * 1024 || ( $expected_size !== null && $size !== $expected_size ) ) { return null; }
    $hash = hash_file( 'sha256', $file );
    return is_string( $hash ) ? $hash : null;
}

function syndamorph_storage_find_reusable_media( string $hash, string $mime, int $bytes ): int {
    $query = array( 'post_type'=>'attachment', 'post_status'=>'inherit', 'post_mime_type'=>$mime,
        'fields'=>'ids', 'orderby'=>'ID', 'order'=>'DESC', 'suppress_filters'=>true );
    $index = get_posts( $query + array( 'numberposts'=>12, 'meta_query'=>array(
        'relation'=>'OR',
        array( 'key'=>'_sm_storage_fingerprint', 'value'=>$hash ),
        array( 'key'=>'_sm_storage_sha256', 'value'=>$hash ),
    ) ) );
    // Older Media Library assets may never have been indexed. Inspect a bounded recent set.
    $recent = get_posts( $query + array( 'numberposts'=>min( 40, max( 1, intdiv( 64 * 1024 * 1024, max( 1, $bytes ) ) ) ) ) );
    foreach ( array_unique( array_merge( $index, $recent ) ) as $candidate ) {
        $id = (int)$candidate;
        if ( !current_user_can( 'edit_post', $id ) || !wp_get_attachment_url( $id ) ) { continue; }
        if ( syndamorph_storage_original_digest( $id, $bytes ) !== $hash ) { continue; }
        update_post_meta( $id, '_sm_storage_fingerprint', $hash );
        return $id;
    }
    return 0;
}

/** Per-site, per-content lock: hold lookup and write together across PHP requests. */
function syndamorph_storage_with_asset_lock( string $hash, callable $save ): string {
    global $wpdb;
    $key = 'sm_media_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix . ':' . $hash ), 0, 52 );
    if ( (int)$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,3)', $key ) ) !== 1 ) { return 'busy'; }
    try {
        return $save();
    } finally {
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
    }
}

/** Remember native Media Library uploads without adding them to the Storage shelf. */
function syndamorph_storage_index_attachment( int $id ): void {
    if ( !in_array( get_post_mime_type( $id ), syndamorph_storage_asset_mimes(), true ) ) { return; }
    $hash = syndamorph_storage_original_digest( $id );
    if ( $hash !== null ) { update_post_meta( $id, '_sm_storage_fingerprint', $hash ); }
}
add_action( 'add_attachment', 'syndamorph_storage_index_attachment' );
