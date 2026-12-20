<?php
/**
 * Settings page (Settings -> Nginx Cache Purger).
 *
 * Every option is optional; the plugin works with none of this touched. The page
 * adds: the warmer toggle, the purge endpoint / SSL-verify overrides, a WP-Cron
 * panel (detect + optionally write DISABLE_WP_CRON, show last worker run), and a
 * one-click cache self-test built on the X-FastCGI-Cache debug header.
 *
 * @package Nginx_Cache_Purger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Register the settings menu entry.
 */
function ngxcp_settings_menu() {
    add_options_page(
        __( 'Reqad Cache Purger for Nginx', 'reqad-cache-purger' ),
        __( 'Reqad Cache Purger', 'reqad-cache-purger' ),
        'manage_options',
        'reqad-cache-purger',
        'ngxcp_settings_render'
    );
}
add_action( 'admin_menu', 'ngxcp_settings_menu' );

/**
 * Register the option and its sanitiser.
 */
function ngxcp_settings_register() {
    register_setting(
        'ngxcp_settings_group',
        NGXCP_OPTION,
        array(
            'type'              => 'array',
            'sanitize_callback' => 'ngxcp_settings_sanitize',
            'default'           => ngxcp_default_options(),
        )
    );
}
add_action( 'admin_init', 'ngxcp_settings_register' );

/**
 * Sanitise submitted settings.
 *
 * @param array $input
 * @return array
 */
function ngxcp_settings_sanitize( $input ) {
    $out = ngxcp_default_options();

    $out['warmer_enabled']  = ! empty( $input['warmer_enabled'] );
    $out['purge_sslverify'] = ! empty( $input['purge_sslverify'] );
    $out['purge_all_on_publish'] = ! empty( $input['purge_all_on_publish'] );

    foreach ( array( 'opt_delay_js', 'opt_defer_js', 'opt_local_fonts', 'opt_no_emojis', 'opt_no_embeds', 'opt_no_dashicons', 'opt_no_jquery_migrate', 'opt_minify_css', 'opt_minify_js', 'opt_ucss', 'opt_lazy_img', 'opt_lazy_iframe', 'opt_lazy_youtube' ) as $key ) {
        $out[ $key ] = ! empty( $input[ $key ] );
    }
    foreach ( array( 'opt_delay_js_exclude', 'opt_defer_js_exclude', 'opt_minify_exclude', 'opt_ucss_keep', 'opt_lazy_exclude', 'cache_exclude' ) as $key ) {
        $lines       = isset( $input[ $key ] ) ? ngxcp_opt_lines( sanitize_textarea_field( (string) $input[ $key ] ) ) : array();
        $out[ $key ] = implode( "\n", array_slice( array_unique( $lines ), 0, 100 ) );
    }

    $full                 = isset( $input['opt_ucss_full'] ) ? (string) $input['opt_ucss_full'] : 'load';
    $out['opt_ucss_full'] = in_array( $full, array( 'load', 'interaction', 'never' ), true ) ? $full : 'load';

    $skip                 = isset( $input['opt_lazy_skip'] ) ? (int) $input['opt_lazy_skip'] : 3;
    $out['opt_lazy_skip'] = min( 20, max( 0, $skip ) );

    $max = isset( $input['warm_max_urls'] ) ? (int) $input['warm_max_urls'] : 15;
    $out['warm_max_urls'] = min( 200, max( 1, $max ) );

    $out['warm_mode'] = isset( $input['warm_mode'] ) && 'all' === $input['warm_mode'] ? 'all' : 'recent';

    $rate                   = isset( $input['warm_per_minute'] ) ? (int) $input['warm_per_minute'] : 5;
    $out['warm_per_minute'] = min( 60, max( 1, $rate ) );

    $endpoint = isset( $input['purge_endpoint'] ) ? trim( (string) $input['purge_endpoint'] ) : '';
    if ( '' !== $endpoint ) {
        $endpoint = esc_url_raw( $endpoint, array( 'http', 'https' ) );
        // Strip any path/query - we only want scheme://host[:port].
        $parts = wp_parse_url( $endpoint );
        if ( ! empty( $parts['scheme'] ) && ! empty( $parts['host'] ) ) {
            $endpoint = $parts['scheme'] . '://' . $parts['host'] . ( ! empty( $parts['port'] ) ? ':' . $parts['port'] : '' );
        } else {
            $endpoint = '';
        }
    }
    $out['purge_endpoint'] = $endpoint;

    return $out;
}

/**
 * Enqueue the tiny settings-page script (AJAX buttons).
 *
 * @param string $hook
 */
