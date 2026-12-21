<?php
/**
 * Page optimization: delay JavaScript, defer JavaScript, host Google Fonts
 * locally, and remove WordPress extras visitors do not need. Minify, unused
 * CSS and lazy load have their own files.
 *
 * Other page caches have to be off next to nginx's cache, and most of them
 * are where sites got these optimizations from. Everything here is off by
 * default and each part has its own switch.
 *
 * The HTML is rewritten in PHP when a page is built, before nginx stores it,
 * so the work is paid once per page per purge. Pages for logged-in users are
 * never cached and are left alone, so the admin bar and editors keep working.
 *
 * @package Nginx_Cache_Purger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Settings that change the HTML of every page, or which pages are cached:
 * a change purges everything.
 *
 * @return string[]
 */
function ngxcp_opt_keys() {
    return array(
        'opt_delay_js',
        'opt_delay_js_exclude',
        'opt_defer_js',
        'opt_defer_js_exclude',
        'opt_local_fonts',
        'opt_no_emojis',
        'opt_no_embeds',
        'opt_no_dashicons',
        'opt_no_jquery_migrate',
        'opt_minify_css',
        'opt_minify_js',
        'opt_minify_exclude',
        'opt_ucss',
        'opt_ucss_keep',
        'opt_ucss_full',
        'opt_lazy_img',
        'opt_lazy_iframe',
        'opt_lazy_youtube',
        'opt_lazy_skip',
        'opt_lazy_exclude',
        // Not the HTML, but which pages are cached: a change purges as well.
        'cache_exclude',
    );
}

/**
 * One line per entry, empty lines dropped.
 *
 * @param string $text
 * @return string[]
 */
function ngxcp_opt_lines( $text ) {
    return array_values( array_filter( array_map( 'trim', explode( "\n", (string) $text ) ), 'strlen' ) );
}

/**
 * Should this response be optimized?
 *
 * @return bool
 */
