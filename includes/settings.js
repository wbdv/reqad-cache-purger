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

    // Delay JavaScript: ask before turning it on. Cancel, Esc or a click
    // outside the box leave it off.
    var dlg = document.getElementById('ngxcp-delay-warning'),
        $delay = $('#ngxcp-opt-delay-js');
    if (dlg && typeof dlg.showModal === 'function') {
        $delay.on('change', function () {
            if (this.checked) {
                dlg.returnValue = '';
                dlg.showModal();
            }
        });
        $('#ngxcp-delay-warning-ok').on('click', function () {
            dlg.close('ok');
        });
        $('#ngxcp-delay-warning-cancel').on('click', function () {
            dlg.close('cancel');
        });
        dlg.addEventListener('click', function (e) {
            var r = dlg.getBoundingClientRect();
            if (e.target === dlg && (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom)) {
                dlg.close('cancel');
            }
        });
        dlg.addEventListener('close', function () {
            if (dlg.returnValue !== 'ok') {
                $delay.prop('checked', false);
            }
            $delay.trigger('focus');
        });
    }

    /**
     * Fill in a translated string: %s, %1$s, %2$s.
     *
     * @param {string} text
     * @param {Array}  args
     * @return {string}
     */
    function ngxcpFormat(text, args) {
        var i = 0;
        return text.replace(/%(?:(\d)\$)?s/g, function (m, n) {
            return String(args[n ? n - 1 : i++]);
        });
    }

    // Database cleanup: tick the kinds, confirm once, then clean them one
    // after another. Each kind is deleted in runs of about 20 seconds until
    // nothing is left, and its row is marked as it starts and ends.
    var $dbForm = $('#ngxcp-db-form'),
        $dbSubmit = $('#ngxcp-db-submit'),
        $dbSummary = $('#ngxcp-db-summary'),
        dbBusy = false;

    function dbChecked() {
        return $dbForm.find('.ngxcp-db-check:checked:enabled');
    }

    $dbForm.on('change', '.ngxcp-db-check', function () {
        $dbSubmit.prop('disabled', dbBusy || dbChecked().length === 0);
    });

    $dbForm.on('submit', function (e) {
        e.preventDefault();
        var $rows = dbChecked().closest('.ngxcp-db-item'),
            list = [],
            queue = [],
            grand = 0,
            failed = false;
        if (dbBusy || !$rows.length) {
            return;
        }
        $rows.each(function () {
            var $row = $(this);
            list.push($row.find('.ngxcp-db-label').text() + ' (' + $row.find('.ngxcp-db-count').text() + ')');
            queue.push($row);
        });
        if (!window.confirm(ngxcpFormat(ngxcp_settings.db_confirm, [list.join(', ')]))) {
            return;
        }

        dbBusy = true;
        $dbSubmit.prop('disabled', true);
        $dbForm.find('.ngxcp-db-check').prop('disabled', true);
        $dbSummary.text(ngxcp_settings.working);
        $.each(queue, function (i, $row) {
            $row.find('.ngxcp-db-result').text(ngxcp_settings.db_waiting);
        });

        function finish() {
            dbBusy = false;
            $dbForm.find('.ngxcp-db-item').each(function () {
                var $row = $(this),
                    left = parseInt($row.attr('data-left') || $row.find('.ngxcp-db-count').text().replace(/\D/g, ''), 10);
                $row.find('.ngxcp-db-check').prop('disabled', left === 0).prop('checked', false);
            });
            $dbSubmit.prop('disabled', true);
            if (failed) {
                ngxcpStatus($dbSummary, false, ngxcp_settings.db_stopped);
            } else {
                ngxcpStatus($dbSummary, true, ngxcpFormat(ngxcp_settings.db_all, [grand.toLocaleString()]));
            }
        }

        function next() {
            var $row = queue.shift();
            if (!$row) {
                finish();
                return;
            }
            var kind = $row.data('kind'),
                $count = $row.find('.ngxcp-db-count'),
                $out = $row.find('.ngxcp-db-result'),
                total = 0;
            $out.empty().append($('<span class="spinner is-active"/>'), ' ', $('<span/>').text(ngxcp_settings.db_running));
            (function run() {
                $.post(ngxcp_settings.ajax_url, {
                    action: 'ngxcp_db_clean',
                    nonce: ngxcp_settings.db_nonce,
                    kind: kind
                }).done(function (r) {
                    if (!r || !r.success) {
                        ngxcpStatus($out, false, (r && r.data && r.data.message) || 'Error');
                        failed = true;
                        $.each(queue, function (i, $r) {
                            $r.find('.ngxcp-db-result').empty();
                        });
                        finish();
                        return;
                    }
                    total += r.data.deleted;
                    grand += r.data.deleted;
                    $count.text(Number(r.data.left).toLocaleString());
                    $row.attr('data-left', r.data.left);
                    if (r.data.left > 0 && r.data.deleted > 0) {
                        $out.find('span:last').text(ngxcpFormat(ngxcp_settings.db_more, [total.toLocaleString()]));
                        run();
                        return;
                    }
                    if (r.data.left > 0) {
                        ngxcpStatus($out, false, ngxcpFormat(ngxcp_settings.db_partial, [total.toLocaleString(), Number(r.data.left).toLocaleString()]));
                    } else {
                        ngxcpStatus($out, true, ngxcpFormat(ngxcp_settings.db_done, [total.toLocaleString()]));
                    }
                    next();
                }).fail(function () {
                    ngxcpStatus($out, false, 'Request failed.');
                    failed = true;
                    $.each(queue, function (i, $r) {
                        $r.find('.ngxcp-db-result').empty();
                    });
                    finish();
                });
            })();
        }
        next();
    });

    // Warming queue: while URLs wait, show how many and hide the "Warm the
    // whole site now" button; check again every 30 seconds until it is empty.
    var $queue = $('#ngxcp-warm-queue'),
        queueTimer = null;

    function showQueue(queued, message) {
        $queue.attr('data-queued', queued);
        $queue.find('.ngxcp-warm-queue-text').text(message);
        $queue.find('.spinner').remove();
        if (queued > 0) {
            $queue.prepend($('<span class="spinner is-active"/>'));
        }
        $('.ngxcp-warm-all-row').prop('hidden', queued > 0);
        clearTimeout(queueTimer);
        if (queued > 0) {
            queueTimer = setTimeout(pollQueue, 30000);
        }
    }

    function pollQueue() {
        $.post(ngxcp_settings.ajax_url, {
            action: 'ngxcp_warm_status',
            nonce: ngxcp_settings.warm_nonce
        }).done(function (r) {
            if (r && r.success) {
                showQueue(r.data.queued, r.data.message);
            }
        });
    }

    if ($queue.length && parseInt($queue.attr('data-queued'), 10) > 0) {
        queueTimer = setTimeout(pollQueue, 30000);
    }

    $('#ngxcp-warm-all').on('click', function () {
        var $btn = $(this),
            $out = $('#ngxcp-warm-all-result');
        $btn.prop('disabled', true);
        $out.text(ngxcp_settings.working);
        $.post(ngxcp_settings.ajax_url, {
            action: 'ngxcp_warm_all',
            nonce: ngxcp_settings.warm_nonce
        }).done(function (r) {
            if (r && r.success) {
                $out.empty();
                showQueue(r.data.queued, r.data.message);
            } else {
                ngxcpStatus($out, false, (r && r.data && r.data.message) || 'Error');
            }
        }).fail(function () {
            ngxcpStatus($out, false, 'Request failed.');
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    ngxcpConfigButton('ngxcp-cron-setup', 'ngxcp_cron_setup', ngxcp_settings.cron_nonce);
    ngxcpConfigButton('ngxcp-pll-cookie', 'ngxcp_pll_cookie', ngxcp_settings.pll_nonce, 'ngxcp-pll-cookie-panel');
});
