<?php
/**
 * Native distribution Gateway, phase 1: client identity and leasing registry.
 * No external administrator credential, service process, or outbound HTTP.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function syndamorph_gateway_native_enabled(): bool {
    // Explicit compatibility switch for archived Node-based deployments and tests.
    return 'legacy' !== syndamorph_internal_setting( 'SYNDAMORPH_GATEWAY_MODE' );
}

function syndamorph_gateway_native_table( string $kind ): string {
    global $wpdb;
    return $wpdb->prefix . 'sm_gateway_' . $kind;
}

function syndamorph_gateway_native_ready(): bool {
    return '1' === get_option( 'syndamorph_native_gateway_schema', '' );
}

/** Install on authorized admin access, including upgrades of already-active plugins. */
function syndamorph_gateway_native_install(): bool {
    if ( ! current_user_can( 'manage_options' ) ) { return false; }
    if ( syndamorph_gateway_native_ready() ) { return true; }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $charset = $wpdb->get_charset_collate();
    $customers = syndamorph_gateway_native_table( 'customers' );
    $keys = syndamorph_gateway_native_table( 'credentials' );
    $packages = syndamorph_gateway_native_table( 'packages' );
    $leases = syndamorph_gateway_native_table( 'leases' );
    dbDelta( "CREATE TABLE $customers (
        id varchar(28) NOT NULL,
        name varchar(120) NOT NULL,
        status varchar(16) NOT NULL,
        created_at bigint(20) unsigned NOT NULL,
        last_seen_at bigint(20) unsigned DEFAULT NULL,
        last_activity varchar(32) DEFAULT NULL,
        PRIMARY KEY  (id)
    ) $charset;" );
    dbDelta( "CREATE TABLE $keys (
        id varchar(28) NOT NULL,
        customer_id varchar(28) NOT NULL,
        digest char(64) NOT NULL,
        prefix varchar(12) NOT NULL,
        status varchar(16) NOT NULL,
        created_at bigint(20) unsigned NOT NULL,
        last_used_at bigint(20) unsigned DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY digest (digest),
        KEY customer_id (customer_id)
    ) $charset;" );
    dbDelta( "CREATE TABLE $packages (
        id varchar(28) NOT NULL,
        customer_id varchar(28) NOT NULL,
        name varchar(120) NOT NULL,
        created_at bigint(20) unsigned NOT NULL,
        PRIMARY KEY  (id),
        KEY customer_id (customer_id)
    ) $charset;" );
    dbDelta( "CREATE TABLE $leases (
        id varchar(30) NOT NULL,
        customer_id varchar(28) NOT NULL,
        package_id varchar(28) NOT NULL,
        active_slot varchar(28) DEFAULT NULL,
        status varchar(16) NOT NULL,
        starts_at bigint(20) unsigned NOT NULL,
        expires_at bigint(20) unsigned DEFAULT NULL,
        created_at bigint(20) unsigned NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY active_slot (active_slot),
        KEY customer_id (customer_id),
        KEY package_id (package_id)
    ) $charset;" );
    foreach ( array( $customers, $keys, $packages, $leases ) as $table ) {
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
            return false;
        }
    }
    update_option( 'syndamorph_native_gateway_schema', '1', false );
    return syndamorph_gateway_native_ready();
}

final class SyndaMorph_Native_Gateway_Error extends RuntimeException {}
function syndamorph_gateway_native_fail( int $status, string $error ): void {
    throw new SyndaMorph_Native_Gateway_Error( $error, $status );
}

/** Do not propagate SQL diagnostics, internal paths, or secrets to the client. */
function syndamorph_gateway_native_guard( callable $action ) {
    global $wpdb;
    $previous = $wpdb->suppress_errors( true );
    try {
        return $action();
    } catch ( SyndaMorph_Native_Gateway_Error $error ) {
        return new WP_Error( $error->getMessage(), $error->getMessage(), array( 'status' => $error->getCode() ) );
    } catch ( Throwable $error ) {
        return new WP_Error( 'gateway_internal_error', 'gateway_internal_error', array( 'status' => 500 ) );
    } finally {
        $wpdb->suppress_errors( $previous );
    }
}

