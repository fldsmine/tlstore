/**
 * TL Store admin — withdrawals workspace.
 *
 * The queue, the request drawer and the settlement dialogs are driven by
 * window.TL_WITHDRAWALS over jQuery AJAX; nothing reloads the page. Settlement
 * posts to the same domain action (SettleWithdrawal) the API uses, so the
 * ledger, the user notification, the Telegram job and the audit entry stay in
 * one place.
 *
 * Batch work — claim a run as processing, reject with one reason, download the
 * payout sheet (optionally advancing the selection) and auto pay through the
 * active provider — runs from the selection bar above the table. The sheet is
 * fetched with fetch() because the response is a binary Excel file, not JSON, and
 * the file name and counts come back as headers.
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
    var selected = {};
    var bulkPending = null;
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
        $confirmField = $('#wdConfirmField'),
        $confirmTitle = $('#wdConfirmTitle'),
        $confirmCopy = $('#wdConfirmCopy'),
        $confirmLabel = $('#wdConfirmLabel'),
        $confirmInput = $('#wdConfirmInput'),
        $confirmText = $('#wdConfirmText'),
        $confirmHelp = $('#wdConfirmHelp'),
        $confirmError = $('#wdConfirmError'),
        $confirmSubmit = $('#wdConfirmSubmit'),
        $toast = $('#wdToast'),
        $bulk = $('#wdBulk'),
        $bulkCount = $('#wdBulkCount'),
        $bulkHint = $('#wdBulkHint'),
        $selectAll = $('#wdSelectAll'),
        $bulkAutoReason = $('#wdBulkAutoReason'),
        $autoPayButton = $('#wdAutoPay'),
        $payoutStatusButton = $('#wdPayoutStatus');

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

    // ------------------------------------------------------------- selection

    function selectedIds() {
        return Object.keys(selected)
            .map(Number)
            .filter(function (id) { return !!rowsById[id]; });
    }

    function clearSelection() {
        selected = {};
        renderSelection();
    }

    function toggleSelect(id, on) {
        if (on) {
            selected[id] = true;
        } else {
            delete selected[id];
        }
        renderSelection();
    }

    function autoPayReady() {
        return !!(cfg.autoPay && cfg.autoPay.enabled && cfg.autoPay.available);
    }

    /**
     * Paint the checkboxes and the batch bar from the selection.
     *
     * The bar only offers what the selected rows can actually do: nothing that
     * moves money is shown for a selection that cannot move, and "Auto pay" is
     * hidden unless at least one selected request is payable by the provider.
     */
    function renderSelection() {
        var ids = selectedIds();
        var pendingCount = 0;
        var processingCount = 0;
        var autoReady = 0;
        var firstBlockedReason = '';

        ids.forEach(function (id) {
            var row = rowsById[id];
            if (!row) {
                return;
            }
            if (row.status === 'pending') {
                pendingCount += 1;
            }
            if (row.status === 'processing') {
                processingCount += 1;
                if (row.can_auto_pay) {
                    autoReady += 1;
                } else if (firstBlockedReason === '' && row.auto_pay_reason) {
                    firstBlockedReason = row.auto_pay_reason;
                }
            }
        });

        $rows.find('tr[data-id]').each(function () {
            var id = Number($(this).data('id'));
            $(this).toggleClass('is-selected', !!selected[id]);
            $(this).find('.wd-pick').prop('checked', !!selected[id]);
        });

        var total = Object.keys(rowsById).length;
        $selectAll
            .prop('checked', total > 0 && ids.length >= total)
            .prop('indeterminate', ids.length > 0 && ids.length < total);

        $bulk.prop('hidden', ids.length === 0);
        $bulkCount.text(ids.length + ' selected');

        var notes = [];
        if (pendingCount) {
            notes.push(pendingCount + ' pending');
        }
        if (processingCount) {
            notes.push(processingCount + ' processing');
        }
        $bulkHint.text(notes.length ? notes.join(' · ') : '');

        $bulk.find('[data-wd-bulk="processing"]').prop('hidden', pendingCount === 0)
            .text('Mark ' + (pendingCount === 1 ? 'processing' : pendingCount + ' processing'));
        $bulk.find('[data-wd-bulk="download"]').prop('hidden', (pendingCount + processingCount) === 0);
        $bulk.find('[data-wd-bulk="paid"]').prop('hidden', (pendingCount + processingCount) === 0)
            .text((pendingCount + processingCount) > 1 ? 'Mark ' + (pendingCount + processingCount) + ' paid' : 'Mark paid');
        $bulk.find('[data-wd-bulk="download-processing"]').prop('hidden', pendingCount === 0);
        $bulk.find('[data-wd-bulk="download-paid"]').prop('hidden', processingCount === 0);
        $bulk.find('[data-wd-bulk="reject"]').prop('hidden', (pendingCount + processingCount) === 0)
            .text((pendingCount + processingCount) > 1 ? 'Reject ' + (pendingCount + processingCount) : 'Reject');
        // Still offered when nothing is payable: clicking it says why, which is
        // the question a "processing" row with no Auto pay button raises.
        $bulk.find('[data-wd-bulk="auto-pay"]')
            .prop('hidden', !autoPayReady() || processingCount === 0)
            .text(autoReady > 0
                ? 'Auto pay ' + (autoReady === 1 ? '1 request' : autoReady + ' requests')
                : 'Auto pay')
            .toggleClass('is-blocked', autoReady === 0)
            .attr('aria-disabled', autoReady === 0 ? 'true' : 'false');

        var autoReason = processingCount > 0 && autoReady === 0 && firstBlockedReason !== ''
            ? 'Not payable automatically: ' + firstBlockedReason
            : '';

        $bulkAutoReason.prop('hidden', autoReason === '').text(autoReason);
    }

    /** The first sentence of a refusal, for a row that has no room for three. */
    function firstSentence(text) {
        var value = String(text || '').trim();
        var cut = value.indexOf('. ');
        return cut === -1 ? value : value.slice(0, cut + 1);
    }

    /**
     * Why this processing row cannot be auto paid, under its status.
     *
     * Hiding the option entirely (the first version did) reads as "the console
     * does not support this yet"; a disabled-looking button plus the reason says
     * what to fix. The full text lives in the tooltip and the drawer.
     */
    function autoBlockedNote(row) {
        if (row.status !== 'processing' || row.can_auto_pay || !row.auto_pay_reason) {
            return '';
        }

        return '<div class="wd-auto-blocked" title="' + esc(row.auto_pay_reason) + '">'
            + '⚠ ' + esc(firstSentence(row.auto_pay_reason)) + '</div>';
    }

    /** The little provider tag under the status of a row that auto pay touched. */
    function autoTag(row) {
        var auto = row.auto || {};

        if (!auto.status) {
            return '';
        }

        var label = auto.status === 'completed' ? 'Provider paid'
            : auto.status === 'accepted' ? 'Provider in flight'
                : auto.status === 'pending_review' ? 'Provider reviewing payee'
                    : 'Provider ' + auto.status;
        var cls = auto.status === 'failed' ? ' is-failed'
            : auto.status === 'completed' ? ' is-paid' : '';

        return '<span class="wd-auto-tag' + cls + '" title="' + esc(auto.message || '') + '">' + esc(label) + '</span>';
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

        // A selection belongs to the page it was made on: keeping ids that are
        // no longer visible would let a batch reach rows the operator cannot see.
        Object.keys(selected).forEach(function (id) {
            if (!rowsById[id]) {
                delete selected[id];
            }
        });

        if (!rows.length) {
            $rows.empty();
            $empty.prop('hidden', false);
            renderSelection();
            return;
        }

        $empty.prop('hidden', true);
        $rows.html(rows.map(function (row) {
            var auto = row.auto || {};
            var autoPayable = !!row.can_auto_pay;
            var actions = '<div class="wd-row-actions">'
                + '<button type="button" class="button secondary small" data-wd-open>Review</button>'
                + (row.status === 'processing'
                    ? '<button type="button" class="button small' + (autoPayable ? '' : ' is-blocked') + '"'
                        + ' data-wd-auto-pay aria-disabled="' + (autoPayable ? 'false' : 'true') + '"'
                        + ' title="' + esc(row.auto_pay_reason || 'Pay this request through the provider') + '">Auto pay</button>'
                    : '')
                + (row.can_settle
                    ? '<button type="button" class="button small" data-wd-paid>Mark paid</button>'
                    + '<button type="button" class="button danger small" data-wd-reject>Reject</button>'
                    : '')
                + '</div>';

            var reference = row.provider_reference || auto.reference || '';
            var referenceCell = reference
                ? '<a href="#" data-wd-status title="Check the provider status">' + esc(reference) + '</a>'
                : 'no reference';

            return '<tr data-id="' + Number(row.id) + '" class="' + (activeId === Number(row.id) ? 'is-active' : '') + '">'
                + '<td class="wd-check"><input type="checkbox" class="wd-pick" value="' + Number(row.id) + '" aria-label="Select request ' + Number(row.id) + '"' + (selected[row.id] ? ' checked' : '') + '></td>'
                + '<td><strong>#' + Number(row.id) + '</strong>'
                + '<div class="muted mono">' + referenceCell + '</div></td>'
                + '<td><a class="wd-user" href="' + esc(row.user.href) + '"><strong>' + esc(row.user.name) + '</strong>'
                + '<small>' + esc(row.user.username ? '@' + row.user.username : row.user.email) + '</small></a></td>'
                + '<td><span class="wd-amount">' + esc(row.payout) + '</span> ' + esc(row.currency)
                + '<div class="muted">Fee ' + esc(row.fee) + '</div></td>'
                + '<td>' + esc(row.method) + '<div class="muted">' + esc(row.wallet) + '</div></td>'
                + '<td><span class="' + badgeClass(row.status_tone) + '">' + esc(row.status_label) + '</span>'
                + autoTag(row) + autoBlockedNote(row) + '</td>'
                + '<td>' + esc(row.requested_at || '—') + '<div class="muted">' + esc(row.requested_ago || '') + '</div></td>'
                + '<td>' + actions + '</td>'
                + '</tr>';
        }).join(''));

        renderSelection();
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
                if (response.auto_pay) {
                    cfg.autoPay = response.auto_pay;
                    renderSelection();
                }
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

        if (request.status === 'processing' || (request.auto && request.auto.status)) {
            var auto = request.auto || {};
            body += panel('Auto pay', (auto.status
                ? kv('Provider', auto.provider)
                + kv('Provider status', auto.status)
                + kv('Provider payout', auto.reference)
                + kv('Attempts', (Number(auto.attempts) || 0) + (auto.attempted_at ? ' · last ' + auto.attempted_at : ''))
                + kv('Provider message', auto.message)
                : '<p class="muted" style="font-size:12px;margin:0">This request has not been sent to a provider yet.</p>')
                + (request.auto_pay_reason && !request.can_auto_pay
                    ? '<p class="muted" style="font-size:11px;margin:9px 0 0">' + esc(request.auto_pay_reason) + '</p>'
                    : ''));
        }

        body += panel('User', kv('Name', request.user ? request.user.name : '')
            + kv('Username', request.user ? request.user.username : '')
            + kv('Email', request.user ? request.user.email : '')
            + '<div style="margin-top:9px"><a class="link" href="' + esc(request.user ? request.user.href : '#') + '">Open user workspace →</a></div>');

        $drawerBody.html(body);

        $markPaid.prop('hidden', !request.can_settle);
        $reject.prop('hidden', !request.can_settle);
        $autoPayButton
            .prop('hidden', request.status !== 'processing')
            .toggleClass('is-blocked', !request.can_auto_pay)
            .attr('aria-disabled', request.can_auto_pay ? 'false' : 'true')
            .attr('title', request.auto_pay_reason || 'Pay through the active provider');
        var hasPayout = !!(request.provider_reference || (request.auto && request.auto.reference));
        $payoutStatusButton.prop('hidden', !hasPayout);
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

        $confirmField.prop('hidden', false);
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
        bulkPending = null;
    }

    function submitConfirm() {
        if (confirmMode === 'bulk') {
            submitBulk();
            return;
        }

        if (confirmMode === 'auto-pay-one') {
            if (activeRow) {
                $confirmSubmit.prop('disabled', true).text('Paying…');
                autoPayOne(activeRow.id);
            }
            return;
        }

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

    // ----------------------------------------------------------------- batch

    var BULK_COPY = {
        processing: {
            title: function (n) { return 'Mark ' + n + ' request' + (n === 1 ? '' : 's') + ' as processing?'; },
            copy: 'Processing means finance is paying this run. The money has not moved and the wallet reservation stays in place, so a request can still be rejected (funds released) or marked paid.',
            submit: 'Mark processing',
            danger: false
        },
        reject: {
            title: function (n) { return 'Reject ' + n + ' request' + (n === 1 ? '' : 's') + '?'; },
            copy: 'Each request is closed and its reserved amount is returned to the withdrawal wallet. The reason below is sent to every affected member.',
            submit: 'Reject',
            danger: true
        },
        paid: {
            title: function (n) { return 'Mark ' + n + ' request' + (n === 1 ? '' : 's') + ' as paid?'; },
            copy: 'Only do this once the transfers have actually been made. Each request posts its wallet reservation, notifies the member and writes an audit entry.',
            submit: 'Mark paid',
            danger: false
        },
        'download-processing': {
            title: function (n) { return 'Download ' + n + ' and mark them processing?'; },
            copy: 'An Excel sheet with each member\'s bank, account number, account name, requested amount, fee, payout and currency is downloaded, and the requests move to processing in the same click.',
            submit: 'Download & mark processing',
            danger: false
        },
        'download-paid': {
            title: function (n) { return 'Download ' + n + ' and mark them paid?'; },
            copy: 'Download the payout sheet, then close the requests as paid. Only mark paid once the transfers in the sheet have actually been made — the wallet reservation posts and the member is notified.',
            submit: 'Download & mark paid',
            danger: false
        },
        download: {
            title: function (n) { return 'Download ' + n + ' request' + (n === 1 ? '' : 's') + '?'; },
            copy: 'The payout sheet is downloaded and no status changes.',
            submit: 'Download Excel',
            danger: false
        },
        'auto-pay': {
            title: function (n) { return 'Auto pay ' + n + ' request' + (n === 1 ? '' : 's') + '?'; },
            copy: 'Each request is sent to the active payout provider. Accepted payouts are marked paid with the provider reference; refusals stay in processing with the provider\'s reason so you can retry or pay by hand.',
            submit: 'Auto pay',
            danger: false
        }
    };

    function openBulk(kind) {
        var copy = BULK_COPY[kind];
        var ids = selectedIds();

        if (!copy || !ids.length) {
            return;
        }

        bulkPending = { kind: kind, ids: ids };
        confirmMode = 'bulk';
        activeRow = null;

        $confirmTitle.text(copy.title(ids.length));
        $confirmCopy.text(copy.copy);
        $confirmLabel.text('Reason');
        $confirmHelp.text('');

        var needsReason = kind === 'reject';
        $confirmField.prop('hidden', !needsReason);
        $confirmInput.prop('hidden', true).val('');
        $confirmText.prop('hidden', !needsReason).val('')
            .attr('placeholder', 'e.g. Bank details could not be verified.');

        $confirmSubmit.text(copy.submit)
            .removeClass('danger')
            .toggleClass('danger', !!copy.danger);

        $confirmError.prop('hidden', true).text('');
        $confirm.prop('hidden', false);

        window.setTimeout(function () {
            (needsReason ? $confirmText : $confirmSubmit).trigger('focus');
        }, 60);
    }

    function submitBulk() {
        if (!bulkPending) {
            return;
        }

        var kind = bulkPending.kind;
        var ids = bulkPending.ids;
        var reason = '';

        if (kind === 'reject') {
            reason = String($confirmText.val() || '').trim();
            if (reason.length < 3) {
                $confirmError.prop('hidden', false).text('Add a short reason — it is sent to every affected member.');
                $confirmText.trigger('focus');
                return;
            }
        }

        if (kind === 'download' || kind === 'download-processing' || kind === 'download-paid') {
            closeConfirm();
            downloadBatch(kind === 'download' ? 'none' : (kind === 'download-paid' ? 'paid' : 'processing'), ids);
            return;
        }

        var url = kind === 'reject' ? cfg.endpoints.bulkReject
            : kind === 'processing' ? cfg.endpoints.bulkProcessing
                : kind === 'paid' ? cfg.endpoints.bulkPaid
                    : kind === 'auto-pay' ? cfg.endpoints.autoPayAll
                        : null;

        if (!url) {
            return;
        }

        var payload = { ids: ids };
        if (kind === 'reject') {
            payload.reason = reason;
        }

        $confirmSubmit.prop('disabled', true).text(kind === 'auto-pay' ? 'Paying…' : 'Saving…');
        $confirmError.prop('hidden', true).text('');

        ajax({
            url: url,
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(payload)
        })
            .done(function (response) {
                closeConfirm();
                closeDrawer();
                bulkPending = null;
                clearSelection();
                toast(response.message || 'Batch complete.', kind === 'auto-pay' && response.paid === 0);
                load();
            })
            .fail(function (xhr) {
                $confirmError.prop('hidden', false).text(firstError(xhr) || 'That batch could not be completed.');
            })
            .always(function () {
                $confirmSubmit.prop('disabled', false).text(BULK_COPY[kind].submit);
            });
    }

    /**
     * Fetch the payout sheet as a file.
     *
     * The response is a spreadsheet, so it is read as a blob and saved through a
     * temporary link; the file name and how many rows were marked are headers,
     * which is also how a partial batch (some rows not payable) reports itself.
     */
    function downloadBatch(mark, ids) {
        var form = new FormData();
        ids.forEach(function (id) {
            form.append('ids[]', id);
        });
        if (mark !== 'none') {
            form.append('mark', mark);
        }

        toast('Building the payout sheet…');

        fetch(cfg.endpoints.download, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrf(), Accept: 'application/json, application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' },
            body: form,
            credentials: 'same-origin'
        })
            .then(function (response) {
                var type = response.headers.get('Content-Type') || '';

                if (type.indexOf('application/json') !== -1) {
                    return response.json().then(function (body) {
                        throw new Error(body.message || 'Nothing in that selection can be paid.');
                    });
                }

                if (!response.ok) {
                    throw new Error('The payout sheet could not be built.');
                }

                var name = response.headers.get('X-Download-Filename') || 'withdrawals.xlsx';
                var marked = Number(response.headers.get('X-Withdrawal-Marked') || 0);
                var skipped = Number(response.headers.get('X-Withdrawal-Skipped') || 0);

                return response.blob().then(function (blob) {
                    saveBlob(blob, name);
                    clearSelection();
                    toast(marked > 0
                        ? name + ' downloaded · ' + marked + ' marked ' + (mark === 'paid' ? 'paid' : 'processing') + (skipped ? ' · ' + skipped + ' skipped' : '')
                        : name + ' downloaded' + (skipped ? ' · ' + skipped + ' skipped' : ''));
                    load();
                });
            })
            .catch(function (error) {
                toast(error.message || 'The payout sheet could not be built.', true);
            });
    }

    function saveBlob(blob, name) {
        var url = URL.createObjectURL(blob);
        var link = document.createElement('a');

        link.href = url;
        link.download = name;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        window.setTimeout(function () {
            URL.revokeObjectURL(url);
        }, 3000);
    }

    /** Confirming money movement is not optional: one provider payout, one dialog. */
    function openAutoPayConfirm(row) {
        if (!row) {
            return;
        }

        confirmMode = 'auto-pay-one';
        bulkPending = null;
        activeRow = row;

        var providerLabel = cfg.autoPay && cfg.autoPay.provider ? cfg.autoPay.provider : 'the active provider';

        $confirmTitle.text('Auto pay request #' + row.id + '?');
        $confirmCopy.text(row.payout + ' ' + row.currency + ' will be sent to ' + providerLabel + ' for ' + row.user.name
            + '. If it is accepted the request is marked paid with the provider reference; if it is refused the request stays in processing with the reason.');
        $confirmLabel.text('');
        $confirmHelp.text('');
        $confirmInput.prop('hidden', true).val('');
        $confirmText.prop('hidden', true).val('');
        $confirmError.prop('hidden', true).text('');
        $confirmField.prop('hidden', true);
        $confirmSubmit.text('Auto pay').removeClass('danger').prop('disabled', false);
        $confirm.prop('hidden', false);
    }

    function autoPayOne(id) {
        ajax({
            url: cfg.endpoints.autoPay.replace('__id__', id),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({})
        })
            .done(function (response) {
                var result = response.result || {};
                closeConfirm();
                toast(response.message || 'Auto pay finished.', !result.paid);
                if (!$drawer.prop('hidden') && activeId) {
                    openDrawer(activeId);
                }
                load();
            })
            .fail(function (xhr) {
                $confirmError.prop('hidden', false).text(firstError(xhr) || 'Auto pay could not be started.');
            })
            .always(function () {
                $confirmSubmit.prop('disabled', false).text('Auto pay');
            });
    }

    function checkPayoutStatus(id) {
        ajax({ url: cfg.endpoints.payoutStatus.replace('__id__', id) })
            .done(function (response) {
                var payout = response.payout || {};
                toast(response.message || 'Provider status checked.', payout.status === 'failed');
                if (!$drawer.prop('hidden')) {
                    openDrawer(id);
                }
                load();
            })
            .fail(function (xhr) {
                toast(firstError(xhr) || 'The provider status could not be read.', true);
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
        if ($(event.target).closest('a, button, input').length) {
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

    $rows.on('change', '.wd-pick', function () {
        toggleSelect(Number($(this).val()), $(this).is(':checked'));
    });

    $selectAll.on('change', function () {
        var on = $(this).is(':checked');
        Object.keys(rowsById).forEach(function (id) {
            if (on) {
                selected[id] = true;
            } else {
                delete selected[id];
            }
        });
        renderSelection();
    });

    $bulk.on('click', '[data-wd-bulk]', function () {
        var kind = String($(this).data('wd-bulk') || '');

        if (kind === 'clear') {
            clearSelection();
            return;
        }

        if (kind === 'auto-pay' && String($(this).attr('aria-disabled')) === 'true') {
            toast($bulkAutoReason.text() || 'None of the selected requests can be paid automatically.', true);
            return;
        }

        openBulk(kind);
    });

    $rows.on('click', '[data-wd-auto-pay]', function (event) {
        event.stopPropagation();
        var row = rowsById[Number($(this).closest('tr').data('id'))];

        if (row && !row.can_auto_pay) {
            toast(row.auto_pay_reason || 'This request cannot be paid automatically yet.', true);
            return;
        }

        openAutoPayConfirm(row);
    });

    $rows.on('click', '[data-wd-status]', function (event) {
        event.preventDefault();
        event.stopPropagation();
        checkPayoutStatus(Number($(this).closest('tr').data('id')));
    });

    $autoPayButton.on('click', function () {
        if (activeRow && !activeRow.can_auto_pay) {
            toast(activeRow.auto_pay_reason || 'This request cannot be paid automatically yet.', true);
            return;
        }

        openAutoPayConfirm(activeRow);
    });

    $payoutStatusButton.on('click', function () {
        if (activeRow) {
            checkPayoutStatus(activeRow.id);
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
