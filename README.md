# Reqad Cache Purger for Nginx

[![License](https://img.shields.io/badge/license-GPL--2.0%2B-blue.svg?style=flat-square)](https://www.gnu.org/licenses/gpl-2.0.txt)

Purges the Nginx FastCGI cache when WordPress content changes - automatically on
publish, update, trash and delete, or site-wide from a button in the admin bar.

It works with nothing configured: the plugin sends an HTTP request to a `/purge`
location that Nginx handles, and the caching policy lives entirely in your Nginx
configuration. An optional Settings page adds page optimization, a list of pages
never to cache, a background cache warmer that can preload the whole site,
database cleanup, a purge-endpoint override and a cache self-test - all of which
you can ignore.

![The Settings page](assets/screenshot-1.png)

---

## Contents

- [Requirements](#requirements)
- [Installing the Nginx module](#installing-the-nginx-module)
- [Nginx configuration](#nginx-configuration)
- [Installing the plugin](#installing-the-plugin)
- [Verifying it works](#verifying-it-works)
- [What gets purged, and when](#what-gets-purged-and-when)
- [Page optimization](#page-optimization)
- [Never cache, warming and database cleanup](#never-cache-warming-and-database-cleanup)
- [Filters](#filters)
- [Purging behind a proxy or Cloudflare](#purging-behind-a-proxy-or-cloudflare)
- [Other caching plugins](#other-caching-plugins)
- [Troubleshooting](#troubleshooting)
- [Credits](#credits)
- [Changelog](#changelog)

---

## Requirements

| | |
|---|---|
| WordPress | 6.0 or newer |
| PHP | 7.4 or newer |
| Nginx | built with **ngx_cache_purge** - see below |
| WooCommerce | optional; product and product-category purging activates automatically |

### The Nginx module matters

This plugin needs [**nginx-modules/ngx_cache_purge**](https://github.com/nginx-modules/ngx_cache_purge)
- the actively maintained continuation of Piotr Sikora's original module, which
passed through torden's fork around 2017 and has been developed there ever since.

**The abandoned FRiCKLE repository will not work.** The admin-bar button clears
the site with a single wildcard request (`/purge/*`), and `purge_all` /
wildcard purging landed after FRiCKLE development stopped around 2015 - that
repository can only purge one exact key per request, and no longer compiles
against current Nginx.

If you have seen this described elsewhere as "the Torden fork", it is the same
lineage: one repository, handed on twice.

Check what you have:

```bash
nginx -V 2>&1 | tr ' ' '\n' | grep cache_purge
```

If that prints nothing, the module is missing. If it prints a path, confirm it is
the fork by testing a wildcard purge once configured (see
[Verifying it works](#verifying-it-works)) - the fork answers `200`, FRiCKLE
answers `404`/`412`.

---

## Installing the Nginx module

The module is compiled into Nginx; it cannot be added to an existing binary at
runtime. Some distributions ship it (`nginx-module-cache-purge`, or Nginx
built by hosting panels), otherwise rebuild Nginx with it:

```bash
git clone https://github.com/nginx-modules/ngx_cache_purge.git
cd /path/to/nginx-source
./configure --add-module=/path/to/ngx_cache_purge \
            ... your existing configure arguments ...
make && make install
```

Copy your existing arguments from `nginx -V` so you do not lose modules you
already depend on. `--add-dynamic-module=` works too if you prefer to load it
with `load_module`.

---

## Nginx configuration

Two pieces are needed: a FastCGI cache, and a `/purge` location. This is a
complete working example - replace `example.com` and the zone name `wpcache`.

### 1. In the `http` context

`fastcgi_cache_path` and `map` are only valid at `http` level. Files in
`conf.d/` are included inside `http`, so the top of your site's `.conf` file
works fine.

```nginx
fastcgi_cache_path /var/cache/nginx/wpcache levels=1:2 keys_zone=wpcache:100m
                   inactive=12h max_size=512m;

# Never cache for a visitor with a session-ish cookie.
map $http_cookie $wp_nc_cookie {
    default                     0;
    ~*wordpress_logged_in       1;
    ~*wp-postpass               1;
    ~*comment_author            1;
    ~*wordpress_no_cache        1;
    ~*woocommerce_items_in_cart 1;
    ~*woocommerce_cart_hash     1;
    ~*wp_woocommerce_session    1;
}

# Never cache these paths.
map $request_uri $wp_nc_uri {
    default                          0;
    ~*^/wp-admin                     1;
    ~*^/wp-.*\.php                    1;   # wp-login, wp-signup, wp-trackback, wp-cron, wp-comments-post, etc.
    ~*^/xmlrpc\.php                   1;
    ~*^/wp-json                       1;
    ~*^/feed                          1;
    ~*sitemap.*\.xml                  1;   # sitemap.xml and Yoast-style post-sitemap.xml / page-sitemap2.xml
    ~*^/purge                         1;
    ~*^/(cart|checkout|my-account)    1;
    ~*^/wc-api                        1;
    ~*^/store-api                     1;
}

map $request_method $wp_nc_method {
    default 1;
    GET     0;
    HEAD    0;
}

# Anything with a query string bypasses the cache. This covers ?wc-ajax=,
# ?add-to-cart=, ?preview=, ?s= without listing them, and keeps query strings
# out of the cache key - which is what wildcard purging needs.
map $query_string $wp_nc_query {
    default 1;
    ""      0;
}

map "$wp_nc_cookie$wp_nc_uri$wp_nc_method$wp_nc_query" $wp_skip_cache {
    default 1;
    "0000"  0;
}
```

### 2. The purge location, inside `server { }`

```nginx
# Purge endpoint. The plugin requests it over the site's own public hostname,
# so the request arrives from this server's public IP - not from 127.0.0.1.
location ~ ^/purge(/.*) {
    allow 127.0.0.1;
    allow ::1;
    allow 203.0.113.10;   # <- this server's own public IP
    deny  all;

    cache_purge_response_type json;
    fastcgi_cache_purge wpcache "$scheme$host$1";
}
```

The key expression here **must match `fastcgi_cache_key` exactly**, with `$1`
standing in for the path. If they differ, every purge answers `412` and nothing
is ever cleared.

### 3. The cached PHP location, inside `server { }`

```nginx
location ~ \.php$ {
    include         fastcgi_params;
    fastcgi_param   SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass    php-fpm;   # your upstream / socket

    # If a global open_file_cache is set, turn it off here: Nginx also caches
    # the descriptors of *cache* files, so after a purge unlinks a file it keeps
    # serving the deleted inode and purges appear to do nothing for up to
    # open_file_cache_valid seconds.
    open_file_cache             off;

    fastcgi_cache               wpcache;
    fastcgi_cache_key           "$scheme$host$request_uri";
    fastcgi_cache_methods       GET;
    fastcgi_cache_valid         200 301 302 12h;
    fastcgi_cache_valid         404 1m;
    fastcgi_cache_lock          on;
    fastcgi_cache_revalidate    on;
    fastcgi_cache_use_stale     error timeout updating invalid_header http_500 http_503;
    fastcgi_cache_background_update on;

    # WordPress sends "Cache-Control: no-cache, must-revalidate" on most pages;
    # without this nothing is ever stored. Set-Cookie is deliberately NOT
    # ignored, so a response that sets a cookie stays uncached.
    fastcgi_ignore_headers      Cache-Control Expires;

    fastcgi_cache_bypass        $wp_skip_cache;
    fastcgi_no_cache            $wp_skip_cache;
}
```

Add this while testing, then remove it:

```nginx
add_header X-FastCGI-Cache $upstream_cache_status always;
```

### Two mistakes worth avoiding

**Use `$request_uri`, not `$uri`, in the cache key.** WordPress vhosts route
everything through `try_files … /index.php`, which rewrites `$uri` to
`/index.php`. A key built on `$uri` collapses the entire site onto one cache
entry - every page serves whatever was cached first.

**Leave `$request_method` out of the key.** With it, `GET` and `HEAD` are stored
as separate entries, and since the plugin always purges with `GET`, the `HEAD`
copies can never be cleared. `fastcgi_cache_methods GET` plus a method-free key
lets a `HEAD` request be answered from the cached `GET` entry.

### Apply

```bash
mkdir -p /var/cache/nginx/wpcache
chown nginx:nginx /var/cache/nginx/wpcache
nginx -t && systemctl reload nginx
```

---

## Installing the plugin

**From a release zip** - *Plugins → Add New → Upload Plugin*, choose the zip,
*Install Now*, then *Activate*.

**From git**

```bash
cd wp-content/plugins
git clone https://github.com/wbdv/reqad-cache-purger.git
wp plugin activate reqad-cache-purger
```

There is nothing to configure in WordPress. The plugin derives the purge URL
from `home_url()`.

---

## Verifying it works

```bash
# 1. Caching. First request MISS, second HIT.
curl -sI https://example.com/ | grep -i x-fastcgi-cache
curl -sI https://example.com/ | grep -i x-fastcgi-cache

# 2. Single-entry purge.
curl -s https://example.com/purge/
# {"Key": "httpsexample.com/", "Status": "purged"}

# 3. Wildcard purge - fork-only. 200 means the fork; 404/412 means FRiCKLE.
curl -s "https://example.com/purge/*"

# 4. Bypasses. All of these must report BYPASS.
curl -sI -b "wordpress_logged_in_x=1" https://example.com/ | grep -i x-fastcgi-cache
curl -sI "https://example.com/?utm=x"                      | grep -i x-fastcgi-cache
curl -sI https://example.com/cart/                         | grep -i x-fastcgi-cache
```

Then edit a post and confirm its URL, the home page and its category archive all
go back to `MISS`.

A `412` from a purge means *"that key was not in the cache"* - normal for a page
nobody has requested yet, and the plugin treats it as success.

---

## What gets purged, and when

| Event | Purged |
|---|---|
| Admin-bar **Purge Nginx Cache** | Everything, in one wildcard request |
| Post/page updated | Its permalink, the home page, its post type archive, its public taxonomy archives |
| Post/page published, unpublished or trashed, or a published one moved to other categories/tags or given another date or order | Everything (see below) |
| Published post/page given a new address (slug, parent) | The old address too |
| Product saved (WooCommerce) | The above, plus the shop page |
| Post permanently deleted | Same set as above |
| Term created or edited (any public taxonomy) | Its archive and the home page |
| Term deleted | Its archive and the home page |
| Comment posted (visible), edited, approved, unapproved, spammed or trashed | The commented post's permalink, the home page and its archives |
| Theme switched | Everything |
| Nav menu, widgets or Customizer saved | Everything |

Post types that are not publicly viewable - menu items, revisions, WooCommerce
orders, most custom internal types - are skipped, since they were never cached.

**Why publishing purges everything.** A new or removed item can show up on any
page: a posts, portfolio or products grid built with Elementor, Avada or a Query
Loop block, a "recent posts" widget, related items. Nothing tells which pages
those are, so the whole cache goes. Edits of an item that stays published (and
keeps its categories) purge only its own paths. Sites that publish many times a
day can uncheck *Settings → Caching and purging → New or removed content*; then publishing
purges the same paths as an edit. The `ngxcp_purge_all_on_publish` filter wins
over the setting.

---

## Page optimization

Running Nginx as the only page cache means switching off the page cache of WP
Rocket, WP-Optimize and the like - and with it the reason many sites installed
them. *Settings → Page optimization* covers the common speed-ups instead. Every
option is off until you turn it on, applies only to visitors who are not logged
in, and purges the cache when saved.

| Option | What it does |
|---|---|
| **Delay JavaScript** | Scripts are not downloaded or run until the visitor scrolls, taps, presses a key or moves the mouse; then they run in page order, and `DOMContentLoaded` / `load` handlers still fire. A *Do not delay* box takes parts of file names or inline code, one per line. Use with caution and test the site: sliders and animations on the first screen often stay still until the visitor moves, so turning it on asks for confirmation first. |
| **Defer JavaScript** | External scripts get `defer`. Inline scripts after the first deferred one are deferred too (as `data:` URLs), so code that needs jQuery still runs after it. With Delay on, this applies to the scripts kept out of the delay. |
| **Minify** | Pages load minified copies of the site's own CSS and JavaScript files, saved in `wp-content/cache/ngxcp/min/` under names that change with the file, so browsers can keep them for ever. Files that are minified already are left alone, and so are scripts that work out their own address (webpack bundles). JavaScript keeps its line breaks, so code relying on automatic semicolons still works. Relative `url()`s in CSS are made absolute. A *Do not minify* box takes parts of file names. |
| **Unused CSS** | Each of the site's own stylesheets is cut down to the rules the page can use and put in the page in its place, so the page shows without waiting for CSS files. The full files then load in their original place after the page has loaded (the default), at the visitor's first interaction, or never. A rule is kept when every class, id, tag and attribute name its selector needs appears as a word in the page or in the page's own JavaScript files; fonts, `@import` and anything not understood are always kept. An *Always keep* box takes classes or their beginnings (`menu-open`, `slick-`), or CSS file names to keep whole. |
| **Lazy load** | Images and iframes get `loading="lazy"`, so the browser loads them when the visitor scrolls near them; no script is added. WordPress does this for images in post content only; this covers the theme, widgets and page builders too. The first images of the page (3 by default: the logo and the main image) load at once, and a `loading="lazy"` on them is removed. *YouTube* gives each YouTube iframe a `srcdoc` with the video's image and a play button: the player (about 1 MB of scripts) loads only when clicked, and the iframe and the theme's styles for it stay as they are. Left alone: images another lazy loader handles (`data-src`, `data-lazy` and similar), `fetchpriority="high"`, `data-no-lazy`, `skip-lazy`, `no-lazy`, and YouTube players that play by themselves (`autoplay=1` with `mute=1` or `allow="autoplay"`; without those the browser blocks the autoplay) or that a script controls (`enablejsapi`). A *Do not lazy load* box takes parts of the tag. |
| **Google Fonts** | The Google Fonts CSS and woff2 files are downloaded by a background job into `wp-content/cache/ngxcp/fonts/`; once there, the cache is purged and pages link to the local copy. The preconnect / dns-prefetch hints to Google are dropped. |
| **Remove** | The emoji script, the embed script, Dashicons for visitors (also when ThickBox asks for it) and jQuery Migrate. |

Things to know:

- Check in a private window. Add `?ngxcp_nooptimize=1` to any address to see the
  page exactly as WordPress made it.
- Scripts with `data-no-optimize`, `data-ngxcp-nodelay` or `data-ngxcp-nodefer`
  are always left alone.
- With Delay on, two CSS rules keep content visible that would otherwise wait for
  its script: the WooCommerce product gallery and Elementor entrance animations.
  Add more with the `ngxcp_delay_js_css` filter.
- Content that only JavaScript draws (sliders, some tabs) appears at the first
  interaction. Add those scripts to *Do not delay* if they are above the fold.
- Minified copies are made while a page is built, at most 2 seconds' worth per
  page. A page built before all its copies were ready is sent with
  `X-Accel-Expires: 0`, so nginx does not keep it (unless
  `fastcgi_ignore_headers` lists that header) and the next visit builds it
  again. Copies are never deleted on purge (a cached page may still link to
  one); a daily job removes copies no page has used for 30 days.
- Unused CSS keeps classes that scripts add later for common cases (state
  classes like `active` / `open` / `is-*`, the WooCommerce mini cart and notices,
  Swiper / Slick / Owl, lightboxes, Elementor popups, Contact Form 7 messages).
  It reads each stylesheet once and keeps the parsed rules in
  `wp-content/cache/ngxcp/ucss/`, cleaned up like the minified copies (so PHP
  must be able to write there directly); a 2-second budget per page build and
  `X-Accel-Expires: 0` work as for minifying. Stylesheets with
  `data-no-optimize` or `data-ngxcp-keepcss`, `media="print"` and other hosts are
  left alone. With *never*, check menus, popups, the cart and forms first.
- Uninstalling the plugin deletes `wp-content/cache/ngxcp/`.

---

## Never cache, warming and database cleanup

**Never cache** (*Settings → Caching and purging*). One address per line: a path
as in the address bar (`/contact/`) or a full URL; a line ending in `*` also
covers everything under it (`/events/*`). A trailing slash and letter case do
not matter. Matching pages are sent with `X-Accel-Expires: 0`, so nginx does not
keep them, with no change to the vhost (unless `fastcgi_ignore_headers` lists
that header). The warmer skips them. Changing the list purges everything.

**Cache warming** (*Settings → Cache warming*, off by default, needs a working
cron). Purged URLs are fetched again in the background, as an anonymous visitor,
so the next real visitor gets a `HIT`. After a full purge it warms either the
home page and the newest posts (15 by default), or the whole site - every
published page, post, product and other public item, the post type archives and
the category and tag pages that have items (up to 5,000 URLs, the
`ngxcp_warm_site_max_urls` filter). The home page and newest posts go first
either way. *Pages per minute* (5 by default, up to 60) sets the pace; a run
stops after 50 seconds and two runs never overlap. The *Queue* row shows how
many URLs are waiting and about how long they will take, and updates itself
every 30 seconds. When the queue is empty, *Warm the whole site now* queues
everything at once, for example after turning the warmer on.

**Database cleanup** (its own box at the bottom of the settings page). Counts and
deletes post revisions, auto-drafts older than a day, trashed posts, spam and
trashed comments, and expired transients. Tick the ones to delete and press
*Delete selected*: after one confirmation they are cleaned one after another and
each row is marked done (or with a cross) as it finishes. Items go through WordPress's own delete functions, so their meta,
terms and comments go with them; each request stops after about 20 seconds and
the page asks again until none are left. None of these items is shown to
visitors, so nothing is purged while it runs. It cannot be undone: have a backup.

---

## Filters

**`ngxcp_purge_endpoint`** - scheme and host the purge is sent to. Defaults to
`home_url()`. Use this when the site sits behind a CDN or proxy and the purge
must reach the origin directly:

```php
add_filter( 'ngxcp_purge_endpoint', function () {
    return 'https://origin.example.com';
} );
```

**`ngxcp_purge_sslverify`** - certificate verification on the purge request,
default `true`. Only disable it if the endpoint is reached over a hostname or IP
the certificate does not cover:

```php
add_filter( 'ngxcp_purge_sslverify', '__return_false' );
```

**`ngxcp_paths_for_post`** - the list of paths purged when a post changes:

```php
add_filter( 'ngxcp_paths_for_post', function ( $paths, $post ) {
    $paths[] = '/blog/';
    return $paths;
}, 10, 2 );
```

**`ngxcp_cache_status_headers`** - response headers read for the cache status,
most specific first. Defaults to `x-fastcgi-cache`, `x-cache-status`,
`x-proxy-cache`. These are also the headers registered with Site Health:

```php
add_filter( 'ngxcp_cache_status_headers', function ( $headers ) {
    array_unshift( $headers, 'x-my-cache' );
    return $headers;
} );
```

**`ngxcp_cookie_owners`** - cookie names (a trailing `*` = a prefix) and the
plugin that sets them, used by the self-test to say who stops a page from being
cached:

```php
add_filter( 'ngxcp_cookie_owners', function ( $owners ) {
    $owners['my_shop_*'] = 'My Shop plugin';
    return $owners;
} );
```

**`ngxcp_cache_conflicts`** - the list of conflicting caching plugins shown on the
Settings page. Return an empty array to silence the warning:

```php
add_filter( 'ngxcp_cache_conflicts', '__return_empty_array' );
```

**`ngxcp_purge_all_on_publish`** - whether publishing, unpublishing or
re-categorising an item purges the whole cache. Gets the setting's value, the
post, the new and the old status:

```php
// Only purge everything for products; posts purge their own paths.
add_filter( 'ngxcp_purge_all_on_publish', function ( $all, $post ) {
    return 'product' === $post->post_type;
}, 10, 2 );
```

**`ngxcp_optimize_skip`** - return `true` to leave a page as WordPress made it:

```php
add_filter( 'ngxcp_optimize_skip', function ( $skip ) {
    return $skip || is_page( 'checkout-test' );
} );
```

**`ngxcp_delay_js_exclude`** / **`ngxcp_defer_js_exclude`** - the exclusion
lines (parts of a script tag or its code), on top of the Settings boxes:

```php
add_filter( 'ngxcp_delay_js_exclude', function ( $lines ) {
    $lines[] = 'googletagmanager.com';
    return $lines;
} );
```

**`ngxcp_minify_exclude`** - the minify exclusion lines (parts of a `<link>` or
`<script>` tag), on top of the Settings box. `ngxcp_minify_time_budget` (seconds
per page build, default 2) and `ngxcp_minify_keep` (seconds an unused copy is
kept, default 30 days) tune the rest:

```php
add_filter( 'ngxcp_minify_exclude', function ( $lines ) {
    $lines[] = 'my-plugin/assets/';
    return $lines;
} );
```

**`ngxcp_unused_css_keep`** - class and id beginnings that Unused CSS always
keeps (the built-in list plus the Settings box). `ngxcp_unused_css_exclude`
(parts of a `<link>` tag that keep a stylesheet whole) and
`ngxcp_unused_css_time_budget` (seconds per page build, default 2) tune the rest:

```php
add_filter( 'ngxcp_unused_css_keep', function ( $keep ) {
    $keep[] = 'my-popup-';
    return $keep;
} );
```

**`ngxcp_lazy_load_exclude`** - the lazy load exclusion lines (parts of an
`<img>` or `<iframe>` tag), the built-in ones and the Settings box.

**`ngxcp_cache_exclude`** - the *Never cache* rules, each
`array( 'path' => '/contact/', 'prefix' => false )`:

```php
add_filter( 'ngxcp_cache_exclude', function ( $rules ) {
    $rules[] = array( 'path' => '/live-prices/', 'prefix' => true );
    return $rules;
} );
```

**`ngxcp_warm_site_paths`** and **`ngxcp_warm_site_max_urls`** - the paths queued
when the whole site is warmed, and their most (default 5,000).

**`ngxcp_delay_js_css`** - CSS added to pages whose scripts are delayed, to show
content that a script would otherwise reveal:

```php
add_filter( 'ngxcp_delay_js_css', function ( $css ) {
    return $css . '.my-slider{opacity:1!important}';
} );
```

---

## Purging behind a proxy or Cloudflare

By default the plugin sends the purge to your site's own address (`home_url()`).
When nginx serves the site directly - Cloudflare **grey-clouded** ("DNS only"),
or no CDN at all - that request loops straight back to nginx from the server's
own IP and everything works. Nothing to configure.

It breaks when the site is **orange-clouded** (Cloudflare "Proxied") or sits
behind any other reverse proxy. In the Cloudflare DNS panel the cloud icon next
to a record is the toggle: **orange = Proxied** (traffic runs through Cloudflare),
**grey = DNS only** (traffic goes straight to your origin). Only the orange case
is a problem.

With the site orange-clouded, `home_url()` no longer resolves to your server -
it resolves to Cloudflare. So the purge request leaves your box, crosses the
internet to Cloudflare, and only then comes back to your origin. Along the way:

- Cloudflare rewrites the source address, so the IP that finally reaches your
  `/purge` location may not be in its `allow` list → **403, purge silently
  fails**.
- Cloudflare's WAF or "Under Attack" mode can block the request before it ever
  reaches the origin.
- Even when it works, it is a pointless round-trip to Cloudflare to purge a
  cache that lives on the same machine.

### The fix: purge over localhost

Point the purge at `127.0.0.1` instead of the public hostname. The request never
leaves the server, never touches Cloudflare, and arrives from `127.0.0.1`, which
your `allow` list already trusts:

```php
// Send purges to nginx directly, bypassing the proxy in front of the site.
add_filter( 'ngxcp_purge_endpoint', function () {
    return 'http://127.0.0.1';
} );
add_filter( 'ngxcp_purge_sslverify', '__return_false' );
```

Two details make this reliable - miss either and the purge quietly does nothing:

1. **Use `http://`, not `https://`.** Over loopback plain HTTP is safe (it never
   leaves the machine), and it avoids a certificate-name mismatch: nginx would
   present the site's certificate, which is issued for the domain, not for
   `127.0.0.1`. (`ngxcp_purge_sslverify` → false covers the case where you must use
   https anyway.)

2. **Hardcode `https` in the purge location's key.** Your cache key is
   `"$scheme$host$request_uri"`, and real visitors store pages under `https…`.
   A purge arriving over `http://127.0.0.1` would otherwise build an `http…` key
   that never matches the stored `https…` entry. Pin the scheme so a localhost
   purge still hits the cached pages:

   ```nginx
   location ~ ^/purge(/.*) {
       allow 127.0.0.1;
       allow ::1;
       deny  all;

       cache_purge_response_type json;
       fastcgi_cache_purge wpcache "https$host$1";   # https, not $scheme
   }
   ```

   With the endpoint set to localhost you can drop the server's public IP from
   the `allow` list entirely - only loopback is needed.

If the proxy is not Cloudflare but a separate front-end (HAProxy, a TLS-
terminating nginx), the same fix applies: purge the origin directly over
`127.0.0.1` rather than the public hostname the proxy answers.

---

## Other caching plugins

**Do not run a second full-page cache.** WP Rocket, W3 Total Cache, WP Super
Cache, LiteSpeed Cache, WP Fastest Cache, Cache Enabler and friends all store
rendered HTML themselves. Nginx caches whatever PHP hands back, so its copy is a
copy of *their* copy - two caches, two lifetimes, two purge mechanisms, neither
aware of the other. When the plugin clears its cache, nginx happily keeps
serving the old page. Symptoms are intermittent stale content that survives a
purge and disappears when you clear the *other* plugin's cache.

Pick one layer:

* **Keep nginx** - switch page caching off in the other plugin. Its other
  features (minification, database cleanup, CDN, lazy-load) are fine to keep
  running alongside this plugin. Or use this plugin's own
  [page optimization](#page-optimization) instead.
* **Keep the plugin** - remove the `fastcgi_cache` directives from the vhost.

The Settings page detects the common ones and warns you. It reads each plugin's
own setting, so WP-Optimize, WP Fastest Cache, W3 Total Cache, Breeze,
Hummingbird or WP Rocket with page caching off - or LiteSpeed Cache on a server
that is not LiteSpeed - only get a short note. (WP Fastest Cache minifies and
combines files only while its page cache is on.) It also warns about
other nginx purgers (Nginx Helper, Nginx Cache, Proxy Cache Purge): not harmful,
just redundant.

Object caches - Redis Object Cache, Memcached, Docket Cache - are a different
layer entirely and work fine with this plugin. So do CDN and image plugins.

### Site Health

WordPress's **Tools → Site Health** page-cache test makes three anonymous
requests to the home page and looks for a known caching header. It recognises
`x-cache-status` and `x-proxy-cache` but not `x-fastcgi-cache`, so a correctly
configured site used to be reported as:

> Page cache is not detected but the server response time is OK

The plugin registers the header with core, so the test passes on its own. If you
prefer not to rely on that, emit the name core already knows:

```nginx
add_header X-Cache-Status $upstream_cache_status always;
```

Either header works - the plugin reads `X-FastCGI-Cache`, `X-Cache-Status` and
`X-Proxy-Cache`, in that order.

---

## Troubleshooting

**Nothing is ever cached (always `MISS`).** Check `X-Cache-Skip` /
`$wp_skip_cache`. Usual causes: a plugin setting a cookie on every response, a
missing `fastcgi_ignore_headers Cache-Control Expires`, or a query string on the
URL you are testing.

**Purges return `412` for pages that are definitely cached.** The key expression
in the `/purge` location does not match `fastcgi_cache_key`. Compare them
character by character. You can read the stored key straight out of a cache
file:

```bash
grep -a -m1 -o "KEY: [^\r]*" /var/cache/nginx/wpcache/*/*/* | head
```

**Purges return `403`.** The request is not coming from an address in the
`allow` list. The plugin calls the site's public hostname, so the source is
usually the server's own public IP. Behind Cloudflare (orange-clouded) or another
proxy the source becomes unpredictable - see
[Purging behind a proxy or Cloudflare](#purging-behind-a-proxy-or-cloudflare) for
the localhost fix.

**Purge answers `200` but pages stay stale.** A global `open_file_cache` is
holding descriptors of the deleted cache files - set `open_file_cache off;` in
the cached location.

**The whole site goes stale after one edit, or edits show up nowhere.** Almost
always `$uri` instead of `$request_uri` in the cache key.

**A menu, popup or slider looks wrong with Unused CSS on.** Its classes are added
by a script the page does not load at first. Add the class or its beginning to
*Always keep*; to find it, compare the page with `?ngxcp_nooptimize=1` in the
browser's inspector.

**Images in a slider show late or with the wrong height with Lazy load on.** The
slider measures its images before they load. Add a class of the slider or the
file name to *Do not lazy load*, or raise *Load the first ... images*.

**A page on *Never cache* still shows `HIT`.** The vhost's
`fastcgi_ignore_headers` lists `X-Accel-Expires`; take it out of that line.

**The self-test says a page sets `PHPSESSID`.** A plugin starts a PHP session
for every visitor, and Nginx never caches a page that sets a cookie. The test
names the plugin and the file and line that call `session_start()`: change that
plugin's setting, or ask its author to start the session only where it is
needed.

**Nothing happens at all.** Enable `WP_DEBUG` and `WP_DEBUG_LOG`; every attempt
is written to `wp-content/debug.log` prefixed with `NGXCP:`, including the URL and
the HTTP status.

---

## Credits

Originally based on [olvy-cache-purger](https://github.com/olvycloud/olvy-cache-purger)
by Olvy Cloud, released under GPL-2.0+. This fork rewrites the purge logic,
fixes several correctness and security issues, and adds documentation. Thanks to
the original authors for the starting point.

---

## Changelog

### 1.3.1

* **Message after saving.** The settings page says when the save purged the
  whole Nginx cache, or why the purge failed.
* **YouTube with `autoplay=1`.** The click-to-play preview skipped every
  autoplay video. Browsers block autoplay unless the video is muted or the
  iframe has `allow="autoplay"`, so the others now get the preview too.

### 1.3.0

* **Minify CSS and JavaScript.** Minified copies live in
  `wp-content/cache/ngxcp/min/` beside the originals and are removed after 30
  days unused, so cached pages that still point at them keep working.
* **Unused CSS.** Each page gets only the CSS rules it uses inline; the full
  files load after the page (or on interaction, or never). *Always keep* holds
  classes that scripts add later.
* **Lazy load.** Native `loading="lazy"` on images and iframes, the first images
  of each page left eager, and a click-to-play facade for YouTube embeds. See
  the `ngxcp_lazy_load_exclude` filter.
* **Never cache.** Addresses (or prefixes ending in `*`) answered with
  `X-Accel-Expires: 0`; see the `ngxcp_cache_exclude` filter.
* **Whole-site preload.** After a full purge the warmer can queue every page,
  post, product and term archive (`ngxcp_warm_site_paths`,
  `ngxcp_warm_site_max_urls`), at a set number of pages a minute. The Queue row
  shows what is left and refreshes itself.
* **Database cleanup.** Revisions, old auto-drafts, trashed posts, spam and
  trashed comments and expired transients: tick, delete, and each kind is marked
  done as it finishes. Nothing is purged while it runs.
* **Session tracer.** When the self-test sees a `PHPSESSID` cookie it names the
  plugin and the file and line that start the session.
* A new date or menu order of a published item purges everything (lists sort by
  them); a new address also purges the old one.
* Delay JavaScript asks for confirmation, since first-screen sliders often stay
  still until the visitor moves.
* Multisite: the wp-config.php buttons need `manage_network_options`.

### 1.2.0

* **Page optimization.** New Settings section: delay or defer JavaScript, serve
  Google Fonts from the site, and remove the emoji script, the embed script,
  Dashicons for visitors and jQuery Migrate. All off by default, visitors only,
  and saving a change purges the cache. See [Page optimization](#page-optimization).
* **Publishing purges everything.** Publishing, unpublishing or trashing an item,
  or moving a published one to other categories or tags, purges the whole cache,
  since builder grids, widgets and related-items blocks can list it on any page.
  On by default; *Settings → Purging* or the `ngxcp_purge_all_on_publish` filter
  turns it off.
* Saving a post also purges its post type archive (the posts page for posts).
* **Polylang.** With Polylang active, a button adds
  `define( 'PLL_COOKIE', false );` to wp-config.php: Polylang's language cookie
  otherwise stops Nginx from caching the first page of every visit.
* The conflict warning reads each cache plugin's own page-cache setting, so a
  plugin installed with page caching off only gets a short note.
* The WP-Cron setup line ignores an `ea-php` / `alt-php` handler left in
  `.htaccess` after a cPanel move when that PHP is not installed.
* Settings page redesign: shorter texts, plain ✓ / ✗ results, the self-test
  result beside its button, and the plugin version in the footer.

### 1.1.2

* **Self-test explains a page that is never cached.** It lists the cookies the
  page sets for anonymous visitors, with the plugin that sets them when known
  (CleanTalk, WooCommerce, Polylang, WPML, cookie banners...): Nginx never
  caches a response that sets a cookie. Extend the list with the
  `ngxcp_cookie_owners` filter.
* It warns about `Vary: Cookie`, which makes Nginx keep one copy per set of
  cookies, so visitors with analytics or consent cookies almost never hit.
* With `X-Cache-Skip: 0` but no cache status, it says the PHP location serving
  the page has no cache directives (a vhost with more than one PHP location).
* It names a PHP-level page cache that answered instead (WP-Optimize,
  LiteSpeed Cache, Cache Enabler; filter `ngxcp_plugin_cache_headers`).
* The WP-Cron setup line uses the site's own PHP version and logs to
  `~/logs/<domain>-cron.log`.

### 1.1.1

* **Conflict warning.** The Settings page now warns when another full-page cache
  plugin is active (WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache
  and a dozen others), or when an unidentified `advanced-cache.php` drop-in is
  loaded with `WP_CACHE` on. Stacking two page caches produces stale pages that
  no single purge can fix.
* A quieter notice for other Nginx purgers (Nginx Helper, Nginx Cache, Proxy
  Cache Purge) - redundant rather than harmful.
* **Site Health fix.** Core's page-cache test reported "Page cache is not
  detected" on correctly configured sites, because its header list does not
  include `x-fastcgi-cache`. The plugin registers the header via
  `site_status_page_cache_supported_cache_headers`, which also clears the
  companion "a page cache plugin was not detected" line.
* The self-test and warmer now read `X-Cache-Status` and `X-Proxy-Cache` as well
  as `X-FastCGI-Cache`; the list is filterable via `ngxcp_cache_status_headers`.
* Settings page polish: a requirements note at the top (nginx + the
  `ngx_cache_purge` module), the conflict warning is now a red `WARNING` box, the
  WP-Cron panel shows a green confirmation and hides the crontab instructions
  once the worker has run within the last 3 minutes, and the page footer links to
  the setup guide and a GitHub star instead of the default WordPress credit.

### 1.1.0

* **Optional background cache warmer.** When enabled, purged URLs are re-fetched
  on a cron tick so the next visitor gets a HIT instead of paying for the MISS. A
  full purge warms a bounded set - the home page plus recent posts, capped by a
  setting - never the whole sitemap at once. Off by default.
* **Settings page** (Settings → Nginx Cache Purger): warmer toggle, purge
  endpoint / SSL-verify overrides, a WP-Cron panel (detect + optionally add
  `DISABLE_WP_CRON` to `wp-config.php`, plus the system-cron line and a last-run
  canary), and a one-click cache self-test using the `X-FastCGI-Cache` header.
* Endpoint and SSL-verify are now settable from the page as well as the filters;
  a code filter still wins.
* **Settings** link on the plugin's row in the Plugins list.
* Everything is optional - with nothing configured the plugin behaves exactly as
  in 1.0.x.

### 1.0.2

* New purge triggers: a new or edited comment - and approve / unapprove / spam /
  trash of an existing one - now purges the post it belongs to.
* Theme switch, nav-menu edits, widget changes and Customizer saves purge the
  whole cache, since they restyle or re-populate every page.
* Several site-wide triggers firing in a single request collapse into one
  wildcard purge instead of many.

### 1.0.1

* **Security:** the purge URL is built from `home_url()` instead of the
  client-supplied `Host` header, which could be spoofed to make the site issue
  an outbound request to an attacker-chosen host.
* **Security:** SSL verification on the purge request is on by default, with the
  `ngxcp_purge_sslverify` filter for setups that need it off.
* Purging a post now also clears the home page, its taxonomy archives and - for
  products - the shop page, instead of only its own permalink.
* Unpublishing, trashing and permanently deleting a post now purge; previously
  only transitions *to* `publish` did, so content pulled offline stayed cached.
* Deleting a term now purges. `delete_term` fires after the term is gone, so the
  old handler's `get_term()` returned null and it always bailed out.
* Term purging covers every public taxonomy, not just `product_cat`.
* Purges are skipped for post types that are not publicly viewable, instead of
  firing an HTTP request for every menu item and WooCommerce order.
* A `412` response (key not in cache) is treated as success rather than an error.
* The admin-bar button now reports through a WordPress notice instead of a
  JavaScript `alert()`, with a working spinner.
* The front-end admin-bar button works; its script was only ever loaded in
  wp-admin.
* Added the `ngxcp_purge_endpoint`, `ngxcp_purge_sslverify` and `ngxcp_paths_for_post`
  filters.

### 1.0.0

* Initial release: admin-bar purge button, automatic purging on post save, and
  WooCommerce product/category purging.