function ngxcp_opt_applies() {
    $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
    $skip   = is_admin()
        || ( defined( 'DOING_AJAX' ) && DOING_AJAX )
        || ( defined( 'DOING_CRON' ) && DOING_CRON )
        || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
        || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
        || ! in_array( $method, array( 'GET', 'HEAD' ), true )
        || is_user_logged_in()
        || is_feed() || is_robots() || is_embed() || is_preview() || is_customize_preview()
        || ( function_exists( 'amp_is_request' ) && amp_is_request() )
        // ?ngxcp_nooptimize=1 shows the page as WordPress made it, to compare.
        || isset( $_GET['ngxcp_nooptimize'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    /**
     * Filters whether this page is left as WordPress made it.
     *
     * @param bool $skip
     */
    return ! apply_filters( 'ngxcp_optimize_skip', $skip );
}

/*
 * ---------------------------------------------------------------------------
 * Cleanup: WordPress extras that visitors' pages rarely need.
 * ---------------------------------------------------------------------------
 */

/**
 * Hook the cleanup switches. Runs on every front-end request; each switch
 * only removes something WordPress would otherwise add.
 */
function ngxcp_opt_cleanup() {
    if ( is_admin() ) {
        return;
    }
    $o = ngxcp_get_options();

    if ( $o['opt_no_emojis'] ) {
        remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
        remove_action( 'wp_print_styles', 'print_emoji_styles' );
        remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
        remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
        remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
        remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
        add_filter( 'emoji_svg_url', '__return_false' );
    }

    if ( $o['opt_no_embeds'] ) {
        // Only this site's own embed support: embedding YouTube and other
        // sites in posts keeps working.
        remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
        remove_action( 'wp_head', 'wp_oembed_add_host_js' );
        add_action( 'wp_footer', 'ngxcp_opt_dequeue_embed', 1 );
    }

    if ( $o['opt_no_dashicons'] ) {
        add_action( 'wp_enqueue_scripts', 'ngxcp_opt_dequeue_dashicons', 100 );
    }

    if ( $o['opt_no_jquery_migrate'] ) {
        // WordPress usually registers its scripts before init, so change
        // the registered jQuery rather than hooking its registration.
        add_action( 'wp_enqueue_scripts', 'ngxcp_opt_drop_jquery_migrate', 1 );
    }
}
add_action( 'init', 'ngxcp_opt_cleanup' );

/**
 * Drop wp-embed.js.
 */
function ngxcp_opt_dequeue_embed() {
    wp_dequeue_script( 'wp-embed' );
}

/**
 * Drop the admin icon font for visitors (logged-in users need it for the
 * admin bar). Styles that list it as a dependency (ThickBox, for one) would
 * load it anyway, so it is taken out of their dependencies too.
 */
function ngxcp_opt_dequeue_dashicons() {
    if ( is_user_logged_in() ) {
        return;
    }
    wp_dequeue_style( 'dashicons' );
    foreach ( wp_styles()->registered as $style ) {
        if ( in_array( 'dashicons', (array) $style->deps, true ) ) {
            $style->deps = array_values( array_diff( $style->deps, array( 'dashicons' ) ) );
        }
    }
}

/**
 * Load jQuery without jQuery Migrate on the front end.
 */
function ngxcp_opt_drop_jquery_migrate() {
    $scripts = wp_scripts();
    if ( empty( $scripts->registered['jquery'] ) ) {
        return;
    }
    $scripts->registered['jquery']->deps = array_values( array_diff( (array) $scripts->registered['jquery']->deps, array( 'jquery-migrate' ) ) );
}

/*
 * ---------------------------------------------------------------------------
 * HTML rewriting: delay / defer JavaScript, local Google Fonts.
 * ---------------------------------------------------------------------------
 */

/**
 * Start the output buffer when any rewriting option is on.
 */
function ngxcp_opt_start_buffer() {
    $o = ngxcp_get_options();
    if ( ! $o['opt_delay_js'] && ! $o['opt_defer_js'] && ! $o['opt_local_fonts'] && ! $o['opt_minify_css'] && ! $o['opt_minify_js'] && ! $o['opt_ucss']
        && ! $o['opt_lazy_img'] && ! $o['opt_lazy_iframe'] && ! $o['opt_lazy_youtube'] ) {
        return;
    }
    if ( ! ngxcp_opt_applies() ) {
        return;
    }
    ob_start( 'ngxcp_opt_buffer' );
}
add_action( 'template_redirect', 'ngxcp_opt_start_buffer', 1 );

/**
 * Output buffer callback.
 *
 * @param string $html
 * @return string
 */
function ngxcp_opt_buffer( $html ) {
    if ( ! is_string( $html ) || false === stripos( $html, '<html' ) || false === stripos( $html, '</body>' ) ) {
        return $html;
    }
    foreach ( headers_list() as $header ) {
        if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'text/html' ) ) {
            return $html;
        }
    }
    return ngxcp_opt_process( $html, ngxcp_get_options() );
}

/**
 * Rewrite a page. Kept free of WordPress state so it can be tested alone.
 *
 * @param string $html
 * @param array  $o    Plugin options.
 * @return string
 */
function ngxcp_opt_process( $html, array $o ) {
    if ( $o['opt_local_fonts'] ) {
        $html = ngxcp_opt_local_fonts( $html );
    }
    if ( $o['opt_lazy_img'] || $o['opt_lazy_iframe'] || $o['opt_lazy_youtube'] ) {
        $html = ngxcp_opt_lazy_load( $html, $o );
    }
    // Before the scripts are rewritten: it reads their words as they are.
    if ( $o['opt_ucss'] ) {
        $html = ngxcp_opt_unused_css( $html, $o );
    }
    if ( $o['opt_delay_js'] || $o['opt_defer_js'] ) {
        $html = ngxcp_opt_scripts( $html, $o );
    }
    // After the scripts: their exclusions match the original file names.
    if ( $o['opt_minify_css'] || $o['opt_minify_js'] ) {
        $html = ngxcp_opt_minify_assets( $html, $o );
    }
    return $html;
}

