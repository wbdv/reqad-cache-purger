=== Reqad Cache Purger for Nginx ===
Contributors: wbdv
Tags: nginx, cache, purge, fastcgi, woocommerce
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPL-2.0+
License URI: http://www.gnu.org/licenses/gpl-2.0.txt

Purges the Nginx FastCGI cache when content changes - automatically on publish, update and delete, or site-wide from the admin bar.

== Description ==

Reqad Cache Purger keeps an Nginx FastCGI page cache in step with WordPress. It
adds a "Purge Nginx Cache" button to the admin bar for clearing the whole site,
and purges the affected pages by itself whenever content changes.

It works with nothing configured: the plugin sends an HTTP request to a `/purge`
location that Nginx handles, and the caching policy itself lives entirely in
your Nginx configuration. A Settings page exists for the optional extras - page
optimization, pages that are never cached, a background cache warmer that can
preload the whole site, database cleanup, a purge-endpoint override for sites
behind a proxy, and a cache self-test - but you can ignore all of it.

**What it purges**

* Admin-bar button - the entire cache, in a single wildcard request.
* A post or page updated - its permalink, the home page, its post type archive
  and its public taxonomy archives.
* A post or page published, unpublished or trashed, or a published one moved to
  other categories or tags or given another date or order - the entire cache, because any page may list it (a
  posts or products grid, a "recent posts" widget). Sites that publish many
  times a day can turn this off under Settings > Caching and purging; then only the pages
  above are purged.
* A WooCommerce product - the above, plus the shop page.
* A published post or page given a new address (slug or parent) - the old
  address too.
* A term created, edited or deleted in any public taxonomy - its archive and the
  home page.

Post types with no front-end URL (menu items, revisions, WooCommerce orders and
similar) are skipped, because they were never cached in the first place.

**Page optimization**

Nginx should be the only page cache, so the plugin offers the speed-ups people
usually keep a cache plugin for. All are off until you turn them on, and they
apply to visitors only: logged-in users see pages unchanged.

* Delay JavaScript - scripts load at the visitor's first scroll, tap, key press
  or mouse move, in their original order. A box lists the scripts to leave alone.
  Use with caution and test your site: sliders and animations on the first
  screen often stay still until the visitor moves.
* Defer JavaScript - scripts run after the page is parsed, inline scripts
  included, so code that needs jQuery still finds it.
* Minify CSS and JavaScript - pages load smaller copies of the site's own
  files, made once and kept in wp-content/cache/ngxcp/min.
* Unused CSS - each page carries only the CSS it uses, so it shows without
  waiting for CSS files. The full files load after the page (or never).
* Lazy load - images and iframes load when the visitor scrolls near them,
  by the browser itself, with no script. The first images of the page (the logo
  and the main image) load at once. YouTube videos can show their image and load
  the player only when clicked.
* Google Fonts - downloaded in the background and served from this site.
* Remove the emoji script, the embed script, Dashicons for visitors and
  jQuery Migrate.

Add `?ngxcp_nooptimize=1` to any address to see the page without them.

**More tools**

* Never cache - a list of addresses Nginx should not keep (`/contact/`, or
  `/events/*` for everything under it). No change to the Nginx configuration.
* Cache warming - purged pages are fetched again in the background, so visitors
  find them cached. After a full purge it warms the home page and the newest
  posts, or the whole site (preload): every page, post, product and category,
  at a set number of pages a minute.
* Database cleanup - deletes post revisions, old auto-drafts, trashed posts,
  spam and trashed comments, and expired transients: tick what to delete and
  each one is marked done as it finishes.

**Requirements**

This plugin does not cache anything itself - Nginx does. It requires Nginx built
with the ngx_cache_purge module from https://github.com/nginx-modules/ngx_cache_purge
- the actively maintained continuation of Piotr Sikora's original module, which
passed through torden's fork around 2017. If you have seen it called "the Torden
fork", that is the same lineage.

The abandoned FRiCKLE repository will not work: the admin-bar button clears the
site with a single wildcard request, and wildcard purging landed after FRiCKLE
development stopped around 2015.

Check yours with:

    nginx -V 2>&1 | tr ' ' '\n' | grep cache_purge

Full Nginx configuration, including a tested FastCGI cache setup with
WooCommerce-safe bypass rules, is in README.md in the plugin folder.

== Installation ==

= 1. Nginx =

You need a working FastCGI cache and a purge location. Minimal version - see
README.md for the complete configuration:

