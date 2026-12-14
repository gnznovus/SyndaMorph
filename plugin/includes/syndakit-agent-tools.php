<?php
/** Admin-registered, read-only SyndaKit capability for the agent pilot. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const SYNDAMORPH_SYNDAKIT_AGENT_OPTION = 'syndamorph_syndakit_agent_rooms_v1';

function syndamorph_syndakit_agent_model( string $name ): bool {
    if ( $name === '' || sanitize_key( $name ) !== $name ) { return false; }
    $type = get_post_type_object( $name );
    return $type && ! $type->_builtin && $type->public && is_post_type_viewable( $type );
}

/** Read the saved mapping once per new job. No enumeration or remote calls. */
function syndamorph_syndakit_agent_snapshot(): array {
    $name = get_option( SYNDAMORPH_SYNDAKIT_AGENT_OPTION, '' );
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
            <p>Optional pilot for new collaborative jobs. Registers a room source for read-only fit checks. Does not replace content automatically.</p>
            <?php if ( ! $active ) { echo '<p>SyndaKit carousel is not available. Agents will use the native workflow.</p>'; } ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="syndamorph_syndakit_agent_save">
            <?php wp_nonce_field( 'syndamorph_syndakit_agent_save' ); ?>
            <label for="sm-agent-room-source">Room content type</label>
            <select id="sm-agent-room-source" name="room_source">
                <option value="">Off (default)</option>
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
    if ( $name === null || ( $name !== '' && (
        ! WP_Block_Type_Registry::get_instance()->is_registered( 'ccb/post-carousel' ) ||
        ! syndamorph_syndakit_agent_model( $name ) ) ) ) {
        wp_die( 'Select an available public custom content type.', '', array( 'response' => 400 ) );
    }
    if ( $name === '' ) { delete_option( SYNDAMORPH_SYNDAKIT_AGENT_OPTION ); }
    else { update_option( SYNDAMORPH_SYNDAKIT_AGENT_OPTION, $name, false ); }
    wp_safe_redirect( admin_url( 'tools.php?page=syndamorph-agent-tools' ) );
    exit;
} );