function syndamorph_gateway_native_rows( string $sql ): array {
    global $wpdb;
    $rows = $wpdb->get_results( $sql, ARRAY_A );
    if ( ! is_array( $rows ) || $wpdb->last_error ) { syndamorph_gateway_native_fail( 503, 'gateway_storage_unavailable' ); }
    return $rows;
}

function syndamorph_gateway_native_write( $result ): void {
    if ( false === $result ) { syndamorph_gateway_native_fail( 503, 'gateway_storage_unavailable' ); }
}

function syndamorph_gateway_native_id( string $prefix ): string {
    return $prefix . '_' . bin2hex( random_bytes( 12 ) );
}

function syndamorph_gateway_native_input_id( array $body, string $field, string $prefix ): string {
    $value = $body[ $field ] ?? null;
    if ( ! is_string( $value ) || ! preg_match( '/^' . $prefix . '_[a-f0-9]{24}$/D', $value ) ) {
        syndamorph_gateway_native_fail( 400, 'invalid_request' );
    }
    return $value;
}

function syndamorph_gateway_native_name( array $body ): string {
    $value = $body['name'] ?? null;
    $name = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
    if ( '' === $name || strlen( $name ) > 120 ) { syndamorph_gateway_native_fail( 400, 'invalid_name' ); }
    return $name;
}

function syndamorph_gateway_native_date( $timestamp ): ?string {
    return null === $timestamp ? null : gmdate( 'Y-m-d\TH:i:s.000\Z', (int) $timestamp );
}

/** New and renewed leases are finite, measured from server time. */
function syndamorph_gateway_native_expiry( array $body, int $now ): int {
    if ( array_key_exists( 'durationDays', $body ) ) {
        $days = $body['durationDays'];
        if ( array_key_exists( 'expiresAt', $body ) || ! is_int( $days ) || $days < 1 || $days > 7 ) {
            syndamorph_gateway_native_fail( 400, 'invalid_dates' );
        }
        return $now + $days * 86400;
    }
    if ( ! array_key_exists( 'expiresAt', $body ) ) { return $now + 3 * 86400; }
    $value = $body['expiresAt'] ?? null;
    if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000Z$/D', $value ) ) {
        syndamorph_gateway_native_fail( 400, 'invalid_dates' );
    }
    $timestamp = strtotime( $value );
    if ( false === $timestamp || $timestamp < $now + 86400 || $timestamp > $now + 7 * 86400 || syndamorph_gateway_native_date( $timestamp ) !== $value ) {
        syndamorph_gateway_native_fail( 400, 'invalid_dates' );
    }
    return $timestamp;
}

/** Read a row scoped to its owner where appropriate. Table/column names are internal. */
function syndamorph_gateway_native_find( string $kind, string $id, ?string $owner = null ): ?array {
    global $wpdb;
    $table = syndamorph_gateway_native_table( $kind );
    $sql = null === $owner ? $wpdb->prepare( "SELECT * FROM $table WHERE id = %s", $id )
        : $wpdb->prepare( "SELECT * FROM $table WHERE id = %s AND customer_id = %s", $id, $owner );
    return syndamorph_gateway_native_rows( $sql )[0] ?? null;
}

function syndamorph_gateway_native_customer_view( array $row ): array {
    $seen = $row['last_seen_at'] ?? null;
    return array(
        'id' => $row['id'], 'name' => $row['name'], 'status' => $row['status'],
        'createdAt' => syndamorph_gateway_native_date( $row['created_at'] ),
        'lastSeenAt' => syndamorph_gateway_native_date( $seen ),
        'lastActivity' => $row['last_activity'] ?? null,
        'activityStatus' => null === $seen ? 'never_connected' : ( time() - (int) $seen < 900 ? 'recently_active' : 'inactive' ),
    );
}

