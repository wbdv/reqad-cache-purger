<?php
/**
 * Lazy load: images and iframes wait until the visitor scrolls near them.
 *
 * Uses the browser's own loading="lazy", so no script is needed and nothing
 * breaks when JavaScript is off or delayed. WordPress adds it to images in
 * post content only; this adds it to the rest of the page (theme, widgets,
 * page builders).
 *
 * The first images of the page (the logo, the main image) load at once:
 * they are on the first screen, and a lazy main image is shown later. A
 * lazy loading attribute on them is removed.
 *
 * YouTube videos can show a preview image until clicked: the iframe gets a
 * srcdoc with the video's thumbnail and a play button that opens the player,
 * so the iframe and the theme's styles for it stay as they are, and the
 * player (about 1 MB of scripts) loads only for visitors who play it.
 *
 * Left alone: images and iframes inside scripts, templates, <noscript> and
 * comments; those another lazy loader handles (data-src and similar);
 * fetchpriority="high"; data-no-lazy, skip-lazy and no-lazy; and the
 * exclusion lines.
 *
 * @package Nginx_Cache_Purger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Lazy load the page's images and iframes.
 *
 * @param string $html
 * @param array  $o    Plugin options.
 * @return string
 */
function ngxcp_opt_lazy_load( $html, array $o ) {
    $img     = (bool) $o['opt_lazy_img'];
    $iframe  = (bool) $o['opt_lazy_iframe'];
    $youtube = (bool) $o['opt_lazy_youtube'];
    $skip    = max( 0, (int) $o['opt_lazy_skip'] );
    $exclude = array_merge(
        array( 'data-no-lazy', 'skip-lazy', 'no-lazy', 'data-src', 'data-lazy', 'data-srcset', 'data-original', 'data-bg' ),
        ngxcp_opt_lines( $o['opt_lazy_exclude'] )
    );

    /**
     * Filters the lazy load exclusion lines (parts of an img or iframe tag).
     *
     * @param string[] $exclude
     */
    $exclude = (array) apply_filters( 'ngxcp_lazy_load_exclude', $exclude );

    $count = 0;

    return (string) preg_replace_callback(
        '#<(script|noscript|template|textarea)\b.*?</\1\s*>|<!--.*?-->|<(img|iframe)\b([^>]*)>#is',
        static function ( $m ) use ( $img, $iframe, $youtube, $skip, $exclude, &$count ) {
            if ( empty( $m[2] ) ) {
                return $m[0];
            }
            $tag   = $m[0];
            $attrs = $m[3];
            $a     = ngxcp_opt_parse_attrs( $attrs );
            $lazy  = isset( $a['loading'] ) && is_string( $a['loading'] ) ? strtolower( trim( $a['loading'] ) ) : '';

            if ( 'img' === strtolower( $m[2] ) ) {
                $count++;
                if ( ! $img ) {
                    return $tag;
                }
                if ( $count <= $skip ) {
                    // On the first screen: load at once.
                    return 'lazy' === $lazy ? '<img' . ngxcp_opt_strip_attr( $attrs, 'loading' ) . '>' : $tag;
                }
                $src = isset( $a['src'] ) && is_string( $a['src'] ) ? trim( $a['src'] ) : '';
                if ( '' !== $lazy || '' === $src || 0 === stripos( $src, 'data:' )
                    || ( isset( $a['fetchpriority'] ) && 'high' === strtolower( (string) $a['fetchpriority'] ) )
                    || ngxcp_opt_excluded( $tag, $exclude ) ) {
                    return $tag;
                }
                return '<img' . ngxcp_lazy_add_attr( $attrs, ' loading="lazy"' ) . '>';
            }

            if ( ( ! $iframe && ! $youtube ) || ngxcp_opt_excluded( $tag, $exclude ) ) {
                return $tag;
            }
            $new = $attrs;
            if ( $youtube && ! isset( $a['srcdoc'] ) ) {
                $new = ngxcp_lazy_youtube( $new, $a );
            }
            if ( $iframe && '' === $lazy ) {
                $new = ngxcp_lazy_add_attr( $new, ' loading="lazy"' );
            }
            return '<iframe' . $new . '>';
        },
        $html
    );
}

/**
 * Add an attribute at the end of a tag's attributes, before a closing "/".
 *
 * @param string $attrs
 * @param string $add   With its leading space.
 * @return string
 */
