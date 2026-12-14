<?php
/** Persistent site assets and fonts. Nothing is attached to a production job. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/production-fonts.php';

function syndamorph_storage_url( string $view='assets', array $args=array() ): string {
    return add_query_arg( array( 'page'=>'syndamorph', 'tab'=>'storage', 'view'=>$view ) + $args, admin_url( 'admin.php' ) );
}

function syndamorph_storage_asset_mimes(): array {
    return array_intersect_assoc( get_allowed_mime_types(), array(
        'jpg|jpeg|jpe'=>'image/jpeg', 'png'=>'image/png', 'gif'=>'image/gif', 'webp'=>'image/webp',
        'avif'=>'image/avif', 'pdf'=>'application/pdf', 'mp4|m4v'=>'video/mp4', 'webm'=>'video/webm', 'mp3|m4a|m4b'=>'audio/mpeg',
    ) );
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
    $finish = static function ( string $result ): void {
        wp_safe_redirect( syndamorph_storage_url( 'assets', array( 'result'=>$result ) ), 303 );
        exit;
    };
    $file = $_FILES['sm_storage_file'] ?? array();
    if ( !is_array( $file ) || ( $file['error'] ?? null ) !== UPLOAD_ERR_OK ||
        !is_string( $file['name'] ?? null ) || !is_string( $file['tmp_name'] ?? null ) || !is_uploaded_file( $file['tmp_name'] ) ) {
        $finish( 'missing' );
    }
    $bytes = filesize( $file['tmp_name'] );
    if ( !$bytes || $bytes > min( wp_max_upload_size(), 25 * 1024 * 1024 ) ) { $finish( 'size' ); }
    $mimes = syndamorph_storage_asset_mimes();
    $type = wp_check_filetype_and_ext( $file['tmp_name'], sanitize_file_name( $file['name'] ), $mimes );
    if ( empty( $type['ext'] ) || !in_array( $type['type'] ?? null, $mimes, true ) ) { $finish( 'type' ); }
    $hash = hash_file( 'sha256', $file['tmp_name'] );
    if ( $hash === false ) { $finish( 'error' ); }
    $existing = get_posts( array( 'post_type'=>'attachment', 'post_status'=>'inherit', 'numberposts'=>1,
        'fields'=>'ids', 'meta_key'=>'_sm_storage_sha256', 'meta_value'=>$hash ) );
    if ( $existing ) { $finish( 'exists' ); }
    $id = media_handle_upload( 'sm_storage_file', 0, array(), array( 'test_form'=>false, 'mimes'=>$mimes ) );
    if ( is_wp_error( $id ) || !$id ) { $finish( 'error' ); }
    update_post_meta( $id, '_sm_storage_sha256', $hash );
    $finish( 'saved' );
} );

function syndamorph_storage_render_tab(): void {
    if ( !current_user_can( 'manage_options' ) ) { return; }
    $view = ( $_GET['view'] ?? '' ) === 'fonts' ? 'fonts' : 'assets';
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
            <a class="nav-tab<?php echo $view === $key ? ' nav-tab-active' : ''; ?>" <?php if ( $view === $key ) : ?>aria-current="page"<?php endif; ?>
              href="<?php echo esc_url( syndamorph_storage_url( $key ) ); ?>"><?php echo esc_html( $label ); ?></a>
          <?php endforeach; ?>
          </nav>
          <section class="sm-card sm-storage-card">
           <?php 'fonts' === $view ? syndamorph_storage_render_fonts() : syndamorph_storage_render_assets(); ?>
          </section>
        </main>
      </div>
    </div>
    <?php
}

function syndamorph_storage_render_assets(): void {
    $raw_page = $_GET['asset_page'] ?? 1;
    $page = is_scalar( $raw_page ) ? max( 1, min( 10000, absint( $raw_page ) ) ) : 1;
    $query = new WP_Query( array( 'post_type'=>'attachment', 'post_status'=>'inherit', 'posts_per_page'=>18,
        'paged'=>$page, 'meta_key'=>'_sm_storage_sha256', 'orderby'=>array( 'date'=>'DESC', 'ID'=>'DESC' ) ) );
    $notice = array( 'saved'=>'Asset saved to Storage and the WordPress Media Library.', 'exists'=>'This file is already in Storage.',
        'missing'=>'Choose a file, then try again.', 'size'=>'The file is empty or too large.', 'type'=>'This file type is not allowed in Storage.',
        'error'=>'WordPress could not save the upload.' );
    $result = $_GET['result'] ?? '';
    if ( is_string( $result ) && isset( $notice[$result] ) ) {
        printf( '<p class="notice sm-storage-notice %s" role="status">%s</p>',
            in_array( $result, array( 'saved', 'exists' ), true ) ? 'notice-success' : 'notice-error', esc_html( $notice[$result] ) );
    }
    ?>
    <h2>Reusable assets</h2>
    <p>Uploads also appear in the Media Library for reuse in Gutenberg. WordPress upload URLs may be public. Don’t store confidential files here.</p>
    <?php if ( current_user_can( 'upload_files' ) ) : ?>
      <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="sm-storage-form">
        <input type="hidden" name="action" value="syndamorph_storage_upload">
        <?php wp_nonce_field( 'syndamorph_storage_upload' ); ?>
        <label for="sm-storage-file">Choose an asset</label>
        <input type="file" id="sm-storage-file" name="sm_storage_file" required accept=".jpg,.jpeg,.png,.gif,.webp,.avif,.pdf,.mp4,.webm,.mp3">
        <button type="submit" class="button button-primary">Upload asset</button>
        <small>Up to <?php echo esc_html( size_format( min( wp_max_upload_size(), 25 * 1024 * 1024 ) ) ); ?> per asset, subject to site settings.</small>
      </form>
    <?php endif; ?>
    <p><a href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>">Open Media Library</a></p>
    <?php if ( !$query->posts ) : ?><p>No assets on this page yet.</p><?php else : ?>
      <ul class="sm-storage-list">
        <?php foreach ( $query->posts as $asset ) :
            $url = wp_get_attachment_url( $asset->ID );
            if ( !$url ) { continue; }
            $edit = get_edit_post_link( $asset->ID, 'raw' ); ?>
          <li><strong><?php echo esc_html( get_the_title( $asset->ID ) ?: 'Untitled asset' ); ?></strong>
            <span><?php echo esc_html( get_post_mime_type( $asset->ID ) ); ?></span>
            <a href="<?php echo esc_url( $url ); ?>">Open file</a>
            <?php if ( $edit ) : ?><a href="<?php echo esc_url( $edit ); ?>">Edit in Media Library</a><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ( $page > 1 || $page < $query->max_num_pages ) : ?>
      <nav class="sm-storage-pagination" aria-label="Asset pages">
        <?php if ( $page > 1 ) : ?><a href="<?php echo esc_url( syndamorph_storage_url( 'assets', array( 'asset_page'=>$page-1 ) ) ); ?>">Previous</a><?php endif; ?>
        <span>Page <?php echo esc_html( (string)$page ); ?></span>
        <?php if ( $page < $query->max_num_pages ) : ?><a href="<?php echo esc_url( syndamorph_storage_url( 'assets', array( 'asset_page'=>$page+1 ) ) ); ?>">Next</a><?php endif; ?>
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
    <h2>Reusable fonts</h2>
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