function ngxcp_settings_assets( $hook ) {
    if ( 'settings_page_reqad-cache-purger' !== $hook ) {
        return;
    }
    // Replace WordPress's "Thank you for creating with WordPress." on this page.
    add_filter( 'admin_footer_text', 'ngxcp_settings_footer_text' );
    // Line up each row's label with the first line of its content: core
    // centres the content cell vertically and gives it a different line
    // height, so text rows sit a few pixels below their label.
    wp_register_style( 'ngxcp-settings', false, array(), NGXCP_VERSION );
    wp_enqueue_style( 'ngxcp-settings' );
    wp_add_inline_style(
        'ngxcp-settings',
        '.ngxcp-settings .form-table th,.ngxcp-settings .form-table td{vertical-align:top;line-height:1.5}'
        . '.ngxcp-settings .form-table th{padding-top:19px}'
        . '.ngxcp-settings .form-table td>p:first-child,.ngxcp-settings .form-table td>label:first-child{display:block;margin-top:4px}'
        . '.ngxcp-settings .ngxcp-checklist>label{display:block;margin-top:4px}'
        . '.ngxcp-settings .ngxcp-box{padding:10px 25px;background:#fff;border-top:6px solid #def}'
        . '.ngxcp-settings .ngxcp-box h2{font-size:22px}'
        . '.ngxcp-settings .form-table th{font-size:15px}'
        . '.ngxcp-settings .form-table td>label{font-size:15px;color:#000}'
        . '.ngxcp-settings .form-table p.description{max-width:70rem}'
        . '.ngxcp-settings .ngxcp-ok{color:#008a20;font-weight:600}'
        . '.ngxcp-settings .ngxcp-err{color:#d63638;font-weight:600}'
        . '.ngxcp-settings p.ngxcp-ok{margin:4px 0 0}'
        . '.ngxcp-settings label,.ngxcp-settings input[type=checkbox],.ngxcp-settings input[type=radio]{cursor:pointer}'
        . '.ngxcp-settings p.ngxcp-warn{margin:6px 0 0;color:#b32d2e;font-weight:600}'
        . '.ngxcp-dialog{max-width:480px;padding:8px 24px 16px;border:0;border-radius:4px;box-shadow:0 8px 32px rgba(0,0,0,.3)}'
        . '.ngxcp-dialog::backdrop{background:rgba(0,0,0,.5)}'
        . '.ngxcp-dialog h2{font-size:18px}'
        . '.ngxcp-dialog p{font-size:14px}'
        . '.ngxcp-dialog .ngxcp-dialog-buttons{display:flex;justify-content:flex-end;gap:8px;margin-top:20px}'
        // Self-test: button in the label column, result in the content
        // column (th 200px + 10px padding, td 10px padding), first line
        // level with the button text, a long message wrapping under itself.
        . '.ngxcp-settings .ngxcp-test-row{display:flex;align-items:flex-start;margin:16px 0 4px}'
        . '.ngxcp-settings .ngxcp-test-button{flex:0 0 220px}'
        . '#ngxcp-cache-test-result{flex:1;max-width:70em;padding-top:4px;font-size:14px;line-height:1.5}'
        . '#ngxcp-cache-test-result>span{display:flex;gap:6px}'
        . '.ngxcp-settings .ngxcp-db-row{display:flex;align-items:center;gap:12px;min-height:30px}'
        . '.ngxcp-settings .ngxcp-db-count{min-width:5em;font-size:15px;font-weight:600}'
        . '.ngxcp-settings .ngxcp-db-item th label{display:flex;align-items:center;gap:8px;min-height:30px}'
        . '.ngxcp-settings .ngxcp-db-item th input{margin:0}'
        . '.ngxcp-settings .ngxcp-db-submit{display:flex;align-items:center;gap:12px;margin:8px 0 16px}'
        . '.ngxcp-settings .ngxcp-db-result .spinner,.ngxcp-settings .ngxcp-warm-queue .spinner{float:none;margin:0}'
        . '.ngxcp-settings .ngxcp-warm-queue{display:flex;align-items:center;gap:8px;margin:0 0 8px;font-size:14px}'
        . '.ngxcp-settings .ngxcp-warm-all-row{display:flex;align-items:center;gap:12px;margin:0 0 8px}'
        . '.ngxcp-settings .ngxcp-warm-all-row[hidden]{display:none}'
        . '.ngxcp-settings input.ngxcp-inline-number{width:4.5em;margin:0 4px}'
    );
    wp_enqueue_script(
        'ngxcp-settings',
        plugins_url( 'settings.js', __FILE__ ),
        array( 'jquery' ),
        NGXCP_VERSION,
        true
    );
    wp_localize_script(
        'ngxcp-settings',
        'ngxcp_settings',
        array(
            'ajax_url'   => admin_url( 'admin-ajax.php' ),
            'test_nonce' => wp_create_nonce( 'ngxcp_cache_test' ),
            'cron_nonce' => wp_create_nonce( 'ngxcp_cron_setup' ),
            'pll_nonce'  => wp_create_nonce( 'ngxcp_pll_cookie' ),
            'db_nonce'   => wp_create_nonce( 'ngxcp_db_clean' ),
            'warm_nonce' => wp_create_nonce( 'ngxcp_warm_all' ),
            /* translators: %s: list of what will be deleted, e.g. "Post revisions (12), Spam comments (3)" */
            'db_confirm' => __( 'Delete %s? This cannot be undone.', 'reqad-cache-purger' ),
            'db_waiting' => __( 'Waiting…', 'reqad-cache-purger' ),
            'db_running' => __( 'Deleting…', 'reqad-cache-purger' ),
            /* translators: %s: number of items */
            'db_done'    => __( '%s deleted.', 'reqad-cache-purger' ),
            /* translators: %s: number of items */
            'db_more'    => __( 'Deleting… %s so far.', 'reqad-cache-purger' ),
            /* translators: 1: number of items deleted, 2: number of items that could not be deleted */
            'db_partial' => __( '%1$s deleted, %2$s could not be.', 'reqad-cache-purger' ),
            /* translators: %s: number of items, in all */
            'db_all'     => __( 'Done: %s deleted in all.', 'reqad-cache-purger' ),
            'db_stopped' => __( 'Stopped: see the row marked with a cross.', 'reqad-cache-purger' ),
            'testing'    => __( 'Testing…', 'reqad-cache-purger' ),
            'working'    => __( 'Working…', 'reqad-cache-purger' ),
        )
    );
}
add_action( 'admin_enqueue_scripts', 'ngxcp_settings_assets' );

/**
 * Footer text shown at the bottom of the settings page, in place of WordPress's
 * default "Thank you for creating with WordPress." - a link to the nginx setup
 * guide and a nudge to star the project on GitHub.
 *
 * @param string $text
 * @return string
 */
function ngxcp_settings_footer_text( $text ) {
    $guide = '<a href="https://github.com/wbdv/reqad-cache-purger#readme" target="_blank" rel="noopener noreferrer">'
        . esc_html__( 'Read the nginx configuration guide', 'reqad-cache-purger' ) . '</a>';
    $star  = '<a href="https://github.com/wbdv/reqad-cache-purger" target="_blank" rel="noopener noreferrer">'
        . esc_html__( 'star it on GitHub', 'reqad-cache-purger' ) . ' &#9733;</a>';

    $line = sprintf(
        /* translators: 1: link to the nginx configuration guide, 2: link to star the repo on GitHub */
        esc_html__( '%1$s, and, if you like it, %2$s.', 'reqad-cache-purger' ),
        $guide,
        $star
    );

    $version = sprintf(
        /* translators: %s: plugin version number */
        esc_html__( 'Reqad Cache Purger %s', 'reqad-cache-purger' ),
        esc_html( NGXCP_VERSION )
    );

    return '<div style="padding-left:15px;"><strong>' . $version . '</strong> &middot; ' . $line . '</div>';
}

/**
 * Locate wp-config.php (same search WordPress core uses).
 *
 * @return string|false Absolute path, or false if not found.
 */
function ngxcp_locate_wp_config() {
    if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
        return ABSPATH . 'wp-config.php';
    }
    // One directory up, but not if wp-settings.php also lives there.
    if ( file_exists( dirname( ABSPATH ) . '/wp-config.php' ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
        return dirname( ABSPATH ) . '/wp-config.php';
    }
    return false;
}

/**
 * Is DISABLE_WP_CRON defined and true?
 *
 * @return bool
 */
function ngxcp_wp_cron_disabled() {
    return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
}

/**
 * Home directory of the account that owns this WordPress install.
 *
 * posix_getpwuid() is often disabled on shared hosting, so fall back to the
 * /home<N>/<user>/ prefix of ABSPATH.
 *
 * @return string Home directory without trailing slash, or '' if unknown.
 */
function ngxcp_account_home() {
    if ( function_exists( 'posix_getpwuid' ) ) {
        $owner = @fileowner( ABSPATH );
        $pw    = false !== $owner ? @posix_getpwuid( $owner ) : false;
        if ( $pw && ! empty( $pw['dir'] ) && 0 === strpos( ABSPATH, trailingslashit( $pw['dir'] ) ) ) {
            return untrailingslashit( $pw['dir'] );
        }
    }
    if ( preg_match( '#^(/home\d*/[^/]+)/#', ABSPATH, $m ) ) {
        return $m[1];
    }
    return '';
}

/**
 * PHP CLI binary matching the version this site runs under, for the cron line.
 *
 * 1. cPanel / CloudLinux: the MultiPHP handler in the nearest .htaccess,
 *    walking up from ABSPATH to the account home (the handler is inherited).
 *    Only when that binary is really there: a site moved from cPanel to
 *    another panel often keeps the handler lines in its .htaccess.
 * 2. Otherwise the CLI binary next to the running php-fpm, e.g.
 *    /opt/remi/php83/root/usr/sbin/php-fpm -> /opt/remi/php83/root/usr/bin/php.
 * 3. cPanel with no handler line, or a Remi build of the running version.
 *
 * @return string Absolute path to php, or '' to fall back to plain `wp`.
 */