function syndamorph_gateway_native_lease_view( array $row ): array {
    $status = $row['status'];
    if ( 'active' === $status ) {
        $status = (int) $row['starts_at'] > time() ? 'scheduled' :
            ( null !== $row['expires_at'] && (int) $row['expires_at'] <= time() ? 'expired' : 'active' );
    }
    return array(
        'id' => $row['id'], 'customerId' => $row['customer_id'], 'packageId' => $row['package_id'],
        'status' => $row['status'], 'effectiveStatus' => $status,
        'startsAt' => syndamorph_gateway_native_date( $row['starts_at'] ),
        'expiresAt' => syndamorph_gateway_native_date( $row['expires_at'] ),
        'createdAt' => syndamorph_gateway_native_date( $row['created_at'] ),
    );
}

function syndamorph_gateway_native_package_view( array $row ): array {
    return array( 'id' => $row['id'], 'customerId' => $row['customer_id'], 'name' => $row['name'],
        'createdAt' => syndamorph_gateway_native_date( $row['created_at'] ), 'versions' => array() );
}

function syndamorph_gateway_native_overview(): array {
    $read = static function( string $kind ): array {
        return syndamorph_gateway_native_rows( 'SELECT * FROM ' . syndamorph_gateway_native_table( $kind ) . ' ORDER BY created_at, id' );
    };
    return array(
        'customers' => array_map( 'syndamorph_gateway_native_customer_view', $read( 'customers' ) ),
        'credentials' => array_map( static function( array $row ): array {
            return array( 'id' => $row['id'], 'customerId' => $row['customer_id'], 'prefix' => $row['prefix'],
                'status' => $row['status'], 'createdAt' => syndamorph_gateway_native_date( $row['created_at'] ),
                'lastUsedAt' => syndamorph_gateway_native_date( $row['last_used_at'] ) );
        }, $read( 'credentials' ) ),
        'packages' => array_map( 'syndamorph_gateway_native_package_view', $read( 'packages' ) ),
        'leases' => array_map( 'syndamorph_gateway_native_lease_view', $read( 'leases' ) ),
    );
}

