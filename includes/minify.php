<?php
/**
 * Page optimization, part 2: minified copies of the site's CSS and
 * JavaScript files.
 *
 * When a page is built, each local stylesheet and script that is not
 * minified already gets a minified copy in wp-content/cache/ngxcp/min/, and
 * the page links to the copy. A copy's name carries a hash of the original's
 * path, size and time, so an updated file gets a new copy and browsers can
 * keep every copy for ever.
 *
 * Copies are never deleted on purge: a page nginx still holds, or serves
 * stale while it rebuilds, may link to them. A daily job removes copies no
 * page has used for 30 days (a page that uses one touches it once a day).
 *
 * The work happens while a page is built and is bounded in time; a page
 * built before all its copies were ready is sent with "X-Accel-Expires: 0",
 * so nginx does not keep it and the next visit builds it again.
 *
 * Minifying is conservative. CSS: comments and whitespace go, relative
 * url()s are made absolute since the copy lives elsewhere. JavaScript:
 * comments and extra whitespace go, but line breaks stay (dropping them can
 * change what the code means), and files that work out their own address -
 * webpack bundles and the like - are left alone.
 *
 * @package Nginx_Cache_Purger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Bump to rebuild every copy after a change in the minifiers.
 */
define( 'NGXCP_MIN_VERSION', '1' );

/**
 * Daily clean-up of copies no page uses.
 */
define( 'NGXCP_MIN_GC_CRON', 'ngxcp_min_gc' );

/**
 * Folder for the minified copies (path and URL).
 *
 * @return array{dir: string, url: string}
 */
function ngxcp_min_location() {
    return array(
        'dir' => WP_CONTENT_DIR . '/cache/ngxcp/min',
        'url' => content_url( 'cache/ngxcp/min' ),
    );
}

/**
 * Rewrite the page's stylesheet and script links to minified copies.
 *
 * Runs after the script rewriting, so the delay and defer exclusions still
 * see the original file names.
 *
 * @param string $html
 * @param array  $o    Options.
 * @return string
 */
function ngxcp_opt_minify_assets( $html, array $o ) {
    $exclude = array_merge( array( 'data-no-optimize', 'data-ngxcp-nominify' ), ngxcp_opt_lines( $o['opt_minify_exclude'] ) );
    /** Filters the minify exclusion lines (parts of a link or script tag). */
    $exclude = (array) apply_filters( 'ngxcp_minify_exclude', $exclude );

    /**
     * Filters how many seconds one page build may spend making copies.
     *
     * @param float $seconds
     */
    $budget = (float) apply_filters( 'ngxcp_minify_time_budget', 2.0 );
    $ctx    = array(
        'deadline'   => microtime( true ) + max( 0.1, $budget ),
        'incomplete' => false,
        'css'        => (bool) $o['opt_minify_css'],
        'js'         => (bool) $o['opt_minify_js'],
    );

    $html = (string) preg_replace_callback(
        '#<link\b[^>]*>#i',
        static function ( $m ) use ( $exclude, &$ctx ) {
            $tag = $m[0];
            $a   = ngxcp_opt_parse_attrs( substr( $tag, 5, -1 ) );
            $rel = isset( $a['rel'] ) && true !== $a['rel'] ? strtolower( $a['rel'] ) : '';
            $as  = isset( $a['as'] ) && true !== $a['as'] ? strtolower( $a['as'] ) : '';
            if ( $ctx['css'] && ( preg_match( '/\bstylesheet\b/', $rel ) || ( preg_match( '/\bpreload\b/', $rel ) && 'style' === $as ) ) ) {
                $type = 'css';
            } elseif ( $ctx['js'] && ( preg_match( '/\bmodulepreload\b/', $rel ) || ( preg_match( '/\bpreload\b/', $rel ) && 'script' === $as ) ) ) {
                $type = 'js';
            } else {
                return $tag;
            }
            // A full stylesheet that unused-CSS loads later has its address here.
            $attr = empty( $a['href'] ) && ! empty( $a['data-ngxcp-href'] ) ? 'data-ngxcp-href' : 'href';
            if ( empty( $a[ $attr ] ) || true === $a[ $attr ] || ngxcp_opt_excluded( $tag, $exclude ) ) {
                return $tag;
            }
            return ngxcp_min_replace_attr( $tag, $attr, $type, $ctx );
        },
        $html
    );

    if ( $ctx['js'] ) {
        $html = (string) preg_replace_callback(
            '#<script\b[^>]*>#i',
            static function ( $m ) use ( $exclude, &$ctx ) {
                $tag = $m[0];
                $a   = ngxcp_opt_parse_attrs( substr( $tag, 7, -1 ) );
                if ( empty( $a['src'] ) || true === $a['src'] || ngxcp_opt_excluded( $tag, $exclude ) ) {
                    return $tag;
                }
                return ngxcp_min_replace_attr( $tag, 'src', 'js', $ctx );
            },
            $html
        );
    }

    if ( $ctx['incomplete'] && ! headers_sent() ) {
        // Some copies are still to be made: nginx must not keep this page.
        header( 'X-Accel-Expires: 0' );
    }
    return $html;
}

