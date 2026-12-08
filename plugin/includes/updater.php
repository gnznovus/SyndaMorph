<?php
/**
 * SyndaMorph's first-party GitHub Releases updater.
 *
 * Stable, published releases with a syndamorph.zip asset are the only
 * eligible update sources. No executable code is fetched from the API.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const SYNDAMORPH_RELEASE_API = 'https://api.github.com/repos/gnznovus/SyndaMorph/releases/latest';
const SYNDAMORPH_UPDATE_URI = 'https://github.com/gnznovus/SyndaMorph';
const SYNDAMORPH_RELEASE_ASSET = 'syndamorph.zip';
const SYNDAMORPH_RELEASE_CACHE = 'syndamorph_github_release_v2';
const SYNDAMORPH_RELEASE_STATUS = 'syndamorph_github_release_status_v1';
const SYNDAMORPH_UPDATE_CHECK = 'syndamorph_check_release';
const SYNDAMORPH_PLUGIN_FILE = 'syndamorph/syndamorph.php';

/** Parse untrusted API data without warnings or falling back to source archives. */
function syndamorph_parse_release( $release ): array {
    if ( ! is_array( $release ) || false !== ( $release['draft'] ?? null ) ||
        false !== ( $release['prerelease'] ?? null ) ||
        ! is_string( $release['published_at'] ?? null ) || '' === $release['published_at'] ||
        ! is_array( $release['assets'] ?? null ) ) {
        return array();
    }
    $tag = $release['tag_name'] ?? null;
    if ( ! is_string( $tag ) || ! preg_match( '/^v?((?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*))$/D', $tag, $match ) ) {
        return array();
    }
    $package = SYNDAMORPH_UPDATE_URI . '/releases/download/' . rawurlencode( $tag ) . '/' . SYNDAMORPH_RELEASE_ASSET;
    foreach ( $release['assets'] as $asset ) {
        if ( ! is_array( $asset ) || ( $asset['name'] ?? null ) !== SYNDAMORPH_RELEASE_ASSET ||
            ( $asset['state'] ?? null ) !== 'uploaded' || ! is_int( $asset['size'] ?? null ) || $asset['size'] <= 0 ||
            ( $asset['browser_download_url'] ?? null ) !== $package ) {
            continue;
        }
        return array(
            'version' => $match[1],
            'package' => $package,
            'url' => SYNDAMORPH_UPDATE_URI . '/releases/tag/' . rawurlencode( $tag ),
            'notes' => is_string( $release['body'] ?? null ) ? $release['body'] : '',
        );
    }
    return array();
}

function syndamorph_release_metadata( bool $force = false ): array {
    $cached = $force ? false : get_transient( SYNDAMORPH_RELEASE_CACHE );
    if ( is_array( $cached ) ) { return $cached; }

    $response = wp_remote_get( SYNDAMORPH_RELEASE_API, array(
        'timeout' => 6,
        'redirection' => 2,
        'limit_response_size' => 1024 * 1024,
        'headers' => array(
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'SyndaMorph-WordPress-Updater',
            'X-GitHub-Api-Version' => '2022-11-28',
        ),
    ) );
    if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
        set_transient( SYNDAMORPH_RELEASE_CACHE, array(), 15 * MINUTE_IN_SECONDS );
        syndamorph_record_release_check( 'lookup_failed' );
        return array();
    }
    $metadata = syndamorph_parse_release( json_decode( wp_remote_retrieve_body( $response ), true ) );
    // A release may briefly exist before its workflow attaches the ZIP.
    set_transient( SYNDAMORPH_RELEASE_CACHE, $metadata, $metadata ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );
    syndamorph_record_release_check( $metadata ? 'eligible' : 'no_eligible_zip', $metadata['version'] ?? '' );
    return $metadata;
}

function syndamorph_record_release_check( string $result, string $version = '' ): void {
    update_site_option( SYNDAMORPH_RELEASE_STATUS, array(
        'checked_at' => time(),
        'result'     => $result,
        'version'    => $version,
    ) );
}

add_filter( 'update_plugins_github.com', static function ( $update, $plugin_data, $plugin_file ) {
    if ( false !== $update || SYNDAMORPH_PLUGIN_FILE !== $plugin_file ||
        SYNDAMORPH_UPDATE_URI !== ( $plugin_data['UpdateURI'] ?? '' ) ) {
        return $update;
    }
    $installed = $plugin_data['Version'] ?? null;
    if ( ! is_string( $installed ) || '' === $installed ) { return $update; }

    $release = syndamorph_release_metadata();
    // Report the installed version with no package when GitHub is unavailable.
    // Core keeps the auto-update toggle visible without offering an install.
    $newer = $release && version_compare( $release['version'], $installed, '>' );
    return array(
        'id' => SYNDAMORPH_UPDATE_URI,
        'slug' => 'syndamorph',
        'version' => $release['version'] ?? $installed,
        'url' => $release['url'] ?? SYNDAMORPH_UPDATE_URI,
        'package' => $newer ? $release['package'] : '',
        'requires' => '6.5',
        'requires_php' => '8.1',
    );
}, 10, 3 );

