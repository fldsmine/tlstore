/**
 * TL Store admin — campaign request workspace.
 *
 * The queue, the order drawer and the approval dialogs are driven by
 * window.TL_CAMPAIGNS over jQuery AJAX; nothing reloads the page. Decisions
 * post to the same domain action (DecideCampaignOrder) the API and the app use,
 * so the live ad, the top-up-wallet refund (service fee excluded), the user
 * notification and the audit entry stay in one place.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_CAMPAIGNS;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var state = {
        q: '',
        status: 'pending',
        platform: '',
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

    var $stats = $('#cpStats'),
        $rows = $('#cpRows'),
        $empty = $('#cpEmpty'),
        $pager = $('#cpPager'),
        $count = $('#cpCount'),
        $pageLabel = $('#cpPageLabel'),
        $range = $('#cpRange'),
        $chips = $('#cpStatusChips'),
        $filters = $('#cpFilters'),
        $reset = $('#cpReset'),
        $search = $('#cpSearch'),
        $drawer = $('#cpDrawer'),
        $drawerBody = $('#cpDrawerBody'),
        $drawerBadge = $('#cpDrawerBadge'),
        $footNote = $('#cpFootNote'),
        $approve = $('#cpApprove'),
        $reject = $('#cpReject'),
        $confirm = $('#cpConfirm'),
        $confirmTitle = $('#cpConfirmTitle'),
        $confirmCopy = $('#cpConfirmCopy'),
        $confirmLabel = $('#cpConfirmLabel'),
        $confirmText = $('#cpConfirmText'),
        $confirmHelp = $('#cpConfirmHelp'),
        $confirmError = $('#cpConfirmError'),
        $confirmSubmit = $('#cpConfirmSubmit'),
        $toast = $('#cpToast');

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
        }, 4600);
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
            return '<button type="button" class="cp-chip' + (state.status === entry.key ? ' is-active' : '') + '"'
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
            var actions = '<div class="cp-row-actions">'
                + '<button type="button" class="button secondary small" data-cp-open>Review</button>'
                + (row.can_decide
                    ? '<button type="button" class="button small" data-cp-approve>Approve</button>'
                    + '<button type="button" class="button danger small" data-cp-reject>Reject</button>'
                    : '')
                + '</div>';

            return '<tr data-id="' + Number(row.id) + '" class="' + (activeId === Number(row.id) ? 'is-active' : '') + '">'
                + '<td><strong>#' + Number(row.id) + '</strong>'
                + '<div class="muted mono">' + esc(row.platform_label) + '</div></td>'
                + '<td><a class="cp-user" href="' + esc(row.user.href) + '"><strong>' + esc(row.user.name) + '</strong>'
                + '<small>' + esc(row.user.username ? '@' + row.user.username : row.user.email) + '</small></a></td>'
                + '<td><strong>' + esc(row.campaign_name) + '</strong>'
                + '<div class="muted">' + esc(row.action_label) + ' · ' + Number(row.quantity).toLocaleString() + '</div>'
                + '<a class="cp-target" href="' + esc(row.target_url || '#') + '" target="_blank" rel="noopener">' + esc(row.target_url || '') + '</a></td>'
                + '<td class="cp-budget"><strong>' + esc(row.total) + '</strong> ' + esc(row.currency)
                + '<small>Budget ' + esc(row.subtotal) + ' · Fee ' + esc(row.fee) + '</small></td>'
                + '<td><span class="' + badgeClass(row.status_tone) + '">' + esc(row.status_label) + '</span></td>'
                + '<td>' + esc(row.created_at || '—') + '<div class="muted">' + esc(row.created_ago || '') + '</div></td>'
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

        $pager.find('[data-cp-page="prev"]').prop('disabled', currentPage <= 1);
        $pager.find('[data-cp-page="next"]').prop('disabled', currentPage >= lastPage);
    }

    function renderFilterState() {
        var dirty = state.q !== '' || state.platform !== '' || state.from !== '' || state.to !== '' || state.sort !== 'newest';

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
                toast(firstError(xhr) || 'Could not load campaign requests.', true);
            })
            .always(function () {
                pendingRequest = null;
                $rows.removeAttr('aria-busy');
            });
    }

    // ---------------------------------------------------------------- drawer

    function fact(label, value) {
        return '<div class="cp-fact"><span>' + esc(label) + '</span><strong>' + esc(value || '—') + '</strong></div>';
    }

    function kv(label, value) {
        return '<div class="cp-kv"><span>' + esc(label) + '</span><strong>' + esc(value || '—') + '</strong></div>';
    }

    function panel(title, body) {
        return '<section class="cp-panel"><h4>' + esc(title) + '</h4>' + body + '</section>';
    }

    function openDrawer(id) {
        activeId = Number(id);

        $drawer.prop('hidden', false);
        $('body').css('overflow', 'hidden');
        $drawerBody.html('<p class="muted">Loading request…</p>');
        $drawerBadge.prop('hidden', true);
        $approve.prop('hidden', true);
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
        var order = response.order || {};
        var wallet = response.wallet || null;
        var history = response.user_history || {};
        activeRow = order;

        $('#cpDrawerTitle').text('Order #' + order.id + ' · ' + (order.campaign_name || ''));
        $('#cpDrawerSubtitle').text(
            (order.platform_label || '') + ' · ' + (order.action_label || '') + ' · '
            + Number(order.quantity || 0).toLocaleString() + ' actions · requested ' + (order.created_at || '—')
        );

        $drawerBadge.text(order.status_label || '').attr('class', badgeClass(order.status_tone)).prop('hidden', false);

        var body = '';

        body += panel('Budget breakdown', '<div class="cp-facts">'
            + (order.breakdown || []).map(function (item) {
                return fact(item.label, item.value);
            }).join('')
            + '</div>');

        var refund = order.refund || {};

        body += panel(order.status === 'pending' ? 'If rejected' : 'Decision', '<div class="cp-flow">'
            + '<div><span>Returns to top-up wallet</span><strong class="cp-net">' + esc(refund.refund || '—') + ' ' + esc(refund.currency || '') + '</strong></div>'
            + '<div><span>Service fee retained</span><strong class="cp-warn">' + esc(refund.retained || '—') + ' ' + esc(refund.currency || '') + '</strong></div>'
            + '</div>'
            + (order.refund_note ? '<p class="muted" style="font-size:11px;margin:9px 0 0;line-height:1.5">' + esc(order.refund_note) + '</p>' : '')
            + (order.refunded_at ? '<p class="muted" style="font-size:11px;margin:9px 0 0">Refunded ' + esc(order.refunded_at) + '</p>' : ''));

        body += panel('Request', kv('Platform', order.platform_label)
            + kv('Action', order.action_label)
            + kv('Quantity', Number(order.quantity || 0).toLocaleString())
            + kv('Target link', order.target_url)
            + kv('Instructions', order.instructions)
            + kv('Requested', order.created_at)
            + kv('Reviewed', order.reviewed_at_full)
            + kv('Reviewed by', order.reviewed_by)
            + kv('Admin note', order.admin_note)
            + kv('Idempotency key', order.idempotency_key));

        if (order.ad) {
            body += panel('Live task', '<div class="cp-kv"><span>Ad</span><strong>'
                + esc(order.ad.title) + ' · <span class="badge green">' + esc(order.ad.status) + '</span></strong></div>'
                + '<div style="margin-top:9px"><a class="link" href="' + esc(order.ad.href) + '">Open in the ads console →</a></div>');
        }

        body += panel('Requester', kv('Name', order.user ? order.user.name : '')
            + kv('Username', order.user ? order.user.username : '')
            + kv('Email', order.user ? order.user.email : '')
            + kv('Top-up wallet', wallet ? wallet.balance + ' ' + wallet.currency : 'No top-up wallet in this currency')
            + kv('History', String(history.orders || 0) + ' request(s) · ' + String(history.approved || 0) + ' approved · '
                + String(history.rejected || 0) + ' rejected · ' + (history.refunded || '0.00') + ' ' + (history.currency || '') + ' refunded')
            + '<div style="margin-top:9px"><a class="link" href="' + esc(order.user ? order.user.href : '#') + '">Open user workspace →</a></div>');

        var activity = response.activity || [];
        body += panel('Administrator activity', activity.length
            ? '<div class="cp-activity">' + activity.map(function (item) {
                return '<div><strong>' + esc(String(item.action).replace(/[._]/g, ' ')) + '</strong>'
                    + '<span>' + esc(item.actor) + ' · ' + esc(item.at || '') + '</span></div>';
            }).join('') + '</div>'
            : '<p class="muted" style="font-size:11px;margin:0">No administrator has acted on this request yet.</p>');

        $drawerBody.html(body);

        $approve.prop('hidden', !order.can_decide);
        $reject.prop('hidden', !order.can_decide);
        $footNote.text(order.can_decide
            ? 'Approving publishes the campaign as a live task. Rejecting refunds the budget to the top-up wallet and keeps the service fee.'
            : 'This request has already been reviewed.');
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

        var approving = mode === 'approved';
        var refund = row.refund || {};

        $confirmTitle.text(approving
            ? 'Approve campaign #' + row.id + '?'
            : 'Reject campaign #' + row.id + '?');

        $confirmCopy.text(approving
            ? ('“' + row.campaign_name + '” becomes a live ' + row.platform_label + ' task paying ' + row.unit_price
                + ' ' + row.currency + ' per action. The ' + row.fee + ' ' + row.currency + ' service fee is retained.')
            : (refund.refund + ' ' + refund.currency + ' returns to ' + row.user.name + '\'s top-up wallet. The '
                + refund.retained + ' ' + refund.currency + ' service fee is non-refundable.'));

        $confirmLabel.text(approving ? 'Admin note (optional)' : 'Reason for rejection');
        $confirmHelp.text(approving
            ? 'Stored on the order and in the audit trail.'
            : 'Sent to the user in their notification.');

        $confirmText.val('')
            .attr('placeholder', approving
                ? 'e.g. Approved — target link verified.'
                : 'e.g. The target link is private or does not match the platform.');

        $confirmSubmit.text(approving ? 'Approve campaign' : 'Reject & refund')
            .removeClass('danger')
            .toggleClass('danger', !approving);

        $confirmError.prop('hidden', true).text('');
        $confirm.prop('hidden', false);

        window.setTimeout(function () {
            $confirmText.trigger('focus');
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

        var approving = confirmMode === 'approved';
        var note = String($confirmText.val() || '').trim();

        if (!approving && note === '') {
            $confirmError.prop('hidden', false).text('Add a short reason — it is sent to the user.');
            $confirmText.trigger('focus');
            return;
        }

        var payload = { decision: approving ? 'approved' : 'rejected', confirm: true };
        if (note !== '') {
            payload.note = note;
        }

        $confirmSubmit.prop('disabled', true).text('Saving…');
        $confirmError.prop('hidden', true).text('');

        ajax({
            url: cfg.endpoints.decide.replace('__id__', activeRow.id),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(payload)
        })
            .done(function (response) {
                closeConfirm();
                closeDrawer();
                toast(response.message || 'Campaign request reviewed.');
                load();
            })
            .fail(function (xhr) {
                $confirmError.prop('hidden', false).text(firstError(xhr) || 'Could not review that campaign.');
            })
            .always(function () {
                $confirmSubmit.prop('disabled', false).text(approving ? 'Approve campaign' : 'Reject & refund');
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

    $('#cpPlatform').on('change', function () {
        state.platform = String($(this).val() || '');
        state.page = 1;
        load();
    });

    $('#cpFrom').on('change', function () {
        state.from = String($(this).val() || '');
        state.page = 1;
        load();
    });

    $('#cpTo').on('change', function () {
        state.to = String($(this).val() || '');
        state.page = 1;
        load();
    });

    $('#cpSort').on('change', function () {
        state.sort = String($(this).val() || 'newest');
        state.page = 1;
        load();
    });

    $('#cpPerPage').on('change', function () {
        state.per_page = Number($(this).val()) || 25;
        state.page = 1;
        load();
    });

    $reset.on('click', function () {
        state.q = '';
        state.platform = '';
        state.from = '';
        state.to = '';
        state.sort = 'newest';
        state.page = 1;
        $search.val('');
        $('#cpPlatform').val('');
        $('#cpFrom').val('');
        $('#cpTo').val('');
        $('#cpSort').val('newest');
        load();
    });

    $pager.on('click', '[data-cp-page]', function () {
        if ($(this).prop('disabled')) {
            return;
        }
        var direction = $(this).data('cp-page');
        if (direction === 'prev' && meta.current_page > 1) {
            state.page = Number(meta.current_page) - 1;
            load();
        } else if (direction === 'next' && meta.current_page < meta.last_page) {
            state.page = Number(meta.current_page) + 1;
            load();
        }
    });

    $('#cpRefresh').on('click', function () {
        load();
        toast('Refreshed.');
    });

    $rows.on('click', 'tr[data-id]', function (event) {
        if ($(event.target).closest('a, button').length) {
            return;
        }
        openDrawer($(this).data('id'));
    });

    $rows.on('click', '[data-cp-open]', function () {
        openDrawer($(this).closest('tr').data('id'));
    });

    $rows.on('click', '[data-cp-approve]', function () {
        openConfirm('approved', rowsById[$(this).closest('tr').data('id')]);
    });

    $rows.on('click', '[data-cp-reject]', function () {
        openConfirm('rejected', rowsById[$(this).closest('tr').data('id')]);
    });

    $approve.on('click', function () {
        openConfirm('approved', activeRow);
    });

    $reject.on('click', function () {
        openConfirm('rejected', activeRow);
    });

    $confirmSubmit.on('click', submitConfirm);

    $('[data-cp-cancel]').on('click', closeConfirm);
    $('[data-cp-close]').on('click', closeDrawer);

    $confirmText.on('keydown', function (event) {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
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
