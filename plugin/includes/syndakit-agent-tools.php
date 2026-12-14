<?php
/** Admin-registered, read-only SyndaKit capability for the agent pilot. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const SYNDAMORPH_SYNDAKIT_AGENT_OPTION = 'syndamorph_syndakit_agent_rooms_v1';

const SYNDAMORPH_SYNDAKIT_AUTO_CACHE = 'syndamorph_syndakit_auto_rooms_v1';

/** Cache one configured and populated Rooms model; ambiguous or absent stays native. */
function syndamorph_syndakit_detect_rooms(): string {
    if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'ccb/post-carousel' ) ||
        ! is_callable( array( 'CCB_Content', 'post_type' ) ) ) { return ''; }
    $candidate = '';
    foreach ( get_post_types( array( 'public' => true, '_builtin' => false ), 'objects' ) as $type ) {
        if ( ! is_post_type_viewable( $type ) ) { continue; }
        $fields = CCB_Content::post_type( $type->name )['fields'] ?? array();
        if ( ( $fields['beds']['type'] ?? null ) !== 'text' ||
            ( $fields['max_guests']['type'] ?? null ) !== 'number' ) { continue; }
        $public = get_posts( array( 'post_type' => $type->name, 'post_status' => 'publish', 'has_password' => false,
            'fields' => 'ids', 'numberposts' => 1, 'no_found_rows' => true ) );
        if ( ! $public ) { continue; }
        if ( $candidate !== '' ) { return ''; }
        $candidate = $type->name;
    }
    return $candidate;
}

add_action( 'admin_init', static function (): void {
    if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ||
        get_option( SYNDAMORPH_SYNDAKIT_AGENT_OPTION, '' ) !== '' ||
        get_transient( SYNDAMORPH_SYNDAKIT_AUTO_CACHE ) !== false ) { return; }
    set_transient( SYNDAMORPH_SYNDAKIT_AUTO_CACHE, syndamorph_syndakit_detect_rooms(), 300 );
} );

function syndamorph_syndakit_agent_model( string $name ): bool {
    if ( $name === '' || sanitize_key( $name ) !== $name ) { return false; }
    $type = get_post_type_object( $name );
    return $type && ! $type->_builtin && $type->public && is_post_type_viewable( $type );
}

/** Read the saved mapping once per new job. No enumeration or remote calls. */
function syndamorph_syndakit_agent_snapshot(): array {
    $name = get_option( SYNDAMORPH_SYNDAKIT_AGENT_OPTION, '' );
    if ( $name === '' ) { $name = get_transient( SYNDAMORPH_SYNDAKIT_AUTO_CACHE ); }
    if ( ! is_string( $name ) || $name === '' ||
        ! WP_Block_Type_Registry::get_instance()->is_registered( 'ccb/post-carousel' ) ||
        ! syndamorph_syndakit_agent_model( $name ) ) { return array(); }
    return array( 'id' => 'syndakit.room-cards.v1', 'postType' => $name,
        'supports' => array( 'dynamic-room-cards', 'responsive-card-carousel' ),
        'requiresSavedGutenbergFallback' => true );
}

function syndamorph_syndakit_agent_match( array $snapshot, array $required ): array {
    $missing = array_values( array_diff( $required, $snapshot['supports'] ) );
    $eligible = in_array( 'dynamic-room-cards', $required, true ) && $missing === array();
    return array(
        'recommendation' => $eligible ? 'prefer-adapter' : 'generate-native',
        'unsupported' => $missing,
        'adapter' => $eligible ? array( 'id' => $snapshot['id'], 'postType' => $snapshot['postType'] ) : null,
        'requiresSavedGutenbergFallback' => true,
        'deliveryVerified' => false,
    );
}

add_action( 'admin_menu', static function (): void {
    add_management_page( 'SyndaMorph Agent Tools', 'SyndaMorph Agent Tools', 'manage_options',
        'syndamorph-agent-tools', static function (): void {
            if ( ! current_user_can( 'manage_options' ) ) { return; }
            $active = WP_Block_Type_Registry::get_instance()->is_registered( 'ccb/post-carousel' );
            $selected = get_option( SYNDAMORPH_SYNDAKIT_AGENT_OPTION, '' );
            ?>
            <div class="wrap"><h1>SyndaMorph Agent Tools</h1>
            <p>The agent pilot auto-detects one populated SyndaKit Rooms model when the match is clear. Ambiguous or missing data stays native. Use this only to override or switch off detection.</p>
            <?php if ( ! $active ) { echo '<p>SyndaKit carousel is not available. Agents will use the native workflow.</p>'; } ?>
            <?php
            $effective = syndamorph_syndakit_agent_snapshot();
            echo '<p>' . ( $effective
                ? 'Effective Rooms source: <code>' . esc_html( $effective['postType'] ) . '</code>.'
                : 'No Rooms source registered. New jobs keep the native workflow.' ) . '</p>';
            ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="syndamorph_syndakit_agent_save">
            <?php wp_nonce_field( 'syndamorph_syndakit_agent_save' ); ?>
            <label for="sm-agent-room-source">Room content type</label>
            <select id="sm-agent-room-source" name="room_source">
                <option value="" <?php selected( $selected, '' ); ?>>Auto-detect (default)</option>
                <option value=":off" <?php selected( $selected, ':off' ); ?>>Off</option>
                <?php if ( $active ) {
                    foreach ( get_post_types( array( 'public' => true, '_builtin' => false ), 'objects' ) as $type ) {
                        if ( ! is_post_type_viewable( $type ) ) { continue; }
                        echo '<option value="' . esc_attr( $type->name ) . '" ' . selected( $selected, $type->name, false ) .
                            '>' . esc_html( $type->labels->name ) . '</option>';
                    }
                } ?>
            </select>
            <?php submit_button( 'Save tool registration' ); ?>
            </form></div>
            <?php
        } );
} );

add_action( 'admin_post_syndamorph_syndakit_agent_save', static function (): void {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
    check_admin_referer( 'syndamorph_syndakit_agent_save' );
    $name = is_string( $_POST['room_source'] ?? null ) ? wp_unslash( $_POST['room_source'] ) : null;
    if ( $name === null || ( $name !== '' && $name !== ':off' && (
        ! WP_Block_Type_Registry::get_instance()->is_registered( 'ccb/post-carousel' ) ||
        ! syndamorph_syndakit_agent_model( $name ) ) ) ) {
        wp_die( 'Select an available public custom content type.', '', array( 'response' => 400 ) );
    }
    if ( $name === '' ) {
        delete_option( SYNDAMORPH_SYNDAKIT_AGENT_OPTION );
        delete_transient( SYNDAMORPH_SYNDAKIT_AUTO_CACHE );
    }
    else { update_option( SYNDAMORPH_SYNDAKIT_AGENT_OPTION, $name, false ); }
    wp_safe_redirect( admin_url( 'tools.php?page=syndamorph-agent-tools' ) );
    exit;
} );
