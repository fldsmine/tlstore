/**
 * TL Store admin — user directory.
 *
 * The page is a shell: filters live in the query string, and every change
 * (search, chips, selects, paging) fetches /admin/users/data and re-renders the
 * table, stats and chip counts in place. Opening an account is the only link
 * that leaves the page, because the workspace is a different screen.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_USERS;
    if (!cfg || !cfg.endpoints || !cfg.endpoints.data) {
        return;
    }

    var state = readQuery();
    var meta = { current_page: 1, last_page: 1, total: 0, from: null, to: null };
    var request = null;
    var searchTimer = null;
    var toastTimer = null;

    var $stats = $('#usrStats');
    var $chips = $('#usrChips');
    var $body = $('#usrBody');
    var $empty = $('#usrEmpty');
    var $pager = $('#usrPager');
    var $range = $('#usrRange');
    var $count = $('#usrCount');
    var $search = $('#usrSearch');
    var $status = $('#usrStatus');
    var $country = $('#usrCountry');
    var $deleted = $('#usrDeleted');
    var $sort = $('#usrSort');
    var $perPage = $('#usrPerPage');
    var $reset = $('#usrReset');
    var $refresh = $('#usrRefresh');
    var $toast = $('#usrToast');

    function readQuery() {
        var params = new URLSearchParams(window.location.search);
        return {
            q: (params.get('q') || '').trim(),
            status: params.get('status') || '',
            state: params.get('state') || '',
            country: (params.get('country') || '').toUpperCase(),
            deleted: ['exclude', 'include', 'only'].indexOf(params.get('deleted')) !== -1 ? params.get('deleted') : 'exclude',
            sort: params.get('sort') || 'newest',
            per_page: parseInt(params.get('per_page'), 10) || 25,
            page: parseInt(params.get('page'), 10) || 1
        };
    }

    function query() {
        var params = {};
        $.each(state, function (key, value) {
            if (value !== '' && value !== null && value !== undefined) {
                params[key] = value;
            }
        });
        if (params.page === 1) {
            delete params.page;
        }
        if (params.per_page === 25) {
            delete params.per_page;
        }
        if (params.deleted === 'exclude') {
            delete params.deleted;
        }
        if (params.sort === 'newest') {
            delete params.sort;
        }
        return params;
    }

    function esc(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    function pushUrl() {
        var params = $.param(query());
        var url = window.location.pathname + (params ? '?' + params : '');
        window.history.replaceState({}, '', url);
    }

    function toast(message, isError) {
        if (!message) {
            return;
        }
        $toast
            .removeClass('is-error')
            .toggleClass('is-error', !!isError)
            .html('<span>' + esc(message) + '</span><button type="button" aria-label="Dismiss">×</button>')
            .prop('hidden', false);
        clearTimeout(toastTimer);
        toastTimer = window.setTimeout(function () {
            $toast.prop('hidden', true);
        }, isError ? 9000 : 4200);
    }

    $toast.on('click', 'button', function () {
        $toast.prop('hidden', true);
    });

    function skeleton() {
        $body.html('<tr><td colspan="9"><div class="usr-skeleton" style="height:52px"></div><div class="usr-skeleton" style="height:52px"></div><div class="usr-skeleton" style="height:52px"></div></td></tr>');
        $empty.prop('hidden', true);
    }

    function load() {
        if (request) {
            request.abort();
        }
        skeleton();

        request = $.ajax({
            url: cfg.endpoints.data,
            method: 'GET',
            dataType: 'json',
            data: query()
        })
            .done(function (payload) {
                request = null;
                render(payload);
            })
            .fail(function (xhr, textStatus) {
                request = null;
                if (textStatus === 'abort') {
                    return;
                }
                $body.html('');
                $empty.prop('hidden', false).text('The account list could not be loaded. Check your connection and try again.');
                $range.text('Unavailable');
                toast((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the account list.', true);
            });
    }

    function render(payload) {
        meta = payload.meta || meta;
        state.page = meta.current_page;
        renderStats(payload.stats || []);
        renderChips(payload.counts || {}, payload.states || {});
        renderRows(payload.rows || []);
        renderPager();
        syncControls(payload.filters || {});
        pushUrl();

        $count.text(meta.total === 1 ? '1 matching account' : meta.total.toLocaleString() + ' matching accounts');
    }

    function renderStats(stats) {
        $stats.html(
            $.map(stats, function (stat) {
                return (
                    '<div class="usr-stat"><div class="usr-stat-icon">' + esc(stat.icon) + '</div><div>' +
                    '<div class="usr-stat-label">' + esc(stat.label) + '</div>' +
                    '<div class="usr-stat-value">' + esc(stat.value) + '</div>' +
                    '<div class="usr-stat-hint">' + esc(stat.hint) + '</div>' +
                    '</div></div>'
                );
            }).join('')
        );
    }

    function renderChips(counts, states) {
        var order = ['', 'active', 'banned', 'verified', 'unverified', 'subscribed', 'no_subscription', 'with_balance'];
        var html = $.map(order, function (key) {
            if (!Object.prototype.hasOwnProperty.call(states, key)) {
                return '';
            }
            var label = key === '' ? 'All accounts' : states[key];
            var count = key === '' ? counts.all : counts[key];
            return (
                '<button type="button" class="usr-chip' + (state.state === key ? ' is-active' : '') + '" data-state="' + esc(key) + '">' +
                esc(label) + '<span class="usr-chip-count">' + esc(count || 0) + '</span></button>'
            );
        }).join('');
        $chips.html(html);
    }

    function walletCells(row) {
        if (!row.totals || !row.totals.length) {
            return '<span class="muted">No wallets</span>';
        }
        return $.map(row.totals, function (total) {
            return '<div class="usr-wallet">' + esc(total.balance) + ' ' + esc(total.currency) + '</div>';
        }).join('');
    }

    function renderRows(rows) {
        if (!rows.length) {
            $body.html('');
            $empty.prop('hidden', false);
            return;
        }

        $empty.prop('hidden', true);
        $body.html(
            $.map(rows, function (row) {
                // Initials stay under the photo so a missing file falls back to
                // them (the image removes itself) instead of a broken icon.
                var avatar = '<div class="usr-avatar">' + esc(row.initials) +
                    (row.avatar ? '<img src="' + esc(row.avatar) + '" alt="" onerror="this.remove()">' : '') +
                    '</div>';
                var meta = [];
                if (row.username) {
                    meta.push('@' + row.username);
                }
                meta.push(row.email || 'no email');

                return (
                    '<tr class="usr-row" data-user="' + esc(row.id) + '" data-href="' + esc(row.url) + '"' +
                    ' tabindex="0" aria-label="Open ' + esc(row.name) + '">' +
                    '<td class="mono">' + esc(row.id) + '</td>' +
                    '<td><div class="usr-who">' + avatar + '<div><strong>' + esc(row.name) + '</strong>' +
                    '<div class="muted">' + esc(meta.join(' · ')) + '</div>' +
                    (row.phone ? '<div class="muted mono">' + esc(row.phone) + '</div>' : '') +
                    '</div></div></td>' +
                    '<td>' + esc(row.country) + '<div class="muted mono">' + esc(row.currency || '—') + '</div></td>' +
                    '<td>' + walletCells(row) + '</td>' +
                    '<td><span class="badge ' + esc(row.tone) + '">' + esc(row.status_label) + '</span>' +
                    (row.verified ? '' : '<div class="muted" style="margin-top:4px">Email unverified</div>') +
                    '</td>' +
                    '<td><div class="mono">' + esc(row.withdrawals) + ' withdrawals</div>' +
                    '<div class="muted mono">' + esc(row.referrals) + ' referrals</div></td>' +
                    '<td class="muted">' + esc(row.last_seen || '—') + '</td>' +
                    '<td class="muted">' + esc(row.joined || '—') + '</td>' +
                    '<td><a class="button secondary small" href="' + esc(row.url) + '">Open</a></td>' +
                    '</tr>'
                );
            }).join('')
        );
    }

    function pageWindow(current, last) {
        var pages = [];
        var start = Math.max(1, current - 2);
        var end = Math.min(last, start + 4);
        start = Math.max(1, end - 4);
        for (var page = start; page <= end; page += 1) {
            pages.push(page);
        }
        return pages;
    }

    function renderPager() {
        if (!meta.total) {
            $range.text('No accounts to show');
            $pager.html('');
            return;
        }

        $range.text('Showing ' + meta.from + '–' + meta.to + ' of ' + meta.total.toLocaleString());

        var html = [
            '<button type="button" data-page="' + (meta.current_page - 1) + '"' + (meta.current_page <= 1 ? ' disabled' : '') + '>‹ Prev</button>'
        ];
        $.each(pageWindow(meta.current_page, meta.last_page), function (_, page) {
            html.push(
                '<button type="button" data-page="' + page + '" class="' + (page === meta.current_page ? 'is-current' : '') + '">' + page + '</button>'
            );
        });
        html.push(
            '<button type="button" data-page="' + (meta.current_page + 1) + '"' + (meta.current_page >= meta.last_page ? ' disabled' : '') + '>Next ›</button>'
        );
        $pager.html(html.join(''));
    }

    function syncControls(filters) {
        // Never rewrite the box while somebody is typing into it.
        if (document.activeElement !== $search[0] && $search.val() !== (filters.q || '')) {
            $search.val(filters.q || '');
        }
        $status.val(filters.status || '');
        $country.val(filters.country || '');
        $deleted.val(filters.deleted || 'exclude');
        $sort.val(filters.sort || 'newest');
        $perPage.val(String(filters.per_page || 25));
    }

    function reload(resetPage) {
        if (resetPage !== false) {
            state.page = 1;
        }
        load();
    }

    $search.on('input', function () {
        clearTimeout(searchTimer);
        var value = $(this).val();
        searchTimer = window.setTimeout(function () {
            state.q = $.trim(value);
            reload();
        }, 280);
    });

    $search.on('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            clearTimeout(searchTimer);
            state.q = $.trim($(this).val());
            reload();
        }
    });

    $status.on('change', function () {
        state.status = $(this).val();
        reload();
    });
    $country.on('change', function () {
        state.country = $(this).val();
        reload();
    });
    $deleted.on('change', function () {
        state.deleted = $(this).val();
        reload();
    });
    $sort.on('change', function () {
        state.sort = $(this).val();
        reload();
    });
    $perPage.on('change', function () {
        state.per_page = parseInt($(this).val(), 10) || 25;
        reload();
    });

    /**
     * The whole row is the target, because on a narrow screen the table scrolls
     * sideways and the Open button sits off-screen. Navigation goes through the
     * row's own anchor so Ctrl/Cmd/middle-click still open a new tab and the
     * browser keeps its normal link behaviour.
     */
    function openRow($row, newTab) {
        var url = $row.data('href') || $row.find('a[href]').first().attr('href');
        if (!url) {
            return;
        }
        if (newTab) {
            window.open(url, '_blank', 'noopener');
            return;
        }
        var $link = $row.find('a[href]').first();
        if ($link.length && $link.attr('href') === url) {
            $link[0].click();
            return;
        }
        window.location.assign(url);
    }

    function rowClickIsMine(event) {
        // Let links, buttons, inputs and text selection do their normal thing.
        if ($(event.target).closest('a, button, input, select, textarea, label, summary, details').length) {
            return false;
        }
        var selection = window.getSelection ? String(window.getSelection()) : '';
        return selection === '';
    }

    $body.on('click', 'tr.usr-row', function (event) {
        if (!rowClickIsMine(event)) {
            return;
        }
        openRow($(this), event.metaKey || event.ctrlKey || event.shiftKey);
    });

    $body.on('keydown', 'tr.usr-row', function (event) {
        if (event.key !== 'Enter') {
            return;
        }
        event.preventDefault();
        openRow($(this), event.metaKey || event.ctrlKey);
    });

    $chips.on('click', '.usr-chip', function () {
        state.state = $(this).data('state') || '';
        reload();
    });

    $pager.on('click', 'button[data-page]', function () {
        var page = parseInt($(this).data('page'), 10);
        if (!page || page < 1 || page > meta.last_page || page === meta.current_page) {
            return;
        }
        state.page = page;
        load();
    });

    $reset.on('click', function () {
        state = { q: '', status: '', state: '', country: '', deleted: 'exclude', sort: 'newest', per_page: 25, page: 1 };
        $search.val('');
        load();
    });

    $refresh.on('click', function () {
        var $button = $(this).addClass('is-busy');
        load();
        window.setTimeout(function () {
            $button.removeClass('is-busy');
        }, 600);
    });

    load();
})(jQuery);
