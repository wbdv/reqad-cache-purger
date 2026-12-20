<?php
/**
 * Page optimization, part 3: remove unused CSS.
 *
 * When a page is built, each of the site's own stylesheets is cut down to
 * the rules the page can use and put in the page, in the stylesheet's place,
 * so the browser draws the page without waiting for any CSS file. The full
 * files still load later (after the page has loaded, or at the visitor's
 * first interaction), in their original place, so anything the check below
 * missed - a class a script adds - is styled a moment later; that can be
 * turned off for the fastest pages.
 *
 * The check is the one PurgeCSS made common, and errs on the side of
 * keeping: a rule stays when every class, id, tag and attribute name its
 * selector needs is a word somewhere in the page (the HTML, its inline
 * scripts and templates) or in the page's own JavaScript files. Pseudo
 * classes and :not() / :is() / :has() and the like add no requirement. Fonts,
 * @import and anything not understood stay; animations stay when a kept rule
 * or the page names them. Classes that only appear later (sliders, popups,
 * the mini cart) are kept by a built-in list and the "Always keep" lines.
 *
 * Stylesheets are parsed once and the result is kept in
 * wp-content/cache/ngxcp/ucss/ (named after the file's path, size and time,
 * like the minified copies, and cleaned up the same way); the per-page
 * filtering is quick. A page whose files could not all be parsed within the
 * time budget keeps those links and is not kept by nginx (X-Accel-Expires: 0),
 * so the next visit finishes it.
 *
 * @package Nginx_Cache_Purger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Bump to parse every stylesheet again after a change in the parser.
 */
define( 'NGXCP_UCSS_VERSION', '1' );

/**
 * Folder for the parsed stylesheets and word lists (path only).
 *
 * @return string
 */
function ngxcp_ucss_dir() {
    return WP_CONTENT_DIR . '/cache/ngxcp/ucss';
}

/**
 * Class and id beginnings kept even when the page does not show them yet:
 * markup that arrives later (the mini cart, notices, lightboxes, sliders
 * once started) and state classes scripts add.
 *
 * @return string[]
 */
function ngxcp_ucss_builtin_keep() {
    return array(
        // State classes.
        'active', 'open', 'show', 'fade', 'collapse', 'collapsing', 'is-', 'has-', 'js-',
        'toggled', 'focus', 'hover', 'sfHover', 'loading', 'loaded', 'sticky', 'fixed',
        'scrolled', 'animated', 'animate', 'lazyload', 'menu-open', 'no-scroll', 'modal',
        'tooltip', 'popover', 'dropdown', 'ui-',
        // WooCommerce: mini cart, notices, AJAX overlays.
        'woocommerce-mini-cart', 'mini_cart', 'widget_shopping_cart', 'cart_list',
        'woocommerce-message', 'woocommerce-error', 'woocommerce-info', 'woocommerce-notice',
        'wc-block-components-notice', 'wc-forward', 'added', 'blockUI', 'blockOverlay',
        'blockMsg', 'select2', 'pswp',
        // Sliders and lightboxes.
        'swiper', 'slick', 'owl-', 'flickity', 'glide', 'splide', 'tns-', 'mfp-',
        'fancybox', 'lightbox', 'glightbox', 'lg-',
        // Elementor popups, sticky and motion effects.
        'dialog-', 'elementor-lightbox', 'elementor-popup', 'elementor-sticky',
        'elementor-motion-effects',
        // Contact Form 7 messages.
        'wpcf7-',
    );
}

/**
 * Cut the page's stylesheets down to what it uses.
 *
 * Runs before the script rewriting (inline scripts are still readable, and
 * its own loader is marked to be left alone) and before minifying: the
 * stylesheets are read from their original files, and the full files loaded
 * later go through the minifier like any other link.
 *
 * @param string $html
 * @param array  $o    Options.
 * @return string
 */