/** Called only by the capability- and nonce-checked admin AJAX controller. */
function syndamorph_gateway_native_admin( string $operation, array $body ) {
    return syndamorph_gateway_native_guard( static function() use ( $operation, $body ) {
        global $wpdb;
        if ( ! current_user_can( 'manage_options' ) ) { syndamorph_gateway_native_fail( 403, 'forbidden' ); }
        if ( ! syndamorph_gateway_native_install() ) { syndamorph_gateway_native_fail( 503, 'gateway_storage_unavailable' ); }
        $customers = syndamorph_gateway_native_table( 'customers' );
        $keys = syndamorph_gateway_native_table( 'credentials' );
        $packages = syndamorph_gateway_native_table( 'packages' );
        $leases = syndamorph_gateway_native_table( 'leases' );
        if ( 'overview' === $operation ) { return syndamorph_gateway_native_overview(); }
        if ( 'publish_version' === $operation ) { syndamorph_gateway_native_fail( 501, 'native_publication_pending' ); }
        if ( 'create_customer' === $operation ) {
            $row = array( 'id' => syndamorph_gateway_native_id( 'cus' ), 'name' => syndamorph_gateway_native_name( $body ),
                'status' => 'active', 'created_at' => time() );
            syndamorph_gateway_native_write( $wpdb->insert( $customers, $row ) );
            return syndamorph_gateway_native_customer_view( $row );
        }
        $customer = syndamorph_gateway_native_input_id( $body, 'customerId', 'cus' );
        $owner = syndamorph_gateway_native_find( 'customers', $customer );
        if ( ! $owner ) { syndamorph_gateway_native_fail( 404, 'customer_not_found' ); }
        switch ( $operation ) {
            case 'set_customer_status':
                $status = $body['status'] ?? '';
                if ( ! in_array( $status, array( 'active', 'suspended' ), true ) ) { syndamorph_gateway_native_fail( 400, 'invalid_status' ); }
                syndamorph_gateway_native_write( $wpdb->update( $customers, array( 'status' => $status ), array( 'id' => $customer ) ) );
                $owner['status'] = $status;
                return syndamorph_gateway_native_customer_view( $owner );
            case 'issue_key':
                if ( 'active' !== $owner['status'] ) { syndamorph_gateway_native_fail( 404, 'customer_not_found' ); }
                $token = 'smup_' . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
                $row = array( 'id' => syndamorph_gateway_native_id( 'key' ), 'customer_id' => $customer,
                    'digest' => hash( 'sha256', $token ), 'prefix' => substr( $token, 0, 12 ),
                    'status' => 'active', 'created_at' => time() );
                syndamorph_gateway_native_write( $wpdb->insert( $keys, $row ) );
                return array( 'id' => $row['id'], 'customerId' => $customer, 'token' => $token,
                    'createdAt' => syndamorph_gateway_native_date( $row['created_at'] ) );
            case 'revoke_key':
                $key = syndamorph_gateway_native_input_id( $body, 'keyId', 'key' );
                if ( ! syndamorph_gateway_native_find( 'credentials', $key, $customer ) ) {
                    syndamorph_gateway_native_fail( 404, 'key_not_found' );
                }
                syndamorph_gateway_native_write( $wpdb->update( $keys, array( 'status' => 'revoked' ),
                    array( 'id' => $key, 'customer_id' => $customer ) ) );
                return array( 'id' => $key, 'status' => 'revoked' );
            case 'create_package':
                $row = array( 'id' => syndamorph_gateway_native_id( 'pkg' ), 'customer_id' => $customer,
                    'name' => syndamorph_gateway_native_name( $body ), 'created_at' => time() );
                // Keep the historical metadata-only operation available; the dashboard
                // creates the package and its finite lease together.
                if ( ! array_key_exists( 'durationDays', $body ) ) {
                    syndamorph_gateway_native_write( $wpdb->insert( $packages, $row ) );
                    return syndamorph_gateway_native_package_view( $row );
                }
                $now = time();
                $expiry = syndamorph_gateway_native_expiry( $body, $now );
                $lease_row = array( 'id' => syndamorph_gateway_native_id( 'lease' ), 'customer_id' => $customer,
                    'package_id' => $row['id'], 'active_slot' => $row['id'], 'status' => 'active',
                    'starts_at' => $now, 'expires_at' => $expiry, 'created_at' => $now );
                // Refuse combined writes on nontransactional tables rather than leave orphan records.
                foreach ( array( $packages, $leases ) as $table ) {
                    $table_info = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A );
                    if ( 'innodb' !== strtolower( (string) ( $table_info['Engine'] ?? '' ) ) ) {
                        syndamorph_gateway_native_fail( 503, 'gateway_storage_unavailable' );
                    }
                }
                syndamorph_gateway_native_write( $wpdb->query( 'START TRANSACTION' ) );
                try {
                    syndamorph_gateway_native_write( $wpdb->insert( $packages, $row ) );
                    syndamorph_gateway_native_write( $wpdb->insert( $leases, $lease_row ) );
                    syndamorph_gateway_native_write( $wpdb->query( 'COMMIT' ) );
                } catch ( Throwable $error ) {
                    $wpdb->query( 'ROLLBACK' );
                    throw $error;
                }
                return syndamorph_gateway_native_package_view( $row );
            case 'create_lease':
                $package = syndamorph_gateway_native_input_id( $body, 'packageId', 'pkg' );
                if ( ! syndamorph_gateway_native_find( 'packages', $package, $customer ) ) {
                    syndamorph_gateway_native_fail( 404, 'package_not_found' );
                }
                $existing = syndamorph_gateway_native_rows( $wpdb->prepare( "SELECT id FROM $leases WHERE active_slot = %s", $package ) );
                if ( $existing ) { syndamorph_gateway_native_fail( 409, 'lease_exists' ); }
                $now = time();
                $expiry = syndamorph_gateway_native_expiry( $body, $now );
                if ( null !== $expiry && $expiry <= $now ) { syndamorph_gateway_native_fail( 400, 'invalid_dates' ); }
                $row = array( 'id' => syndamorph_gateway_native_id( 'lease' ), 'customer_id' => $customer,
                    'package_id' => $package, 'active_slot' => $package, 'status' => 'active',
                    'starts_at' => $now, 'expires_at' => $expiry, 'created_at' => $now );
                // The unique active_slot also prevents duplicate leases under concurrent requests.
                $insert = $wpdb->insert( $leases, $row );
                if ( false === $insert ) {
                    if ( syndamorph_gateway_native_rows( $wpdb->prepare( "SELECT id FROM $leases WHERE active_slot = %s", $package ) ) ) {
                        syndamorph_gateway_native_fail( 409, 'lease_exists' );
                    }
                    syndamorph_gateway_native_write( $insert );
                }
                return syndamorph_gateway_native_lease_view( $row );
            case 'update_lease':
                $id = syndamorph_gateway_native_input_id( $body, 'leaseId', 'lease' );
                $row = syndamorph_gateway_native_find( 'leases', $id, $customer );
                if ( ! $row ) { syndamorph_gateway_native_fail( 404, 'lease_not_found' ); }
                if ( 'revoked' === $row['status'] ) { syndamorph_gateway_native_fail( 409, 'revoked_lease' ); }
                $status = $body['status'] ?? '';
                if ( ! in_array( $status, array( 'active', 'suspended', 'revoked' ), true ) ) {
                    syndamorph_gateway_native_fail( 400, 'invalid_lease' );
                }
                $renew = array_key_exists( 'durationDays', $body ) || array_key_exists( 'expiresAt', $body );
                $expiry = $renew ? syndamorph_gateway_native_expiry( $body, time() ) :
                    ( null === $row['expires_at'] ? null : (int) $row['expires_at'] );
                // Historical unlimited leases are not silently mutated. Resuming one
                // requires a finite renewal; suspension/revocation remain available.
                if ( 'active' === $status && null === $expiry ) {
                    syndamorph_gateway_native_fail( 400, 'invalid_dates' );
                }
                if ( null !== $expiry && $expiry <= (int) $row['starts_at'] ) {
                    syndamorph_gateway_native_fail( 400, 'invalid_dates' );
                }
                $changes = array( 'status' => $status, 'expires_at' => $expiry,
                    'active_slot' => 'revoked' === $status ? null : $row['package_id'] );
                // Conditional update prevents a stale request from undoing concurrent revocation.
                syndamorph_gateway_native_write( $wpdb->update( $leases, $changes,
                    array( 'id' => $id, 'customer_id' => $customer, 'status' => $row['status'] ) ) );
                $updated = syndamorph_gateway_native_find( 'leases', $id, $customer );
                if ( ! $updated || $updated['status'] !== $status ) { syndamorph_gateway_native_fail( 409, 'lease_changed' ); }
                return syndamorph_gateway_native_lease_view( $updated );
            default:
                syndamorph_gateway_native_fail( 400, 'invalid_operation' );
        }
    } );
}