/**
 * Point one href / src attribute of a tag at the minified copy, if there is
 * (or can now be made) one.
 *
 * @param string $tag
 * @param string $attr href or src.
 * @param string $type css or js.
 * @param array  $ctx  Passed by reference: deadline and incomplete flag.
 * @return string
 */
function ngxcp_min_replace_attr( $tag, $attr, $type, array &$ctx ) {
    return (string) preg_replace_callback(
        '#(\s' . $attr . '\s*=\s*)(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))#i',
        static function ( $m ) use ( $type, &$ctx ) {
            $url = '' !== $m[2] ? $m[2] : ( isset( $m[3] ) && '' !== $m[3] ? $m[3] : ( isset( $m[4] ) ? $m[4] : '' ) );
            $new = ngxcp_min_copy_url( $url, $type, $ctx );
            return null === $new ? $m[0] : $m[1] . '"' . esc_url( $new ) . '"';
        },
        $tag,
        1
    );
}

/**
 * The local file a URL points to, when it is a CSS or JS file of this site
 * (and, unless $allow_min, not minified already).
 *
 * @param string $url       As written in the page.
 * @param bool   $allow_min Also .min.css / .min.js files.
 * @return array{file: string, path: string, ext: string}|null
 */
function ngxcp_min_local_file( $url, $allow_min = false ) {
    $url = html_entity_decode( trim( $url ), ENT_QUOTES );
    if ( 0 === strpos( $url, '//' ) ) {
        $url = 'https:' . $url;
    }
    $p = wp_parse_url( $url );
    if ( empty( $p['path'] ) || '/' !== $p['path'][0] ) {
        return null;
    }
    if ( ! empty( $p['host'] ) ) {
        $hosts = array_filter( array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) ) );
        if ( ! in_array( strtolower( $p['host'] ), array_map( 'strtolower', $hosts ), true ) ) {
            return null;
        }
    }
    $path = rawurldecode( $p['path'] );
    if ( ! preg_match( '/\.(css|js)$/i', $path, $em ) || ( ! $allow_min && preg_match( '/[.\-]min\.(css|js)$/i', $path ) ) || false !== strpos( $path, '..' ) ) {
        return null;
    }

    // Longest prefix first: wp-content can live outside the WordPress folder.
    $roots = array(
        array( (string) wp_parse_url( content_url( '/' ), PHP_URL_PATH ), WP_CONTENT_DIR . '/' ),
        array( (string) wp_parse_url( includes_url( '/' ), PHP_URL_PATH ), ABSPATH . WPINC . '/' ),
        array( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ), ABSPATH ),
    );
    $file = '';
    foreach ( $roots as $root ) {
        if ( '' !== $root[0] && 0 === strpos( $path, $root[0] ) ) {
            $file = $root[1] . substr( $path, strlen( $root[0] ) );
            break;
        }
    }
    if ( '' === $file ) {
        return null;
    }

    $real = realpath( $file );
    if ( false === $real || ! is_file( $real ) ) {
        return null;
    }
    $real    = wp_normalize_path( $real );
    $allowed = array_filter( array( realpath( ABSPATH ), realpath( WP_CONTENT_DIR ) ) );
    $inside  = false;
    foreach ( $allowed as $dir ) {
        if ( 0 === strpos( $real, trailingslashit( wp_normalize_path( $dir ) ) ) ) {
            $inside = true;
        }
    }
    $own = wp_normalize_path( WP_CONTENT_DIR . '/cache/' );
    if ( ! $inside || 0 === strpos( $real, $own ) ) {
        return null;
    }

    return array(
        'file' => $real,
        'path' => $path,
        'ext'  => strtolower( $em[1] ),
    );
}