function ngxcp_opt_unused_css( $html, array $o ) {
    if ( ! ngxcp_opt_fs() ) {
        // Without a place to keep parsed stylesheets every build would parse them all.
        return $html;
    }
    $keep    = array();
    $exclude = array( 'data-no-optimize', 'data-ngxcp-keepcss' );
    foreach ( ngxcp_opt_lines( $o['opt_ucss_keep'] ) as $line ) {
        if ( false !== stripos( $line, '.css' ) || false !== strpos( $line, '/' ) ) {
            $exclude[] = $line; // A stylesheet kept whole.
        } else {
            $keep[] = rtrim( ltrim( $line, '.#' ), '*' );
        }
    }
    /** Filters the class and id beginnings that are always kept. */
    $keep = array_values( array_filter( (array) apply_filters( 'ngxcp_unused_css_keep', array_merge( ngxcp_ucss_builtin_keep(), $keep ) ), 'strlen' ) );
    /** Filters the lines that keep a stylesheet whole (parts of its link tag). */
    $exclude = (array) apply_filters( 'ngxcp_unused_css_exclude', $exclude );

    /**
     * Filters how many seconds one page build may spend reading stylesheets.
     *
     * @param float $seconds
     */
    $budget   = (float) apply_filters( 'ngxcp_unused_css_time_budget', 2.0 );
    $deadline = microtime( true ) + max( 0.1, $budget );
    $full     = in_array( $o['opt_ucss_full'], array( 'load', 'interaction', 'never' ), true ) ? $o['opt_ucss_full'] : 'load';

    // The stylesheets this can work on.
    $sheets     = array();
    $incomplete = false;
    if ( ! preg_match_all( '#<link\b[^>]*>#i', $html, $links, PREG_OFFSET_CAPTURE ) ) {
        return $html;
    }
    // Links inside scripts, templates, <noscript> and comments are text, not links.
    $text = array();
    if ( preg_match_all( '#<(script|noscript|template)\b.*?</\1>|<!--.*?-->#is', $html, $blocks, PREG_OFFSET_CAPTURE ) ) {
        foreach ( $blocks[0] as $block ) {
            $text[] = array( $block[1], $block[1] + strlen( $block[0] ) );
        }
    }
    foreach ( $links[0] as $link ) {
        foreach ( $text as $range ) {
            if ( $link[1] >= $range[0] && $link[1] < $range[1] ) {
                continue 2;
            }
        }
        $tag   = $link[0];
        $a     = ngxcp_opt_parse_attrs( substr( $tag, 5, -1 ) );
        $rel   = isset( $a['rel'] ) && true !== $a['rel'] ? strtolower( $a['rel'] ) : '';
        $media = isset( $a['media'] ) && true !== $a['media'] ? trim( $a['media'] ) : '';
        if ( ! preg_match( '/(?:^|\s)stylesheet(?:\s|$)/', $rel ) || false !== strpos( $rel, 'alternate' )
            || empty( $a['href'] ) || true === $a['href'] || isset( $a['onload'] ) || isset( $a['disabled'] )
            || ( '' !== $media && ! preg_match( '/^(?:all|screen)\b/i', $media ) )
            || ngxcp_opt_excluded( $tag, $exclude ) ) {
            continue;
        }
        $f = ngxcp_min_local_file( $a['href'], true );
        if ( ! $f || 'css' !== $f['ext'] ) {
            continue;
        }
        $nodes = ngxcp_ucss_nodes( $f, $deadline );
        if ( false === $nodes ) {
            $incomplete = true;
            continue;
        }
        if ( null === $nodes ) {
            continue;
        }
        $sheets[] = array(
            'tag'   => $tag,
            'pos'   => $link[1],
            'media' => $media,
            'nodes' => $nodes,
            'name'  => basename( $f['path'], '.css' ),
        );
    }

    if ( $sheets ) {
        $words = ngxcp_ucss_page_words( $html, $deadline );
        if ( ! is_array( $words ) ) {
            // A script's words are missing: cutting now could drop what it adds.
            $sheets     = array();
            $incomplete = $incomplete || null === $words;
        }
    }

    if ( $sheets ) {
        $ctx = array(
            'words'  => $words,
            'keep'   => $keep,
            'memo'   => array(),
            'frames' => array(),
        );
        foreach ( $sheets as $i => $sheet ) {
            $sheets[ $i ]['css'] = ngxcp_ucss_filter( $sheet['nodes'], $ctx );
        }
        ngxcp_ucss_resolve_frames( $sheets, $ctx );

        // Replace from the end so the earlier offsets stay right.
        $fallback = false;
        for ( $i = count( $sheets ) - 1; $i >= 0; $i-- ) {
            $sheet = $sheets[ $i ];
            if ( false !== stripos( $sheet['css'], '</style' ) ) {
                continue;
            }
            $new = '';
            if ( '' !== $sheet['css'] ) {
                $media = '' !== $sheet['media'] && 'all' !== strtolower( $sheet['media'] ) ? ' media="' . esc_attr( $sheet['media'] ) . '"' : '';
                $new  .= '<style data-ngxcp-ucss="' . esc_attr( $sheet['name'] ) . '"' . $media . '>' . $sheet['css'] . '</style>';
            }
            if ( 'never' !== $full ) {
                // The full file, after the cut copy: rules it adds back keep their order.
                $new     .= (string) preg_replace( '#(\s)href(\s*=)#i', '$1data-ngxcp-href$2', $sheet['tag'], 1 );
                $fallback = true;
            }
            $html = substr_replace( $html, $new, $sheet['pos'], strlen( $sheet['tag'] ) );
        }

        if ( $fallback ) {
            $pos = strripos( $html, '</body>' );
            if ( false !== $pos ) {
                $html = substr( $html, 0, $pos ) . '<script id="ngxcp-full-css" data-no-optimize="1">' . ngxcp_ucss_loader( $full ) . '</script>' . substr( $html, $pos );
            }
        }
    }

    if ( $incomplete && ! headers_sent() ) {
        // Some stylesheets are still to be read: nginx must not keep this page.
        header( 'X-Accel-Expires: 0' );
    }
    return $html;
}

