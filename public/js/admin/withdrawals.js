/**
 * TL Store admin — withdrawals workspace.
 *
 * The queue, the request drawer and the settlement dialogs are driven by
 * window.TL_WITHDRAWALS over jQuery AJAX; nothing reloads the page. Settlement
 * posts to the same domain action (SettleWithdrawal) the API uses, so the
 * ledger, the user notification, the Telegram job and the audit entry stay in
 * one place.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_WITHDRAWALS;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var state = {
        q: '',
        status: 'pending',
        method: '',
        currency: '',
        from: '',
        to: '',
        sort: 'newest',
        page: 1,
        per_page: 25
    };

    var meta = { current_page: 1, last_page: 1, total: 0, from: null, to: null };
    var statusCounts = {};
    var rowsById = {};
    var activeId = null;
    var activeRow = null;
    var pendingRequest = null;
    var toastTimer = null;
    var searchTimer = null;
    var confirmMode = null;

    var $stats = $('#wdStats'),
        $rows = $('#wdRows'),
        $empty = $('#wdEmpty'),
        $pager = $('#wdPager'),
        $count = $('#wdCount'),
        $pageLabel = $('#wdPageLabel'),
        $range = $('#wdRange'),
        $chips = $('#wdStatusChips'),
        $filters = $('#wdFilters'),
        $reset = $('#wdReset'),
        $search = $('#wdSearch'),
        $drawer = $('#wdDrawer'),
        $drawerBody = $('#wdDrawerBody'),
        $drawerBadge = $('#wdDrawerBadge'),
        $footNote = $('#wdFootNote'),
        $markPaid = $('#wdMarkPaid'),
        $reject = $('#wdReject'),
        $confirm = $('#wdConfirm'),
        $confirmTitle = $('#wdConfirmTitle'),
        $confirmCopy = $('#wdConfirmCopy'),
        $confirmLabel = $('#wdConfirmLabel'),
        $confirmInput = $('#wdConfirmInput'),
        $confirmText = $('#wdConfirmText'),
        $confirmHelp = $('#wdConfirmHelp'),
        $confirmError = $('#wdConfirmError'),
        $confirmSubmit = $('#wdConfirmSubmit'),
        $toast = $('#wdToast');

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

    function toast(message, isError) {
        window.clearTimeout(toastTimer);
        $toast.text(message).toggleClass('is-error', !!isError).prop('hidden', false);
        toastTimer = window.setTimeout(function () {
            $toast.prop('hidden', true);
        }, 4200);
    }

    function firstError(xhr) {
        var body = xhr.responseJSON;
        if (!body) {
            return null;
        }
        if (body.errors) {
            var keys = Object.keys(body.errors);
            for (var i = 0; i < keys.length; i += 1) {
                if (body.errors[keys[i]] && body.errors[keys[i]].length) {
                    return body.errors[keys[i]][0];
                }
            }
        }
        return body.message || null;
    }

    function badgeClass(tone) {
        return tone === 'green' ? 'badge green' : tone === 'gold' ? 'badge gold' : tone === 'red' ? 'badge red' : 'badge';
    }

    // ---------------------------------------------------------------- render

    function renderStats(stats) {
        $stats.html((stats || []).map(function (stat) {
            return '<div class="card metric-card">'
                + '<span class="metric-icon">' + esc(stat.icon) + '</span>'
                + '<div><div class="metric-label">' + esc(stat.label) + '</div>'
                + '<div class="metric-value">' + esc(stat.value) + '</div>'
                + '<div class="metric-label" style="font-weight:600">' + esc(stat.hint || '') + '</div></div>'
                + '</div>';
        }).join(''));
    }

    function renderChips() {
        var entries = [{ key: 'all', label: 'All' }].concat(
            Object.keys(cfg.statuses).map(function (key) {
                return { key: key, label: cfg.statuses[key] };
            })
        );

        $chips.html(entries.map(function (entry) {
            var count = statusCounts[entry.key];
            return '<button type="button" class="wd-chip' + (state.status === entry.key ? ' is-active' : '') + '"'
                + ' data-status="' + esc(entry.key) + '">'
                + esc(entry.label)
                + (count === undefined ? '' : ' <b>' + Number(count) + '</b>')
                + '</button>';
        }).join(''));
    }

    function renderRows(rows) {
        rowsById = {};
        rows.forEach(function (row) {
            rowsById[row.id] = row;
        });

        if (!rows.length) {
            $rows.empty();
            $empty.prop('hidden', false);
            return;
        }

        $empty.prop('hidden', true);
        $rows.html(rows.map(function (row) {
            var actions = '<div class="wd-row-actions">'
                + '<button type="button" class="button secondary small" data-wd-open>Review</button>'
                + (row.can_settle
                    ? '<button type="button" class="button small" data-wd-paid>Mark paid</button>'
                    + '<button type="button" class="button danger small" data-wd-reject>Reject</button>'
                    : '')
                + '</div>';

            return '<tr data-id="' + Number(row.id) + '" class="' + (activeId === Number(row.id) ? 'is-active' : '') + '">'
                + '<td><strong>#' + Number(row.id) + '</strong>'
                + '<div class="muted mono">' + (row.provider_reference ? esc(row.provider_reference) : 'no reference') + '</div></td>'
                + '<td><a class="wd-user" href="' + esc(row.user.href) + '"><strong>' + esc(row.user.name) + '</strong>'
                + '<small>' + esc(row.user.username ? '@' + row.user.username : row.user.email) + '</small></a></td>'
                + '<td><span class="wd-amount">' + esc(row.payout) + '</span> ' + esc(row.currency)
                + '<div class="muted">Fee ' + esc(row.fee) + '</div></td>'
                + '<td>' + esc(row.method) + '<div class="muted">' + esc(row.wallet) + '</div></td>'
                + '<td><span class="' + badgeClass(row.status_tone) + '">' + esc(row.status_label) + '</span></td>'
                + '<td>' + esc(row.requested_at || '—') + '<div class="muted">' + esc(row.requested_ago || '') + '</div></td>'
                + '<td>' + actions + '</td>'
                + '</tr>';
        }).join(''));
    }

    function renderMeta() {
        var total = Number(meta.total || 0);
        $count.text(total === 1 ? '1 request' : total.toLocaleString() + ' requests');

        var lastPage = Math.max(1, Number(meta.last_page || 1));
        var currentPage = Math.min(lastPage, Math.max(1, Number(meta.current_page || 1)));

        $pager.prop('hidden', total === 0);
        $pageLabel.text('Page ' + currentPage + ' of ' + lastPage);
        $range.text(meta.from && meta.to ? 'Showing ' + meta.from + '–' + meta.to + ' of ' + total.toLocaleString() : '');

        $pager.find('[data-wd-page="prev"]').prop('disabled', currentPage <= 1);
        $pager.find('[data-wd-page="next"]').prop('disabled', currentPage >= lastPage);
    }

    function renderFilterState() {
        var dirty = state.q !== '' || state.method !== '' || state.currency !== ''
            || state.from !== '' || state.to !== '' || state.sort !== 'newest';

        $reset.prop('hidden', !dirty);
        $filters.find('[data-filter-wrap]').each(function () {
            var key = $(this).data('filter-wrap');
            var value = state[key];
            $(this).toggleClass('is-set', String(value || '') !== '');
        });
    }

    // ------------------------------------------------------------------ data

    function load() {
        if (pendingRequest) {
            pendingRequest.abort();
        }

        $rows.attr('aria-busy', 'true');

        pendingRequest = ajax({ url: cfg.endpoints.data, data: state })
            .done(function (response) {
                meta = response.meta || meta;
                statusCounts = response.status_counts || {};
                renderStats(response.stats || []);
                renderChips();
                renderRows(response.rows || []);
                renderMeta();
                renderFilterState();
            })
            .fail(function (xhr) {
                if (xhr.statusText === 'abort') {
                    return;
                }
                toast(firstError(xhr) || 'Could not load withdrawals.', true);
            })
            .always(function () {
                pendingRequest = null;
                $rows.removeAttr('aria-busy');
            });
    }

    // ---------------------------------------------------------------- drawer

    function fact(label, value) {
        return '<div class="wd-fact"><span>' + esc(label) + '</span><strong>' + esc(value || '—') + '</strong></div>';
    }

    function kv(label, value) {
        return '<div class="wd-kv"><span>' + esc(label) + '</span><strong>' + esc(value || '—') + '</strong></div>';
    }

    function panel(title, body) {
        return '<section class="wd-panel"><h4>' + esc(title) + '</h4>' + body + '</section>';
    }

    function openDrawer(id) {
        activeId = Number(id);

        $drawer.prop('hidden', false);
        $('body').css('overflow', 'hidden');
        $drawerBody.html('<p class="muted">Loading request…</p>');
        $drawerBadge.prop('hidden', true);
        $markPaid.prop('hidden', true);
        $reject.prop('hidden', true);
        $footNote.text('');

        ajax({ url: cfg.endpoints.show.replace('__id__', activeId) })
            .done(function (response) {
                renderDrawer(response);
            })
            .fail(function (xhr) {
                $drawerBody.html('<p class="errors">' + esc(firstError(xhr) || 'Could not load that request.') + '</p>');
            });
    }

    function renderDrawer(response) {
        var request = response.request || {};
        var context = response.context || {};
        activeRow = request;

        $('#wdDrawerTitle').text('Withdrawal #' + request.id + ' · ' + (request.user ? request.user.name : ''));
        $('#wdDrawerSubtitle').text(
            (request.payout || '') + ' ' + (request.currency || '') + ' · ' + (request.method || '')
            + ' · requested ' + (request.requested_at_full || '—')
        );

        $drawerBadge.text(request.status_label || '').attr('class', badgeClass(request.status_tone)).prop('hidden', false);

        var body = '';

        body += panel('Payout', '<div class="wd-facts">'
            + fact('Payout', (request.payout || '') + ' ' + (request.currency || ''))
            + fact('Amount', (request.amount || '') + ' ' + (request.currency || ''))
            + fact('Fee', (request.fee || '') + ' ' + (request.currency || ''))
            + fact('Method', request.method)
            + fact('Wallet', request.wallet)
            + fact('Wallet balance', request.wallet_balance)
            + fact('Plan', request.subscription ? request.subscription.plan : 'No active plan snapshot')
            + fact('User history', String(context.user_withdrawals || 0) + ' request(s) · ' + String(context.user_pending || 0) + ' pending')
            + '</div>');

        body += panel('Request', kv('Requested', request.requested_at_full)
            + kv('Processed', request.processed_at_full)
            + kv('Processed by', request.processed_by)
            + kv('Reference', request.provider_reference)
            + kv('Rejection reason', request.failure_reason)
            + kv('Idempotency key', request.idempotency_key));

        if (request.payout_details && request.payout_details.length) {
            body += panel('Payout details', request.payout_details.map(function (item) {
                return kv(item.label || item.key, item.value);
            }).join(''));
        } else {
            body += panel('Payout details', '<p class="muted" style="font-size:12px;margin:0">No payout details were captured with this request.</p>');
        }

        var ledger = response.ledger || [];
        body += panel('Ledger', ledger.length
            ? '<table class="wd-mini"><thead><tr><th>Entry</th><th>Amount</th><th>Status</th><th>Posted</th></tr></thead><tbody>'
                + ledger.map(function (entry) {
                    return '<tr><td><strong>' + esc(entry.label) + '</strong><div class="muted">' + esc(entry.description) + '</div></td>'
                        + '<td>' + esc(entry.direction === 'credit' ? '+' : '−') + esc(entry.amount) + '</td>'
                        + '<td><span class="badge">' + esc(entry.status) + '</span></td>'
                        + '<td>' + esc(entry.posted_at || '—') + '</td></tr>';
                }).join('')
                + '</tbody></table>'
            : '<p class="muted" style="font-size:12px;margin:0">No ledger entries are attached to this request.</p>');

        var activity = response.activity || [];
        body += panel('Administrator activity', activity.length
            ? '<div class="wd-activity">' + activity.map(function (item) {
                return '<div><strong>' + esc(String(item.action).replace(/[._]/g, ' ')) + '</strong>'
                    + '<span>' + esc(item.actor) + ' · ' + esc(item.at || '') + '</span></div>';
            }).join('') + '</div>'
            : '<p class="muted" style="font-size:12px;margin:0">No administrator has acted on this request yet.</p>');

        body += panel('User', kv('Name', request.user ? request.user.name : '')
            + kv('Username', request.user ? request.user.username : '')
            + kv('Email', request.user ? request.user.email : '')
            + '<div style="margin-top:9px"><a class="link" href="' + esc(request.user ? request.user.href : '#') + '">Open user workspace →</a></div>');

        $drawerBody.html(body);

        $markPaid.prop('hidden', !request.can_settle);
        $reject.prop('hidden', !request.can_settle);
        $footNote.text(request.note || (request.can_settle ? '' : 'This request is already settled.'));
    }

    function closeDrawer() {
        $drawer.prop('hidden', true);
        $('body').css('overflow', '');
        activeId = null;
        activeRow = null;
    }

    // --------------------------------------------------------------- confirm

    function openConfirm(mode, row) {
        if (!row) {
            return;
        }

        confirmMode = mode;
        activeRow = row;

        var paid = mode === 'paid';

        $confirmTitle.text(paid
            ? 'Mark withdrawal #' + row.id + ' as paid?'
            : 'Reject withdrawal #' + row.id + '?');

        $confirmCopy.text(paid
            ? (row.payout + ' ' + row.currency + ' will be posted to ' + row.user.name + ' and their wallet reservation closed. Add the payout reference from your provider so the receipt and audit trail stay traceable.')
            : (row.payout + ' ' + row.currency + ' will be released back to ' + row.user.name + '\'s ' + row.wallet.toLowerCase() + ' and they will be notified.'));

        $confirmLabel.text(paid ? 'Payout reference (optional)' : 'Reason for rejection');
        $confirmHelp.text(paid
            ? 'Shown on the user receipt and in the audit trail.'
            : 'Sent to the user in the withdrawal notification.');

        $confirmInput.prop('hidden', !paid).val('');
        $confirmText.prop('hidden', paid).val('');
        $confirmInput.attr('placeholder', 'e.g. BANK-REF-9931');
        $confirmText.attr('placeholder', 'e.g. Bank details could not be verified.');

        $confirmSubmit.text(paid ? 'Mark paid' : 'Reject withdrawal')
            .removeClass('danger')
            .toggleClass('danger', !paid);

        $confirmError.prop('hidden', true).text('');
        $confirm.prop('hidden', false);

        window.setTimeout(function () {
            (paid ? $confirmInput : $confirmText).trigger('focus');
        }, 60);
    }

    function closeConfirm() {
        $confirm.prop('hidden', true);
        confirmMode = null;
    }

    function submitConfirm() {
        if (!confirmMode || !activeRow) {
            return;
        }

        var paid = confirmMode === 'paid';
        var payload = { decision: paid ? 'paid' : 'rejected', confirm: true };

        if (paid) {
            payload.provider_reference = String($confirmInput.val() || '').trim();
        } else {
            var reason = String($confirmText.val() || '').trim();
            if (reason === '') {
                $confirmError.prop('hidden', false).text('Add a short reason — it is sent to the user.');
                $confirmText.trigger('focus');
                return;
            }
            payload.reason = reason;
        }

        $confirmSubmit.prop('disabled', true).text('Saving…');
        $confirmError.prop('hidden', true).text('');

        var id = activeRow.id;

        ajax({
            url: cfg.endpoints.settle.replace('__id__', id),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(payload)
        })
            .done(function (response) {
                closeConfirm();
                closeDrawer();
                toast(response.message || 'Withdrawal settled.');
                load();
            })
            .fail(function (xhr) {
                $confirmError.prop('hidden', false).text(firstError(xhr) || 'Could not settle that withdrawal.');
            })
            .always(function () {
                $confirmSubmit.prop('disabled', false).text(paid ? 'Mark paid' : 'Reject withdrawal');
            });
    }

    // ---------------------------------------------------------------- events

    $search.on('input', function () {
        var value = String($(this).val() || '');
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(function () {
            state.q = value.trim();
            state.page = 1;
            load();
        }, 280);
    });

    $chips.on('click', '[data-status]', function () {
        var status = $(this).data('status');
        if (state.status === status) {
            return;
        }
        state.status = status;
        state.page = 1;
        load();
    });

    $('#wdMethod').on('change', function () {
        state.method = String($(this).val() || '');
        state.page = 1;
        load();
    });

    $('#wdCurrency').on('change', function () {
        state.currency = String($(this).val() || '');
        state.page = 1;
        load();
    });

    $('#wdFrom').on('change', function () {
        state.from = String($(this).val() || '');
        state.page = 1;
        load();
    });

    $('#wdTo').on('change', function () {
        state.to = String($(this).val() || '');
        state.page = 1;
        load();
    });

    $('#wdSort').on('change', function () {
        state.sort = String($(this).val() || 'newest');
        state.page = 1;
        load();
    });

    $('#wdPerPage').on('change', function () {
        state.per_page = Number($(this).val()) || 25;
        state.page = 1;
        load();
    });

    $reset.on('click', function () {
        state.q = '';
        state.method = '';
        state.currency = '';
        state.from = '';
        state.to = '';
        state.sort = 'newest';
        state.page = 1;
        $search.val('');
        $('#wdMethod').val('');
        $('#wdCurrency').val('');
        $('#wdFrom').val('');
        $('#wdTo').val('');
        $('#wdSort').val('newest');
        load();
    });

    $pager.on('click', '[data-wd-page]', function () {
        if ($(this).prop('disabled')) {
            return;
        }
        var direction = $(this).data('wd-page');
        if (direction === 'prev' && meta.current_page > 1) {
            state.page = Number(meta.current_page) - 1;
            load();
        } else if (direction === 'next' && meta.current_page < meta.last_page) {
            state.page = Number(meta.current_page) + 1;
            load();
        }
    });

    $('#wdRefresh').on('click', function () {
        load();
        toast('Refreshed.');
    });

    $rows.on('click', 'tr[data-id]', function (event) {
        if ($(event.target).closest('a, button').length) {
            return;
        }
        openDrawer($(this).data('id'));
    });

    $rows.on('click', '[data-wd-open]', function () {
        openDrawer($(this).closest('tr').data('id'));
    });

    $rows.on('click', '[data-wd-paid]', function () {
        var id = $(this).closest('tr').data('id');
        openConfirm('paid', rowsById[id]);
    });

    $rows.on('click', '[data-wd-reject]', function () {
        var id = $(this).closest('tr').data('id');
        openConfirm('rejected', rowsById[id]);
    });

    $markPaid.on('click', function () {
        openConfirm('paid', activeRow);
    });

    $reject.on('click', function () {
        openConfirm('rejected', activeRow);
    });

    $confirmSubmit.on('click', submitConfirm);

    $('[data-wd-cancel]').on('click', closeConfirm);
    $('[data-wd-close]').on('click', closeDrawer);

    $confirmInput.on('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            submitConfirm();
        }
    });

    $(document).on('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        if (!$confirm.prop('hidden')) {
            closeConfirm();
        } else if (!$drawer.prop('hidden')) {
            closeDrawer();
        }
    });

    // ----------------------------------------------------------------- start

    load();
}(window.jQuery));
