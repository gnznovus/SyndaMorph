<?php
/** WP-CLI: wp eval-file scripts/private-rooms-typography.php <history-id> <REF-label> --user=<authorized-admin> */
if ( ! defined( 'ABSPATH' ) || PHP_SAPI !== 'cli' || ! class_exists( 'WP_CLI' ) ) { exit; }
require_once dirname( __DIR__ ) . '/plugin/includes/storage-private-font-compare.php';
$input = $args ?? array();
$result = syndamorph_private_rooms_typography_compare( (int) ( $input[0] ?? 0 ), (string) ( $input[1] ?? '' ) );
if ( is_wp_error( $result ) ) {
    $details = $result->get_error_data();
    WP_CLI::error( $result->get_error_message() . ( $details ? ' ' . wp_json_encode( $details ) : '' ) );
}
WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