/**
 * URL of the minified copy of a file, making the copy if needed. null when
 * the file keeps its own URL (not local, minified already, excluded by the
 * checks below, or out of time on this build).
 *
 * @param string $url
 * @param string $type css or js.
 * @param array  $ctx  Passed by reference.
 * @return string|null
 */
function ngxcp_min_copy_url( $url, $type, array &$ctx ) {
    static $seen = array();
    $memo = $type . '|' . $url;
    if ( array_key_exists( $memo, $seen ) ) {
        return $seen[ $memo ];
    }

    $f = ngxcp_min_local_file( $url );
    if ( ! $f || $f['ext'] !== $type ) {
        $seen[ $memo ] = null;
        return null;
    }

    $size = (int) filesize( $f['file'] );
    $key  = substr( md5( $f['file'] . '|' . $size . '|' . (int) filemtime( $f['file'] ) . '|' . NGXCP_MIN_VERSION ), 0, 12 );
    $base = substr( (string) preg_replace( '/[^A-Za-z0-9_-]+/', '-', basename( $f['file'], '.' . $f['ext'] ) ), 0, 40 );
    $name = $base . '-' . $key . '.min.' . $f['ext'];
    $loc  = ngxcp_min_location();
    $dest = $loc['dir'] . '/' . $name;
    $skip = $loc['dir'] . '/' . $key . '.skip';

    if ( file_exists( $dest ) ) {
        if ( filemtime( $dest ) < time() - DAY_IN_SECONDS ) {
            // Still in use: keep the clean-up away from it.
            $fs = ngxcp_opt_fs();
            if ( $fs ) {
                $fs->touch( $dest );
            }
        }
        $seen[ $memo ] = $loc['url'] . '/' . $name;
        return $seen[ $memo ];
    }
    if ( file_exists( $skip ) ) {
        $seen[ $memo ] = null;
        return null;
    }
    if ( microtime( true ) > $ctx['deadline'] ) {
        $ctx['incomplete'] = true;
        return null;
    }

    $made          = ngxcp_min_make_copy( $f, $dest, $skip );
    $seen[ $memo ] = $made ? $loc['url'] . '/' . $name : null;
    return $seen[ $memo ];
}

/**
 * Minify one file into its copy, or leave a .skip marker when it is not
 * worth it (minified already, a self-locating bundle, no gain).
 *
 * @param array  $f    From ngxcp_min_local_file().
 * @param string $dest
 * @param string $skip
 * @return bool The copy exists now.
 */
function ngxcp_min_make_copy( array $f, $dest, $skip ) {
    $fs = ngxcp_opt_fs();
    if ( ! $fs ) {
        return false;
    }
    $dir = dirname( $dest );
    if ( ! wp_mkdir_p( $dir ) ) {
        ngxcp_log( 'Minify: cannot create ' . $dir );
        return false;
    }

    $src = (string) $fs->get_contents( $f['file'] );
    $out = '';
    if ( '' !== $src && strlen( $src ) <= 2 * MB_IN_BYTES && ! ngxcp_min_is_minified( $src ) ) {
        if ( 'css' === $f['ext'] ) {
            $out = ngxcp_minify_css( $src, $f['path'] );
        } elseif ( ! ngxcp_min_js_self_locating( $src ) ) {
            $out = ngxcp_minify_js( $src );
        }
    }

    // Less than 3% smaller: not worth a second file.
    if ( '' === trim( $out ) || strlen( $out ) > 0.97 * strlen( $src ) ) {
        $fs->put_contents( $skip, '', FS_CHMOD_FILE );
        return false;
    }

    $tmp = $dest . '.' . wp_generate_password( 6, false, false ) . '.tmp';
    if ( ! $fs->put_contents( $tmp, $out, FS_CHMOD_FILE ) ) {
        return false;
    }
    if ( ! $fs->move( $tmp, $dest, true ) ) {
        $fs->delete( $tmp );
        return file_exists( $dest );
    }
    return true;
}