/**
 * Attributes of a tag, names lower-cased.
 *
 * @param string $attrs The part of the tag after its name.
 * @return array<string, string|true>
 */
function ngxcp_opt_parse_attrs( $attrs ) {
    $out = array();
    if ( preg_match_all( '/([^\s=\/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/', $attrs, $m, PREG_SET_ORDER ) ) {
        foreach ( $m as $a ) {
            if ( isset( $a[4] ) && '' !== $a[4] ) {
                $value = $a[4];
            } elseif ( isset( $a[3] ) && '' !== $a[3] ) {
                $value = $a[3];
            } elseif ( isset( $a[2] ) ) {
                $value = $a[2];
            } else {
                $value = true;
            }
            $out[ strtolower( $a[1] ) ] = $value;
        }
    }
    return $out;
}

/**
 * Remove one attribute from a tag's attribute string.
 *
 * @param string $attrs
 * @param string $name
 * @return string
 */
function ngxcp_opt_strip_attr( $attrs, $name ) {
    return (string) preg_replace( '/\s' . preg_quote( $name, '/' ) . '(\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?(?=[\s>\/]|$)/i', '', $attrs );
}

/**
 * Does a tag (with its code) match one of the exclusion lines?
 *
 * @param string   $tag
 * @param string[] $patterns
 * @return bool
 */
function ngxcp_opt_excluded( $tag, array $patterns ) {
    foreach ( $patterns as $pattern ) {
        if ( false !== stripos( $tag, $pattern ) ) {
            return true;
        }
    }
    return false;
}

/**
 * Delay and / or defer the page's scripts.
 *
 * Delay: a script's type becomes "ngxcp/delay", which browsers neither
 * download nor run. A small loader puts them back, in page order, at the
 * visitor's first scroll, tap, click, key press or mouse move.
 *
 * Defer: external scripts get `defer`. Inline scripts after the first
 * deferred one become deferred data: URLs, so they still run after the code
 * they use (jQuery and its inline setup stay in order). Inline scripts before
 * it stay where they are.
 *
 * Scripts that are not JavaScript (JSON, templates), carry data-no-optimize,
 * or match an exclusion line are left alone. A script delayed is not also
 * deferred; scripts kept out of the delay are deferred when that is on.
 *
 * @param string $html
 * @param array  $o
 * @return string
 */
