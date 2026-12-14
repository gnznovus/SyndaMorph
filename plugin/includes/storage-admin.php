<?php
/** Persistent site assets and fonts. Nothing is attached to a production job. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/production-fonts.php';
require_once __DIR__ . '/storage-media.php';
require_once __DIR__ . '/storage-private-fonts.php';

function syndamorph_storage_url( string $view='assets', array $args=array() ): string {
    return add_query_arg( array( 'page'=>'syndamorph', 'tab'=>'storage', 'view'=>$view ) + $args, admin_url( 'admin.php' ) );
}

function syndamorph_storage_asset_mimes(): array {
    return array_intersect_assoc( get_allowed_mime_types(), array(
        'jpg|jpeg|jpe'=>'image/jpeg', 'png'=>'image/png', 'gif'=>'image/gif', 'webp'=>'image/webp',
        'avif'=>'image/avif', 'pdf'=>'application/pdf', 'mp4|m4v'=>'video/mp4', 'webm'=>'video/webm', 'mp3|m4a|m4b'=>'audio/mpeg',
    ) );
}

function syndamorph_storage_upload_result( string $result ): void {
    wp_safe_redirect( syndamorph_storage_url( 'assets', array( 'result'=>$result ) ), 303 );
    exit;
}

add_action( 'admin_post_syndamorph_storage_upload', static function (): void {
    if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) {
        wp_die( 'You cannot upload assets here.', '', array( 'response'=>403 ) );
    }
    if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
        wp_die( 'Use the upload form.', '', array( 'response'=>405 ) );
    }
    check_admin_referer( 'syndamorph_storage_upload' );
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $file = $_FILES['sm_storage_file'] ?? array();
    if ( !is_array( $file ) || ( $file['error'] ?? null ) !== UPLOAD_ERR_OK ||
        !is_string( $file['name'] ?? null ) || !is_string( $file['tmp_name'] ?? null ) || !is_uploaded_file( $file['tmp_name'] ) ) {
        syndamorph_storage_upload_result( 'missing' );
    }
    $bytes = filesize( $file['tmp_name'] );
    if ( !$bytes || $bytes > min( wp_max_upload_size(), 25 * 1024 * 1024 ) ) { syndamorph_storage_upload_result( 'size' ); }
    $mimes = syndamorph_storage_asset_mimes();
    $type = wp_check_filetype_and_ext( $file['tmp_name'], sanitize_file_name( $file['name'] ), $mimes );
    if ( empty( $type['ext'] ) || !in_array( $type['type'] ?? null, $mimes, true ) ) { syndamorph_storage_upload_result( 'type' ); }
    $hash = hash_file( 'sha256', $file['tmp_name'] );
    if ( $hash === false ) { syndamorph_storage_upload_result( 'error' ); }
    $result = syndamorph_storage_with_asset_lock( $hash, static function () use ( $hash, $type, $bytes, $mimes ): string {
        $id = syndamorph_storage_find_reusable_media( $hash, $type['type'], $bytes );
        if ( $id ) {
            update_post_meta( $id, '_sm_storage_pinned', '1' );
            return 'exists';
        }
        $id = media_handle_upload( 'sm_storage_file', 0, array(), array( 'test_form'=>false, 'mimes'=>$mimes ) );
        if ( is_wp_error( $id ) || !$id ) { return 'error'; }
        update_post_meta( $id, '_sm_storage_sha256', $hash );
        update_post_meta( $id, '_sm_storage_fingerprint', $hash );
        return 'saved';
    } );
    syndamorph_storage_upload_result( $result );
} );

/** Pin an existing attachment without copying or changing the underlying file. */
add_action( 'admin_post_syndamorph_storage_pin', static function (): void {
    if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) {
        wp_die( 'You cannot add assets here.', '', array( 'response'=>403 ) );
    }
    if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
        wp_die( 'Use the Storage asset picker.', '', array( 'response'=>405 ) );
    }
    $raw_id = $_POST['attachment_id'] ?? '';
    if ( !is_string( $raw_id ) || !ctype_digit( $raw_id ) || absint( $raw_id ) < 1 ) {
        syndamorph_storage_upload_result( 'unavailable' );
    }
    $id = absint( $raw_id );
    check_admin_referer( 'syndamorph_storage_pin_' . $id, 'sm_storage_pin_nonce' );
    $asset = get_post( $id );
    if ( !$asset || $asset->post_type !== 'attachment' || $asset->post_status !== 'inherit' ||
        !current_user_can( 'edit_post', $id ) || !wp_get_attachment_url( $id ) ||
        !in_array( get_post_mime_type( $id ), syndamorph_storage_asset_mimes(), true ) ) {
        syndamorph_storage_upload_result( 'unavailable' );
    }
    if ( metadata_exists( 'post', $id, '_sm_storage_sha256' ) ||
        metadata_exists( 'post', $id, '_sm_storage_pinned' ) ) {
        syndamorph_storage_upload_result( 'pinned_already' );
    }
    if ( ! add_post_meta( $id, '_sm_storage_pinned', '1', true ) &&
        !metadata_exists( 'post', $id, '_sm_storage_pinned' ) ) {
        syndamorph_storage_upload_result( 'error' );
    }
    syndamorph_storage_index_attachment( $id );
    syndamorph_storage_upload_result( 'pinned' );
} );

