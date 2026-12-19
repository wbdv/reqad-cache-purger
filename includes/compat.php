<?php
/**
 * Interoperability with other caching layers and with core Site Health.
 *
 * Two unrelated jobs live here because both are about how this plugin is seen
 * from the outside:
 *
 * 1. Detecting other full-page caches. nginx caches what PHP returns, so a
 *    second plugin that also stores rendered HTML means two caches with two
 *    lifetimes and two purge mechanisms - neither of which knows about the
 *    other. Stale pages follow. We warn; we never deactivate anything.
 * 2. Telling Site Health that the page cache it cannot see is in fact there.
 *
 * @package Nginx_Cache_Purger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Response headers that carry an nginx cache status, most specific first.
 *
 * The README asks for X-FastCGI-Cache, but plenty of vhosts in the wild use the
 * more generic names, so read all three before concluding the cache is absent.
 *
 * @return string[] Lower-case header names.
 */
function ngxcp_cache_status_headers() {
    return (array) apply_filters(
        'ngxcp_cache_status_headers',
        array( 'x-fastcgi-cache', 'x-cache-status', 'x-proxy-cache' )
    );
}

/**
 * Pull the cache status out of a response, whichever header carries it.
 *
 * @param array|WP_Error $response Response from wp_remote_get().
 * @return string Status such as HIT, MISS, BYPASS; '' when no header was sent.
 */
function ngxcp_read_cache_status( $response ) {
    foreach ( ngxcp_cache_status_headers() as $header ) {
        $value = wp_remote_retrieve_header( $response, $header );
        if ( is_array( $value ) ) {
            $value = reset( $value );
        }
        $value = trim( (string) $value );
        if ( '' !== $value ) {
            return $value;
        }
    }
    return '';
}

/**
 * Status headers sent by page-cache plugins, keyed by lower-case header name.
 *
 * These are NOT nginx cache statuses - the page came out of a PHP-level cache.
 * The self-test reads them only so it can say which cache actually answered,
 * instead of reporting "no cache" on a site that is plainly caching.
 *
 * @return array<string, string> Header name => plugin name.
 */
function ngxcp_plugin_cache_headers() {
    return (array) apply_filters(
        'ngxcp_plugin_cache_headers',
        array(
            'wpo-cache-status'  => 'WP-Optimize',
            'x-litespeed-cache' => 'LiteSpeed Cache',
            'x-cache-enabler'   => 'Cache Enabler',
        )
    );
}

/**
 * Find a page-cache plugin's status header in a response.
 *
 * @param array|WP_Error $response Response from wp_remote_get().
 * @return array{plugin: string, header: string, value: string}|null
 */
function ngxcp_read_plugin_cache_status( $response ) {
    foreach ( ngxcp_plugin_cache_headers() as $header => $plugin ) {
        $value = wp_remote_retrieve_header( $response, $header );
        if ( is_array( $value ) ) {
            $value = reset( $value );
        }
        $value = trim( (string) $value );
        if ( '' !== $value ) {
            return array( 'plugin' => $plugin, 'header' => $header, 'value' => $value );
        }
    }
    return null;
}

/**
 * Cookie names (or name prefixes, ending in *) set by well-known plugins, so the
 * self-test can say who sets a cookie that stops nginx from caching a page.
 *
 * @return array<string, string> Cookie name or prefix* => plugin name.
 */
function ngxcp_cookie_owners() {
    return (array) apply_filters(
        'ngxcp_cookie_owners',
        array(
            'apbct_*'                 => 'CleanTalk Anti-Spam',
            'ct_*'                    => 'CleanTalk Anti-Spam',
            'PHPSESSID'               => 'a plugin that starts a PHP session',
            'wp_woocommerce_session_*' => 'WooCommerce',
            'woocommerce_*'           => 'WooCommerce',
            'yith_wcwl_session_*'     => 'YITH WooCommerce Wishlist',
            'mailchimp_*'             => 'Mailchimp for WooCommerce',
            'pll_language'            => 'Polylang',
            'wp-wpml_current_language' => 'WPML',
            '_icl_*'                  => 'WPML',
            'wordfence_verifiedHuman' => 'Wordfence',
            'wfwaf-authcookie-*'      => 'Wordfence',
            'cookielawinfo-*'         => 'CookieYes (GDPR Cookie Consent)',
            'cookieyes-*'             => 'CookieYes',
            'tk_ai'                   => 'Jetpack',
        )
    );
}