function ngxcp_cli_php_binary() {
    $home = ngxcp_account_home();
    $dir  = untrailingslashit( ABSPATH );
    while ( '' !== $dir && '/' !== $dir ) {
        $htaccess = $dir . '/.htaccess';
        if ( @is_readable( $htaccess ) ) {
            $conf = (string) @file_get_contents( $htaccess );
            if ( preg_match( '/^\s*AddHandler\s+application\/x-httpd-ea-php(\d+)\b/mi', $conf, $m ) ) {
                $cli = '/opt/cpanel/ea-php' . $m[1] . '/root/usr/bin/php';
                if ( ngxcp_php_binary_usable( $cli, '/opt/cpanel' ) ) {
                    return $cli;
                }
                break;
            }
            if ( preg_match( '/^\s*AddHandler\s+application\/x-httpd-alt-php(\d+)\b/mi', $conf, $m ) ) {
                $cli = '/opt/alt/php' . $m[1] . '/usr/bin/php';
                if ( ngxcp_php_binary_usable( $cli, '/opt/alt' ) ) {
                    return $cli;
                }
                break;
            }
        }
        if ( '' === $home || $dir === $home ) {
            break;
        }
        $dir = dirname( $dir );
    }

    if ( defined( 'PHP_BINARY' ) && preg_match( '#^(.*)/sbin/php-fpm[\d.]*$#', PHP_BINARY, $m ) ) {
        $cli = $m[1] . '/bin/php';
        if ( @is_executable( $cli ) || '' !== (string) ini_get( 'open_basedir' ) ) {
            return $cli;
        }
    }

    $ver = PHP_MAJOR_VERSION . PHP_MINOR_VERSION;

    // cPanel with no handler line: the site inherits the server default,
    // which is the version PHP is running under right now.
    if ( @is_dir( '/opt/cpanel' ) ) {
        return '/opt/cpanel/ea-php' . $ver . '/root/usr/bin/php';
    }

    // Remi software collections (Reqad and other EL panels), e.g. mod_php.
    $cli = '/opt/remi/php' . $ver . '/root/usr/bin/php';
    if ( @is_executable( $cli ) ) {
        return $cli;
    }

    return '';
}

/**
 * Can the cron line use this PHP binary?
 *
 * Yes when it is executable, no when the panel's folder is there without it.
 * When open_basedir hides both, the running PHP tells which panel this is
 * (php-fpm under /opt/cpanel or /opt/alt); with no answer from it (mod_php),
 * believe the handler line as before.
 *
 * @param string $cli  Binary path.
 * @param string $root The panel's PHP folder (/opt/cpanel, /opt/alt).
 * @return bool
 */
function ngxcp_php_binary_usable( $cli, $root ) {
    if ( @is_executable( $cli ) ) {
        return true;
    }
    if ( @is_dir( $root ) || '' === (string) ini_get( 'open_basedir' ) ) {
        return false;
    }
    if ( defined( 'PHP_BINARY' ) && '' !== PHP_BINARY ) {
        return 0 === strpos( PHP_BINARY, $root . '/' );
    }
    return true;
}

/**
 * The WP-CLI cron command to show in the setup instructions.
 *
 * Output goes to ~user/logs/<domain>-cron.log rather than /dev/null so a
 * failing cron can actually be diagnosed.
 *
 * @return array{wp: string, curl: string} Command lines without the schedule.
 */
function ngxcp_cron_commands() {
    $home   = ngxcp_account_home();
    $domain = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
    $log    = ( '' !== $home ? $home : '~' ) . '/logs/' . ( '' !== $domain ? $domain : 'wordpress' ) . '-cron.log';
    $php    = ngxcp_cli_php_binary();

    // disable_functions is cleared because hosts often disable proc_open and
    // friends in the CLI php.ini, which WP-CLI needs for some operations.
    $wp = '' !== $php
        ? $php . ' -d disable_functions="" /usr/local/bin/wp'
        : 'wp';

    return array(
        'wp'   => 'cd ' . untrailingslashit( ABSPATH ) . ' && ' . $wp . ' cron event run --due-now >> ' . $log . ' 2>&1',
        'curl' => 'curl -s ' . site_url( 'wp-cron.php?doing_wp_cron' ) . ' >> ' . $log . ' 2>&1',
    );
}

/**
 * Try to add `define( 'DISABLE_WP_CRON', true );` to wp-config.php.
 *
 * @return array { 'ok' => bool, 'message' => string }
 */
function ngxcp_write_disable_wp_cron() {
    if ( ngxcp_wp_cron_disabled() ) {
        return array( 'ok' => true, 'message' => __( 'DISABLE_WP_CRON is already set.', 'reqad-cache-purger' ) );
    }

    $result = ngxcp_write_wp_config_define( 'DISABLE_WP_CRON', 'true' );
    if ( $result['ok'] ) {
        $result['message'] = __( 'Added DISABLE_WP_CRON to wp-config.php. Now add the system cron line below.', 'reqad-cache-purger' );
    }
    return $result;
}

/**
 * Is Polylang (free or Pro) active?
 *
 * @return bool
 */
function ngxcp_polylang_active() {
    return defined( 'POLYLANG_VERSION' );
}

/**
 * Is Polylang's language cookie turned off (PLL_COOKIE false)?
 *
 * Polylang defines PLL_COOKIE as 'pll_language' itself when wp-config.php
 * does not, so only an explicit false counts.
 *
 * @return bool
 */
function ngxcp_pll_cookie_disabled() {
    return defined( 'PLL_COOKIE' ) && false === PLL_COOKIE;
}

/**
 * Try to add `define( 'PLL_COOKIE', false );` to wp-config.php.
 *
 * @return array { 'ok' => bool, 'message' => string }
 */
function ngxcp_write_pll_cookie_off() {
    if ( ngxcp_pll_cookie_disabled() ) {
        return array( 'ok' => true, 'message' => __( 'PLL_COOKIE is already set to false.', 'reqad-cache-purger' ) );
    }

    $result = ngxcp_write_wp_config_define( 'PLL_COOKIE', 'false' );
    if ( $result['ok'] ) {
        $result['message'] = __( 'Added PLL_COOKIE to wp-config.php: Polylang no longer sets its cookie. Run the cache self-test to check.', 'reqad-cache-purger' );
    }
    return $result;
}

/**
 * May the current user change wp-config.php? On a multisite network the file
 * belongs to every site, so only a network admin may.
 *
 * @return bool
 */
function ngxcp_can_edit_wp_config() {
    return is_multisite() ? current_user_can( 'manage_network_options' ) : current_user_can( 'manage_options' );
}

/**
 * Add `define( '<name>', <value> );` right after the opening PHP tag of
 * wp-config.php. Refuses when the file already mentions the constant, so a
 * hand-made define is never doubled or contradicted.
 *
 * @param string $name  Constant name.
 * @param string $value PHP literal for the value, e.g. 'true' or 'false'.
 * @return array { 'ok' => bool, 'message' => string }
 */
