<?php
/** Optional SyndaKit carousel; the saved Gutenberg group remains the fallback. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function syndamorph_syndakit_carousel_render( array $attributes, string $fallback ): string {
    $type = $attributes['postType'] ?? '';
    if ( ! is_string( $type ) || $type === '' || sanitize_key( $type ) !== $type ||
        ! WP_Block_Type_Registry::get_instance()->is_registered( 'ccb/post-carousel' ) ) {
        return $fallback;
    }
    $model = get_post_type_object( $type );
    if ( ! $model || $model->_builtin || ! $model->public || ! is_post_type_viewable( $model ) ) {
        return $fallback;
    }
    $html = render_block( array(
        'blockName' => 'ccb/post-carousel',
        'attrs' => array( 'source' => 'dynamic', 'postType' => $type, 'terms' => array(),
            'fallback' => 'hide', 'columns' => 3, 'columnsTablet' => 2, 'columnsMobile' => 1 ),
        'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array(),
    ) );
    return trim( $html ) !== '' ? $html : $fallback;
}

add_action( 'init', static function (): void {
    $plugin = dirname( __DIR__ ) . '/syndamorph.php';
    $editor = 'syndakit-carousel-editor.js';
    wp_register_script( 'syndamorph-syndakit-carousel-editor', plugins_url( 'assets/' . $editor, $plugin ),
        array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element' ),
        (string) filemtime( dirname( __DIR__ ) . '/assets/' . $editor ), true );
    register_block_type( 'syndamorph/syndakit-carousel', array(
        'api_version' => 3, 'title' => 'SyndaKit Carousel with Fallback', 'category' => 'widgets',
        'attributes' => array( 'postType' => array( 'type' => 'string', 'default' => '' ) ),
        'supports' => array( 'html' => false, 'customClassName' => false ),
        'editor_script' => 'syndamorph-syndakit-carousel-editor',
        'render_callback' => 'syndamorph_syndakit_carousel_render',
    ) );
} );

add_action( 'enqueue_block_editor_assets', static function (): void {
    $types = array();
    foreach ( get_post_types( array( 'public' => true, '_builtin' => false ), 'objects' ) as $type ) {
        if ( is_post_type_viewable( $type ) ) {
            $types[] = array( 'label' => $type->labels->name, 'value' => $type->name );
        }
    }
    wp_add_inline_script( 'syndamorph-syndakit-carousel-editor', 'window.SyndaMorphCarousel = ' .
        wp_json_encode( array( 'types' => $types, 'available' =>
            WP_Block_Type_Registry::get_instance()->is_registered( 'ccb/post-carousel' ) ),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
} );
