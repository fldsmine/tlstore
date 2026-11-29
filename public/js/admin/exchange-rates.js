/**
 * TL Store admin — exchange-rate console.
 *
 * Two writes, both JSON:
 *   "Reload live rates"  POST …/refresh  → pulls the configured feed and
 *                        writes one dated snapshot per tracked currency;
 *   "Manual rate"        POST …/manual   → writes an operator snapshot for one
 *                        pair, for when the feed is late, down or wrong.
 *
 * CurrencyConverter reads the newest snapshot per pair, so a manual rate applies
 * immediately and the next successful reload takes over again.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_FX;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var state = {
        base: cfg.base || 'USD',
        q: '',
        source: 'all',
        sort: 'currency'
    };
    var currencies = [];
    var toastTimer = null;
    var searchTimer = null;
    var activePair = null;
    var reloading = false;

    var $status = $('#exStatus'),
        $stats = $('#exStats'),
        $chips = $('#exChips'),
        $board = $('#exBoard'),
        $empty = $('#exEmpty'),
        $search = $('#exSearch'),
        $sort = $('#exSort'),
        $reset = $('#exReset'),
        $base = $('#exBase'),
        $reload = $('#exReload'),
        $manualOpen = $('#exManualOpen'),
        $drawer = $('#exDrawer'),
        $drawerTitle = $('#exDrawerTitle'),
        $drawerSubtitle = $('#exDrawerSubtitle'),
        $drawerBadge = $('#exDrawerBadge'),
        $drawerBody = $('#exDrawerBody'),
        $toast = $('#exToast');

    function csrf() {
        return $('meta[name="csrf-token"]').attr('content') || '';
    }

    function ajax(options) {
        return $.ajax($.extend({
            dataType: 'json',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() }
        }, options));
    }

    function esc(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function toneClass(tone) {
        return 'badge' + (tone ? ' ' + tone : '');
    }

    function toast(message, isError) {
        $toast.text(message).toggleClass('is-error', !!isError).prop('hidden', false);
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            $toast.prop('hidden', true);
        }, 5200);
    }

    function xhrMessage(xhr, fallback) {
        var body = xhr && xhr.responseJSON ? xhr.responseJSON : null;
        if (body && body.message) {
            return body.message;
        }
        if (body && body.errors) {
            var keys = Object.keys(body.errors);
            if (keys.length) {
                return body.errors[keys[0]][0];
            }
        }
        return fallback;
    }

    // ----------------------------------------------------------------- status

    function renderStatus(freshness, failedMessage) {
        var provider = esc(cfg.provider);
        var hours = freshness && freshness.stale_after_hours ? freshness.stale_after_hours : cfg.stale_after_hours;
        var tone = 'ok';
        var icon = '✓';
        var title;
        var detail;

        if (failedMessage) {
            tone = 'bad';
            icon = '✕';
            title = 'Live reload failed';
            detail = failedMessage + ' You can still set a manual rate for any pair.';
        } else if (!freshness || !freshness.endpoint_configured) {
            tone = 'bad';
            icon = '⚠';
            title = 'No live feed configured';
            detail = 'Set EXCHANGE_RATE_ENDPOINT to pull live rates. Until then, edit rates manually.';
        } else if (!freshness.last_live_at) {
            tone = 'warn';
            icon = '⚠';
            title = 'No live rate has been stored yet';
            detail = 'Press “Reload live rates” to pull ' + provider + ', or enter a manual rate.';
        } else if (freshness.is_stale) {
            tone = 'warn';
            icon = '⚠';
            title = 'Live rates are older than ' + hours + 'h (last pull ' + freshness.last_live_age + ' ago)';
            detail = 'Reload ' + provider + ', or override the pairs you need. Manual rates stay in force until the next successful reload.';
        } else {
            title = 'Live feed healthy · ' + provider;
            detail = 'Last pull ' + freshness.last_live_age + ' ago' + (freshness.last_live_source ? ' (' + freshness.last_live_source + ')' : '') + '. Manual overrides win until the next reload.';
        }

        $status
            .removeClass('is-warn is-bad')
            .addClass(tone === 'warn' ? 'is-warn' : (tone === 'bad' ? 'is-bad' : ''))
            .html(
                '<span class="ex-status-icon" aria-hidden="true">' + icon + '</span>' +
                '<div><strong>' + esc(title) + '</strong><small>' + esc(detail) + '</small></div>' +
                '<button type="button" class="button secondary small" id="exStatusReload">' + (reloading ? 'Reloading…' : '↻ Reload now') + '</button>'
            );
    }

    function renderStats(stats) {
        if (!stats || !stats.length) {
            $stats.html('');
            return;
        }
        $stats.html(stats.map(function (stat) {
            return '<div class="card metric-card">' +
                '<span class="metric-icon" aria-hidden="true">' + esc(stat.icon || '•') + '</span>' +
                '<div><div class="metric-label">' + esc(stat.label) + '</div>' +
                '<div class="metric-value" data-stat="' + esc(stat.key) + '">' + esc(stat.value) + '</div>' +
                '<div class="field-help">' + esc(stat.hint || '') + '</div></div></div>';
        }).join(''));
    }

    function renderChips(counts) {
        counts = counts || {};
        var items = [
            { key: 'all', label: 'All pairs', count: counts.all },
            { key: 'live', label: 'From the feed', count: counts.live },
            { key: 'manual', label: 'Manual overrides', count: counts.manual },
            { key: 'fallback', label: 'Fallback', count: counts.fallback }
        ];
        $chips.html(items.map(function (item) {
            return '<button type="button" class="ex-chip' + (state.source === item.key ? ' is-active' : '') + '" data-source="' + item.key + '">' +
                esc(item.label) + ' <b>' + esc(item.count === undefined ? 0 : item.count) + '</b></button>';
        }).join(''));
    }

    function renderBoard(rows, base) {
        if (!rows || !rows.length) {
            $board.html('');
            $empty.prop('hidden', false);
            return;
        }
        $empty.prop('hidden', true);

        $board.html(rows.map(function (row) {
            var classes = 'ex-tile' + (row.is_manual ? ' is-manual' : '') + (row.stale ? ' is-stale' : '');
            var flags = row.stale && !row.is_fallback ? '<span class="ex-flag">⚠ stale</span>' : '';
            var note = row.note ? '<div class="ex-note">“' + esc(row.note) + '”</div>' : '';

            return '<article class="' + classes + '" data-quote="' + esc(row.quote) + '" role="button" tabindex="0" aria-label="Edit ' + esc(base) + ' to ' + esc(row.quote) + '">' +
                '<header class="ex-tile-head">' +
                '<span class="ex-code">' + esc(row.quote) + '</span>' + flags +
                '<span class="' + toneClass(row.tone) + '">' + esc(row.source_label) + '</span>' +
                '</header>' +
                '<div class="ex-rate"><small>1 ' + esc(row.base) + ' =</small><strong>' + esc(row.rate) + '</strong><span>' + esc(row.quote) + '</span></div>' +
                '<div class="ex-inverse">1 ' + esc(row.quote) + ' = ' + esc(row.inverse) + ' ' + esc(row.base) + '</div>' +
                '<div class="ex-meta">Updated ' + esc(row.age) + ' ago' + (row.updated_by ? ' · by ' + esc(row.updated_by) : '') + '</div>' +
                note +
                '<footer class="ex-tile-foot">' +
                '<button type="button" class="button small" data-ex-edit="' + esc(row.quote) + '">✎ Edit rate</button>' +
                '<button type="button" class="button secondary small" data-ex-history="' + esc(row.quote) + '">History</button>' +
                '</footer></article>';
        }).join(''));
    }

    function load() {
        $board.addClass('is-busy');
        return ajax({
            url: cfg.endpoints.data,
            method: 'GET',
            data: { base: state.base, q: state.q, source: state.source, sort: state.sort }
        }).done(function (res) {
            state.base = res.base || state.base;
            currencies = res.currencies || currencies;
            renderStatus(res.freshness || null);
            renderStats(res.stats);
            renderChips(res.status_counts);
            renderBoard(res.rows, state.base);
            $sort.val(state.sort);
            $reset.prop('hidden', !state.q && state.source === 'all' && state.sort === 'currency');
        }).fail(function (xhr) {
            toast(xhrMessage(xhr, 'The rate board could not be loaded.'), true);
        }).always(function () {
            $board.removeClass('is-busy');
        });
    }

    // ------------------------------------------------------------------ drawer

    function pairSummary(pair) {
        var current = pair.current;
        if (!current) {
            return '<section class="ex-panel"><h4>Current rate</h4><p class="ex-hint">No rate has been stored for this pair yet. Saving a manual rate creates the first snapshot.</p></section>';
        }

        var delta = pair.delta_percent === null || pair.delta_percent === undefined
            ? '—'
            : (pair.delta_percent > 0 ? '+' : '') + pair.delta_percent + '%';

        return '<section class="ex-panel"><h4>Current rate</h4>' +
            '<div class="ex-kv"><span>Rate</span><strong>1 ' + esc(pair.base) + ' = ' + esc(current.rate) + ' ' + esc(pair.quote) + '</strong></div>' +
            '<div class="ex-kv"><span>Inverse</span><strong>1 ' + esc(pair.quote) + ' = ' + esc(current.inverse) + ' ' + esc(pair.base) + '</strong></div>' +
            '<div class="ex-kv"><span>Source</span><strong>' + esc(current.source_label) + '</strong></div>' +
            '<div class="ex-kv"><span>Stored</span><strong>' + esc(current.fetched_at || '—') + ' (' + esc(current.age) + ' ago)</strong></div>' +
            '<div class="ex-kv"><span>Change</span><strong>' + esc(delta) + ' vs previous snapshot</strong></div>' +
            (current.note ? '<div class="ex-kv"><span>Note</span><strong>' + esc(current.note) + '</strong></div>' : '') +
            '</section>';
    }

    function liveReference(pair) {
        if (!pair.live_reference) {
            return '<p class="ex-hint">No live rate has been pulled for this pair yet.</p>';
        }
        return '<p class="ex-hint">Newest live rate: <b>1 ' + esc(pair.base) + ' = ' + esc(pair.live_reference.rate) + ' ' + esc(pair.quote) + '</b> · ' +
            esc(pair.live_reference.age) + ' ago (' + esc(pair.live_reference.source_label) + ').</p>';
    }

    function manualForm(pair, isNew) {
        var options = (pair.currencies || currencies || []).map(function (code) {
            var selected = !isNew && code === pair.quote ? ' selected' : '';
            return '<option value="' + esc(code) + '"' + selected + '>' + esc(code) + '</option>';
        }).join('');

        var quoteField = isNew
            ? '<div class="field"><label for="exQuote">Currency</label><select class="select" id="exQuote">' + options + '</select></div>'
            : '<div class="field"><label>Currency</label><input class="input" value="' + esc(pair.quote) + '" readonly id="exQuote"></div>';

        var rate = isNew ? '' : (pair.manual && pair.manual.rate ? String(parseFloat(pair.manual.rate)) : '');

        return '<section class="ex-panel"><h4>Manual rate</h4>' +
            '<div class="ex-form">' +
            quoteField +
            '<div class="field"><label for="exRate">Rate</label><input class="input" id="exRate" type="number" step="any" min="0" value="' + esc(rate) + '" placeholder="e.g. 1510.5"></div>' +
            '<div class="field full"><label for="exNote">Note (optional)</label><input class="input" id="exNote" maxlength="191" value="' + esc(isNew ? '' : (pair.manual && pair.manual.note ? pair.manual.note : '')) + '" placeholder="Why this override, e.g. “bank rate 1,510”"></div>' +
            '</div>' +
            '<p class="ex-hint" style="margin-top:9px">Units of <b>' + esc(pair.quote) + '</b> per <b>1 ' + esc(pair.base) + '</b>. ' +
            liveReference(pair).replace(/^<p class="ex-hint">|<\/p>$/g, '') + '</p>' +
            '<p class="errors" id="exFormError" hidden></p>' +
            '<div class="ex-form-actions"><button type="button" class="button" id="exSave">Save manual rate</button></div>' +
            '</section>';
    }

    function history(pair) {
        if (!pair.history || !pair.history.length) {
            return '<section class="ex-panel"><h4>History</h4><p class="ex-hint">No snapshots yet.</p></section>';
        }
        var events = pair.history.map(function (item) {
            var who = item.updated_by ? ' · ' + esc(item.updated_by) : '';
            var note = item.note ? '<small>“' + esc(item.note) + '”</small>' : '';
            return '<div class="ex-event">' +
                '<div><strong>1 ' + esc(pair.base) + ' = ' + esc(item.rate) + ' ' + esc(pair.quote) + '</strong>' +
                '<small>' + esc(item.fetched_at || '—') + who + '</small>' + note + '</div>' +
                '<span class="' + toneClass(item.tone) + '">' + esc(item.source_label) + '</span>' +
                '</div>';
        }).join('');

        return '<section class="ex-panel"><h4>History · last ' + pair.history.length + '</h4><div class="ex-timeline">' + events + '</div></section>';
    }

    function renderPair(pair, isNew) {
        activePair = { base: pair.base, quote: isNew ? null : pair.quote, isNew: !!isNew };

        $drawerTitle.text(isNew ? 'Manual exchange rate' : '1 ' + pair.base + ' in ' + pair.quote);
        $drawerSubtitle.text(isNew ? 'Pick a currency and type the rate the store should use.' : pair.base + ' → ' + pair.quote + ' · manual override');
        if (pair.current) {
            $drawerBadge.text(pair.current.source_label).attr('class', toneClass(pair.current.tone)).prop('hidden', false);
        } else {
            $drawerBadge.prop('hidden', true);
        }

        $drawerBody.html(pairSummary(pair) + manualForm(pair, isNew) + (isNew ? '' : history(pair)));
        $drawer.prop('hidden', false);
    }

    function openPair(quote) {
        $drawer.prop('hidden', false);
        $drawerBody.html('<div class="ex-empty"><span class="ex-empty-icon">…</span><h3>Loading pair…</h3></div>');
        $drawerBadge.prop('hidden', true);

        ajax({
            url: cfg.endpoints.show.replace('__base__', encodeURIComponent(state.base)).replace('__quote__', encodeURIComponent(quote)),
            method: 'GET'
        }).done(function (res) {
            if (res && res.pair) {
                currencies = res.pair.currencies || currencies;
                renderPair(res.pair, false);
                $('#exRate').trigger('focus');
            }
        }).fail(function (xhr) {
            $drawerBody.html('<div class="ex-empty"><span class="ex-empty-icon">!</span><h3>Pair unavailable</h3><p>' + esc(xhrMessage(xhr, 'This pair could not be loaded.')) + '</p></div>');
        });
    }

    function openNewPair() {
        renderPair({
            base: state.base,
            quote: null,
            current: null,
            manual: { rate: '', note: '' },
            live_reference: null,
            currencies: currencies,
            history: []
        }, true);
        $('#exRate').trigger('focus');
    }

    function closeDrawer() {
        $drawer.prop('hidden', true);
        activePair = null;
    }

    function saveManual() {
        var quote = $.trim($('#exQuote').val() || '').toUpperCase();
        var rate = $.trim($('#exRate').val() || '');
        var note = $.trim($('#exNote').val() || '');
        var $error = $('#exFormError');
        var $save = $('#exSave');

        $error.prop('hidden', true).text('');

        if (!quote || quote.length !== 3) {
            $error.text('Pick the currency for this rate.').prop('hidden', false);
            return;
        }
        if (!rate || isNaN(parseFloat(rate)) || parseFloat(rate) <= 0) {
            $error.text('Enter a rate greater than zero.').prop('hidden', false);
            return;
        }

        $save.prop('disabled', true).text('Saving…');

        ajax({
            url: cfg.endpoints.manual,
            method: 'POST',
            data: { base: state.base, quote: quote, rate: rate, note: note || null }
        }).done(function (res) {
            toast(res.message || 'Manual rate saved.');
            if (res.pair) {
                renderPair(res.pair, false);
            }
            load();
        }).fail(function (xhr) {
            $error.text(xhrMessage(xhr, 'The manual rate could not be saved.')).prop('hidden', false);
        }).always(function () {
            $save.prop('disabled', false).text('Save manual rate');
        });
    }

    function reloadLive() {
        if (reloading) {
            return;
        }
        reloading = true;
        $reload.prop('disabled', true).text('↻ Reloading…');
        $('#exStatusReload').prop('disabled', true).text('Reloading…');

        ajax({
            url: cfg.endpoints.refresh,
            method: 'POST',
            data: { base: state.base }
        }).done(function (res) {
            toast(res.message || 'Live rates refreshed.');
            load();
            if (activePair && activePair.quote) {
                openPair(activePair.quote);
            }
        }).fail(function (xhr) {
            var message = xhrMessage(xhr, 'The live feed could not be read.');
            toast(message, true);
            renderStatus(null, message);
        }).always(function () {
            reloading = false;
            $reload.prop('disabled', false).text('↻ Reload live rates');
        });
    }

    // ------------------------------------------------------------------ events

    $search.on('input', function () {
        var value = $(this).val();
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            state.q = $.trim(value || '');
            load();
        }, 280);
    });

    $chips.on('click', '.ex-chip', function () {
        state.source = $(this).data('source');
        load();
    });

    $sort.on('change', function () {
        state.sort = $(this).val();
        load();
    });

    $reset.on('click', function () {
        state.q = '';
        state.source = 'all';
        state.sort = 'currency';
        $search.val('');
        $sort.val('currency');
        load();
    });

    $base.on('change', function () {
        state.base = $(this).val();
        closeDrawer();
        load();
    });

    $reload.on('click', reloadLive);
    $('#exStatus').on('click', '#exStatusReload', reloadLive);
    $manualOpen.on('click', openNewPair);

    $board.on('click', '[data-ex-edit]', function (event) {
        event.stopPropagation();
        openPair($(this).data('ex-edit'));
    });
    $board.on('click', '[data-ex-history]', function (event) {
        event.stopPropagation();
        openPair($(this).data('ex-history'));
    });
    $board.on('click', '.ex-tile', function () {
        openPair($(this).data('quote'));
    });
    $board.on('keydown', '.ex-tile', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            openPair($(this).data('quote'));
        }
    });

    $drawer.on('click', '[data-ex-close]', closeDrawer);
    $drawer.on('click', '#exSave', saveManual);
    $drawer.on('keydown', function (event) {
        if (event.key === 'Enter' && $(event.target).is('#exRate, #exNote')) {
            event.preventDefault();
            saveManual();
        }
    });

    $(document).on('keydown', function (event) {
        if (event.key === 'Escape' && !$drawer.prop('hidden')) {
            closeDrawer();
        }
    });

    load();
})(window.jQuery);