/** Production bearer credentials must travel over TLS. Local fixtures are loopback-only. */
function syndamorph_gateway_native_secure_request(): bool {
    if ( is_ssl() ) { return true; }
    return 'local' === wp_get_environment_type() &&
        in_array( wp_parse_url( home_url( '/' ), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true );
}

function syndamorph_gateway_native_authenticate( WP_REST_Request $request ): array {
    global $wpdb;
    if ( ! syndamorph_gateway_native_secure_request() ) { syndamorph_gateway_native_fail( 403, 'https_required' ); }
    $header = $request->get_header( 'authorization' );
    if ( ! is_string( $header ) || ! preg_match( '/^Bearer (smup_[A-Za-z0-9_-]{43})$/D', $header, $match ) ) {
        syndamorph_gateway_native_fail( 401, 'unauthorized' );
    }
    if ( ! syndamorph_gateway_native_ready() ) { syndamorph_gateway_native_fail( 503, 'gateway_storage_unavailable' ); }
    $digest = hash( 'sha256', $match[1] );
    $customers = syndamorph_gateway_native_table( 'customers' );
    $keys = syndamorph_gateway_native_table( 'credentials' );
    $row = syndamorph_gateway_native_rows( $wpdb->prepare(
        "SELECT c.id, c.name, k.id AS credential_id, k.digest FROM $customers c INNER JOIN $keys k ON k.customer_id = c.id
         WHERE k.digest = %s AND k.status = 'active' AND c.status = 'active' LIMIT 1", $digest ) )[0] ?? null;
    if ( ! $row || ! hash_equals( $row['digest'], $digest ) ) { syndamorph_gateway_native_fail( 401, 'unauthorized' ); }
    unset( $row['digest'] );
    return $row;
}

function syndamorph_gateway_native_activity( array $owner, string $event ): void {
    global $wpdb;
    $customers = syndamorph_gateway_native_table( 'customers' );
    $keys = syndamorph_gateway_native_table( 'credentials' );
    $now = time();
    syndamorph_gateway_native_write( $wpdb->query( $wpdb->prepare(
        "UPDATE $customers c INNER JOIN $keys k ON k.customer_id = c.id
         SET c.last_seen_at = %d, c.last_activity = %s, k.last_used_at = %d
         WHERE c.id = %s AND k.id = %s AND c.status = 'active' AND k.status = 'active'",
        $now, $event, $now, $owner['id'], $owner['credential_id'] ) ) );
}

/** The public contract matches Unpacker 0.1.6. No unpublished package bytes are served. */
function syndamorph_gateway_native_client( WP_REST_Request $request ) {
    return syndamorph_gateway_native_guard( static function() use ( $request ) {
        global $wpdb;
        $owner = syndamorph_gateway_native_authenticate( $request );
        $route = $request->get_route();
        if ( '/syndamorph-gateway/v1/client/me' === $route ) {
            syndamorph_gateway_native_activity( $owner, 'authenticated' );
            return rest_ensure_response( array( 'id' => $owner['id'], 'name' => $owner['name'] ) );
        }
        $packages = syndamorph_gateway_native_table( 'packages' );
        $leases = syndamorph_gateway_native_table( 'leases' );
        $now = time();
        $rows = syndamorph_gateway_native_rows( $wpdb->prepare(
            "SELECT p.* FROM $packages p INNER JOIN $leases l ON l.package_id = p.id AND l.customer_id = p.customer_id
             WHERE p.customer_id = %s AND l.status = 'active' AND l.starts_at <= %d
             AND (l.expires_at IS NULL OR l.expires_at > %d) ORDER BY p.created_at, p.id",
            $owner['id'], $now, $now ) );
        syndamorph_gateway_native_activity( $owner, 'packages_listed' );
        return rest_ensure_response( array( 'packages' => array_map( static function( array $row ): array {
            return array( 'id' => $row['id'], 'name' => $row['name'], 'versions' => array() );
        }, $rows ) ) );
    } );
}

add_action( 'rest_api_init', static function(): void {
    if ( ! syndamorph_gateway_native_enabled() ) { return; }
    foreach ( array( '/client/me', '/packages' ) as $path ) {
        register_rest_route( 'syndamorph-gateway/v1', $path, array(
            'methods' => 'GET',
            'permission_callback' => static function( WP_REST_Request $request ) {
                return syndamorph_gateway_native_guard( static function() use ( $request ) {
                    syndamorph_gateway_native_authenticate( $request );
                    return true;
                } );
            },
            'callback' => 'syndamorph_gateway_native_client',
        ) );
    }
} );

/** Compatibility alias for released Unpacker clients; no global rewrite flush. */
add_action( 'parse_request', static function( $wp ): void {
    if ( ! syndamorph_gateway_native_enabled() ) { return; }
    // Match the actual root-installed producer request, independent of WP's
    // matched rewrite or 404 query vars. The web server must route it to WP.
    $home_path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if ( ! in_array( $home_path, array( null, '', '/' ), true ) || ! is_string( $uri ) ) { return; }
    $path = wp_parse_url( $uri, PHP_URL_PATH );
    if ( in_array( $path, array( '/v1/client/me', '/v1/packages' ), true ) ) {
        $wp->query_vars['rest_route'] = '/syndamorph-gateway' . $path;
        unset( $wp->query_vars['error'] );
    }
}, 0 );

/** Includes error and anonymous responses; identity/lease data must not be cached. */
add_filter( 'rest_post_dispatch', static function( $response, $server, $request ) {
    if ( str_starts_with( $request->get_route(), '/syndamorph-gateway/v1/' ) ) {
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        $response->header( 'Vary', 'Authorization', false );
    }
    return $response;
}, 10, 3 );
