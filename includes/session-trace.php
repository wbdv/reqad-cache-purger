<?php
/**
 * Session tracer for the cache self-test.
 *
 * A PHP session sets a PHPSESSID cookie, and nginx never caches a page that
 * sets a cookie. The cookie itself does not say who started the session, so
 * when the self-test sees it, it asks the home page once more with a one-time
 * token. On that request only, this file wraps PHP's session handler and
 * records the file and line that call session_start(), and the self-test
 * names them.
 *
 * Plugins load in alphabetical order, so one that starts its session as soon
 * as its file is loaded, before this plugin, cannot be caught in the act. For
 * those, and for plugins that install their own session handler, the tracer
 * lists the loaded files that call session_start() instead.
 *
 * @package reqad-cache-purger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Wraps the session handler PHP is configured with, to see who opens it.
 */
class NGXCP_Session_Trace_Handler extends SessionHandler {

    /**
     * Record the caller, then open the session as usual.
     *
     * @param string $path Save path.
     * @param string $name Session name.
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function open( $path, $name ) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the point of the tracer, only on a self-test request.
        ngxcp_session_trace_record( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) );
        return parent::open( $path, $name );
    }
}

/**
 * Transient key for a trace token. The self-test stores the token under one
 * key and reads the result from another: with a persistent object cache the
 * admin request keeps its own copy of what it stored, and would never see the
 * trace request overwrite it.
 *
 * @param string $token
 * @param bool   $result The result key instead of the token key.
 * @return string
 */
function ngxcp_session_trace_key( $token, $result = false ) {
    return ( $result ? 'ngxcp_strace_r_' : 'ngxcp_strace_' ) . $token;
}

/**
 * On a self-test trace request (?ngxcp_session_trace=<token> with a token the
 * self-test stored a moment ago), start watching the session. Runs as soon as
 * the plugin file loads, to catch as many plugins as possible.
 */
function ngxcp_session_trace_maybe_start() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a one-time token checked against a transient, not a form.
    if ( empty( $_GET['ngxcp_session_trace'] ) || ! is_string( $_GET['ngxcp_session_trace'] ) ) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $token = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['ngxcp_session_trace'] ) ) );
    if ( 32 !== strlen( $token ) ) {
        return;
    }
    $state = get_transient( ngxcp_session_trace_key( $token ) );
    if ( ! is_array( $state ) || empty( $state['pending'] ) ) {
        return;
    }

    $GLOBALS['ngxcp_session_trace'] = array(
        'token'  => $token,
        'early'  => false,
        'caller' => '',
        'stack'  => array(),
        'files'  => array(),
    );

    $status = session_status();
    if ( PHP_SESSION_ACTIVE === $status ) {
        // Started before this plugin was loaded: only the files loaded so
        // far can have done it.
        $GLOBALS['ngxcp_session_trace']['early'] = true;
        $GLOBALS['ngxcp_session_trace']['files'] = get_included_files();
    } elseif ( PHP_SESSION_NONE === $status && ! headers_sent() ) {
        session_set_save_handler( new NGXCP_Session_Trace_Handler(), true );
    }

    register_shutdown_function( 'ngxcp_session_trace_save' );
}

/**
 * Remember who opened the session.
 *
 * @param array $frames debug_backtrace() from inside the handler.
 */
function ngxcp_session_trace_record( array $frames ) {
    if ( empty( $GLOBALS['ngxcp_session_trace'] ) || '' !== $GLOBALS['ngxcp_session_trace']['caller'] ) {
        return;
    }
    $stack = array();
    foreach ( $frames as $frame ) {
        if ( empty( $frame['file'] ) || __FILE__ === $frame['file'] ) {
            continue;
        }
        $where = ngxcp_session_trace_path( $frame['file'] ) . ':' . ( isset( $frame['line'] ) ? (int) $frame['line'] : 0 );
        // The frame of the session_start() call (or session_regenerate_id()
        // and the like) carries the caller's file and line.
        if ( '' === $GLOBALS['ngxcp_session_trace']['caller'] && isset( $frame['function'] ) && 0 === strpos( $frame['function'], 'session_' ) ) {
            $GLOBALS['ngxcp_session_trace']['caller'] = $where;
        }
        $stack[] = $where;
        if ( count( $stack ) >= 8 ) {
            break;
        }
    }
    if ( '' === $GLOBALS['ngxcp_session_trace']['caller'] && $stack ) {
        $GLOBALS['ngxcp_session_trace']['caller'] = $stack[0];
    }
    $GLOBALS['ngxcp_session_trace']['stack'] = $stack;
}

/**
 * A path relative to the site, as the admin knows it (wp-content/plugins/...).
 *
 * @param string $file
 * @return string
 */
function ngxcp_session_trace_path( $file ) {
    $file    = wp_normalize_path( $file );
    $content = wp_normalize_path( WP_CONTENT_DIR ) . '/';
    $abspath = wp_normalize_path( ABSPATH );
    if ( 0 === strpos( $file, $content ) ) {
        return 'wp-content/' . substr( $file, strlen( $content ) );
    }
    if ( 0 === strpos( $file, $abspath ) ) {
        return substr( $file, strlen( $abspath ) );
    }
    return $file;
}

/**
 * Loaded files under wp-content that call session_start(), with the line.
 *
 * @param string[] $files Full paths.
 * @return string[] "wp-content/...:line"
 */