function syndamorph_storage_render_tab(): void {
    if ( !current_user_can( 'manage_options' ) ) { return; }
    $requested = $_GET['view'] ?? '';
    $view = in_array( $requested, array( 'fonts', 'media' ), true ) ? $requested : 'assets';
    ?>
    <div class="wrap" id="syndamorph-storage">
      <div class="sm-dashboard">
        <aside class="sm-sidebar" aria-label="Operations navigation">
          <div class="sm-brand"><span class="sm-brand-mark" aria-hidden="true">S</span><div>
            <div class="sm-brand-name">SyndaMorph</div><div class="sm-brand-caption">Operations</div></div></div>
          <div><p class="sm-nav-label">Workspace</p><?php syndamorph_operations_navigation( 'storage' ); ?></div>
          <div class="sm-sidebar-footer"><strong>Site-owned files</strong><br>Files stay available outside individual jobs.</div>
        </aside>
        <main class="sm-main">
          <div class="sm-topline"><span class="sm-breadcrumb">Workspace / <strong>Storage</strong></span></div>
          <p class="sm-kicker">Reuse across jobs</p><h1 class="sm-page-title">Storage</h1>
          <p class="sm-page-description">Keep approved assets and webfonts available on this WordPress site.</p>
          <nav class="nav-tab-wrapper sm-storage-tabs" aria-label="Storage categories">
          <?php foreach ( array( 'assets'=>'Assets', 'fonts'=>'Fonts' ) as $key=>$label ) : ?>
            <?php $active = $view === $key || ( $view === 'media' && $key === 'assets' ); ?>
            <a class="nav-tab<?php echo $active ? ' nav-tab-active' : ''; ?>" <?php if ( $active ) : ?>aria-current="page"<?php endif; ?>
              href="<?php echo esc_url( syndamorph_storage_url( $key ) ); ?>"><?php echo esc_html( $label ); ?></a>
          <?php endforeach; ?>
          </nav>
          <section class="sm-card sm-storage-card">
           <?php
           if ( 'fonts' === $view ) { syndamorph_storage_render_fonts(); }
           else { syndamorph_storage_render_assets( 'media' === $view ); }
           ?>
          </section>
        </main>
      </div>
    </div>
    <?php
}