/**
 * Does the code look minified already? Normal source averages well under
 * 100 characters a line; minified code puts thousands on one.
 *
 * @param string $code
 * @return bool
 */
function ngxcp_min_is_minified( $code ) {
    $len = strlen( $code );
    if ( $len < 2000 ) {
        return false;
    }
    return $len / ( substr_count( $code, "\n" ) + 1 ) > 200;
}

/**
 * Does the script find its own address (to load more files next to it)?
 * Moving such a file to the cache folder would break it.
 *
 * @param string $code
 * @return bool
 */
function ngxcp_min_js_self_locating( $code ) {
    return (bool) preg_match( '/currentScript|__webpack_require__|webpackChunk|webpackJsonp|import\.meta|sourceURL=/', $code );
}

/*
 * ---------------------------------------------------------------------------
 * CSS
 * ---------------------------------------------------------------------------
 */

/**
 * Minify a stylesheet.
 *
 * @param string $css
 * @param string $url_path The original's URL path, to resolve relative url()s.
 * @return string
 */
function ngxcp_minify_css( $css, $url_path ) {
    if ( 0 === strpos( $css, "\xEF\xBB\xBF" ) ) {
        $css = substr( $css, 3 );
    }
    $base = rtrim( str_replace( '\\', '/', dirname( $url_path ) ), '/' ) . '/';

    $out = '';
    $buf = '';
    $len = strlen( $css );
    $i   = 0;
    while ( $i < $len ) {
        $c = $css[ $i ];

        // Comments: dropped, except /*! ... */ (licences).
        if ( '/' === $c && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
            $end = strpos( $css, '*/', $i + 2 );
            $end = false === $end ? $len : $end + 2;
            if ( $i + 2 < $len && '!' === $css[ $i + 2 ] ) {
                $out .= ngxcp_min_css_chunk( $buf ) . substr( $css, $i, $end - $i ) . "\n";
                $buf  = '';
            } else {
                $buf .= ' ';
            }
            $i = $end;
            continue;
        }

        // Strings, kept as they are.
        if ( '"' === $c || "'" === $c ) {
            $j = ngxcp_min_string_end( $css, $i );
            $s = substr( $css, $i, $j - $i );
            // @import "file.css" is a URL too.
            if ( preg_match( '/@import\s*$/i', $buf ) ) {
                $s = $c . ngxcp_min_css_url( substr( $s, 1, -1 ), $base ) . $c;
            }
            $out .= ngxcp_min_css_chunk( $buf ) . $s;
            $buf  = '';
            $i    = $j;
            continue;
        }

        // url(...): made absolute, and kept as it is.
        if ( ( 'u' === $c || 'U' === $c ) && 0 === substr_compare( $css, 'url(', $i, 4, true ) && ( 0 === $i || ! preg_match( '/[\w-]/', $css[ $i - 1 ] ) ) ) {
            $j = $i + 4;
            while ( $j < $len && ctype_space( $css[ $j ] ) ) {
                $j++;
            }
            if ( $j < $len && ( '"' === $css[ $j ] || "'" === $css[ $j ] ) ) {
                $q     = $css[ $j ];
                $e     = ngxcp_min_string_end( $css, $j );
                $value = substr( $css, $j + 1, max( 0, $e - $j - 2 ) );
                $close = strpos( $css, ')', $e );
                $close = false === $close ? $len : $close + 1;
                $out  .= ngxcp_min_css_chunk( $buf ) . 'url(' . $q . ngxcp_min_css_url( $value, $base ) . $q . ')';
            } else {
                $close = strpos( $css, ')', $j );
                $close = false === $close ? $len : $close + 1;
                $value = trim( substr( $css, $j, $close - 1 - $j ) );
                $out  .= ngxcp_min_css_chunk( $buf ) . 'url(' . ngxcp_min_css_url( $value, $base ) . ')';
            }
            $buf = '';
            $i   = $close;
            continue;
        }

        $buf .= $c;
        $i++;
    }
    $out .= ngxcp_min_css_chunk( $buf );

    return trim( $out );
}