function ngxcp_session_trace_scan( array $files ) {
    $content = wp_normalize_path( WP_CONTENT_DIR ) . '/';
    $found   = array();
    foreach ( $files as $file ) {
        $norm = wp_normalize_path( $file );
        if ( 0 !== strpos( $norm, $content ) || __FILE__ === $file || ! is_readable( $file ) ) {
            continue;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local PHP file, only on a self-test trace request.
        $code = (string) file_get_contents( $file );
        if ( ! preg_match( '/\bsession_start\s*\(/', $code, $m, PREG_OFFSET_CAPTURE ) ) {
            continue;
        }
        $line    = substr_count( substr( $code, 0, $m[0][1] ), "\n" ) + 1;
        $found[] = ngxcp_session_trace_path( $file ) . ':' . $line;
        if ( count( $found ) >= 10 ) {
            break;
        }
    }
    return $found;
}

/**
 * At the end of the trace request, store what was seen for the self-test.
 */
function ngxcp_session_trace_save() {
    if ( empty( $GLOBALS['ngxcp_session_trace'] ) ) {
        return;
    }
    $t = $GLOBALS['ngxcp_session_trace'];

    // Did a session cookie go out? (A plugin that closes its session early
    // leaves no active session, but the cookie header stays.)
    $name    = session_name();
    $started = $t['early'] || '' !== $t['caller'] || PHP_SESSION_ACTIVE === session_status();
    foreach ( headers_list() as $header ) {
        if ( 0 === stripos( $header, 'Set-Cookie: ' . $name . '=' ) ) {
            $started = true;
        }
    }

    $candidates = array();
    if ( $started && '' === $t['caller'] ) {
        $candidates = ngxcp_session_trace_scan( $t['early'] ? $t['files'] : get_included_files() );
    }

    delete_transient( ngxcp_session_trace_key( $t['token'] ) );
    set_transient(
        ngxcp_session_trace_key( $t['token'], true ),
        array(
            'started'    => $started,
            'name'       => $name,
            'early'      => $t['early'],
            'caller'     => $t['caller'],
            'stack'      => $t['stack'],
            'candidates' => $candidates,
        ),
        2 * MINUTE_IN_SECONDS
    );
}

ngxcp_session_trace_maybe_start();

/**
 * Self-test side: request the home page with a trace token and describe who
 * starts the PHP session. '' when nothing useful came back.
 *
 * @param string $url  Home page URL (through the purge endpoint).
 * @param array  $args wp_remote_get() arguments of the self-test.
 * @return string
 */
function ngxcp_session_trace_run( $url, array $args ) {
    $token = wp_generate_password( 32, false, false );
    set_transient( ngxcp_session_trace_key( $token ), array( 'pending' => true ), 2 * MINUTE_IN_SECONDS );

    // A query string: nginx passes it to PHP instead of answering from cache.
    $r     = wp_remote_get( add_query_arg( 'ngxcp_session_trace', $token, $url ), $args );
    $state = get_transient( ngxcp_session_trace_key( $token, true ) );
    delete_transient( ngxcp_session_trace_key( $token ) );
    delete_transient( ngxcp_session_trace_key( $token, true ) );

    if ( is_wp_error( $r ) || ! is_array( $state ) || empty( $state['started'] ) ) {
        return '';
    }

    if ( '' !== $state['caller'] ) {
        return sprintf(
            /* translators: 1: session cookie name, 2: plugin or theme, 3: file:line */
            __( 'The PHP session (%1$s) is started by %2$s, in %3$s.', 'reqad-cache-purger' ),
            $state['name'],
            ngxcp_session_trace_owner( $state['caller'] ),
            $state['caller']
        );
    }

    if ( $state['candidates'] ) {
        $owners = array_unique( array_map( 'ngxcp_session_trace_owner', $state['candidates'] ) );
        if ( empty( $state['early'] ) ) {
            // Started later, but through a session handler of its own.
            return sprintf(
                /* translators: 1: session cookie name, 2: plugins or themes, 3: file:line list */
                __( 'The PHP session (%1$s) is started by %2$s (%3$s).', 'reqad-cache-purger' ),
                $state['name'],
                implode( ', ', $owners ),
                implode( ', ', $state['candidates'] )
            );
        }
        return sprintf(
            /* translators: 1: session cookie name, 2: plugins or themes, 3: file:line list */
            __( 'The PHP session (%1$s) starts before this plugin can watch it. Loaded code that starts sessions: %2$s (%3$s).', 'reqad-cache-purger' ),
            $state['name'],
            implode( ', ', $owners ),
            implode( ', ', $state['candidates'] )
        );
    }

    return sprintf(
        /* translators: %s: session cookie name */
        __( 'The PHP session (%s) starts before this plugin can watch it, in a must-use plugin or a plugin that loads earlier.', 'reqad-cache-purger' ),
        $state['name']
    );
}

/**
 * Who a file belongs to: a plugin's or theme's name, "a must-use plugin", or
 * "WordPress".
 *
 * @param string $where "wp-content/...:line" or a path.
 * @return string
 */
function ngxcp_session_trace_owner( $where ) {
    $path = preg_replace( '/:\d+$/', '', $where );
    if ( preg_match( '#^wp-content/plugins/([^/]+)/#', $path, $m ) ) {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach ( get_plugins() as $file => $data ) {
            if ( 0 === strpos( $file, $m[1] . '/' ) && ! empty( $data['Name'] ) ) {
                return $data['Name'];
            }
        }
        return $m[1];
    }
    if ( preg_match( '#^wp-content/themes/([^/]+)/#', $path, $m ) ) {
        $theme = wp_get_theme( $m[1] );
        return $theme->exists() ? sprintf( /* translators: %s: theme name */ __( 'the %s theme', 'reqad-cache-purger' ), $theme->get( 'Name' ) ) : $m[1];
    }
    if ( 0 === strpos( $path, 'wp-content/mu-plugins/' ) ) {
        return __( 'a must-use plugin', 'reqad-cache-purger' );
    }
    if ( 0 === strpos( $path, 'wp-content/' ) ) {
        return $path;
    }
    return __( 'WordPress', 'reqad-cache-purger' );
}