function ngxcp_lazy_add_attr( $attrs, $add ) {
    if ( preg_match( '#^(.*?)(\s*/)$#s', $attrs, $m ) ) {
        return $m[1] . $add . $m[2];
    }
    return $attrs . $add;
}

/**
 * Give a YouTube iframe a preview: its srcdoc shows the thumbnail and a play
 * button linking to the player, which then starts at once.
 *
 * Left as they are: playlists (videoseries), players a script controls (enablejsapi) and
 * videos that play by themselves (usually backgrounds). autoplay=1 alone is not
 * enough for that: browsers block it in an iframe unless the video is muted or
 * the iframe has allow="autoplay", and the visitor has to click anyway.
 *
 * @param string $attrs The iframe's attribute string.
 * @param array  $a     The same, parsed.
 * @return string
 */
function ngxcp_lazy_youtube( $attrs, array $a ) {
    $src = isset( $a['src'] ) && is_string( $a['src'] ) ? html_entity_decode( trim( $a['src'] ), ENT_QUOTES ) : '';
    if ( ! preg_match( '#^(?:https?:)?//(www\.youtube(?:-nocookie)?\.com|youtube\.com)/embed/([A-Za-z0-9_-]{11})(?:[?&](.*))?$#i', $src, $m )
        || 'videoseries' === strtolower( $m[2] ) ) {
        return $attrs;
    }
    $host  = strtolower( $m[1] );
    $id    = $m[2];
    $query = isset( $m[3] ) ? $m[3] : '';
    parse_str( $query, $q );
    $allow = isset( $a['allow'] ) && is_string( $a['allow'] ) ? $a['allow'] : null;
    $plays = ! empty( $q['autoplay'] ) && ( ! empty( $q['mute'] ) || false !== stripos( (string) $allow, 'autoplay' ) );
    if ( ! empty( $q['enablejsapi'] ) || $plays ) {
        return $attrs;
    }
    $q['autoplay'] = '1';
    $play          = 'https://' . ( 'youtube.com' === $host ? 'www.youtube.com' : $host ) . '/embed/' . $id . '?' . http_build_query( $q, '', '&' );
    $title         = isset( $a['title'] ) && is_string( $a['title'] ) ? html_entity_decode( $a['title'], ENT_QUOTES ) : '';
    /* translators: %s: video title */
    $label = '' !== $title ? sprintf( __( 'Play: %s', 'reqad-cache-purger' ), $title ) : __( 'Play video', 'reqad-cache-purger' );

    $doc = '<style>*{margin:0;padding:0;overflow:hidden}html,body{height:100%;background:#000}'
        . 'a,img{position:absolute;top:0;left:0;width:100%;height:100%}img{object-fit:cover}'
        . 'span{position:absolute;top:50%;left:50%;width:68px;height:48px;margin:-24px 0 0 -34px;border-radius:12px;background:rgba(0,0,0,.75);transition:background .2s}'
        . 'span:after{content:"";position:absolute;top:14px;left:27px;border-style:solid;border-width:10px 0 10px 18px;border-color:transparent transparent transparent #fff}'
        . 'a:hover span,a:focus span{background:#e00}</style>'
        . '<a href="' . esc_url( $play ) . '" aria-label="' . esc_attr( $label ) . '">'
        . '<img src="' . esc_url( 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg' ) . '" alt="' . esc_attr( $title ) . '"><span></span></a>';

    // Encoded in full (esc_attr would keep the &#038; of the link as it is).
    $attrs = ngxcp_lazy_add_attr( $attrs, ' srcdoc="' . htmlspecialchars( $doc, ENT_QUOTES, 'UTF-8' ) . '"' );

    // The player starts at the click only when the iframe allows autoplay.
    if ( null === $allow ) {
        $attrs = ngxcp_lazy_add_attr( $attrs, ' allow="autoplay; encrypted-media; picture-in-picture"' );
    } elseif ( false === stripos( $allow, 'autoplay' ) ) {
        $attrs = ngxcp_lazy_add_attr( ngxcp_opt_strip_attr( $attrs, 'allow' ), ' allow="' . esc_attr( rtrim( trim( $allow ), ';' ) . '; autoplay' ) . '"' );
    }
    return $attrs;
}