/**
 * Minify a stretch of CSS with no strings, comments or url()s in it.
 *
 * Spaces go around { } ; , and > only: around : they can matter
 * ("a :hover" is not "a:hover"), and around + and - in calc() they must stay.
 *
 * @param string $s
 * @return string
 */
function ngxcp_min_css_chunk( $s ) {
    if ( '' === $s ) {
        return '';
    }
    $s = (string) preg_replace( '/\s+/', ' ', $s );
    $s = (string) preg_replace( '/ ?([{};,>]) ?/', '$1', $s );
    return str_replace( ';}', '}', $s );
}

/**
 * A url() value from a moved stylesheet, made absolute (root-relative).
 *
 * @param string $value
 * @param string $base  Folder of the original, as a URL path ending in /.
 * @return string
 */
function ngxcp_min_css_url( $value, $base ) {
    if ( '' === $value || preg_match( '#^(?:[a-z][a-z0-9+.\-]*:|//|/|\#|%23)#i', $value ) ) {
        return $value;
    }
    $suffix = '';
    if ( preg_match( '/^([^?#]*)([?#].*)$/s', $value, $m ) ) {
        $value  = $m[1];
        $suffix = $m[2];
    }
    $out = array();
    foreach ( explode( '/', $base . $value ) as $seg ) {
        if ( '..' === $seg ) {
            array_pop( $out );
        } elseif ( '.' !== $seg && '' !== $seg ) {
            $out[] = $seg;
        }
    }
    return '/' . implode( '/', $out ) . $suffix;
}

/**
 * Index just past the end of the quoted string starting at $i.
 *
 * @param string $s
 * @param int    $i Position of the opening quote.
 * @return int
 */
function ngxcp_min_string_end( $s, $i ) {
    $q   = $s[ $i ];
    $len = strlen( $s );
    for ( $j = $i + 1; $j < $len; $j++ ) {
        if ( '\\' === $s[ $j ] ) {
            $j++;
            continue;
        }
        if ( $q === $s[ $j ] ) {
            return $j + 1;
        }
    }
    return $len;
}

/*
 * ---------------------------------------------------------------------------
 * JavaScript
 * ---------------------------------------------------------------------------
 */

/**
 * Minify a script, conservatively: comments and extra whitespace go, line
 * breaks stay where removing them could change the code (automatic
 * semicolon insertion). Strings, template literals and regular expressions
 * are copied as they are.
 *
 * @param string $js
 * @return string
 */
function ngxcp_minify_js( $js ) {
    if ( 0 === strpos( $js, "\xEF\xBB\xBF" ) ) {
        $js = substr( $js, 3 );
    }
    $len  = strlen( $js );
    $out  = '';
    $ws   = '';   // Pending whitespace: '', ' ' or "\n".
    $last = '';   // Last significant character written.
    $word = '';   // Last identifier / keyword written, to tell regex from division.
    $i    = 0;

    while ( $i < $len ) {
        $c = $js[ $i ];

        if ( ' ' === $c || "\t" === $c || "\r" === $c || "\f" === $c || "\v" === $c ) {
            if ( '' === $ws ) {
                $ws = ' ';
            }
            $i++;
            continue;
        }
        if ( "\n" === $c ) {
            $ws = "\n";
            $i++;
            continue;
        }

        if ( '/' === $c && $i + 1 < $len && '/' === $js[ $i + 1 ] ) {
            $end = strpos( $js, "\n", $i );
            $i   = false === $end ? $len : $end;
            continue;
        }
        if ( '/' === $c && $i + 1 < $len && '*' === $js[ $i + 1 ] ) {
            $end  = strpos( $js, '*/', $i + 2 );
            $end  = false === $end ? $len : $end + 2;
            $body = substr( $js, $i, $end - $i );
            if ( $i + 2 < $len && '!' === $js[ $i + 2 ] ) {
                // Licence comment: kept, on its own lines.
                $out .= ( '' === $out ? '' : "\n" ) . $body . "\n";
                $ws   = '';
                $last = "\n";
                $word = '';
            } elseif ( false !== strpos( $body, "\n" ) ) {
                $ws = "\n";
            } elseif ( '' === $ws ) {
                $ws = ' ';
            }
            $i = $end;
            continue;
        }

        // Start of a token: decide what the pending whitespace becomes.
        $regex = '/' === $c && ngxcp_min_js_regex_allowed( $last, $word );
        $out  .= ngxcp_min_js_gap( $ws, $last, $regex ? '/' : $c, $out, $word );
        $ws    = '';

        if ( '"' === $c || "'" === $c ) {
            $j     = ngxcp_min_string_end( $js, $i );
            $out  .= substr( $js, $i, $j - $i );
            $last  = $c;
            $word  = '';
            $i     = $j;
            continue;
        }
        if ( '`' === $c ) {
            $j     = ngxcp_min_js_template_end( $js, $i );
            $out  .= substr( $js, $i, $j - $i );
            $last  = '`';
            $word  = '';
            $i     = $j;
            continue;
        }
        if ( $regex ) {
            $j     = ngxcp_min_js_regex_end( $js, $i );
            $out  .= substr( $js, $i, $j - $i );
            $last  = 'a'; // A regex ends like a value: a / after it divides.
            $word  = '';
            $i     = $j;
            continue;
        }
        if ( ngxcp_min_js_is_word_char( $c ) ) {
            $j = $i;
            while ( $j < $len && ngxcp_min_js_is_word_char( $js[ $j ] ) ) {
                $j++;
            }
            $word  = substr( $js, $i, $j - $i );
            $out  .= $word;
            $last  = substr( $word, -1 );
            $i     = $j;
            continue;
        }

        $out .= $c;
        $last = $c;
        $word = '';
        $i++;
    }

    return trim( $out ) . "\n";
}