function ngxcp_write_wp_config_define( $name, $value ) {
    $file = ngxcp_locate_wp_config();
    if ( ! $file ) {
        return array( 'ok' => false, 'message' => __( 'Could not locate wp-config.php.', 'reqad-cache-purger' ) );
    }

    // Use the WP_Filesystem API rather than raw PHP file calls. When the files
    // are owned by the web user it resolves to the 'direct' method and writes
    // silently; otherwise it cannot get credentials in this AJAX context and we
    // fall back to telling the user to add the line by hand.
    require_once ABSPATH . 'wp-admin/includes/file.php';
    global $wp_filesystem;
    if ( ! WP_Filesystem() || ! $wp_filesystem ) {
        return array( 'ok' => false, 'message' => __( 'Cannot write to the filesystem automatically. Add the line manually (shown below).', 'reqad-cache-purger' ) );
    }

    if ( ! $wp_filesystem->is_writable( $file ) ) {
        return array( 'ok' => false, 'message' => __( 'wp-config.php is not writable. Add the line manually (shown below).', 'reqad-cache-purger' ) );
    }

    $contents = $wp_filesystem->get_contents( $file );
    if ( false === $contents ) {
        return array( 'ok' => false, 'message' => __( 'Could not read wp-config.php.', 'reqad-cache-purger' ) );
    }
    if ( false !== strpos( $contents, $name ) ) {
        return array(
            'ok'      => false,
            /* translators: %s: constant name, e.g. DISABLE_WP_CRON */
            'message' => sprintf( __( 'wp-config.php already mentions %s; edit it by hand to avoid a conflict.', 'reqad-cache-purger' ), $name ),
        );
    }

    $line = "define( '" . $name . "', " . $value . " ); // Added by Reqad Cache Purger\n";

    // Insert right after the opening PHP tag, like WP_CACHE-writing plugins do.
    $new = preg_replace( '/^<\?php\s*\n/', "<?php\n" . $line, $contents, 1, $count );
    if ( ! $count ) {
        return array( 'ok' => false, 'message' => __( 'Unexpected wp-config.php format; add the line manually.', 'reqad-cache-purger' ) );
    }

    if ( ! $wp_filesystem->put_contents( $file, $new, FS_CHMOD_FILE ) ) {
        return array( 'ok' => false, 'message' => __( 'Write failed. Add the line manually.', 'reqad-cache-purger' ) );
    }

    // Drop the cached bytecode of wp-config.php so the new define takes effect on
    // the very next request. Without this, OPcache keeps running the old file for
    // up to opcache.revalidate_freq seconds and the page looks unchanged.
    if ( function_exists( 'opcache_invalidate' ) ) {
        opcache_invalidate( $file, true );
    }

    return array( 'ok' => true, 'message' => '' );
}

/**
 * AJAX: attempt the wp-config write.
 */
function ngxcp_ajax_cron_setup() {
    check_ajax_referer( 'ngxcp_cron_setup', 'nonce' );
    if ( ! ngxcp_can_edit_wp_config() ) {
        wp_send_json_error( array( 'message' => __( 'Permission denied.', 'reqad-cache-purger' ) ) );
    }
    $result = ngxcp_write_disable_wp_cron();
    if ( $result['ok'] ) {
        wp_send_json_success( array( 'message' => $result['message'] ) );
    }
    wp_send_json_error( array( 'message' => $result['message'] ) );
}
add_action( 'wp_ajax_ngxcp_cron_setup', 'ngxcp_ajax_cron_setup' );

/**
 * AJAX: add PLL_COOKIE false to wp-config.php.
 */
function ngxcp_ajax_pll_cookie() {
    check_ajax_referer( 'ngxcp_pll_cookie', 'nonce' );
    if ( ! ngxcp_can_edit_wp_config() ) {
        wp_send_json_error( array( 'message' => __( 'Permission denied.', 'reqad-cache-purger' ) ) );
    }
    $result = ngxcp_write_pll_cookie_off();
    if ( $result['ok'] ) {
        wp_send_json_success( array( 'message' => $result['message'] ) );
    }
    wp_send_json_error( array( 'message' => $result['message'] ) );
}
add_action( 'wp_ajax_ngxcp_pll_cookie', 'ngxcp_ajax_pll_cookie' );

/**
 * What the warming queue holds, in words.
 *
 * @param int $queued URLs in the queue.
 * @return string
 */
function ngxcp_warm_queue_message( $queued ) {
    if ( $queued < 1 ) {
        return __( 'The queue is empty: every page that was waiting has been warmed.', 'reqad-cache-purger' );
    }
    $seconds = (int) max( 60, ceil( $queued / ngxcp_warm_batch() ) * MINUTE_IN_SECONDS );
    return sprintf(
        /* translators: 1: number of URLs, 2: time, e.g. "5 mins" */
        _n( '%1$s URL waiting to be warmed, about %2$s left.', '%1$s URLs waiting to be warmed, about %2$s left.', $queued, 'reqad-cache-purger' ),
        number_format_i18n( $queued ),
        human_time_diff( 0, $seconds )
    );
}

/**
 * AJAX: queue the whole site for warming.
 */
function ngxcp_ajax_warm_all() {
    check_ajax_referer( 'ngxcp_warm_all', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => __( 'Permission denied.', 'reqad-cache-purger' ) ) );
    }
    if ( ! ngxcp_warm_enabled() ) {
        wp_send_json_error( array( 'message' => __( 'Turn on the warmer and save first.', 'reqad-cache-purger' ) ) );
    }
    ngxcp_warm_fill();
    $queued = ngxcp_warm_queue_count();
    wp_send_json_success(
        array(
            'queued'  => $queued,
            'message' => ngxcp_warm_queue_message( $queued ),
        )
    );
}
add_action( 'wp_ajax_ngxcp_warm_all', 'ngxcp_ajax_warm_all' );

/**
 * AJAX: how many URLs are still waiting (the Queue row refreshes itself).
 */
function ngxcp_ajax_warm_status() {
    check_ajax_referer( 'ngxcp_warm_all', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => __( 'Permission denied.', 'reqad-cache-purger' ) ) );
    }
    $queued = ngxcp_warm_queue_count();
    wp_send_json_success(
        array(
            'queued'  => $queued,
            'message' => ngxcp_warm_queue_message( $queued ),
        )
    );
}
add_action( 'wp_ajax_ngxcp_warm_status', 'ngxcp_ajax_warm_status' );

/**
 * AJAX: cache self-test. Fetch the home page twice through the endpoint and
 * report what the X-FastCGI-Cache header said.
 */