function ngxcp_opt_scripts( $html, array $o ) {
    $delay         = (bool) $o['opt_delay_js'];
    $defer         = (bool) $o['opt_defer_js'];
    $delay_exclude = array_merge( array( 'data-no-optimize', 'data-ngxcp-nodelay' ), ngxcp_opt_lines( $o['opt_delay_js_exclude'] ) );
    $defer_exclude = array_merge( array( 'data-no-optimize', 'data-ngxcp-nodefer' ), ngxcp_opt_lines( $o['opt_defer_js_exclude'] ) );

    /** Filters the delay exclusion lines (parts of a script tag or its code). */
    $delay_exclude = (array) apply_filters( 'ngxcp_delay_js_exclude', $delay_exclude );
    /** Filters the defer exclusion lines (parts of a script tag or its code). */
    $defer_exclude = (array) apply_filters( 'ngxcp_defer_js_exclude', $defer_exclude );

    $state = array( 'delayed' => 0, 'deferring' => false );

    $html = (string) preg_replace_callback(
        '#<script\b([^>]*)>(.*?)</script>#is',
        static function ( $m ) use ( $delay, $defer, $delay_exclude, $defer_exclude, &$state ) {
            $tag   = $m[0];
            $attrs = $m[1];
            $code  = $m[2];
            $a     = ngxcp_opt_parse_attrs( $attrs );
            $type  = isset( $a['type'] ) && true !== $a['type'] ? strtolower( trim( $a['type'] ) ) : '';

            if ( ! in_array( $type, array( '', 'text/javascript', 'application/javascript', 'module' ), true ) ) {
                return $tag;
            }

            $external = isset( $a['src'] ) && true !== $a['src'] && '' !== $a['src'];

            if ( $delay && ! ngxcp_opt_excluded( $tag, $delay_exclude ) ) {
                $new = ngxcp_opt_strip_attr( $attrs, 'type' ) . ' type="ngxcp/delay"';
                if ( 'module' === $type ) {
                    $new .= ' data-ngxcp-type="module"';
                }
                $state['delayed']++;
                return '<script' . $new . '>' . $code . '</script>';
            }

            if ( ! $defer || 'module' === $type || ngxcp_opt_excluded( $tag, $defer_exclude ) ) {
                return $tag;
            }

            if ( $external ) {
                if ( ! isset( $a['async'] ) && ! isset( $a['defer'] ) ) {
                    $state['deferring'] = true;
                    return '<script' . $attrs . ' defer>' . $code . '</script>';
                }
                return $tag;
            }

            if ( $state['deferring'] && '' !== trim( $code ) ) {
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a data: URL, not obfuscation.
                $src = 'data:text/javascript;base64,' . base64_encode( $code );
                return '<script' . ngxcp_opt_strip_attr( $attrs, 'type' ) . ' src="' . $src . '" defer></script>';
            }
            return $tag;
        },
        $html
    );

    if ( $state['delayed'] ) {
        $pos = strripos( $html, '</body>' );
        if ( false !== $pos ) {
            $html = substr( $html, 0, $pos ) . '<script id="ngxcp-delay-js">' . ngxcp_opt_delay_loader() . '</script>' . substr( $html, $pos );
        }
        $css = ngxcp_opt_delay_css();
        $pos = stripos( $html, '</head>' );
        if ( '' !== $css && false !== $pos ) {
            $html = substr( $html, 0, $pos ) . '<style id="ngxcp-delay-css">' . $css . '</style>' . substr( $html, $pos );
        }
    }

    return $html;
}

/**
 * CSS for content that stays hidden until its script runs: with the script
 * delayed it would wait for the visitor's first move. The WooCommerce
 * product gallery starts at opacity 0, Elementor's entrance-animation
 * elements start hidden.
 *
 * @return string
 */
function ngxcp_opt_delay_css() {
    /**
     * Filters the CSS added to pages whose scripts are delayed.
     *
     * @param string $css
     */
    return (string) apply_filters(
        'ngxcp_delay_js_css',
        '.woocommerce-product-gallery{opacity:1!important}.elementor-invisible{visibility:visible!important}'
    );
}

/**
 * The loader that runs delayed scripts at the first interaction.
 *
 * While they run, DOMContentLoaded and load listeners they add are kept and
 * called at the end: those events happened long before, and scripts written
 * to wait for them would otherwise never start.
 *
 * @return string
 */