/**
 * What the whitespace between two tokens becomes: nothing, a space, or a
 * line break.
 *
 * @param string $ws   Pending whitespace: '', ' ' or "\n".
 * @param string $prev Last character written.
 * @param string $next First character of the next token.
 * @param string $out  Output so far.
 * @param string $word Last identifier or number written.
 * @return string
 */
function ngxcp_min_js_gap( $ws, $prev, $next, $out, $word = '' ) {
    if ( '' === $ws || '' === $out || "\n" === $prev ) {
        return '';
    }
    $both_words = ngxcp_min_js_is_word_char( $prev ) && ngxcp_min_js_is_word_char( $next );
    $joins      = ( '+' === $prev && '+' === $next ) || ( '-' === $prev && '-' === $next )
        || ( '/' === $prev && '/' === $next ) || ( '<' === $prev && '!' === $next )
        || ( '.' === $next && '' !== $word && ctype_digit( $word ) );

    if ( "\n" === $ws ) {
        // A line break cannot matter after these, or before these.
        if ( false !== strpos( '{;,([', $prev ) || false !== strpos( '});,]', $next ) ) {
            return ( $both_words || $joins ) ? ' ' : '';
        }
        return "\n";
    }
    return ( $both_words || $joins ) ? ' ' : '';
}

/**
 * Identifier characters (and any non-ASCII byte, to be safe).
 *
 * @param string $c One byte.
 * @return bool
 */
function ngxcp_min_js_is_word_char( $c ) {
    return '' !== $c && ( ctype_alnum( $c ) || '_' === $c || '$' === $c || '\\' === $c || ord( $c ) > 127 );
}

/**
 * Can a / here start a regular expression (and not divide)?
 *
 * @param string $last Last character written.
 * @param string $word Last identifier written, when $last ends one.
 * @return bool
 */
function ngxcp_min_js_regex_allowed( $last, $word ) {
    if ( '' === $last || "\n" === $last ) {
        return true;
    }
    if ( '' !== $word ) {
        return in_array( $word, array( 'return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await' ), true );
    }
    // After a value - ) ] a string, a number - a / divides.
    return false !== strpos( '(,=:[!&|?{};+-*%<>~^', $last );
}

/**
 * Index just past the regular expression literal starting at $i.
 *
 * @param string $s
 * @param int    $i
 * @return int
 */