In the `http` context (the top of your site's file in `conf.d/` is fine):

    fastcgi_cache_path /var/cache/nginx/wpcache levels=1:2 keys_zone=wpcache:100m
                       inactive=12h max_size=512m;

In `server { }`:

    location ~ ^/purge(/.*) {
        allow 127.0.0.1;
        allow ::1;
        allow 203.0.113.10;   # this server's own public IP
        deny  all;

        cache_purge_response_type json;
        fastcgi_cache_purge wpcache "$scheme$host$1";
    }

In the PHP location:

    open_file_cache          off;
    fastcgi_cache            wpcache;
    fastcgi_cache_key        "$scheme$host$request_uri";
    fastcgi_cache_methods    GET;
    fastcgi_cache_valid      200 301 302 12h;
    fastcgi_ignore_headers   Cache-Control Expires;

Three things that catch people out:

* Use `$request_uri`, not `$uri`, in the cache key. WordPress routes everything
  through `try_files ... /index.php`, so `$uri` becomes `/index.php` and the
  whole site collapses onto one cache entry.
* Leave `$request_method` out of the key, and set `fastcgi_cache_methods GET`.
  Otherwise GET and HEAD are stored separately and the HEAD copies can never be
  purged.
* If you set a global `open_file_cache`, turn it off in the cached location.
  Nginx caches the descriptors of cache files too, so purges appear to do
  nothing for up to `open_file_cache_valid` seconds.

The key expression in the purge location must match `fastcgi_cache_key` exactly,
with `$1` in place of the path. If they differ, every purge returns 412.

Then:

    nginx -t && systemctl reload nginx

= 2. The plugin =

1. Upload the `reqad-cache-purger` folder to `wp-content/plugins/`, or install
   the zip through Plugins > Add New > Upload Plugin.
2. Activate it through the Plugins menu.

There is nothing to configure. The purge URL is derived from your site address.

= 3. Check it =

    curl -sI https://example.com/ | grep -i x-fastcgi-cache   # MISS
    curl -sI https://example.com/ | grep -i x-fastcgi-cache   # HIT
    curl -s  https://example.com/purge/                       # {"Status": "purged"}
    curl -s  "https://example.com/purge/*"                    # 200 = correct module

Add `add_header X-FastCGI-Cache $upstream_cache_status always;` while testing.

== Frequently Asked Questions ==

= Does this plugin cache my pages? =

No. Nginx does the caching; this plugin only tells it what to throw away.

= Why doesn't it work with the FRiCKLE ngx_cache_purge module? =

That module purges one exact key per request and has no wildcard support, so the
"purge everything" button cannot work. It has also been unmaintained since 2015
and no longer builds against current Nginx. Use
https://github.com/nginx-modules/ngx_cache_purge instead.

= Purges return 403. =

The request is not reaching Nginx from an address in your `allow` list. The
plugin calls the site's own public hostname, so the source address is normally
the server's public IP - not 127.0.0.1. Behind a proxy that sets
`real_ip_header`, `$remote_addr` becomes the visitor's address instead; in that
case point the plugin at your origin with the `ngxcp_purge_endpoint` filter.

= Purges return 412. =

412 means "this key was not in the cache". For a page nobody has requested yet
that is normal and the plugin treats it as success. If it happens for pages that
are definitely cached, your purge-location key expression does not match
`fastcgi_cache_key`.

= Nothing happens when content changes. =

Enable `WP_DEBUG` and `WP_DEBUG_LOG`. Every purge attempt is logged to
`wp-content/debug.log` with an `NGXCP:` prefix, including the URL and HTTP status.

= Can I change where purge requests are sent? =

Yes, with the `ngxcp_purge_endpoint` filter. `ngxcp_purge_sslverify` controls
certificate verification, and `ngxcp_paths_for_post` controls which paths are
purged when a post changes. See README.md.

= Does it work with WooCommerce? =

Yes. Product and product-category purging switch on automatically. Make sure
your Nginx bypass rules exclude cart, checkout, my-account and the WooCommerce
session cookies - the configuration in README.md does.

= Can I use it with WP Rocket, W3 Total Cache or LiteSpeed Cache? =

Not for page caching, no. Those plugins store rendered HTML themselves, and
Nginx then caches *their* output - two caches with two lifetimes and two purge
mechanisms that know nothing about each other, so pages go stale in ways no
single purge fixes. Turn page caching off in the other plugin (its minification,
database and CDN features are fine to keep), or drop the fastcgi_cache
directives from your vhost and let that plugin do the caching. The Settings page
warns you when it detects one with page caching on.

Object caches such as Redis Object Cache work fine - they are a different layer.

= Something stops working with Delay JavaScript on. =

Add part of the script's file name, or a word from the inline script, to the
"Do not delay" box under Settings > Page optimization, one per line. To compare,
open the page in a private window with `?ngxcp_nooptimize=1` added to the address.

= Something looks wrong with Unused CSS on. =

Usually a menu, popup or slider whose classes a script adds later. Add the class,
or its beginning (for example `menu-open` or `slick-`), to the "Always keep" box,
or the name of a CSS file to keep that file whole. With "after the page has
loaded" chosen, such styles still arrive a moment later.

= Images in a slider show late or with the wrong height with Lazy load on. =

Some sliders measure their images before they have loaded. Add part of the
image tag (a class name of the slider, or the file name) to the "Do not lazy
load" box, or raise "Load the first ... images".

= How do I keep one page out of the cache? =

Add its address to "Never cache" under Settings > Caching and purging. The page
is sent with `X-Accel-Expires: 0`, so Nginx does not keep it, unless the vhost's
`fastcgi_ignore_headers` lists that header.

= Polylang pages are never cached. =

Polylang sets a `pll_language` cookie on the first visit, and Nginx does not
cache a page that sets a cookie. With Polylang active, the Settings page has a
button that adds `define( 'PLL_COOKIE', false );` to wp-config.php. The language
then comes from the URL only.

= Site Health says "Page cache is not detected". =

Core's test looks for a fixed list of caching headers and does not know
`x-fastcgi-cache`. The plugin registers the header with core, so the test should
pass once this plugin is active. If it still does not, either the cache status
header is missing from your vhost, or the home page is being bypassed - run the
cache self-test on the Settings page to see which. You can also emit the name
core already knows: `add_header X-Cache-Status $upstream_cache_status always;`.

== Screenshots ==

1. Caching and purging: purge everything on publish, the Never cache list, and the start of page optimization (delay and defer JavaScript).
2. Page optimization: minify, unused CSS, lazy load, local Google Fonts and script cleanup.
3. Cache warming: preload the whole site at a set number of pages a minute, with the queue updating by itself.
4. Database cleanup: tick what to delete, then each kind is marked done as it finishes.

== Changelog ==

= 1.3.1 =
* Improved: after saving the settings, the message says when the whole Nginx
  cache was purged, or why it could not be.
* Fixed: the YouTube option skipped videos with autoplay=1 even when the browser
  would not let them start by themselves. They now show their picture until
  clicked. Videos that can autoplay (mute=1 or allow="autoplay") are left alone.

= 1.3.0 =
* New: Minify CSS and JavaScript. Minified copies are kept beside the
  originals and old ones are removed after 30 days unused.
* New: Unused CSS - each page gets only the CSS rules it uses, and the full
  files load after the page. An "Always keep" box keeps classes added by
  scripts (menus, popups, sliders).
* New: Lazy load for images and iframes, with the browser's own loading="lazy"
  (no script). The first images of each page still load at once, and YouTube
  videos show their picture until clicked.
* New: Never cache - a list of addresses Nginx should never cache.
* New: Cache warming can preload the whole site after a full purge, at a set
  number of pages a minute. The Queue row shows what is left and updates by
  itself; "Warm the whole site now" starts it by hand.
* New: Database cleanup - tick post revisions, old auto-drafts, trashed posts,
  spam and trashed comments or expired transients and delete them in one go.
* The self-test names the plugin and the file that starts a PHP session
  (PHPSESSID cookie), which stops Nginx from caching.
* Changing the date or order of a published item purges the whole cache, as
  lists sort by them. Changing its address also purges the old address.
* Delay JavaScript asks for confirmation: sliders on the first screen often
  stay still until the visitor moves.
* Multisite: the wp-config.php buttons are for network admins only.

= 1.2.0 =
* New: Page optimization settings - delay or defer JavaScript, serve Google
  Fonts from the site, and remove the emoji script, the embed script, Dashicons
  for visitors and jQuery Migrate. All off by default and only for visitors who
  are not logged in. Saving a change purges the cache.
* New: publishing, unpublishing or trashing an item, or moving a published one to
  other categories or tags, purges the whole cache, since builder grids, widgets
  and related-items blocks can list it on any page. On by default; turn it off
  under Settings > Purging or with the `ngxcp_purge_all_on_publish` filter.
* Saving a post also purges its post type archive (the posts page for posts).
* New: with Polylang active, a button adds `define( 'PLL_COOKIE', false );` to
  wp-config.php. Polylang's language cookie otherwise stops Nginx from caching
  the first page of every visit.
* The conflict warning reads each cache plugin's own setting. WP-Optimize, WP
  Fastest Cache, W3 Total Cache, Breeze, Hummingbird and WP Rocket with page
  caching off, or LiteSpeed Cache on a server that is not LiteSpeed, get a short
  note instead of a warning.
* The WP-Cron setup line ignores an ea-php or alt-php handler left in .htaccess
  after a cPanel move when that PHP is not installed.
* Settings page redesign: shorter texts, plain ✓ / ✗ results, the self-test
  result beside its button, and the plugin version in the footer.

= 1.1.2 =
* The cache self-test now says why a page is never cached: it names the cookies
  the page sets for visitors who are not logged in (and the plugin that sets
  them, when known - CleanTalk, WooCommerce, Polylang, WPML, cookie banners...),
  since Nginx never caches a page that sets a cookie.
* It also warns about "Vary: Cookie", which makes Nginx keep a copy per set of
  cookies, so real visitors almost never get a cached page.
* When the vhost's cache rules let a page through but no cache status comes
  back, it says the PHP location serving the page has no cache directives
  (common with a second WordPress in a folder).
* The self-test names the page cache plugin that answered when the page came
  from a PHP-level cache (WP-Optimize, LiteSpeed Cache, Cache Enabler).
* The WP-Cron setup line uses the PHP version the site runs and logs to
  ~/logs/<domain>-cron.log.

= 1.1.1 =
* New: the Settings page warns when another full-page cache plugin is active
  (WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache and others), or
  when an unidentified advanced-cache.php drop-in is loaded. Two page caches
  stacked on each other cause stale pages that a purge cannot fix.
* New: also warns, less loudly, about other Nginx purgers.
* Fixed: WordPress Site Health reported "Page cache is not detected" on properly
  configured sites, because core does not know the X-FastCGI-Cache header. The
  plugin now registers it.
* The cache self-test and warmer accept X-Cache-Status and X-Proxy-Cache as well
  as X-FastCGI-Cache.
* Settings page polish: a requirements note, the conflict warning shown as a red
  WARNING box, a WP-Cron panel that confirms (and hides its setup steps) once the
  worker has run in the last 3 minutes, and footer links to the setup guide and a
  GitHub star.

= 1.1.0 =
* New: optional background cache warmer. When enabled, purged URLs are re-fetched
  on a cron tick so visitors keep hitting cached pages. A full purge warms a
  bounded set (home page + recent posts), never the whole sitemap at once.
* New: Settings page (Settings -> Nginx Cache Purger) - toggle the warmer, set a
  purge-endpoint / SSL-verify override, a WP-Cron panel that can add
  DISABLE_WP_CRON to wp-config.php and shows the last worker run, and a one-click
  cache self-test built on the X-FastCGI-Cache header.
* The purge endpoint and SSL-verify can now be set from the Settings page as well
  as the filters; a code filter still wins.
* New: Settings link on the plugin's row in the Plugins list.
* All optional - with nothing configured the plugin behaves exactly as before.

= 1.0.2 =
* New purge triggers: a new or edited comment (and approve/unapprove/spam/trash)
  now purges the post it belongs to.
* Theme switch, nav-menu changes, widget changes and Customizer saves now purge
  the whole cache, since they affect every page.
* Multiple site-wide triggers firing in one request collapse into a single
  wildcard purge.

= 1.0.1 =
* Security: the purge URL is built from the site address instead of the
  client-supplied Host header, which could be spoofed into making the site issue
  an outbound request to an attacker-chosen host.
* Security: SSL verification on the purge request is enabled by default, with
  the `ngxcp_purge_sslverify` filter for setups that need it off.
* Purging a post now also clears the home page, its taxonomy archives and, for
  products, the shop page - previously only its own permalink.
* Unpublishing, trashing and permanently deleting a post now purge. Previously
  only transitions to `publish` did, so content pulled offline stayed cached.
* Deleting a term now purges; the old handler always bailed out because
  `delete_term` fires after the term is already gone.
* Term purging covers every public taxonomy, not only `product_cat`.
* Post types that are not publicly viewable no longer trigger purge requests.
* A 412 response (key not in cache) counts as success instead of an error.
* The admin-bar button reports through a WordPress notice instead of a
  JavaScript alert, with a working spinner.
* Fixed the front-end admin-bar button, whose script only loaded in wp-admin.
* Added the `ngxcp_purge_endpoint`, `ngxcp_purge_sslverify` and `ngxcp_paths_for_post`
  filters.

= 1.0.0 =
* Initial release: admin-bar purge button, automatic purging on post save, and
  WooCommerce product and product-category purging.

== Upgrade Notice ==

= 1.3.1 =
The settings page says when a save purged the cache, and the YouTube option
works on more videos.

= 1.3.0 =
Adds minify, unused CSS, lazy load, Never cache, whole-site preload and
database cleanup. All off by default.

= 1.2.0 =
Publishing or unpublishing content now purges the whole cache by default
(Settings > Purging turns it off). Adds optional page optimization: delay or
defer JavaScript, local Google Fonts.

= 1.1.1 =
Fixes the Site Health "Page cache is not detected" warning and adds a conflict
warning when another page cache plugin is active.

= 1.1.0 =
Adds an optional background cache warmer and a Settings page. Existing behaviour
is unchanged unless you turn these on.

= 1.0.2 =
Adds comment, theme, menu, widget and Customizer purge triggers.

= 1.0.1 =
Fixes a spoofable Host header used to build the outbound purge URL, enables SSL
verification, and purges the home page and archives - not just the edited post.
