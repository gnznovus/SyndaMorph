<?php
/** WP-CLI: wp eval-file scripts/private-rooms-typography.php <history-id> <REF-label> --user=<authorized-admin> */
if ( ! defined( 'ABSPATH' ) || PHP_SAPI !== 'cli' || ! class_exists( 'WP_CLI' ) ) { exit; }
require_once dirname( __DIR__ ) . '/plugin/includes/storage-private-font-compare.php';
$input = $args ?? array();
if ( ($input[0] ?? '') === 'packet' ) {
    $path = (string) ( $input[1] ?? '' );
    if ( ! is_file( $path ) || ! is_readable( $path ) || filesize( $path ) > 1350000 ) { WP_CLI::error( 'Provide one private Rooms transfer packet under 1.35 MB.' ); }
    $json = file_get_contents( $path, false, null, 0, 1350001 );
    $packet = is_string( $json ) && strlen( $json ) <= 1350000 ? json_decode( $json, true, 32 ) : null;
    if ( ! is_array( $packet ) ) { WP_CLI::error( 'Invalid private Rooms transfer packet.' ); }
    $result = syndamorph_private_rooms_compare_packet( $packet, (string) ( $input[2] ?? '' ) );
} else {
    $result = syndamorph_private_rooms_typography_compare( (int) ( $input[0] ?? 0 ), (string) ( $input[1] ?? '' ) );
}
if ( is_wp_error( $result ) ) {
    $details = $result->get_error_data();
    WP_CLI::error( $result->get_error_message() . ( $details ? ' ' . wp_json_encode( $details ) : '' ) );
}
WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