function ngxcp_min_js_regex_end( $s, $i ) {
    $len   = strlen( $s );
    $class = false;
    for ( $j = $i + 1; $j < $len; $j++ ) {
        $c = $s[ $j ];
        if ( '\\' === $c ) {
            $j++;
            continue;
        }
        if ( "\n" === $c ) {
            return $j; // Not a regex after all; copy no further.
        }
        if ( $class ) {
            if ( ']' === $c ) {
                $class = false;
            }
            continue;
        }
        if ( '[' === $c ) {
            $class = true;
        } elseif ( '/' === $c ) {
            $j++;
            while ( $j < $len && ctype_alpha( $s[ $j ] ) ) {
                $j++;
            }
            return $j;
        }
    }
    return $len;
}

/**
 * Index just past the template literal starting at $i, with ${...}
 * expressions (and templates inside them) copied as they are.
 *
 * @param string $s
 * @param int    $i Position of the opening backtick.
 * @return int
 */
function ngxcp_min_js_template_end( $s, $i ) {
    $len = strlen( $s );
    for ( $j = $i + 1; $j < $len; $j++ ) {
        $c = $s[ $j ];
        if ( '\\' === $c ) {
            $j++;
            continue;
        }
        if ( '`' === $c ) {
            return $j + 1;
        }
        if ( '$' === $c && $j + 1 < $len && '{' === $s[ $j + 1 ] ) {
            $depth = 1;
            for ( $j += 2; $j < $len && $depth > 0; $j++ ) {
                $d = $s[ $j ];
                if ( '"' === $d || "'" === $d ) {
                    $j = ngxcp_min_string_end( $s, $j ) - 1;
                } elseif ( '`' === $d ) {
                    $j = ngxcp_min_js_template_end( $s, $j ) - 1;
                } elseif ( '{' === $d ) {
                    $depth++;
                } elseif ( '}' === $d ) {
                    $depth--;
                }
            }
            $j--; // The loop's $j++ lands on the character after the closing }.
        }
    }
    return $len;
}

/*
 * ---------------------------------------------------------------------------
 * Clean-up
 * ---------------------------------------------------------------------------
 */

/**
 * Keep the daily clean-up scheduled while minifying is on.
 */
function ngxcp_min_schedule() {
    if ( ngxcp_min_files_on() && ! wp_next_scheduled( NGXCP_MIN_GC_CRON ) ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', NGXCP_MIN_GC_CRON );
    }
}
add_action( 'init', 'ngxcp_min_schedule' );

/**
 * Is an option on that makes files in cache/ngxcp/min or cache/ngxcp/ucss?
 *
 * @return bool
 */
function ngxcp_min_files_on() {
    $o = ngxcp_get_options();
    return $o['opt_minify_css'] || $o['opt_minify_js'] || $o['opt_ucss'];
}

/**
 * Cron: delete minified copies, parsed stylesheets (unused-css.php) and
 * markers no page has used for 30 days. With the options off, everything
 * goes after those 30 days too.
 */
function ngxcp_min_gc() {
    $loc  = ngxcp_min_location();
    $dirs = array_filter( array( $loc['dir'], ngxcp_ucss_dir() ), 'is_dir' );
    $fs   = $dirs ? ngxcp_opt_fs() : null;
    if ( $dirs && ! $fs ) {
        return;
    }
    /**
     * Filters how long an unused minified copy is kept, in seconds.
     *
     * @param int $age
     */
    $max_age = (int) apply_filters( 'ngxcp_minify_keep', 30 * DAY_IN_SECONDS );
    $cutoff  = time() - max( DAY_IN_SECONDS, $max_age );
    $left    = 0;
    foreach ( $dirs as $dir ) {
        foreach ( (array) $fs->dirlist( $dir, false ) as $name => $info ) {
            if ( ! preg_match( '/\.(?:css|js|json|words|skip|tmp)$/', $name ) ) {
                continue;
            }
            $mtime = isset( $info['lastmodunix'] ) ? (int) $info['lastmodunix'] : time();
            // Leftover temp files from a crash: an hour is plenty.
            $limit = '.tmp' === substr( $name, -4 ) ? time() - HOUR_IN_SECONDS : $cutoff;
            if ( $mtime < $limit ) {
                $fs->delete( $dir . '/' . $name );
            } else {
                $left++;
            }
        }
    }
    if ( ! $left && ! ngxcp_min_files_on() ) {
        wp_clear_scheduled_hook( NGXCP_MIN_GC_CRON );
    }
}
add_action( NGXCP_MIN_GC_CRON, 'ngxcp_min_gc' );