/**
 * The script that loads the full stylesheets: at the first interaction,
 * and with "load" also once the page has loaded.
 *
 * @param string $full load or interaction.
 * @return string
 */
function ngxcp_ucss_loader( $full ) {
    $js = "(function(){var d=document,done=false,ev=['keydown','mousedown','mousemove','touchstart','scroll','wheel'],o={passive:true};"
        . "function go(){if(done)return;done=true;ev.forEach(function(e){window.removeEventListener(e,go,o);});"
        . "[].forEach.call(d.querySelectorAll('link[data-ngxcp-href]'),function(l){l.href=l.getAttribute('data-ngxcp-href');l.removeAttribute('data-ngxcp-href');});}"
        . "ev.forEach(function(e){window.addEventListener(e,go,o);});";
    if ( 'load' === $full ) {
        $js .= "if(d.readyState==='complete'){setTimeout(go,0);}else{window.addEventListener('load',function(){setTimeout(go,0);});}";
    }
    return $js . '})();';
}

/*
 * ---------------------------------------------------------------------------
 * Words on the page
 * ---------------------------------------------------------------------------
 */

/**
 * Every word in the page and in its local scripts, as a set. null when the
 * time ran out before every script was read, false when a script is too big
 * to read.
 *
 * @param string $html
 * @param float  $deadline
 * @return array<string, true>|null|false
 */