function ngxcp_ajax_cache_test() {
    check_ajax_referer( 'ngxcp_cache_test', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => __( 'Permission denied.', 'reqad-cache-purger' ) ) );
    }

    $endpoint = ngxcp_purge_endpoint();
    if ( '' === $endpoint ) {
        wp_send_json_error( array( 'message' => __( 'Could not determine the site endpoint.', 'reqad-cache-purger' ) ) );
    }
    if ( ngxcp_cache_excluded( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) ) {
        wp_send_json_error( array( 'message' => __( 'The home page is on the "Never cache" list, so this test cannot check the cache.', 'reqad-cache-purger' ) ) );
    }

    $home_host     = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
    $endpoint_host = wp_parse_url( $endpoint, PHP_URL_HOST );
    $args          = array(
        'timeout'     => 15,
        'redirection' => 0,
        'sslverify'   => apply_filters( 'ngxcp_purge_sslverify', (bool) ngxcp_get_option( 'purge_sslverify' ) ),
        'cookies'     => array(),
        'user-agent'  => 'nginx-cache-purger-selftest/' . NGXCP_VERSION,
    );
    if ( $home_host && $endpoint_host && $home_host !== $endpoint_host ) {
        $args['headers'] = array( 'Host' => $home_host );
    }

    $statuses     = array();
    $plugin_cache = null;
    $set_cookies  = array();
    $vary_cookie  = false;
    $skip_header  = '';
    for ( $i = 0; $i < 2; $i++ ) {
        $r = wp_remote_get( $endpoint . '/', $args );
        if ( is_wp_error( $r ) ) {
            wp_send_json_error( array( 'message' => sprintf( /* translators: %s: error */ __( 'Request failed: %s', 'reqad-cache-purger' ), $r->get_error_message() ) ) );
        }
        $statuses[] = ngxcp_read_cache_status( $r );
        // Keep the last one seen: the second request is the one that shows
        // whether the plugin served from its cache.
        $plugin_cache = ngxcp_read_plugin_cache_status( $r ) ?: $plugin_cache;
        // The requests carry no cookies, as a first-time visitor's.
        $set_cookies  = array_values( array_unique( array_merge( $set_cookies, ngxcp_read_set_cookies( $r ) ) ) );
        $vary_cookie  = $vary_cookie || ngxcp_varies_on_cookie( $r );
        $skip         = wp_remote_retrieve_header( $r, 'x-cache-skip' );
        $skip_header  = trim( (string) ( is_array( $skip ) ? reset( $skip ) : $skip ) );
    }

    $cookie_note = '';
    if ( $set_cookies ) {
        $cookie_note = ' ' . sprintf(
            /* translators: %s: cookie names, with the plugin that sets them when known */
            __( 'The page sets cookies for visitors who are not logged in: %s. Nginx never caches a page that sets a cookie, so every visit goes to PHP. Turn the cookies off in that plugin\'s settings (many have a "no cookies" or "store in the database" option), or deactivate it.', 'reqad-cache-purger' ),
            ngxcp_describe_cookies( $set_cookies )
        );
        if ( ngxcp_polylang_active() && defined( 'PLL_COOKIE' ) && in_array( PLL_COOKIE, $set_cookies, true ) ) {
            $cookie_note .= ' ' . __( 'For Polylang, use the Polylang section above.', 'reqad-cache-purger' );
        }
        // A PHP session cookie does not say who started the session: ask the
        // page once more with the tracer on (includes/session-trace.php).
        $session_names = array_unique( array( 'PHPSESSID', (string) ini_get( 'session.name' ) ) );
        if ( array_intersect( $session_names, $set_cookies ) ) {
            $trace = ngxcp_session_trace_run( $endpoint . '/', $args );
            if ( '' !== $trace ) {
                $cookie_note .= ' ' . $trace;
            }
        }
    }
    if ( $vary_cookie ) {
        $cookie_note .= ' ' . __( 'The page also sends "Vary: Cookie": nginx then keeps a separate copy for every set of cookies, so real visitors (analytics and consent cookies) almost never get a cached page. This header usually comes from another page cache plugin; deactivate it.', 'reqad-cache-purger' );
    }

    if ( '' === $statuses[0] && '' === $statuses[1] && $plugin_cache ) {
        wp_send_json_error( array(
            'message' => sprintf(
                /* translators: 1: plugin name, 2: header name, 3: header value */
                __( 'No nginx cache header seen, but %1$s answered (%2$s: %3$s). This page is served from %1$s\'s own PHP-level cache, not from the nginx FastCGI cache, so this plugin\'s purges do not affect it. Either turn off page caching in %1$s and enable the FastCGI cache in the vhost, or keep %1$s and skip the nginx cache.', 'reqad-cache-purger' ),
                $plugin_cache['plugin'],
                $plugin_cache['header'],
                $plugin_cache['value']
            ),
        ) );
    }

    if ( '' === $statuses[0] && '' === $statuses[1] ) {
        if ( '0' === $skip_header ) {
            // Reqad's vhost sends X-Cache-Skip with the status header; the
            // status alone missing means the PHP location that answered has
            // no cache directives (e.g. a hand-made location ahead of it).
            wp_send_json_error( array(
                'message' => __( 'The vhost\'s cache rules let this page be cached (X-Cache-Skip: 0), but no cache status came back: the PHP location that serves this page has no cache directives. Common when the vhost has more than one PHP location (for example a second WordPress in a folder); add the cache directives to this one too.', 'reqad-cache-purger' ) . $cookie_note,
            ) );
        }
        wp_send_json_error( array(
            'message' => __( 'No cache status header seen (X-FastCGI-Cache, X-Cache-Status or X-Proxy-Cache). Either the cache is not configured for this site, or the header is not enabled in the vhost.', 'reqad-cache-purger' ) . $cookie_note,
        ) );
    }

    $second = strtoupper( $statuses[1] );
    if ( 'HIT' === $second ) {
        $verdict = __( 'Caching is working - the second request was a HIT.', 'reqad-cache-purger' );
    } elseif ( 'BYPASS' === $second ) {
        $verdict = __( 'The home page is being BYPASSED (a cookie, query string or bypass rule matched). That can be normal for a logged-in test.', 'reqad-cache-purger' );
    } elseif ( $set_cookies ) {
        $verdict = sprintf( /* translators: 1,2: cache statuses */ __( 'Cache responded (%1$s then %2$s) but did not settle on HIT.', 'reqad-cache-purger' ), $statuses[0], $second );
    } else {
        $verdict = sprintf( /* translators: 1,2: cache statuses */ __( 'Cache responded (%1$s then %2$s) but did not settle on HIT. Check the vhost cache rules.', 'reqad-cache-purger' ), $statuses[0], $second );
    }
    $verdict .= $cookie_note;

    if ( $plugin_cache ) {
        $verdict .= ' ' . sprintf(
            /* translators: 1: plugin name, 2: header name, 3: header value */
            __( 'Note: %1$s is also caching pages (%2$s: %3$s) - two page caches stacked on each other lead to stale pages.', 'reqad-cache-purger' ),
            $plugin_cache['plugin'],
            $plugin_cache['header'],
            $plugin_cache['value']
        );
    }

    if ( $set_cookies || $vary_cookie ) {
        wp_send_json_error( array( 'message' => $verdict ) );
    }

    wp_send_json_success( array(
        'message' => $verdict,
        'first'   => $statuses[0],
        'second'  => $statuses[1],
    ) );
}
add_action( 'wp_ajax_ngxcp_cache_test', 'ngxcp_ajax_cache_test' );

/**
 * Render the settings page.
 */
