<?php
/**
 * Pages that are never cached.
 *
 * Settings > "Never cache" lists addresses, one per line. A page that matches
 * is sent with "X-Accel-Expires: 0", which tells nginx not to keep it, so
 * every visit is built by WordPress. Nothing in the nginx configuration has
 * to change.
 *
 * A line is a path as in the address bar (/contact/) or a full address; one
 * that ends in * also matches everything under it (/events/*). A trailing
 * slash and letter case do not matter.
 *
 * @package Nginx_Cache_Purger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * One "Never cache" line as a path rule.
 *
 * @param string $line
 * @return array{path: string, prefix: bool}|null
 */
function ngxcp_exclude_rule( $line ) {
    $line = trim( $line );
    if ( preg_match( '#^(?:https?:)?//[^/]+(.*)$#i', $line, $m ) ) {
        $line = '' !== $m[1] ? $m[1] : '/';
    }
    $line = (string) preg_replace( '/[?#].*$/', '', $line );
    if ( '' === $line ) {
        return null;
    }
    $prefix = '*' === substr( $line, -1 );
    $path   = rtrim( $line, '*' );
    if ( '/' !== substr( $path, 0, 1 ) ) {
        $path = '/' . $path;
    }
    return array(
        'path'   => strtolower( rawurldecode( $path ) ),
        'prefix' => $prefix,
    );
}

/**
 * Is this path on the "Never cache" list?
 *
 * @param string $path  Site path, may carry a query string.
 * @param string $lines The list; the saved setting when null.
 * @return bool
 */
function ngxcp_cache_excluded( $path, $lines = null ) {
    if ( null === $lines ) {
        $lines = (string) ngxcp_get_option( 'cache_exclude' );
    }
    $rules = array();
    foreach ( ngxcp_opt_lines( $lines ) as $line ) {
        $rule = ngxcp_exclude_rule( $line );
        if ( $rule ) {
            $rules[] = $rule;
        }
    }

    /**
     * Filters the "Never cache" rules.
     *
     * @param array[] $rules Each array( 'path' => '/contact/', 'prefix' => false ).
     */
    $rules = (array) apply_filters( 'ngxcp_cache_exclude', $rules );
    if ( ! $rules ) {
        return false;
    }

    $path = strtolower( rawurldecode( (string) preg_replace( '/[?#].*$/', '', (string) $path ) ) );
    $bare = rtrim( $path, '/' );
    foreach ( $rules as $rule ) {
        if ( empty( $rule['path'] ) ) {
            continue;
        }
        if ( ! empty( $rule['prefix'] ) ) {
            if ( 0 === strpos( $path, $rule['path'] ) || rtrim( $rule['path'], '/' ) === $bare ) {
                return true;
            }
        } elseif ( rtrim( $rule['path'], '/' ) === $bare ) {
            return true;
        }
    }
    return false;
}

/**
 * Send the no-cache header on pages from the list.
 */
function ngxcp_exclude_send_header() {
    if ( is_admin() || headers_sent() || '' === trim( (string) ngxcp_get_option( 'cache_exclude' ) ) ) {
        return;
    }
    // The path as in the browser's address bar (a site in a folder included),
    // the same paths the purges and the warmer use.
    $uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared, never printed.
    if ( ngxcp_cache_excluded( $uri ) ) {
        header( 'X-Accel-Expires: 0' );
    }
}
add_action( 'send_headers', 'ngxcp_exclude_send_header' );
