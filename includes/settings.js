/* global jQuery, ngxcp_settings */
jQuery(function ($) {
    'use strict';

    /**
     * Show a status message: bold green with a check mark, or bold red with
     * a cross. Uses .text() so anything the server relayed (e.g. a
     * cache-status response header echoed back in the verdict) is inserted
     * as text, never parsed as HTML.
     *
     * @param {jQuery}  $out Target element.
     * @param {boolean} ok   Success or failure.
     * @param {string}  text Message.
     */
    function ngxcpStatus($out, ok, text) {
        $out.empty().append(
            $('<span/>').addClass(ok ? 'ngxcp-ok' : 'ngxcp-err').append(
                $('<span/>').addClass('ngxcp-icon').text(ok ? '\u2713' : '\u2717'),
                ' ',
                $('<span/>').text(text)
            )
        );
    }

    $('#ngxcp-cache-test').on('click', function () {
        var $btn = $(this),
            $out = $('#ngxcp-cache-test-result');
        $btn.prop('disabled', true);
        $out.text(ngxcp_settings.testing);

        $.post(ngxcp_settings.ajax_url, {
            action: 'ngxcp_cache_test',
            nonce: ngxcp_settings.test_nonce
        }).done(function (r) {
            if (r && r.success) {
                ngxcpStatus($out, true, r.data.message);
            } else {
                ngxcpStatus($out, false, (r && r.data && r.data.message) || 'Error');
            }
        }).fail(function () {
            ngxcpStatus($out, false, 'Request failed.');
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    /**
     * A button that adds a define to wp-config.php over AJAX.
     *
     * @param {string} id     Button id; the result goes in #<id>-result.
     * @param {string} action AJAX action.
     * @param {string} nonce  Nonce for it.
     * @param {string} [panel] Id of the block that holds the button and its
     *                         explanation: on success it is replaced by the
     *                         check mark line alone, as a reload would show.
     */
    function ngxcpConfigButton(id, action, nonce, panel) {
        $('#' + id).on('click', function () {
            var $btn = $(this),
                $out = $('#' + id + '-result');
            $btn.prop('disabled', true);
            $out.text(ngxcp_settings.working);

            $.post(ngxcp_settings.ajax_url, {
                action: action,
                nonce: nonce
            }).done(function (r) {
                if (r && r.success) {
                    // Update the UI directly rather than waiting for a refresh: the
                    // running PHP process booted before the define existed, so the
                    // button's server-side condition would still show it for a moment.
                    if (panel) {
                        $('#' + panel).replaceWith(
                            $('<p/>').addClass('ngxcp-ok').text('\u2713 ' + r.data.message)
                        );
                    } else {
                        ngxcpStatus($out, true, r.data.message);
                        $btn.remove();
                    }
                } else {
                    ngxcpStatus($out, false, (r && r.data && r.data.message) || 'Error');
                    $btn.prop('disabled', false);
                }
            }).fail(function () {
                ngxcpStatus($out, false, 'Request failed.');
                $btn.prop('disabled', false);
            });
        });
    }

    ngxcpConfigButton('ngxcp-cron-setup', 'ngxcp_cron_setup', ngxcp_settings.cron_nonce);
    ngxcpConfigButton('ngxcp-pll-cookie', 'ngxcp_pll_cookie', ngxcp_settings.pll_nonce, 'ngxcp-pll-cookie-panel');
});