function ngxcp_settings_render() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    $o             = ngxcp_get_options();
    $cron_disabled = ngxcp_wp_cron_disabled();
    $last_run      = (int) get_option( 'ngxcp_cron_last_run', 0 );
    // The worker running within the last 3 minutes means a real system cron is
    // firing, so the setup instructions become a confirmation instead.
    $cron_ok       = $last_run && ( time() - $last_run <= 180 );
    $cron_cmds     = ngxcp_cron_commands();
    ?>
    <div class="wrap ngxcp-settings">
        <h1><?php esc_html_e( 'Reqad Cache Purger for Nginx', 'reqad-cache-purger' ); ?></h1>
        <?php ngxcp_render_conflict_notice(); ?>
	<div class="ngxcp-notice notice" style="padding:10px 20px;background:#FFF;border:0;margin-bottom:5px;">
        <img src="<?php echo esc_url( NGXCP_URL . 'images/reqad-logo.svg' ); ?>" alt="Reqad" width="80" height="30" style="float:right;width:80px;height:30px;margin:8px 0 8px 40px;" />
        <p style="font-size:16px;"><strong><?php esc_html_e( 'Requirements:', 'reqad-cache-purger' ); ?></strong> <?php
        printf(
            /* translators: 1: link to the setup guide on GitHub, 2: link to reqad.com */
            esc_html__( 'this plugin does not cache anything itself - it needs nginx with FastCGI caching and the ngx_cache_purge module compiled in (%1$s). It is the cache companion for %2$s, the open-source hosting control panel, which ships nginx already built with that module, so there is nothing to compile. It works exactly the same on any server that has nginx and the module.', 'reqad-cache-purger' ),
            '<a href="https://github.com/wbdv/reqad-cache-purger#readme" target="_blank" rel="noopener noreferrer">' . esc_html__( 'setup guide', 'reqad-cache-purger' ) . '</a>',
            '<a href="https://reqad.com" target="_blank" rel="noopener noreferrer">Reqad</a>'
        );
        ?></p>
	</div>
	
	<br/>

	<div class="ngxcp-box">
        <form method="post" action="options.php">
            <?php settings_fields( 'ngxcp_settings_group' ); ?>

            <h2><?php esc_html_e( 'Caching and purging', 'reqad-cache-purger' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'New or removed content', 'reqad-cache-purger' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[purge_all_on_publish]" value="1" <?php checked( $o['purge_all_on_publish'] ); ?> />
                            <?php esc_html_e( 'Purge the whole cache when a post, page, project or product is published, unpublished, trashed, moved to other categories or tags, or given another date.', 'reqad-cache-purger' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Keeps lists of posts and products up to date on every page - uncheck it only if you publish many times a day.', 'reqad-cache-purger' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="ngxcp_cache_exclude"><?php esc_html_e( 'Never cache', 'reqad-cache-purger' ); ?></label></th>
                    <td>
                        <p class="description"><?php esc_html_e( 'Pages that change for every visit (a form with a counter, live prices). Every visit to them is built by WordPress, so keep the list short.', 'reqad-cache-purger' ); ?></p>
                        <p><textarea id="ngxcp_cache_exclude" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[cache_exclude]" rows="3" class="large-text code" placeholder="<?php esc_attr_e( 'One per line, the address or its path: /contact/ or, with everything under it, /events/*', 'reqad-cache-purger' ); ?>"><?php echo esc_textarea( $o['cache_exclude'] ); ?></textarea></p>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e( 'Page optimization', 'reqad-cache-purger' ); ?></h2>
            <p class="description"><?php esc_html_e( 'Applies to visitors only: logged-in users see pages unchanged, so check in a private window. Saving a change here purges the cache.', 'reqad-cache-purger' ); ?></p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Delay JavaScript', 'reqad-cache-purger' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" id="ngxcp-opt-delay-js" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_delay_js]" value="1" <?php checked( $o['opt_delay_js'] ); ?> />
                            <?php esc_html_e( 'Run scripts only after the visitor scrolls, taps or moves the mouse.', 'reqad-cache-purger' ); ?>
                        </label>
                        <p class="ngxcp-warn"><?php esc_html_e( 'Use with caution and test your site: sliders and animations on the first screen often stay still until the visitor moves.', 'reqad-cache-purger' ); ?></p>
                        <p class="description"><?php esc_html_e( 'The biggest speed gain. If something on the first screen (a slider, an animation, a menu) waits for the mouse, add its script below.', 'reqad-cache-purger' ); ?></p>
                        <dialog id="ngxcp-delay-warning" class="ngxcp-dialog" aria-labelledby="ngxcp-delay-warning-title">
                            <h2 id="ngxcp-delay-warning-title"><?php esc_html_e( 'Delay JavaScript: test your site', 'reqad-cache-purger' ); ?></h2>
                            <p><?php esc_html_e( 'Sliders, animations, menus and other things on the first screen may stay still until the visitor scrolls, taps or moves the mouse.', 'reqad-cache-purger' ); ?></p>
                            <p><?php esc_html_e( 'After saving, open your main pages in a private window. If something does not work, add its script to "Do not delay" or turn this off.', 'reqad-cache-purger' ); ?></p>
                            <p class="ngxcp-dialog-buttons">
                                <button type="button" class="button" id="ngxcp-delay-warning-cancel"><?php esc_html_e( 'Cancel', 'reqad-cache-purger' ); ?></button>
                                <button type="button" class="button button-primary" id="ngxcp-delay-warning-ok"><?php esc_html_e( 'Turn on, I will test', 'reqad-cache-purger' ); ?></button>
                            </p>
                        </dialog>
                        <p><textarea name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_delay_js_exclude]" rows="3" class="large-text code" placeholder="<?php esc_attr_e( 'Do not delay: one per line, part of the file name or code, e.g. revslider', 'reqad-cache-purger' ); ?>"><?php echo esc_textarea( $o['opt_delay_js_exclude'] ); ?></textarea></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Defer JavaScript', 'reqad-cache-purger' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_defer_js]" value="1" <?php checked( $o['opt_defer_js'] ); ?> />
                            <?php esc_html_e( 'Load scripts without holding up the page.', 'reqad-cache-purger' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'With Delay on, this applies to the scripts kept out of the delay.', 'reqad-cache-purger' ); ?></p>
                        <p><textarea name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_defer_js_exclude]" rows="3" class="large-text code" placeholder="<?php esc_attr_e( 'Do not defer: one per line, part of the file name or code', 'reqad-cache-purger' ); ?>"><?php echo esc_textarea( $o['opt_defer_js_exclude'] ); ?></textarea></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Minify', 'reqad-cache-purger' ); ?></th>
                    <td class="ngxcp-checklist">
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_minify_css]" value="1" <?php checked( $o['opt_minify_css'] ); ?> />
                            <?php esc_html_e( 'CSS files', 'reqad-cache-purger' ); ?>
                        </label>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_minify_js]" value="1" <?php checked( $o['opt_minify_js'] ); ?> />
                            <?php esc_html_e( 'JavaScript files', 'reqad-cache-purger' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Pages load smaller copies of the site\'s CSS and JavaScript files, made once and kept in wp-content/cache/ngxcp/min. Files that are minified already stay as they are.', 'reqad-cache-purger' ); ?></p>
                        <p><textarea name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_minify_exclude]" rows="3" class="large-text code" placeholder="<?php esc_attr_e( 'Do not minify: one per line, part of the file name', 'reqad-cache-purger' ); ?>"><?php echo esc_textarea( $o['opt_minify_exclude'] ); ?></textarea></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Unused CSS', 'reqad-cache-purger' ); ?></th>
                    <td class="ngxcp-checklist">
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_ucss]" value="1" <?php checked( $o['opt_ucss'] ); ?> />
                            <?php esc_html_e( 'Put only the CSS each page uses in the page.', 'reqad-cache-purger' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'The page shows without waiting for CSS files. Then load the full files:', 'reqad-cache-purger' ); ?></p>
                        <?php
                        $ngxcp_full = array(
                            'load'        => __( 'after the page has loaded (safest)', 'reqad-cache-purger' ),
                            'interaction' => __( 'when the visitor scrolls, taps or moves the mouse', 'reqad-cache-purger' ),
                            'never'       => __( 'never (fastest: check menus, popups and the cart first)', 'reqad-cache-purger' ),
                        );
                        foreach ( $ngxcp_full as $ngxcp_value => $ngxcp_label ) :
                            ?>
                            <label>
                                <input type="radio" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_ucss_full]" value="<?php echo esc_attr( $ngxcp_value ); ?>" <?php checked( $o['opt_ucss_full'], $ngxcp_value ); ?> />
                                <?php echo esc_html( $ngxcp_label ); ?>
                            </label>
                        <?php endforeach; ?>
                        <p><textarea name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_ucss_keep]" rows="3" class="large-text code" placeholder="<?php esc_attr_e( 'Always keep: one per line, a class or the start of one (menu-open, slick-), or a CSS file name', 'reqad-cache-purger' ); ?>"><?php echo esc_textarea( $o['opt_ucss_keep'] ); ?></textarea></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Lazy load', 'reqad-cache-purger' ); ?></th>
                    <td class="ngxcp-checklist">
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_lazy_img]" value="1" <?php checked( $o['opt_lazy_img'] ); ?> />
                            <?php esc_html_e( 'Images: load them when the visitor scrolls near them.', 'reqad-cache-purger' ); ?>
                        </label>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_lazy_iframe]" value="1" <?php checked( $o['opt_lazy_iframe'] ); ?> />
                            <?php esc_html_e( 'Iframes: videos, maps and other embeds, the same way.', 'reqad-cache-purger' ); ?>
                        </label>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_lazy_youtube]" value="1" <?php checked( $o['opt_lazy_youtube'] ); ?> />
                            <?php esc_html_e( 'YouTube: show the video\'s image and load the player when it is clicked.', 'reqad-cache-purger' ); ?>
                        </label>
                        <p>
                            <label for="ngxcp_lazy_skip" style="display:inline;margin:0">
                                <?php esc_html_e( 'Load the first', 'reqad-cache-purger' ); ?>
                            </label>
                            <input type="number" min="0" max="20" id="ngxcp_lazy_skip" class="ngxcp-inline-number" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_lazy_skip]" value="<?php echo esc_attr( $o['opt_lazy_skip'] ); ?>" />
                            <?php esc_html_e( 'images of each page at once (the logo and the main image).', 'reqad-cache-purger' ); ?>
                        </p>
                        <p class="description"><?php esc_html_e( 'The browser does the loading, no script is added. If an image in a slider or gallery shows late or with the wrong height, add it below.', 'reqad-cache-purger' ); ?></p>
                        <p><textarea name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_lazy_exclude]" rows="3" class="large-text code" placeholder="<?php esc_attr_e( 'Do not lazy load: one per line, part of the image or iframe tag, e.g. logo or a class name', 'reqad-cache-purger' ); ?>"><?php echo esc_textarea( $o['opt_lazy_exclude'] ); ?></textarea></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Google Fonts', 'reqad-cache-purger' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_local_fonts]" value="1" <?php checked( $o['opt_local_fonts'] ); ?> />
                            <?php esc_html_e( 'Serve Google Fonts from this site.', 'reqad-cache-purger' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Faster, and visitors\' browsers no longer contact Google. The fonts are downloaded in the background; pages switch to them a minute later.', 'reqad-cache-purger' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Remove', 'reqad-cache-purger' ); ?></th>
                    <td class="ngxcp-checklist">
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_no_emojis]" value="1" <?php checked( $o['opt_no_emojis'] ); ?> />
                            <?php esc_html_e( 'Emoji script (browsers show emoji themselves)', 'reqad-cache-purger' ); ?>
                        </label>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_no_embeds]" value="1" <?php checked( $o['opt_no_embeds'] ); ?> />
                            <?php esc_html_e( 'Embed script (YouTube and other embeds keep working)', 'reqad-cache-purger' ); ?>
                        </label>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_no_dashicons]" value="1" <?php checked( $o['opt_no_dashicons'] ); ?> />
                            <?php esc_html_e( 'Dashicons for visitors (only if the theme does not use them)', 'reqad-cache-purger' ); ?>
                        </label>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[opt_no_jquery_migrate]" value="1" <?php checked( $o['opt_no_jquery_migrate'] ); ?> />
                            <?php esc_html_e( 'jQuery Migrate (only with up-to-date themes and plugins)', 'reqad-cache-purger' ); ?>
                        </label>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e( 'Cache warming', 'reqad-cache-purger' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Enable warmer', 'reqad-cache-purger' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[warmer_enabled]" value="1" <?php checked( $o['warmer_enabled'] ); ?> />
                            <?php esc_html_e( 'Re-fetch purged URLs in the background so visitors keep hitting cached pages.', 'reqad-cache-purger' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Requires a working cron (see below). Warming adds background load, so it is off by default.', 'reqad-cache-purger' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'After a full purge', 'reqad-cache-purger' ); ?></th>
                    <td class="ngxcp-checklist">
                        <label>
                            <input type="radio" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[warm_mode]" value="recent" <?php checked( 'all' !== $o['warm_mode'] ); ?> />
                            <?php esc_html_e( 'Warm the home page and the newest posts:', 'reqad-cache-purger' ); ?>
                            <input type="number" min="1" max="200" id="ngxcp_warm_max" class="ngxcp-inline-number" aria-label="<?php esc_attr_e( 'Number of URLs', 'reqad-cache-purger' ); ?>" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[warm_max_urls]" value="<?php echo esc_attr( $o['warm_max_urls'] ); ?>" />
                            <?php esc_html_e( 'URLs', 'reqad-cache-purger' ); ?>
                        </label>
                        <label>
                            <input type="radio" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[warm_mode]" value="all" <?php checked( 'all', $o['warm_mode'] ); ?> />
                            <?php esc_html_e( 'Warm the whole site: every page, post, product and category (preload).', 'reqad-cache-purger' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'The home page and the newest posts are warmed first either way.', 'reqad-cache-purger' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="ngxcp_warm_rate"><?php esc_html_e( 'Pages per minute', 'reqad-cache-purger' ); ?></label></th>
                    <td>
                        <input type="number" min="1" max="60" id="ngxcp_warm_rate" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[warm_per_minute]" value="<?php echo esc_attr( $o['warm_per_minute'] ); ?>" class="small-text" />
                        <p class="description"><?php esc_html_e( 'How fast the queue is warmed. Each page warmed is built by PHP like a visit: raise it only if the server has room.', 'reqad-cache-purger' ); ?></p>
                    </td>
                </tr>
                <?php if ( $o['warmer_enabled'] ) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Queue', 'reqad-cache-purger' ); ?></th>
                    <td>
                        <?php $queued = ngxcp_warm_queue_count(); ?>
                        <p id="ngxcp-warm-queue" class="ngxcp-warm-queue" data-queued="<?php echo esc_attr( $queued ); ?>">
                            <?php if ( $queued > 0 ) : ?>
                                <span class="spinner is-active"></span>
                            <?php endif; ?>
                            <span class="ngxcp-warm-queue-text"><?php echo esc_html( ngxcp_warm_queue_message( $queued ) ); ?></span>
                        </p>
                        <p class="ngxcp-warm-all-row" <?php echo $queued > 0 ? 'hidden' : ''; ?>>
                            <button type="button" class="button" id="ngxcp-warm-all"><?php esc_html_e( 'Warm the whole site now', 'reqad-cache-purger' ); ?></button>
                            <span id="ngxcp-warm-all-result"></span>
                        </p>
                        <p class="description"><?php esc_html_e( 'Warmed at the speed set above, on each cron run. This count updates by itself.', 'reqad-cache-purger' ); ?></p>
                    </td>
                </tr>
                <?php endif; ?>
            </table>

            <h2><?php esc_html_e( 'Purge endpoint', 'reqad-cache-purger' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="ngxcp_endpoint"><?php esc_html_e( 'Endpoint override', 'reqad-cache-purger' ); ?></label></th>
                    <td>
                        <input type="text" id="ngxcp_endpoint" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[purge_endpoint]" value="<?php echo esc_attr( $o['purge_endpoint'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( home_url( '' ) ); ?>" />
                        <p class="description"><?php esc_html_e( 'Leave blank to use the site address. Behind Cloudflare (orange-cloud) or a proxy, set http://127.0.0.1 so purges reach nginx directly.', 'reqad-cache-purger' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Verify SSL', 'reqad-cache-purger' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( NGXCP_OPTION ); ?>[purge_sslverify]" value="1" <?php checked( $o['purge_sslverify'] ); ?> />
                            <?php esc_html_e( 'Verify the TLS certificate on purge/warm requests.', 'reqad-cache-purger' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Turn off only when using an http://127.0.0.1 endpoint or a hostname the certificate does not cover.', 'reqad-cache-purger' ); ?></p>
                    </td>
                </tr>
            </table>

            <?php submit_button(); ?>
        </form>
	</div>

        <hr />

	<div class="ngxcp-box">
        <h2><?php esc_html_e( 'WP-Cron', 'reqad-cache-purger' ); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e( 'Status', 'reqad-cache-purger' ); ?></th>
                <td>
                    <?php if ( $cron_disabled ) : ?>
                        <p class="ngxcp-ok">
                            &#10003; <?php esc_html_e( 'DISABLE_WP_CRON is set - WordPress relies on your system cron.', 'reqad-cache-purger' ); ?>
                        </p>
                    <?php else : ?>
                        <p><?php esc_html_e( 'WP-Cron runs on page visits. On a quiet site that means warming lags. For reliable warming, set DISABLE_WP_CRON and add a real cron job.', 'reqad-cache-purger' ); ?></p>
                        <?php if ( ngxcp_can_edit_wp_config() ) : ?>
                        <p>
                            <button type="button" class="button" id="ngxcp-cron-setup"><?php esc_html_e( 'Set DISABLE_WP_CRON in wp-config.php', 'reqad-cache-purger' ); ?></button>
                            <span id="ngxcp-cron-setup-result"></span>
                        </p>
                        <?php else : ?>
                        <p class="description"><?php esc_html_e( 'Only a network admin can change wp-config.php. The line to add:', 'reqad-cache-purger' ); ?></p>
                        <p><code>define( 'DISABLE_WP_CRON', true );</code></p>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ( $cron_ok ) : ?>
                        <p class="ngxcp-ok">
                            &#10003;
                            <?php
                            echo esc_html(
                                sprintf(
                                    /* translators: %s: human-readable time difference, e.g. "40 secs" */
                                    __( 'System cron is running - the worker last ran %s ago.', 'reqad-cache-purger' ),
                                    human_time_diff( $last_run )
                                )
                            );
                            ?>
                        </p>
                    <?php else : ?>
                        <p class="description">
                            <?php
                            if ( $cron_disabled ) {
                                esc_html_e( 'Add this to your server crontab (every minute):', 'reqad-cache-purger' );
                            } else {
                                esc_html_e( 'Then add this to your server crontab (every minute):', 'reqad-cache-purger' );
                            }
                            ?>
                        </p>
                        <p><code>* * * * * <?php echo esc_html( $cron_cmds['wp'] ); ?></code></p>
                        <p class="description"><?php esc_html_e( 'Or, without WP-CLI:', 'reqad-cache-purger' ); ?></p>
                        <p><code>* * * * * <?php echo esc_html( $cron_cmds['curl'] ); ?></code></p>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Last worker run', 'reqad-cache-purger' ); ?></th>
                <td>
                    <?php if ( $last_run ) : ?>
                        <p><?php echo esc_html( sprintf( /* translators: %s: human time diff */ __( '%s ago', 'reqad-cache-purger' ), human_time_diff( $last_run ) ) ); ?>
                        <?php if ( time() - $last_run > 300 ) : ?>
                            <span style="color:#d63638;">&#9888; <?php esc_html_e( 'more than 5 minutes ago - cron may not be firing', 'reqad-cache-purger' ); ?></span>
                        <?php endif; ?>
                        </p>
                    <?php else : ?>
                        <p><?php esc_html_e( 'The worker has not run yet.', 'reqad-cache-purger' ); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
	</div>

        <?php if ( ngxcp_polylang_active() ) : ?>
        <hr />

	<div class="ngxcp-box">
        <h2><?php esc_html_e( 'Polylang', 'reqad-cache-purger' ); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e( 'Language cookie', 'reqad-cache-purger' ); ?></th>
                <td>
                    <?php if ( ngxcp_pll_cookie_disabled() ) : ?>
                        <p class="ngxcp-ok">
                            &#10003; <?php esc_html_e( 'PLL_COOKIE is set to false - Polylang does not set its cookie, so pages can be cached.', 'reqad-cache-purger' ); ?>
                        </p>
                    <?php else : ?>
                        <div id="ngxcp-pll-cookie-panel">
                        <p><?php esc_html_e( 'Polylang\'s pll_language cookie stops nginx from caching the first page of every visit.', 'reqad-cache-purger' ); ?></p>
                        <?php if ( ngxcp_can_edit_wp_config() ) : ?>
                        <p style="margin:16px 0;">
                            <button type="button" class="button" id="ngxcp-pll-cookie"><?php esc_html_e( 'Turn off the Polylang cookie in wp-config.php', 'reqad-cache-purger' ); ?></button>
                            <span id="ngxcp-pll-cookie-result" style="margin-left:8px;"></span>
                        </p>
                        <?php endif; ?>
                        <p class="description"><?php esc_html_e( 'The language then comes from the URL only. Keep the cookie if a page with no language in its URL has to remember the visitor\'s choice.', 'reqad-cache-purger' ); ?></p>
                        <p class="description" style="margin-top:12px;">
                            <?php
                            if ( ngxcp_can_edit_wp_config() ) {
                                esc_html_e( 'Or add this line to wp-config.php by hand:', 'reqad-cache-purger' );
                            } else {
                                esc_html_e( 'Only a network admin can change wp-config.php. The line to add:', 'reqad-cache-purger' );
                            }
                            ?>
                        </p>
                        <p><code>define( 'PLL_COOKIE', false );</code></p>
                        </div>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
	</div>
        <?php endif; ?>

        <hr />

	<div class="ngxcp-box">
        <h2><?php esc_html_e( 'Cache self-test', 'reqad-cache-purger' ); ?></h2>
        <p><?php esc_html_e( 'Fetches the home page twice and reads the cache status header to confirm caching is active.', 'reqad-cache-purger' ); ?></p>
        <div class="ngxcp-test-row">
            <div class="ngxcp-test-button">
                <button type="button" class="button button-secondary" id="ngxcp-cache-test"><?php esc_html_e( 'Run cache test', 'reqad-cache-purger' ); ?></button>
            </div>
            <div id="ngxcp-cache-test-result"></div>
        </div>
	</div>

        <hr />

        <?php ngxcp_db_render(); ?>
    </div>
    <?php
}