function syndamorph_storage_render_assets( bool $picking = false ): void {
    $can_upload = current_user_can( 'upload_files' );
    if ( $picking && !$can_upload ) { echo '<p>You cannot add assets to Storage.</p>'; return; }
    $raw_page = $_GET['asset_page'] ?? 1;
    $page = is_scalar( $raw_page ) ? max( 1, min( 10000, absint( $raw_page ) ) ) : 1;
    $raw_search = $_GET['asset_search'] ?? '';
    $search = is_string( $raw_search ) ? sanitize_text_field( substr( wp_unslash( $raw_search ), 0, 200 ) ) : '';
    $view = $picking ? 'media' : 'assets';
    $visible = $picking ? syndamorph_storage_asset_mimes() : array();
    $query = new WP_Query( array( 'post_type'=>'attachment', 'post_status'=>'inherit', 'posts_per_page'=>18,
        'paged'=>$page, 's'=>$search, 'orderby'=>array( 'date'=>'DESC', 'ID'=>'DESC' ),
        'meta_query'=>array( 'relation' => $picking ? 'AND' : 'OR',
            array( 'key'=>'_sm_storage_sha256', 'compare'=>$picking ? 'NOT EXISTS' : 'EXISTS' ),
            array( 'key'=>'_sm_storage_pinned', 'compare'=>$picking ? 'NOT EXISTS' : 'EXISTS' ),
        ),
    ) + ( $picking ? array( 'post_mime_type'=>array_values( array_unique( $visible ) ),
        'post__in'=> $visible ? array() : array( 0 ) ) : array() ) );
    $notice = array( 'saved'=>'Asset saved to Storage and the WordPress Media Library.', 'exists'=>'Identical original found in Media Library and reused in Storage.',
        'busy'=>'Another upload is saving this file. Please retry in a moment.',
        'pinned'=>'Asset added to Storage. The original Media Library entry is unchanged.',
        'pinned_already'=>'This asset is already in Storage.',
        'unavailable'=>'That Media Library asset is unavailable or not supported by Storage.',
        'missing'=>'Choose a file, then try again.', 'size'=>'The file is empty or too large.', 'type'=>'This file type is not allowed in Storage.',
        'error'=>'WordPress could not save the upload.' );
    $result = $_GET['result'] ?? '';
    if ( is_string( $result ) && isset( $notice[$result] ) ) {
        printf( '<p class="notice sm-storage-notice %s" role="status">%s</p>',
            in_array( $result, array( 'saved', 'exists', 'pinned', 'pinned_already' ), true ) ? 'notice-success' : 'notice-error', esc_html( $notice[$result] ) );
    }
    ?>
    <h2><?php echo $picking ? 'Add from Media Library' : 'Reusable assets'; ?></h2>
    <?php if ( $picking ) : ?>
      <p>Choose an existing asset to add it to this shelf without creating another file.</p>
      <p><a href="<?php echo esc_url( syndamorph_storage_url() ); ?>">Back to Assets</a></p>
    <?php else : ?>
      <p>Uploads also appear in the Media Library for reuse in Gutenberg. WordPress upload URLs may be public. Don’t store confidential files here.</p>
      <?php if ( $can_upload ) : ?>
        <p><a class="button" href="<?php echo esc_url( syndamorph_storage_url( 'media' ) ); ?>">Add from Media Library</a></p>
      <?php endif; ?>
    <?php endif; ?>
    <?php if ( $can_upload && !$picking ) : ?>
      <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="sm-storage-form">
        <input type="hidden" name="action" value="syndamorph_storage_upload">
        <?php wp_nonce_field( 'syndamorph_storage_upload' ); ?>
        <label for="sm-storage-file">Choose an asset</label>
        <input type="file" id="sm-storage-file" name="sm_storage_file" required accept=".jpg,.jpeg,.png,.gif,.webp,.avif,.pdf,.mp4,.webm,.mp3">
        <button type="submit" class="button button-primary">Upload asset</button>
        <small>Up to <?php echo esc_html( size_format( min( wp_max_upload_size(), 25 * 1024 * 1024 ) ) ); ?> per asset, subject to site settings.</small>
      </form>
    <?php endif; ?>
    <form class="sm-storage-form sm-storage-search" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
      <input type="hidden" name="page" value="syndamorph"><input type="hidden" name="tab" value="storage">
      <input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>">
      <label for="sm-storage-search">Search assets</label>
      <input type="search" id="sm-storage-search" name="asset_search" value="<?php echo esc_attr( $search ); ?>">
      <button type="submit" class="button">Search</button>
      <?php if ( $search !== '' ) : ?><a href="<?php echo esc_url( syndamorph_storage_url( $view ) ); ?>">Clear search</a><?php endif; ?>
    </form>
    <p><a href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>">Open Media Library</a></p>
    <?php if ( !$query->posts ) : ?><p><?php echo $search !== '' ? 'No assets match your search.' : 'No assets on this page yet.'; ?></p><?php else : ?>
      <ul class="sm-storage-list">
        <?php foreach ( $query->posts as $asset ) :
            $url = wp_get_attachment_url( $asset->ID );
            if ( !$url || !current_user_can( 'edit_post', $asset->ID ) ) { continue; }
            $edit = get_edit_post_link( $asset->ID, 'raw' ); ?>
          <li><strong><?php echo esc_html( get_the_title( $asset->ID ) ?: 'Untitled asset' ); ?></strong>
            <span><?php echo esc_html( get_post_mime_type( $asset->ID ) ); ?></span>
            <a href="<?php echo esc_url( $url ); ?>">Open file</a>
            <?php if ( $edit ) : ?><a href="<?php echo esc_url( $edit ); ?>">Edit in Media Library</a><?php endif; ?>
            <?php if ( $picking ) : ?>
              <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="syndamorph_storage_pin">
                <input type="hidden" name="attachment_id" value="<?php echo absint( $asset->ID ); ?>">
                <input type="hidden" name="sm_storage_pin_nonce" value="<?php echo esc_attr( wp_create_nonce( 'syndamorph_storage_pin_' . $asset->ID ) ); ?>">
                <button type="submit" class="button" aria-label="<?php echo esc_attr( 'Add ' . ( get_the_title( $asset->ID ) ?: 'asset' ) . ' to Storage' ); ?>">Add to Storage</button>
              </form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ( $page > 1 || $page < $query->max_num_pages ) : ?>
      <nav class="sm-storage-pagination" aria-label="Asset pages">
        <?php if ( $page > 1 ) : ?><a href="<?php echo esc_url( syndamorph_storage_url( $view, array( 'asset_page'=>$page-1, 'asset_search'=>$search ) ) ); ?>">Previous</a><?php endif; ?>
        <span>Page <?php echo esc_html( (string)$page ); ?></span>
        <?php if ( $page < $query->max_num_pages ) : ?><a href="<?php echo esc_url( syndamorph_storage_url( $view, array( 'asset_page'=>$page+1, 'asset_search'=>$search ) ) ); ?>">Next</a><?php endif; ?>
      </nav>
    <?php endif;
}