function ngxcp_opt_delay_loader() {
    return <<<'JS'
(function(){var ev=['keydown','mousedown','mousemove','touchstart','scroll','wheel'],done=false,o={passive:true};
function go(){if(done)return;done=true;ev.forEach(function(e){window.removeEventListener(e,go,o);});run();}
ev.forEach(function(e){window.addEventListener(e,go,o);});
function fire(list,target,type){list.forEach(function(f){try{var e=new Event(type);if(typeof f==='function'){f.call(target,e);}else if(f&&f.handleEvent){f.handleEvent(e);}}catch(err){console.error(err);}});}
function run(){var q=[].slice.call(document.querySelectorAll('script[type="ngxcp/delay"]')),dcl=[],ld=[],dAdd=document.addEventListener,wAdd=window.addEventListener;
document.addEventListener=function(t,f,p){if(t==='DOMContentLoaded'){dcl.push(f);return;}return dAdd.call(document,t,f,p);};
window.addEventListener=function(t,f,p){if(t==='DOMContentLoaded'){dcl.push(f);return;}if(t==='load'){ld.push(f);return;}return wAdd.call(window,t,f,p);};
(function next(){var old=q.shift();if(!old){document.addEventListener=dAdd;window.addEventListener=wAdd;fire(dcl,document,'DOMContentLoaded');fire(ld,window,'load');return;}
var s=document.createElement('script');[].slice.call(old.attributes).forEach(function(a){if(a.name==='type')return;if(a.name==='data-ngxcp-type'){s.type=a.value;return;}s.setAttribute(a.name,a.value);});
if(old.src){var wait=!old.hasAttribute('async');if(wait){s.async=false;s.onload=s.onerror=next;}old.parentNode.replaceChild(s,old);if(!wait)next();}
else{s.text=old.text;old.parentNode.replaceChild(s,old);next();}})();}})();
JS;
}

/*
 * ---------------------------------------------------------------------------
 * Google Fonts on this site.
 * ---------------------------------------------------------------------------
 */

/**
 * Folder for the local font files (path and URL).
 *
 * @return array{dir: string, url: string}
 */
function ngxcp_fonts_location() {
    return array(
        'dir' => WP_CONTENT_DIR . '/cache/ngxcp/fonts',
        'url' => content_url( 'cache/ngxcp/fonts' ),
    );
}

/**
 * The Google Fonts stylesheet address a link points to, ready to fetch.
 *
 * @param string $href As written in the page.
 * @return string
 */
function ngxcp_fonts_normalize( $href ) {
    $href = html_entity_decode( trim( $href ), ENT_QUOTES );
    if ( 0 === strpos( $href, '//' ) ) {
        $href = 'https:' . $href;
    }
    return $href;
}

/**
 * Point Google Fonts stylesheets at the local copies. A stylesheet not
 * downloaded yet keeps its Google address on this page and is queued; once
 * it is fetched the cache is purged and the next build uses the copy.
 *
 * @param string $html
 * @return string
 */
function ngxcp_opt_local_fonts( $html ) {
    $loc     = ngxcp_fonts_location();
    $missing = array();
    $done    = 0;

    $html = (string) preg_replace_callback(
        '#<link\b[^>]*\bhref\s*=\s*(["\'])((?:https?:)?//fonts\.googleapis\.com/css2?\?[^"\']+)\1[^>]*>#i',
        static function ( $m ) use ( $loc, &$missing, &$done ) {
            $url  = ngxcp_fonts_normalize( $m[2] );
            $file = md5( $url ) . '.css';
            if ( ! file_exists( $loc['dir'] . '/' . $file ) ) {
                $missing[] = $url;
                return $m[0];
            }
            $done++;
            return str_replace( $m[2], esc_url( $loc['url'] . '/' . $file ), $m[0] );
        },
        $html
    );

    if ( $missing ) {
        ngxcp_fonts_queue( $missing );
    } elseif ( $done ) {
        // Every font is local: the connections to Google are not needed.
        $html = (string) preg_replace( '#<link\b[^>]*\brel\s*=\s*["\']?(?:preconnect|dns-prefetch)["\']?[^>]*fonts\.(?:googleapis|gstatic)\.com[^>]*>\s*#i', '', $html );
        $html = (string) preg_replace( '#<link\b[^>]*fonts\.(?:googleapis|gstatic)\.com[^>]*\brel\s*=\s*["\']?(?:preconnect|dns-prefetch)["\']?[^>]*>\s*#i', '', $html );
    }

    return $html;
}

/**
 * Queue Google Fonts stylesheets for download in the background.
 *
 * @param string[] $urls
 */