/**
 * The plugin that sets a cookie, or '' when it is not a known one.
 *
 * @param string $name Cookie name.
 * @return string
 */
function ngxcp_cookie_owner( $name ) {
    foreach ( ngxcp_cookie_owners() as $pattern => $plugin ) {
        if ( '*' === substr( $pattern, -1 )
            ? 0 === strpos( $name, substr( $pattern, 0, -1 ) )
            : $name === $pattern ) {
            return $plugin;
        }
    }
    return '';
}

/**
 * Names of the cookies a response sets. nginx never caches a response that
 * sets a cookie (it would hand that cookie to every visitor), so a page that
 * sets one for anonymous visitors is a MISS every time.
 *
 * @param array|WP_Error $response Response from wp_remote_get().
 * @return string[]
 */
function ngxcp_read_set_cookies( $response ) {
    $names = array();
    foreach ( (array) wp_remote_retrieve_cookies( $response ) as $cookie ) {
        if ( is_object( $cookie ) && isset( $cookie->name ) && '' !== (string) $cookie->name ) {
            $names[] = (string) $cookie->name;
        }
    }
    return array_values( array_unique( $names ) );
}

/**
 * Whether a response says it differs by cookie (Vary: Cookie). nginx keeps a
 * separate cached copy for every different Cookie header, so visitors who
 * carry analytics or consent cookies almost never get a HIT.
 *
 * @param array|WP_Error $response Response from wp_remote_get().
 * @return bool
 */
