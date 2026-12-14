<?php
/** Offline contracts for the optional carousel adapter. */
define( 'ABSPATH', __DIR__ );
$GLOBALS['block_registered'] = true;
$GLOBALS['calls'] = array();
$GLOBALS['output'] = '<div>Room A</div>';
class WP_Block_Type_Registry {
    public static function get_instance() { return new self(); }
    public function is_registered( $name ) { return 'ccb/post-carousel' === $name && $GLOBALS['block_registered']; }
}
function add_action( $name, $callback ) {}
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
function get_post_type_object( $type ) {
    return match ( $type ) {
        'room' => (object) array( '_builtin' => false, 'public' => true ),
        'post' => (object) array( '_builtin' => true, 'public' => true ),
        'private_room' => (object) array( '_builtin' => false, 'public' => false ),
        default => null,
    };
}
function is_post_type_viewable( $model ) { return $model->public; }
function render_block( $block ) { $GLOBALS['calls'][] = $block; return $GLOBALS['output']; }
require __DIR__ . '/../plugin/includes/syndakit-carousel.php';
function assert_carousel( $actual, $expected ) {
    if ( $actual !== $expected ) { throw new RuntimeException( var_export( array( $actual, $expected ), true ) ); }
}
$fallback = '<div>Original Gutenberg</div>';
foreach ( array( array(), array( 'postType' => 'post' ), array( 'postType' => 'missing' ),
    array( 'postType' => 'private_room' ), array( 'postType' => 'Room!' ), array( 'postType' => array() ) ) as $attributes ) {
    assert_carousel( syndamorph_syndakit_carousel_render( $attributes, $fallback ), $fallback );
}
$GLOBALS['block_registered'] = false;
assert_carousel( syndamorph_syndakit_carousel_render( array( 'postType' => 'room' ), $fallback ), $fallback );
assert_carousel( $GLOBALS['calls'], array() );
$GLOBALS['block_registered'] = true;
assert_carousel( syndamorph_syndakit_carousel_render( array( 'postType' => 'room' ), $fallback ), '<div>Room A</div>' );
assert_carousel( $GLOBALS['calls'][0]['blockName'], 'ccb/post-carousel' );
assert_carousel( $GLOBALS['calls'][0]['attrs']['postType'], 'room' );
assert_carousel( $GLOBALS['calls'][0]['attrs']['source'], 'dynamic' );
$GLOBALS['output'] = '<div>Room B</div>';
assert_carousel( syndamorph_syndakit_carousel_render( array( 'postType' => 'room' ), $fallback ), '<div>Room B</div>' );
$GLOBALS['output'] = ' ';
assert_carousel( syndamorph_syndakit_carousel_render( array( 'postType' => 'room' ), $fallback ), $fallback );
echo "PASS: 14 optional carousel assertions\n";