function ngxcp_fonts_queue( array $urls ) {
    $pending = (array) get_option( 'ngxcp_fonts_pending', array() );
    $failed  = (array) get_option( 'ngxcp_fonts_failed', array() );
    $added   = false;
    foreach ( $urls as $url ) {
        // A failed download is tried again after a day, not on every page.
        if ( isset( $failed[ $url ] ) && time() - (int) $failed[ $url ] < DAY_IN_SECONDS ) {
            continue;
        }
        if ( ! in_array( $url, $pending, true ) && count( $pending ) < 50 ) {
            $pending[] = $url;
            $added     = true;
        }
    }
    if ( $added ) {
        update_option( 'ngxcp_fonts_pending', $pending, false );
    }
    if ( $pending && ! wp_next_scheduled( 'ngxcp_fonts_fetch' ) ) {
        wp_schedule_single_event( time(), 'ngxcp_fonts_fetch' );
    }
}

/**
 * The filesystem, when PHP can write files directly. Font files are written
 * from cron, where no credentials can be asked for.
 *
 * @return WP_Filesystem_Base|null
 */
function ngxcp_opt_fs() {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    if ( 'direct' !== get_filesystem_method( array(), WP_CONTENT_DIR ) ) {
        return null;
    }
    global $wp_filesystem;
    if ( ! WP_Filesystem() || ! $wp_filesystem ) {
        return null;
    }
    return $wp_filesystem;
}

/**
 * Cron: download the queued Google Fonts stylesheets and their font files,
 * then purge the cache so pages are built with the local copies.
 */
function ngxcp_fonts_fetch() {
    $pending = (array) get_option( 'ngxcp_fonts_pending', array() );
    if ( ! $pending ) {
        return;
    }
    delete_option( 'ngxcp_fonts_pending' );

    $fs = ngxcp_opt_fs();
    if ( ! $fs ) {
        ngxcp_log( 'Local fonts: PHP cannot write to wp-content directly; fonts stay on Google.' );
        return;
    }
    $loc = ngxcp_fonts_location();
    if ( ! wp_mkdir_p( $loc['dir'] ) ) {
        ngxcp_log( 'Local fonts: cannot create ' . $loc['dir'] );
        return;
    }

    $failed  = (array) get_option( 'ngxcp_fonts_failed', array() );
    $fetched = 0;
    foreach ( $pending as $url ) {
        if ( ngxcp_fonts_fetch_one( $url, $loc['dir'], $fs ) ) {
            unset( $failed[ $url ] );
            $fetched++;
        } else {
            $failed[ $url ] = time();
        }
    }
    update_option( 'ngxcp_fonts_failed', $failed, false );

    if ( $fetched ) {
        ngxcp_log( 'Local fonts: ' . $fetched . ' stylesheet(s) downloaded. Purging everything.' );
        ngxcp_purge_everything( 'local fonts' );
    }
}
add_action( 'ngxcp_fonts_fetch', 'ngxcp_fonts_fetch' );

/**
 * Download one Google Fonts stylesheet and the fonts it uses.
 *
 * @param string             $url Stylesheet address.
 * @param string             $dir Local folder.
 * @param WP_Filesystem_Base $fs
 * @return bool
 */