function ngxcp_varies_on_cookie( $response ) {
    foreach ( (array) wp_remote_retrieve_header( $response, 'vary' ) as $value ) {
        foreach ( explode( ',', (string) $value ) as $field ) {
            $field = strtolower( trim( $field ) );
            if ( 'cookie' === $field || '*' === $field ) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Cookie names with their plugin when known, for a message:
 * "apbct_page_hits (CleanTalk Anti-Spam), foo".
 *
 * @param string[] $names Cookie names.
 * @return string
 */
function ngxcp_describe_cookies( array $names ) {
    $out = array();
    foreach ( array_slice( $names, 0, 6 ) as $name ) {
        $owner = ngxcp_cookie_owner( $name );
        $out[] = '' !== $owner ? $name . ' (' . $owner . ')' : $name;
    }
    if ( count( $names ) > 6 ) {
        $out[] = '...';
    }
    return implode( ', ', $out );
}

/**
 * Teach Site Health to recognise our cache headers.
 *
 * Core's page-cache test makes three anonymous requests to the home page and
 * looks for a known caching header. It already knows x-cache-status and
 * x-proxy-cache but not x-fastcgi-cache, so a correctly configured site was
 * reported as having no page cache at all. Registering the header fixes both
 * complaints at once: once any header is found, core also stops saying "a page
 * cache plugin was not detected", because that line is suppressed whenever an
 * external caching layer is visible.
 *
 * @param array $headers Header name => validation callback (or null).
 * @return array
 */
function ngxcp_site_status_cache_headers( $headers ) {
    // Same matcher core uses for x-cache-status: the value must contain HIT.
    $is_hit = static function ( $value ) {
        return 1 === preg_match( '/(^| |,)HIT(,| |$)/i', (string) $value );
    };

    foreach ( ngxcp_cache_status_headers() as $header ) {
        if ( ! isset( $headers[ $header ] ) ) {
            $headers[ $header ] = $is_hit;
        }
    }

    return $headers;
}
add_filter( 'site_status_page_cache_supported_cache_headers', 'ngxcp_site_status_cache_headers' );

/**
 * Plugins that cache rendered pages themselves, keyed by directory slug.
 *
 * Object caches (Redis Object Cache, Docket Cache), asset optimisers and CDN
 * plugins are deliberately absent: they do not store HTML, so they coexist
 * fine. Only whole-page caches and rival nginx purgers belong here.
 *
 * 'dropin' is a string found only in that plugin's advanced-cache.php, so a
 * drop-in it owns is not reported a second time as an unidentified cache.
 * Whether the page cache is switched on: ngxcp_plugin_page_cache_on().
 *
 * @return array<string, array{name: string, type: string, dropin?: string}>
 */
function ngxcp_known_cache_plugins() {
    return array(
        // Full-page caches - these store rendered HTML of their own.
        'wp-rocket'               => array( 'name' => 'WP Rocket',              'type' => 'page-cache' ),
        'w3-total-cache'          => array( 'name' => 'W3 Total Cache',         'type' => 'page-cache', 'dropin' => 'W3 Total Cache advanced cache module' ),
        'wp-super-cache'          => array( 'name' => 'WP Super Cache',         'type' => 'page-cache' ),
        'litespeed-cache'         => array( 'name' => 'LiteSpeed Cache',        'type' => 'page-cache' ),
        'wp-fastest-cache'        => array( 'name' => 'WP Fastest Cache',       'type' => 'page-cache' ),
        'cache-enabler'           => array( 'name' => 'Cache Enabler',          'type' => 'page-cache' ),
        'comet-cache'             => array( 'name' => 'Comet Cache',            'type' => 'page-cache' ),
        'comet-cache-pro'         => array( 'name' => 'Comet Cache Pro',        'type' => 'page-cache' ),
        'hummingbird-performance' => array( 'name' => 'Hummingbird',            'type' => 'page-cache', 'dropin' => 'WPHB_ADVANCED_CACHE' ),
        'breeze'                  => array( 'name' => 'Breeze',                 'type' => 'page-cache', 'dropin' => 'BREEZE_ADVANCED_CACHE' ),
        'swift-performance'       => array( 'name' => 'Swift Performance',      'type' => 'page-cache' ),
        'swift-performance-lite'  => array( 'name' => 'Swift Performance Lite', 'type' => 'page-cache' ),
        'sg-cachepress'           => array( 'name' => 'SiteGround Optimizer',   'type' => 'page-cache' ),
        'wp-optimize'             => array( 'name' => 'WP-Optimize',            'type' => 'page-cache', 'dropin' => 'WPO_ADVANCED_CACHE' ),
        'powered-cache'           => array( 'name' => 'Powered Cache',          'type' => 'page-cache' ),
        'surge'                   => array( 'name' => 'Surge',                  'type' => 'page-cache' ),
        'cachify'                 => array( 'name' => 'Cachify',                'type' => 'page-cache' ),
        'simple-cache'            => array( 'name' => 'Simple Cache',           'type' => 'page-cache' ),

        // Rival purgers - harmless but redundant, and they can fight over rules.
        'nginx-helper'            => array( 'name' => 'Nginx Helper',           'type' => 'purger' ),
        'nginx-cache'             => array( 'name' => 'Nginx Cache',            'type' => 'purger' ),
        'varnish-http-purge'      => array( 'name' => 'Proxy Cache Purge',      'type' => 'purger' ),
    );
}

/**
 * Directory slugs of all active plugins, including network-activated ones.
 *
 * Matching on the directory rather than the main file avoids having to know
 * each plugin's entry-point filename, which is where such lists usually rot.
 *
 * @return string[]
 */
function ngxcp_active_plugin_slugs() {
    $active = (array) get_option( 'active_plugins', array() );

    if ( is_multisite() ) {
        $active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
    }

    $slugs = array();
    foreach ( $active as $file ) {
        $dir     = dirname( $file );
        $slugs[] = ( '.' === $dir ) ? basename( $file, '.php' ) : $dir;
    }

    return array_unique( $slugs );
}

/**
 * Is this plugin's own page cache switched on?
 *
 * Several "cache" plugins are optimisers as well (minify, defer, lazy load).
 * With their page cache off they sit fine next to nginx's cache, and their
 * other features can stay. Each check reads the plugin's own setting, as of
 * WP-Optimize 4.7, WP Fastest Cache 1.5, W3 Total Cache 2.11, LiteSpeed Cache
 * 7.9, Hummingbird 4.1 and Breeze 2.6. Plugins whose only job is the page
 * cache, and any check that cannot run, count as on.
 *
 * @param string $slug Plugin directory slug.
 * @return bool
 */
function ngxcp_plugin_page_cache_on( $slug ) {
    switch ( $slug ) {
        case 'wp-optimize':
            $config = is_multisite() ? get_site_option( 'wpo_cache_config', array() ) : get_option( 'wpo_cache_config', array() );
            return is_array( $config ) && ! empty( $config['enable_page_caching'] );

        case 'wp-fastest-cache':
            // A JSON string; the key is there only while "Cache System" is checked.
            $options = json_decode( (string) get_option( 'WpFastestCache', '' ), true );
            return is_array( $options ) && isset( $options['wpFastestCacheStatus'] );

        case 'w3-total-cache':
            if ( class_exists( '\W3TC\Dispatcher' ) ) {
                return (bool) \W3TC\Dispatcher::config()->get_boolean( 'pgcache.enabled' );
            }
            return true;

        case 'litespeed-cache':
            // Its page cache lives in the LiteSpeed web server (or QUIC.cloud):
            // LITESPEED_ON is defined only when the cache is checked and one
            // of those is in front. Behind plain nginx it caches nothing.
            return defined( 'LITESPEED_ON' ) && LITESPEED_ON;

        case 'hummingbird-performance':
            return (bool) apply_filters( 'wp_hummingbird_is_active_module_page_cache', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hummingbird's own filter, read only.

        case 'breeze':
            // Keeps its drop-in when the cache is off; "breeze-active" decides.
            if ( class_exists( 'Breeze_Options_Reader' ) ) {
                return ! empty( Breeze_Options_Reader::get_option_value( 'breeze-active' ) );
            }
            return true;

        case 'wp-rocket':
            // WP Rocket has no switch for it; its "Disable page caching"
            // helper plugin turns it off through this filter.
            return (bool) apply_filters( 'do_rocket_generate_caching_files', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Rocket's own filter, read only.
    }
    return true;
}

/**
 * Slug of the active known plugin that wrote advanced-cache.php, or ''.
 *
 * @param string[] $active Active plugin slugs.
 * @return string
 */
function ngxcp_dropin_owner( array $active ) {
    $dropin = (string) @file_get_contents( WP_CONTENT_DIR . '/advanced-cache.php' );
    foreach ( ngxcp_known_cache_plugins() as $slug => $plugin ) {
        if ( ! empty( $plugin['dropin'] ) && in_array( $slug, $active, true ) && false !== strpos( $dropin, $plugin['dropin'] ) ) {
            return $slug;
        }
    }
    return '';
}

/**
 * Find caching layers that overlap with this plugin.
 *
 * @return array<int, array{name: string, type: string}>
 */
function ngxcp_detect_cache_conflicts() {
    $known  = ngxcp_known_cache_plugins();
    $active = ngxcp_active_plugin_slugs();
    $found  = array();
    $matched_page_cache = false;

    foreach ( $active as $slug ) {
        if ( ! isset( $known[ $slug ] ) ) {
            continue;
        }
        if ( 'page-cache' === $known[ $slug ]['type'] ) {
            if ( ! ngxcp_plugin_page_cache_on( $slug ) ) {
                continue; // Listed by ngxcp_detect_idle_cache_plugins().
            }
            $matched_page_cache = true;
        }
        $found[] = $known[ $slug ];
    }

    /*
     * Catch page caches we do not have by name. This is exactly the test core's
     * Site Health uses: a drop-in plus the constant that makes WordPress load
     * it. Only report it when no known page cache already explains the drop-in,
     * otherwise every WP Rocket install gets warned about twice, and not when
     * it belongs to an active plugin whose page cache is off (Breeze keeps
     * its drop-in then).
     */
    if ( ! $matched_page_cache
        && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' )
        && defined( 'WP_CACHE' ) && WP_CACHE
        && '' === ngxcp_dropin_owner( $active )
    ) {
        $found[] = array(
            'name' => __( 'an unidentified page cache (advanced-cache.php drop-in)', 'reqad-cache-purger' ),
            'type' => 'page-cache',
        );
    }

    return (array) apply_filters( 'ngxcp_cache_conflicts', $found );
}

/**
 * Known cache plugins that are active with their page cache off.
 *
 * @return array<string, string> Slug => plugin name.
 */
function ngxcp_detect_idle_cache_plugins() {
    $known = ngxcp_known_cache_plugins();
    $idle  = array();
    foreach ( ngxcp_active_plugin_slugs() as $slug ) {
        if ( isset( $known[ $slug ] ) && 'page-cache' === $known[ $slug ]['type'] && ! ngxcp_plugin_page_cache_on( $slug ) ) {
            $idle[ $slug ] = $known[ $slug ]['name'];
        }
    }
    return $idle;
}

/**
 * Render the conflict warning. Called at the top of the settings page.
 */
function ngxcp_render_conflict_notice() {
    ngxcp_render_idle_cache_notice();

    $conflicts = ngxcp_detect_cache_conflicts();
    if ( empty( $conflicts ) ) {
        return;
    }

    $page_caches = array();
    $purgers     = array();
    foreach ( $conflicts as $c ) {
        if ( 'page-cache' === $c['type'] ) {
            $page_caches[] = $c['name'];
        } else {
            $purgers[] = $c['name'];
        }
    }

    if ( $page_caches ) {
        ?>
        <div class="notice notice-error is-dismissible" style="padding:4px 15px;font-size:14px;margin:16px 0;">
            <h4 style="font-size:16px;color:red;margin:0px"><?php esc_html_e( 'WARNING', 'reqad-cache-purger' ); ?></h4>
            <p style="font-size:14px;">
                <strong><?php esc_html_e( 'Another page cache is active.', 'reqad-cache-purger' ); ?></strong>
                <?php
                echo esc_html(
                    sprintf(
                        /* translators: %s: comma-separated plugin names */
                        _n(
                            '%s also caches rendered pages.',
                            '%s also cache rendered pages.',
                            count( $page_caches ),
                            'reqad-cache-purger'
                        ),
                        implode( ', ', $page_caches )
                    )
                );
                ?>
            </p>
            <p style="font-size:14px;max-width:70em;">
                <?php esc_html_e( 'nginx caches whatever PHP returns, so its copy is made from the other plugin\'s copy. You end up with two caches, two expiry times and two purge mechanisms that do not know about each other - when that plugin clears its cache, nginx keeps serving the old page, and visitors see stale content.', 'reqad-cache-purger' ); ?>
                <?php esc_html_e( 'Pick one layer. Either turn off page caching in the other plugin (its minification, database and CDN features are fine to keep), or disable the FastCGI cache in your vhost and let that plugin do the caching.', 'reqad-cache-purger' ); ?>
            </p>
        </div>
        <?php
    }

    if ( $purgers ) {
        ?>
        <div class="notice notice-info">
            <p>
                <?php
                echo esc_html(
                    sprintf(
                        /* translators: %s: comma-separated plugin names */
                        _n(
                            '%s also purges a server-side cache.',
                            '%s also purge a server-side cache.',
                            count( $purgers ),
                            'reqad-cache-purger'
                        ),
                        implode( ', ', $purgers )
                    )
                );
                ?>
                <?php esc_html_e( 'That is not harmful, but the two will issue overlapping purges. Running just one purger keeps the behaviour predictable.', 'reqad-cache-purger' ); ?>
            </p>
        </div>
        <?php
    }
}

/**
 * Say that a cache plugin with its page cache off is fine to keep, so its
 * owner does not deactivate it for nothing.
 */
function ngxcp_render_idle_cache_notice() {
    $idle = ngxcp_detect_idle_cache_plugins();
    if ( empty( $idle ) ) {
        return;
    }
    ?>
    <div class="notice notice-info">
        <p>
            <?php
            echo esc_html(
                sprintf(
                    /* translators: %s: comma-separated plugin names */
                    __( '%s: page cache is off, so there is no conflict. Its other features can stay on.', 'reqad-cache-purger' ),
                    implode( ', ', $idle )
                )
            );
            ?>
            <?php if ( isset( $idle['wp-fastest-cache'] ) ) : ?>
                <?php esc_html_e( 'WP Fastest Cache minifies and combines files only while its page cache is on, so those options do nothing now.', 'reqad-cache-purger' ); ?>
            <?php endif; ?>
        </p>
    </div>
    <?php
}