function ngxcp_ucss_page_words( $html, $deadline ) {
    // CSS in <style> says nothing about what is on the page.
    $text  = (string) preg_replace( '#<style\b[^>]*>.*?</style>#is', ' ', $html );
    $words = array();
    if ( preg_match_all( '/[A-Za-z0-9_-]+/', $text, $m ) ) {
        $words = array_fill_keys( $m[0], true );
    }

    if ( preg_match_all( '#<script\b[^>]*\ssrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))#i', $html, $sm, PREG_SET_ORDER ) ) {
        foreach ( $sm as $s ) {
            $url = isset( $s[3] ) && '' !== $s[3] ? $s[3] : ( isset( $s[2] ) && '' !== $s[2] ? $s[2] : $s[1] );
            $f   = ngxcp_min_local_file( $url, true );
            if ( ! $f || 'js' !== $f['ext'] ) {
                continue;
            }
            $list = ngxcp_ucss_script_words( $f, $deadline );
            if ( ! is_array( $list ) ) {
                return $list;
            }
            foreach ( $list as $w ) {
                $words[ $w ] = true;
            }
        }
    }
    return $words;
}

/**
 * The words of one script, from the cache or read now.
 *
 * @param array $f        From ngxcp_min_local_file().
 * @param float $deadline
 * @return string[]|null|false null when out of time, false when too big.
 */