// The native plugin information dialog displays the release's change notes.
add_filter( 'plugins_api', static function ( $result, $action, $args ) {
    if ( 'plugin_information' !== $action || ! is_object( $args ) ||
        'syndamorph' !== ( $args->slug ?? '' ) ) {
        return $result;
    }
    $release = syndamorph_release_metadata();
    if ( ! $release ) { return $result; }
    return (object) array(
        'name' => 'SyndaMorph',
        'slug' => 'syndamorph',
        'version' => $release['version'],
        'author' => 'Syndacast',
        'homepage' => 'https://github.com/gnznovus/SyndaMorph',
        'download_link' => $release['package'],
        'requires' => '6.5',
        'requires_php' => '8.1',
        'sections' => array(
            'description' => '<p>Convert static HTML into editable native Gutenberg blocks.</p>',
            'changelog' => '<pre style="white-space:pre-wrap">' . esc_html( $release['notes'] ?: 'See the CHANGELOG.md inside the release package.' ) . '</pre>',
        ),
    );
}, 10, 3 );

/** Refresh SyndaMorph metadata and let WordPress rebuild its native update list. */
function syndamorph_refresh_plugin_updates(): array {
    $release = syndamorph_release_metadata( true );
    delete_site_transient( 'update_plugins' );
    if ( ! function_exists( 'wp_update_plugins' ) ) { require_once ABSPATH . WPINC . '/update.php'; }
    wp_update_plugins();
    return $release;
}

add_action( 'admin_post_' . SYNDAMORPH_UPDATE_CHECK, static function (): void {
    if ( ! current_user_can( 'update_plugins' ) ) {
        wp_die( 'You cannot check plugin updates.', '', array( 'response' => 403 ) );
    }
    if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
        wp_die( 'Use the update check form to refresh release information.', '', array( 'response' => 405 ) );
    }
    check_admin_referer( SYNDAMORPH_UPDATE_CHECK );
    syndamorph_refresh_plugin_updates();
    wp_safe_redirect( add_query_arg( 'page', 'syndamorph-updates', admin_url( 'admin.php' ) ) );
    exit;
} );

add_action( 'admin_menu', static function (): void {
    add_submenu_page( 'syndamorph', 'SyndaMorph Updates', 'Plugin Updates', 'update_plugins',
        'syndamorph-updates', 'syndamorph_render_updates_page' );
}, 20 );

function syndamorph_render_updates_page(): void {
    if ( ! current_user_can( 'update_plugins' ) ) { return; }
    $headers = get_file_data( dirname( __DIR__ ) . '/syndamorph.php', array( 'version' => 'Version' ) );
    $installed = $headers['version'];
    $status = get_site_option( SYNDAMORPH_RELEASE_STATUS, array() );
    if ( ! is_array( $status ) ) { $status = array(); }
    $remote = (string) ( $status['version'] ?? '' );
    $last = ! empty( $status['checked_at'] ) ? wp_date( 'Y-m-d H:i:s T', (int) $status['checked_at'] ) : 'Never';
    $result = match ( $status['result'] ?? '' ) {
        'eligible'        => version_compare( $remote, $installed, '>' ) ? 'Newer release detected.' : 'No newer published release found.',
        'lookup_failed'   => 'GitHub release lookup failed. Try again later.',
        'no_eligible_zip' => 'No published stable release with the required ZIP could be confirmed.',
        default           => 'No checks recorded.',
    };
    ?>
    <div class="wrap">
      <h1>SyndaMorph Updates</h1>
      <p><strong>Installed:</strong> <?php echo esc_html( $installed ); ?> · <strong>Latest published:</strong> <?php echo esc_html( $remote ?: 'Not confirmed' ); ?></p>
      <p><strong>Last GitHub check:</strong> <?php echo esc_html( $last ); ?> · <strong>Result:</strong> <?php echo esc_html( $result ); ?></p>
      <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="<?php echo esc_attr( SYNDAMORPH_UPDATE_CHECK ); ?>">
        <?php wp_nonce_field( SYNDAMORPH_UPDATE_CHECK ); ?>
        <?php submit_button( 'Check GitHub for updates now', 'secondary', 'submit', false ); ?>
      </form>
      <p><a href="<?php echo esc_url( self_admin_url( 'plugins.php' ) ); ?>">Open Installed Plugins</a> to install an available update or enable WordPress automatic updates.</p>
      <p class="description">WordPress checks for updates automatically. A manual check refreshes both update caches without installing anything. Draft and prerelease builds are not eligible.</p>
    </div>
    <?php
}