function ngxcp_fonts_fetch_one( $url, $dir, $fs ) {
    $host = wp_parse_url( $url, PHP_URL_HOST );
    if ( 'fonts.googleapis.com' !== $host ) {
        return false;
    }
    // Google picks the font format by browser: ask as a current one to get woff2.
    $args = array(
        'timeout'    => 15,
        'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    );
    $r = wp_remote_get( $url, $args );
    if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
        ngxcp_log( 'Local fonts: cannot fetch ' . $url );
        return false;
    }
    $css = (string) wp_remote_retrieve_body( $r );
    if ( false === stripos( $css, '@font-face' ) ) {
        return false;
    }

    if ( ! preg_match_all( '#url\(\s*["\']?(https://fonts\.gstatic\.com/[^"\')\s]+)["\']?\s*\)#i', $css, $m ) ) {
        return false;
    }
    foreach ( array_unique( $m[1] ) as $font_url ) {
        $ext  = strtolower( (string) pathinfo( (string) wp_parse_url( $font_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
        $ext  = in_array( $ext, array( 'woff2', 'woff', 'ttf', 'otf', 'eot', 'svg' ), true ) ? $ext : 'woff2';
        $name = md5( $font_url ) . '.' . $ext;
        if ( ! file_exists( $dir . '/' . $name ) ) {
            $f = wp_remote_get( $font_url, $args );
            if ( is_wp_error( $f ) || 200 !== (int) wp_remote_retrieve_response_code( $f ) ) {
                ngxcp_log( 'Local fonts: cannot fetch ' . $font_url );
                return false;
            }
            if ( ! $fs->put_contents( $dir . '/' . $name, wp_remote_retrieve_body( $f ), FS_CHMOD_FILE ) ) {
                return false;
            }
        }
        $css = str_replace( $font_url, $name, $css );
    }

    // Show text in a fallback font while the font loads, unless Google
    // was already asked for a font-display.
    if ( false === stripos( $css, 'font-display' ) ) {
        $css = (string) preg_replace( '/@font-face\s*\{/i', '@font-face{font-display:swap;', $css );
    }

    // The stylesheet last: a page uses it only once every font is in place.
    return (bool) $fs->put_contents( $dir . '/' . md5( $url ) . '.css', $css, FS_CHMOD_FILE );
}

/**
 * Settings that change pages changed: purge everything so every page is
 * built again with them.
 *
 * @param mixed $old
 * @param mixed $new
 */
function ngxcp_opt_settings_changed( $old, $new ) {
    $old = is_array( $old ) ? $old : array();
    $new = is_array( $new ) ? $new : array();
    foreach ( ngxcp_opt_keys() as $key ) {
        $a = isset( $old[ $key ] ) ? $old[ $key ] : null;
        $b = isset( $new[ $key ] ) ? $new[ $key ] : null;
        if ( $a != $b ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- false and missing are the same.
            ngxcp_log( 'Page optimization settings changed. Purging everything.' );
            ngxcp_opt_purged_notice( ngxcp_purge_everything( 'optimization settings' ) );
            return;
        }
    }
}
add_action( 'update_option_' . NGXCP_OPTION, 'ngxcp_opt_settings_changed', 10, 2 );

/**
 * Say on the settings page that the save purged the cache, so nobody purges it
 * again by hand. WordPress adds its own "Settings saved." only when there is no
 * other message, so this one replaces it.
 *
 * @param array|null $result From ngxcp_purge_everything().
 */
function ngxcp_opt_purged_notice( $result ) {
    if ( ! is_array( $result ) || ! function_exists( 'add_settings_error' ) ) {
        return; // Not an admin page (WP-CLI, for example).
    }
    if ( $result['success'] ) {
        add_settings_error( 'general', 'settings_updated', __( 'Settings saved and the whole Nginx cache purged.', 'reqad-cache-purger' ), 'success' );
        return;
    }
    add_settings_error(
        'general',
        'ngxcp_purge_failed',
        /* translators: %s: error message */
        sprintf( __( 'Settings saved, but the Nginx cache could not be purged: %s', 'reqad-cache-purger' ), esc_html( wp_html_excerpt( wp_strip_all_tags( $result['message'] ), 200, '…' ) ) ),
        'warning'
    );
}

/**
 * First save of the settings: the option is added, not updated.
 *
 * @param string $option
 * @param mixed  $value
 */
function ngxcp_opt_settings_added( $option, $value ) {
    ngxcp_opt_settings_changed( ngxcp_default_options(), $value );
}
add_action( 'add_option_' . NGXCP_OPTION, 'ngxcp_opt_settings_added', 10, 2 );