function ngxcp_ucss_script_words( array $f, $deadline ) {
    static $memo = array();
    $file = ngxcp_ucss_dir() . '/' . ngxcp_ucss_cache_name( $f ) . '.words';
    if ( isset( $memo[ $file ] ) ) {
        return $memo[ $file ];
    }
    if ( file_exists( $file ) ) {
        ngxcp_ucss_touch( $file );
        $memo[ $file ] = explode( "\n", (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local cache file.
        return $memo[ $file ];
    }
    if ( filesize( $f['file'] ) > 4 * MB_IN_BYTES ) {
        return false;
    }
    if ( microtime( true ) > $deadline ) {
        return null;
    }
    $list = array();
    if ( preg_match_all( '/[A-Za-z0-9_-]+/', (string) file_get_contents( $f['file'] ), $m ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
        $list = array_keys( array_fill_keys( $m[0], true ) );
    }
    ngxcp_ucss_write( $file, implode( "\n", $list ) );
    $memo[ $file ] = $list;
    return $list;
}

/*
 * ---------------------------------------------------------------------------
 * Parsed stylesheets
 * ---------------------------------------------------------------------------
 */

/**
 * Cache file name for a local file: its name and a hash of path, size and
 * time.
 *
 * @param array $f From ngxcp_min_local_file().
 * @return string
 */
function ngxcp_ucss_cache_name( array $f ) {
    $key  = substr( md5( $f['file'] . '|' . (int) filesize( $f['file'] ) . '|' . (int) filemtime( $f['file'] ) . '|' . NGXCP_UCSS_VERSION ), 0, 12 );
    $base = substr( (string) preg_replace( '/[^A-Za-z0-9_-]+/', '-', basename( $f['file'], '.' . $f['ext'] ) ), 0, 40 );
    return $base . '-' . $key;
}

/**
 * A stylesheet's parsed rules, from the cache or parsed now.
 *
 * @param array $f        From ngxcp_min_local_file().
 * @param float $deadline
 * @return array|null|false Rules; null when it cannot be cut (too big, not
 *                          understood); false when out of time.
 */
function ngxcp_ucss_nodes( array $f, $deadline ) {
    $base = ngxcp_ucss_dir() . '/' . ngxcp_ucss_cache_name( $f );
    $file = $base . '.json';
    if ( file_exists( $file ) ) {
        ngxcp_ucss_touch( $file );
        $nodes = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local cache file.
        return is_array( $nodes ) ? $nodes : null;
    }
    if ( file_exists( $base . '.skip' ) ) {
        ngxcp_ucss_touch( $base . '.skip' );
        return null;
    }
    if ( microtime( true ) > $deadline ) {
        return false;
    }

    $nodes = null;
    if ( filesize( $f['file'] ) <= 2 * MB_IN_BYTES ) {
        $css   = ngxcp_minify_css( (string) file_get_contents( $f['file'] ), $f['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
        $nodes = ngxcp_ucss_parse( $css );
    }
    if ( null === $nodes ) {
        ngxcp_ucss_write( $base . '.skip', '' );
        return null;
    }
    ngxcp_ucss_write( $file, (string) wp_json_encode( $nodes ) );
    return $nodes;
}

/**
 * A cache file still in use: keep the clean-up away from it.
 *
 * @param string $file
 */
function ngxcp_ucss_touch( $file ) {
    if ( filemtime( $file ) < time() - DAY_IN_SECONDS ) {
        $fs = ngxcp_opt_fs();
        if ( $fs ) {
            $fs->touch( $file );
        }
    }
}

/**
 * Write a cache file in one go (temp file, then rename).
 *
 * @param string $file
 * @param string $content
 * @return bool
 */
function ngxcp_ucss_write( $file, $content ) {
    $fs = ngxcp_opt_fs();
    if ( ! $fs || ! wp_mkdir_p( dirname( $file ) ) ) {
        return false;
    }
    $tmp = $file . '.' . wp_generate_password( 6, false, false ) . '.tmp';
    if ( ! $fs->put_contents( $tmp, $content, FS_CHMOD_FILE ) ) {
        return false;
    }
    if ( ! $fs->move( $tmp, $file, true ) ) {
        $fs->delete( $tmp );
        return file_exists( $file );
    }
    return true;
}

/**
 * Parse a (minified) stylesheet into rules.
 *
 * Each rule is one of:
 * - array( 'k', text ): always kept (@import, @font-face, anything else);
 * - array( 'r', needs, text ): a style rule; needs lists, per selector, what
 *   that selector needs on the page (".class", "#id", "[attribute", "tag");
 * - array( 'g', prelude, rules ): @media, @supports and the like, kept when
 *   a rule inside is;
 * - array( 'f', name, text ): @keyframes, kept when the name is used.
 *
 * @param string $css
 * @return array|null null when the stylesheet is not understood.
 */
function ngxcp_ucss_parse( $css ) {
    $i     = 0;
    $nodes = ngxcp_ucss_parse_block( $css, $i, strlen( $css ) );
    return null === $nodes || $i < strlen( $css ) ? null : $nodes;
}

/**
 * Parse rules from $i up to $end.
 *
 * @param string $css
 * @param int    $i   Passed by reference: where parsing stopped.
 * @param int    $end
 * @return array|null
 */
function ngxcp_ucss_parse_block( $css, &$i, $end ) {
    $nodes = array();
    while ( $i < $end ) {
        $c = $css[ $i ];
        if ( ctype_space( $c ) || ';' === $c ) {
            $i++;
            continue;
        }
        if ( '/' === $c && $i + 1 < $end && '*' === $css[ $i + 1 ] ) {
            $close = strpos( $css, '*/', $i + 2 );
            $close = false === $close || $close + 2 > $end ? $end : $close + 2;
            if ( $i + 2 < $end && '!' === $css[ $i + 2 ] ) {
                $nodes[] = array( 'k', substr( $css, $i, $close - $i ) . "\n" );
            }
            $i = $close;
            continue;
        }
        if ( '}' === $c ) {
            return null; // Stray brace: not a stylesheet this parser understands.
        }

        $stop = ngxcp_ucss_find( $css, $i, $end, '{;}' );
        if ( '@' === $c ) {
            $prelude = trim( substr( $css, $i, $stop - $i ) );
            if ( $stop >= $end || ';' === $css[ $stop ] ) {
                $nodes[] = array( 'k', $prelude . ';' );
                $i       = min( $end, $stop + 1 );
                continue;
            }
            if ( '}' === $css[ $stop ] ) {
                return null;
            }
            $close = ngxcp_ucss_block_end( $css, $stop + 1, $end );
            if ( $close >= $end ) {
                return null;
            }
            $name = strtolower( (string) preg_replace( '/^@([\w-]+).*$/s', '$1', $prelude ) );
            if ( in_array( $name, array( 'media', 'supports', 'container', 'layer', 'document', '-moz-document', 'starting-style' ), true ) ) {
                $j        = $stop + 1;
                $children = ngxcp_ucss_parse_block( $css, $j, $close );
                if ( null === $children ) {
                    return null;
                }
                $nodes[] = array( 'g', $prelude, $children );
            } elseif ( preg_match( '/keyframes$/', $name ) ) {
                $nodes[] = array( 'f', trim( (string) preg_replace( '/^@[\w-]+/', '', $prelude ), " \t\n\r\"'" ), substr( $css, $i, $close + 1 - $i ) );
            } else {
                $nodes[] = array( 'k', substr( $css, $i, $close + 1 - $i ) );
            }
            $i = $close + 1;
            continue;
        }

        // A style rule.
        if ( $stop >= $end || '{' !== $css[ $stop ] ) {
            return null;
        }
        $close = ngxcp_ucss_block_end( $css, $stop + 1, $end );
        if ( $close >= $end ) {
            return null;
        }
        $text  = substr( $css, $i, $close + 1 - $i );
        $needs = array();
        foreach ( ngxcp_ucss_split_selectors( substr( $css, $i, $stop - $i ) ) as $selector ) {
            $need = ngxcp_ucss_selector_needs( $selector );
            if ( ! $need ) {
                $needs = null; // A selector that needs nothing: always kept.
                break;
            }
            $needs[] = $need;
        }
        $nodes[] = null === $needs ? array( 'k', $text ) : array( 'r', $needs, $text );
        $i       = $close + 1;
    }
    return $nodes;
}

/**
 * Position of the first of $chars at or after $i, outside strings,
 * comments, brackets and parentheses; $end when there is none.
 *
 * @param string $s
 * @param int    $i
 * @param int    $end
 * @param string $chars
 * @return int
 */
function ngxcp_ucss_find( $s, $i, $end, $chars ) {
    $depth = 0;
    while ( $i < $end ) {
        $c = $s[ $i ];
        if ( '"' === $c || "'" === $c ) {
            $i = ngxcp_min_string_end( $s, $i );
            continue;
        }
        if ( '\\' === $c ) {
            $i += 2;
            continue;
        }
        if ( '/' === $c && $i + 1 < $end && '*' === $s[ $i + 1 ] ) {
            $close = strpos( $s, '*/', $i + 2 );
            $i     = false === $close ? $end : $close + 2;
            continue;
        }
        if ( '(' === $c || '[' === $c ) {
            $depth++;
        } elseif ( ( ')' === $c || ']' === $c ) && $depth > 0 ) {
            $depth--;
        } elseif ( 0 === $depth && false !== strpos( $chars, $c ) ) {
            return $i;
        }
        $i++;
    }
    return $end;
}

/**
 * Position of the } closing the block that starts at $i (just after its {);
 * $end when it is not closed.
 *
 * @param string $s
 * @param int    $i
 * @param int    $end
 * @return int
 */
function ngxcp_ucss_block_end( $s, $i, $end ) {
    $depth = 0;
    while ( $i < $end ) {
        $c = $s[ $i ];
        if ( '"' === $c || "'" === $c ) {
            $i = ngxcp_min_string_end( $s, $i );
            continue;
        }
        if ( '\\' === $c ) {
            $i += 2;
            continue;
        }
        if ( '/' === $c && $i + 1 < $end && '*' === $s[ $i + 1 ] ) {
            $close = strpos( $s, '*/', $i + 2 );
            $i     = false === $close ? $end : $close + 2;
            continue;
        }
        if ( '{' === $c ) {
            $depth++;
        } elseif ( '}' === $c ) {
            if ( 0 === $depth ) {
                return $i;
            }
            $depth--;
        }
        $i++;
    }
    return $end;
}

/**
 * Split a selector list at its top-level commas.
 *
 * @param string $list
 * @return string[]
 */
function ngxcp_ucss_split_selectors( $list ) {
    $out = array();
    $len = strlen( $list );
    $i   = 0;
    while ( $i <= $len ) {
        $j     = ngxcp_ucss_find( $list, $i, $len, ',' );
        $out[] = trim( substr( $list, $i, $j - $i ) );
        $i     = $j + 1;
    }
    return $out;
}

/**
 * What one selector needs on the page: ".class", "#id", "[attribute" and
 * tag names. An empty list means it needs nothing the check can see, and
 * the rule is kept.
 *
 * Only plain names count (letters, digits, - and _): a class like
 * "md:flex" is not required, so its rules stay. Nothing inside :not(),
 * :is(), :has() and other functions counts. Shadow DOM and namespaced
 * selectors need nothing.
 *
 * @param string $sel
 * @return string[]
 */
function ngxcp_ucss_selector_needs( $sel ) {
    $needs = array();
    $len   = strlen( $sel );
    $i     = 0;
    while ( $i < $len ) {
        $c = $sel[ $i ];
        if ( '.' === $c || '#' === $c ) {
            $i++;
            $name = ngxcp_ucss_ident( $sel, $i );
            if ( '' === $name ) {
                return array();
            }
            if ( preg_match( '/^[A-Za-z0-9_-]+$/', $name ) ) {
                $needs[] = $c . $name;
            }
            continue;
        }
        if ( '[' === $c ) {
            $close = ngxcp_ucss_find( $sel, $i + 1, $len, ']' );
            $inner = substr( $sel, $i + 1, $close - $i - 1 );
            if ( preg_match( '/^\s*([A-Za-z_][\w-]*)\s*(?:[~|^$*]?=|$)/', $inner, $m ) ) {
                $needs[] = '[' . strtolower( $m[1] );
            }
            $i = $close + 1;
            continue;
        }
        if ( ':' === $c ) {
            $i++;
            if ( $i < $len && ':' === $sel[ $i ] ) {
                $i++;
            }
            $name = strtolower( ngxcp_ucss_ident( $sel, $i ) );
            if ( in_array( $name, array( 'host', 'host-context', 'part', 'slotted', 'deep', 'v-deep', 'global' ), true ) ) {
                return array();
            }
            if ( $i < $len && '(' === $sel[ $i ] ) {
                $i = ngxcp_ucss_find( $sel, $i + 1, $len, ')' ) + 1;
            }
            continue;
        }
        if ( '|' === $c ) {
            return array();
        }
        if ( ctype_alpha( $c ) || '_' === $c || ord( $c ) >= 0x80 || '\\' === $c ) {
            $name = ngxcp_ucss_ident( $sel, $i );
            if ( '' === $name ) {
                return array();
            }
            if ( preg_match( '/^[A-Za-z][A-Za-z0-9-]*$/', $name ) && ! in_array( strtolower( $name ), array( 'html', 'body' ), true ) ) {
                $needs[] = $name;
            }
            continue;
        }
        $i++;
    }
    return array_values( array_unique( $needs ) );
}

/**
 * Read a CSS name at $i (escapes decoded) and move $i past it.
 *
 * @param string $s
 * @param int    $i Passed by reference.
 * @return string
 */
function ngxcp_ucss_ident( $s, &$i ) {
    $len  = strlen( $s );
    $name = '';
    while ( $i < $len ) {
        $c = $s[ $i ];
        if ( '\\' === $c ) {
            if ( $i + 1 >= $len ) {
                break;
            }
            if ( preg_match( '/\G[0-9a-fA-F]{1,6} ?/', $s, $m, 0, $i + 1 ) ) {
                // Only plain ASCII names are ever required: anything else
                // just has to stay "not plain".
                $code  = (int) hexdec( trim( $m[0] ) );
                $name .= $code > 0 && $code < 0x80 ? chr( $code ) : "\x80";
                $i    += 1 + strlen( $m[0] );
            } else {
                $name .= $s[ $i + 1 ];
                $i    += 2;
            }
            continue;
        }
        if ( ctype_alnum( $c ) || '-' === $c || '_' === $c || ord( $c ) >= 0x80 ) {
            $name .= $c;
            $i++;
            continue;
        }
        break;
    }
    return $name;
}

/*
 * ---------------------------------------------------------------------------
 * Cutting
 * ---------------------------------------------------------------------------
 */

/**
 * The rules a page uses, as CSS text. @keyframes are left as placeholders
 * for ngxcp_ucss_resolve_frames().
 *
 * @param array $nodes
 * @param array $ctx   Passed by reference: words, keep, memo, frames.
 * @return string
 */
function ngxcp_ucss_filter( array $nodes, array &$ctx ) {
    $out = '';
    foreach ( $nodes as $node ) {
        switch ( $node[0] ) {
            case 'r':
                foreach ( $node[1] as $needs ) {
                    if ( ngxcp_ucss_present( $needs, $ctx ) ) {
                        $out .= $node[2];
                        break;
                    }
                }
                break;
            case 'g':
                $inner = ngxcp_ucss_filter( $node[2], $ctx );
                if ( '' !== $inner ) {
                    $out .= $node[1] . '{' . $inner . '}';
                }
                break;
            case 'f':
                $ctx['frames'][] = array( $node[1], $node[2] );
                $out            .= "\x00" . ( count( $ctx['frames'] ) - 1 ) . "\x00";
                break;
            default:
                $out .= $node[1];
        }
    }
    return $out;
}

/**
 * Is everything a selector needs on the page?
 *
 * @param string[] $needs
 * @param array    $ctx   Passed by reference.
 * @return bool
 */
function ngxcp_ucss_present( array $needs, array &$ctx ) {
    foreach ( $needs as $need ) {
        if ( ! isset( $ctx['memo'][ $need ] ) ) {
            $c = $need[0];
            if ( '.' === $c || '#' === $c ) {
                $name = substr( $need, 1 );
                $yes  = isset( $ctx['words'][ $name ] );
                if ( ! $yes ) {
                    foreach ( $ctx['keep'] as $start ) {
                        if ( 0 === strncmp( $name, $start, strlen( $start ) ) ) {
                            $yes = true;
                            break;
                        }
                    }
                }
            } elseif ( '[' === $c ) {
                $yes = isset( $ctx['words'][ substr( $need, 1 ) ] );
            } else {
                $yes = isset( $ctx['words'][ $need ] ) || isset( $ctx['words'][ strtolower( $need ) ] );
            }
            $ctx['memo'][ $need ] = $yes;
        }
        if ( ! $ctx['memo'][ $need ] ) {
            return false;
        }
    }
    return true;
}

/**
 * Put back the @keyframes a kept rule or the page names; drop the rest.
 *
 * @param array $sheets Passed by reference: each with its cut 'css'.
 * @param array $ctx
 */
function ngxcp_ucss_resolve_frames( array &$sheets, array $ctx ) {
    if ( ! $ctx['frames'] ) {
        return;
    }
    $all = '';
    foreach ( $sheets as $sheet ) {
        $all .= (string) preg_replace( '/\x00\d+\x00/', '', $sheet['css'] );
    }
    $used = array();
    foreach ( $ctx['frames'] as $n => $frame ) {
        $name       = $frame[0];
        $used[ $n ] = isset( $ctx['words'][ $name ] ) || preg_match( '/(?<![\w-])' . preg_quote( $name, '/' ) . '(?![\w-])/', $all );
    }
    foreach ( $sheets as $i => $sheet ) {
        $sheets[ $i ]['css'] = (string) preg_replace_callback(
            '/\x00(\d+)\x00/',
            static function ( $m ) use ( $ctx, $used ) {
                return $used[ (int) $m[1] ] ? $ctx['frames'][ (int) $m[1] ][1] : '';
            },
            $sheet['css']
        );
    }
}