function syndamorph_storage_render_fonts(): void {
    $fonts = syndamorph_production_font_families();
    $stored = get_posts( array( 'post_type'=>'wp_font_family', 'post_status'=>'publish', 'numberposts'=>100,
        'orderby'=>array( 'title'=>'ASC','ID'=>'ASC' ), 'suppress_filters'=>true ) );
    $ready_names = array_map( static fn( $font ) => strtolower( $font['name'] ), $fonts );
    $native = is_file( ABSPATH . 'wp-admin/font-library.php' )
        ? admin_url( 'font-library.php' ) : admin_url( 'site-editor.php?path=%2Fwp_global_styles' );
    ?>

    <h2>Private preview fonts</h2>
    <p>Site administrators can reuse these files in the local proof renderer. They are not installed as webfonts, are not in the Media Library, and are never included in a portable export. Store only files you have permission to use for this purpose. Database backups can contain these files.</p>
    <?php if ( syndamorph_private_fonts_allowed() ) :
        $result = $_GET['private_result'] ?? '';
        $messages = array( 'saved'=>'Private font saved.', 'verified'=>'The local Chromium renderer loaded and verified the face.',
            'removed'=>'Private font removed.', 'renderer'=>'Local font proof failed. The shared renderer was not contacted.',
            'invalid'=>'The private font request could not be completed.', 'sm_private_font_type'=>'Choose a valid font and face settings.',
            'sm_private_font_conflict'=>'A different file exists for that face. Remove it explicitly before replacing it.',
            'sm_private_font_capacity'=>'Private font storage is full or unavailable.',
            'sm_private_font_busy'=>'Private font storage is busy. Retry shortly.' );
        if ( is_string( $result ) && isset( $messages[$result] ) ) :
            ?> <p role="status"><?php echo esc_html( $messages[$result] ); ?></p> <?php
        endif;
        $action = admin_url( 'admin-post.php' );
        ?>
      <form class="sm-storage-form" method="post" action="<?php echo esc_url( $action ); ?>" enctype="multipart/form-data">
        <input type="hidden" name="action" value="syndamorph_private_font">
        <input type="hidden" name="operation" value="upload">
        <?php wp_nonce_field( 'syndamorph_private_font' ); ?>
        <label for="sm-private-family">Family</label><input id="sm-private-family" name="family" type="text" required maxlength="64">
        <label for="sm-private-weight">Weight</label><input id="sm-private-weight" name="weight" type="number" value="400" min="1" max="1000" required>
        <label for="sm-private-style">Style</label>
        <select id="sm-private-style" name="face_style"><option value="normal">Normal</option><option value="italic">Italic</option></select>
        <label for="sm-private-file">Font file</label>
        <input id="sm-private-file" name="private_font" type="file" accept=".woff,.woff2,.otf,.ttf" required>
        <button type="submit" class="button button-primary">Store private font</button>
        <small>256 KiB per face. This does not change the website’s typography.</small>
      </form>
      <ul class="sm-storage-list">
        <?php foreach ( syndamorph_private_font_ids() as $id ) :
            $face = syndamorph_private_font_record( $id );
            if ( ! $face ) { continue; } ?>
          <li><strong><?php echo esc_html( $face['family'] ); ?></strong>
            <span><?php echo esc_html( $face['weight'] . ' ' . $face['style'] ); ?></span>
            <form method="post" action="<?php echo esc_url( $action ); ?>">
              <input type="hidden" name="action" value="syndamorph_private_font">
              <input type="hidden" name="font_id" value="<?php echo esc_attr( $id ); ?>">
              <?php wp_nonce_field( 'syndamorph_private_font' ); ?>
              <button name="operation" value="preview" class="button">Verify local render</button>
              <button name="operation" value="remove" class="button">Remove private font</button>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <h2>Publishable webfonts</h2>
    <p>Upload approved webfonts through the WordPress Font Library. Adding a face does not set it as the site default. Removing one can change saved blocks that use it.</p>
    <p>Only use files licensed for web embedding on this site. A desktop font or a font detected in a reference does not grant permission to reuse it.</p>
    <p><a class="button button-primary" href="<?php echo esc_url( $native ); ?>">Upload fonts in WordPress</a></p>
    <h3>Stored in WordPress</h3>
    <?php if ( !$stored ) : ?><p>No uploaded font families.</p><?php else : ?>
      <ul class="sm-storage-list">
      <?php foreach ( $stored as $family ) : ?>
        <li><strong><?php echo esc_html( $family->post_title ); ?></strong>
          <span><?php echo in_array( strtolower( $family->post_title ), $ready_names, true ) ?
              'Local faces available to SyndaMorph (see weights below)' : 'Stored; enable matching local faces in WordPress before use'; ?></span>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <h3>Local faces available to SyndaMorph</h3>
    <?php if ( !$fonts ) : ?><p>No renderer-compatible local font faces are registered.</p><?php else : ?>
      <ul class="sm-storage-list">
      <?php foreach ( $fonts as $slug=>$font ) : ?>
        <li><strong><?php echo esc_html( $font['name'] ); ?></strong><code><?php echo esc_html( $slug ); ?></code>
          <span><?php echo esc_html( implode( ', ', array_map( static fn( $face ) => $face['weight'] . ' ' . $face['style'], $font['faces'] ) ) ); ?></span>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php endif;
}

add_action( 'admin_enqueue_scripts', static function ( string $hook ): void {
    if ( 'toplevel_page_syndamorph' !== $hook || ( $_GET['tab'] ?? '' ) !== 'storage' || !current_user_can( 'manage_options' ) ) { return; }
    $dir = plugin_dir_path( __DIR__ ) . 'assets/';
    $url = plugin_dir_url( __DIR__ ) . 'assets/';
    wp_enqueue_style( 'syndamorph-operations', $url . 'operations-dashboard.css', array(), (string)filemtime( $dir . 'operations-dashboard.css' ) );
    wp_enqueue_style( 'syndamorph-storage', $url . 'storage.css', array( 'syndamorph-operations' ), (string)filemtime( $dir . 'storage.css' ) );
} );
