/**
 * TL Store admin — moderation queues (deposits, app reviews, ad shares).
 *
 * One script drives all three queues added when the generic modules
 * (deposit-moderation, review-moderation, share-moderation) were retired. The
 * page only renders the shell; every interaction below is jQuery AJAX against
 * window.TL_MOD_QUEUE, and the decisions post to the same domain actions the
 * API uses (DecideManualDeposit, DecideReviewSubmission, DecideAdShare) so the
 * wallet ledger, audit entry and user notification stay in one place.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_MOD_QUEUE;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var state = {
        q: '',
        status: 'pending',
        sort: 'oldest',
        page: 1,
        per_page: 12
    };
    var extraFilters = [];
    var statuses = cfg.statuses || {};
    var firstStatus = Object.keys(statuses)[0] || 'all';
    state.status = firstStatus;

    var meta = { current_page: 1, last_page: 1, total: 0, from: null, to: null };
    var statusCounts = {};
    var rowsById = {};
    var activeRow = null;
    var activeId = null;
    var confirmDecision = null;
    var toastTimer = null;
    var searchTimer = null;
    var busy = false;

    var $stats = $('#mqStats'),
        $list = $('#mqList'),
        $empty = $('#mqEmpty'),
        $pager = $('#mqPager'),
        $count = $('#mqCount'),
        $pageLabel = $('#mqPageLabel'),
        $range = $('#mqRange'),
        $chips = $('#mqStatusChips'),
        $filters = $('#mqFilters'),
        $reset = $('#mqReset'),
        $search = $('#mqSearch'),
        $perPage = $('#mqPerPage'),
        $refresh = $('#mqRefresh'),
        $drawer = $('#mqDrawer'),
        $drawerBody = $('#mqDrawerBody'),
        $drawerTitle = $('#mqDrawerTitle'),
        $drawerSubtitle = $('#mqDrawerSubtitle'),
        $drawerBadge = $('#mqDrawerBadge'),
        $footNote = $('#mqFootNote'),
        $approve = $('#mqApprove'),
        $reject = $('#mqReject'),
        $proof = $('#mqProof'),
        $confirm = $('#mqConfirm'),
        $confirmTitle = $('#mqConfirmTitle'),
        $confirmCopy = $('#mqConfirmCopy'),
        $reasonCodeField = $('#mqReasonCodeField'),
        $reasonCode = $('#mqReasonCode'),
        $reasonLabel = $('#mqReasonLabel'),
        $reasonText = $('#mqReasonText'),
        $reasonHelp = $('#mqReasonHelp'),
        $confirmError = $('#mqConfirmError'),
        $confirmSubmit = $('#mqConfirmSubmit'),
        $toast = $('#mqToast');

    if (!cfg.endpoints.data) {
        return;
    }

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
        return tone === 'green' ? 'badge green' : (tone === 'red' ? 'badge red' : (tone === 'gold' ? 'badge gold' : 'badge'));
    }

    function toast(message, isError) {
        $toast.text(message).toggleClass('is-error', !!isError).prop('hidden', false);
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            $toast.prop('hidden', true);
        }, 4600);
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

    function query() {
        var params = {
            q: state.q,
            status: state.status,
            sort: state.sort,
            page: state.page,
            per_page: state.per_page
        };
        extraFilters.forEach(function (key) {
            params[key] = state[key] || '';
        });
        return params;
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
                '<div class="field-help">' + esc(stat.hint || '') + '</div></div>' +
                '</div>';
        }).join(''));
    }

    function renderChips(counts) {
        statusCounts = counts || {};
        var items = [{ key: 'all', label: 'All', count: statusCounts.all }];
        Object.keys(statuses).forEach(function (key) {
            items.push({ key: key, label: statuses[key], count: statusCounts[key] });
        });

        $chips.html(items.map(function (item) {
            var count = item.count === undefined || item.count === null ? '0' : String(item.count);
            return '<button type="button" class="mq-chip' + (state.status === item.key ? ' is-active' : '') + '" data-status="' + esc(item.key) + '">' +
                esc(item.label) + ' <b>' + esc(count) + '</b></button>';
        }).join(''));
    }

    function renderRows(rows) {
        rowsById = {};
        (rows || []).forEach(function (row) {
            rowsById[String(row.id)] = row;
        });

        if (!rows || !rows.length) {
            $list.prop('hidden', true);
            $empty.prop('hidden', false);
            return;
        }

        $empty.prop('hidden', true);
        $list.prop('hidden', false);
        $list.html(rows.map(function (row) {
            var facts = (row.facts || []).map(function (fact) {
                return '<span class="mq-fact">' + esc(fact.label) + ' <b>' + esc(fact.value) + '</b></span>';
            }).join('');
            var risk = row.has_risk
                ? '<span class="badge red">⚑ ' + esc(row.risk_signals) + ' risk</span>'
                : '';
            var proof = row.has_proof ? '<span class="mq-fact">Proof <b>attached</b></span>' : '';

            return '<div class="mq-item" data-id="' + esc(row.id) + '" role="button" tabindex="0">' +
                '<span class="mq-avatar" aria-hidden="true">' + esc(row.initials) + '</span>' +
                '<div class="mq-item-main">' +
                '<div class="mq-item-title"><strong>' + esc(row.title) + '</strong>' +
                '<span class="' + toneClass(row.status_tone) + '">' + esc(row.status_label) + '</span>' + risk + '</div>' +
                '<div class="mq-item-sub">' + esc(row.subtitle) + ' · ' + esc(row.submitted_at || '—') + '</div>' +
                '<div class="mq-facts">' + facts + proof + '</div>' +
                '</div>' +
                '<div class="mq-item-side">' +
                '<span class="mq-amount">' + esc(row.amount) + '</span>' +
                '<span class="mq-wait">waiting ' + esc(row.waiting) + '</span>' +
                '<span class="button secondary small" data-open="' + esc(row.id) + '">' +
                (row.can_decide ? 'Review →' : 'View →') + '</span>' +
                '</div>' +
                '</div>';
        }).join(''));
    }

    function renderMeta() {
        $count.text(meta.total ? meta.total + ' record' + (meta.total === 1 ? '' : 's') : 'No records');
        $pageLabel.text('Page ' + meta.current_page + ' / ' + meta.last_page);
        $range.text(meta.from ? ('Showing ' + meta.from + '–' + meta.to) : '');
        $pager.prop('hidden', meta.last_page <= 1);
        $('[data-mq-page="prev"]').prop('disabled', meta.current_page <= 1);
        $('[data-mq-page="next"]').prop('disabled', meta.current_page >= meta.last_page);
    }

    function setFilterState() {
        var dirty = !!state.q || state.status !== firstStatus || state.sort !== 'oldest';
        extraFilters.forEach(function (key) {
            if (state[key]) {
                dirty = true;
            }
            var $wrap = $('[data-filter-wrap="' + key + '"]');
            $wrap.toggleClass('is-set', !!state[key]);
        });
        $('[data-filter-wrap="sort"]').toggleClass('is-set', state.sort !== 'oldest');
        $reset.prop('hidden', !dirty);
    }

    function load() {
        if (busy) {
            return;
        }
        busy = true;
        $list.addClass('is-busy');
        ajax({
            url: cfg.endpoints.data,
            method: 'GET',
            data: query()
        }).done(function (res) {
            meta = res.meta || meta;
            state.page = meta.current_page || 1;
            renderStats(res.stats);
            renderChips(res.status_counts);
            renderRows(res.rows);
            renderMeta();
            setFilterState();
        }).fail(function (xhr) {
            toast(xhrMessage(xhr, 'The queue could not be loaded.'), true);
        }).always(function () {
            busy = false;
            $list.removeClass('is-busy');
        });
    }

    // ------------------------------------------------------------------ drawer

    function renderSections(sections) {
        return (sections || []).map(function (section) {
            var rows = (section.rows || []).map(function (row) {
                return '<div class="mq-kv"><span>' + esc(row.label) + '</span><strong>' + esc(row.value) + '</strong></div>';
            }).join('');
            return '<section class="mq-panel"><h4>' + esc(section.title) + '</h4>' + rows + '</section>';
        }).join('');
    }

    function renderAnswers(record) {
        if (!record.answers || !record.answers.length) {
            return '';
        }
        var items = record.answers.map(function (answer) {
            var flags = '';
            if (answer.risk) {
                flags += '<span class="mq-answer-flag">Risk option</span>';
            }
            if (answer.attention && answer.attention.passed === false) {
                flags += '<span class="mq-answer-flag">Attention check failed</span>';
            }
            return '<div class="mq-answer' + (answer.risk ? ' is-risk' : '') + (answer.empty ? ' is-empty' : '') + '">' +
                '<div class="mq-answer-ph">' + esc(answer.step || 'Questions') + ' · ' + esc(answer.type_label || '') + flags + '</div>' +
                '<div class="mq-answer-value">' + esc(answer.display || 'No answer recorded') + '</div>' +
                '<div class="mq-item-sub">' + esc(answer.prompt) + '</div>' +
                '</div>';
        }).join('');

        return '<section class="mq-panel"><h4>Answers (' + record.answers.length + ')</h4>' +
            '<div class="mq-answers">' + items + '</div></section>';
    }

    function proofMeta(item) {
        return [item.size, item.mime].filter(function (part) {
            return !!part;
        }).join(' · ');
    }

    function renderEvidence(record) {
        if (!record.evidence || !record.evidence.length) {
            return '';
        }
        var links = record.evidence.map(function (item) {
            // Clicking opens the proof in the preview dialog (proof-preview.js);
            // the file is streamed inline, so nothing is downloaded unless the
            // admin presses "Save image" inside it.
            return '<button type="button" class="mq-evidence-btn"' +
                ' data-proof-url="' + esc(item.url) + '"' +
                ' data-proof-download="' + esc(item.download_url || '') + '"' +
                ' data-proof-type="' + esc(item.type || 'image') + '"' +
                ' data-proof-label="' + esc(item.label) + '"' +
                ' data-proof-meta="' + esc(proofMeta(item)) + '">' +
                esc(item.label) + ' <span aria-hidden="true">⌕</span></button>';
        }).join('');
        return '<section class="mq-panel"><h4>Evidence</h4><div class="mq-evidence">' + links + '</div></section>';
    }

    function renderRecord(record) {
        activeRow = record;
        activeId = record.id;

        $drawerTitle.text(record.title);
        $drawerSubtitle.text(record.subtitle + ' · ' + record.amount);
        $drawerBadge.text(record.status_label).attr('class', toneClass(record.status_tone)).prop('hidden', false);

        $drawerBody.html(
            renderSections(record.sections) +
            renderEvidence(record) +
            renderAnswers(record)
        );

        var pending = !!record.can_decide;
        $approve.prop('hidden', !pending).prop('disabled', false);
        $reject.prop('hidden', !pending).prop('disabled', false);
        $footNote.text(record.decision_notes || ('Waiting ' + record.waiting));

        var proof = (record.evidence && record.evidence.length) ? record.evidence[0] : null;
        $proof
            .prop('hidden', !proof)
            .attr('data-proof-url', proof ? proof.url : '')
            .attr('data-proof-download', proof ? (proof.download_url || '') : '')
            .attr('data-proof-type', proof ? (proof.type || 'image') : 'image')
            .attr('data-proof-label', proof ? proof.label : 'Proof')
            .attr('data-proof-meta', proof ? proofMeta(proof) : '');

        $drawer.prop('hidden', false);
        $('body').addClass('mq-drawer-open');
    }

    function openDrawer(id) {
        activeId = id;
        $drawer.prop('hidden', false);
        $drawerBody.html('<div class="mq-empty"><span class="mq-empty-icon">…</span><h3>Loading record…</h3></div>');
        $approve.prop('hidden', true);
        $reject.prop('hidden', true);
        $proof.prop('hidden', true);
        $drawerBadge.prop('hidden', true);
        $footNote.text('');

        ajax({
            url: cfg.endpoints.show.replace('__id__', String(id)),
            method: 'GET'
        }).done(function (res) {
            if (res && res.record) {
                renderRecord(res.record);
            }
        }).fail(function (xhr) {
            $drawerBody.html('<div class="mq-empty"><span class="mq-empty-icon">!</span><h3>Record unavailable</h3><p>' +
                esc(xhrMessage(xhr, 'This record could not be loaded.')) + '</p></div>');
        });
    }

    function closeDrawer() {
        $drawer.prop('hidden', true);
        $('body').removeClass('mq-drawer-open');
        activeRow = null;
        activeId = null;
    }

    // ----------------------------------------------------------------- decisions

    function reasonCodes() {
        if (activeRow && activeRow.reason_codes && Object.keys(activeRow.reason_codes).length) {
            return activeRow.reason_codes;
        }
        return cfg.reason_codes || {};
    }

    function openConfirm(decision) {
        if (!activeId) {
            return;
        }
        confirmDecision = decision;
        $confirmError.prop('hidden', true).text('');
        $reasonText.val('');
        $reasonCode.val('');

        var codes = reasonCodes();
        var hasCodes = Object.keys(codes).length > 0;
        $reasonCodeField.prop('hidden', !hasCodes);
        if (hasCodes) {
            var options = ['<option value="">No reason code</option>'];
            Object.keys(codes).forEach(function (key) {
                options.push('<option value="' + esc(key) + '">' + esc(codes[key]) + '</option>');
            });
            $reasonCode.html(options.join(''));
        }

        var label = activeRow ? activeRow.title : 'this record';
        if (decision === 'approved') {
            $confirmTitle.text('Approve ' + label + '?');
            $confirmCopy.text('The wallet reward or deposit credit is applied immediately and the user is notified in the app.');
            $reasonLabel.text('Note (optional)');
            $reasonHelp.text('Shown in the audit trail. The user is notified of the approval either way.');
        } else {
            $confirmTitle.text('Reject ' + label + '?');
            $confirmCopy.text('The user is notified with your reason so they can fix and resubmit.');
            $reasonLabel.text('Reason (required)');
            $reasonHelp.text('At least 4 characters. Delivered to the user with the rejection notification.');
        }

        $confirmSubmit.text(decision === 'approved' ? 'Approve' : 'Reject')
            .toggleClass('danger', decision !== 'approved');
        $confirm.prop('hidden', false);
        setTimeout(function () {
            $reasonText.trigger('focus');
        }, 30);
    }

    function closeConfirm() {
        $confirm.prop('hidden', true);
        confirmDecision = null;
    }

    function submitDecision() {
        if (!confirmDecision || !activeId) {
            return;
        }
        var reason = $.trim($reasonText.val() || '');
        if (confirmDecision === 'rejected' && reason.length < 4) {
            $confirmError.text('A reason of at least 4 characters is required to reject.').prop('hidden', false);
            return;
        }

        var payload = { decision: confirmDecision, reason: reason || null };
        var code = $reasonCode.val();
        if (code) {
            payload.reason_code = code;
        }

        $confirmSubmit.prop('disabled', true);
        $confirmError.prop('hidden', true);

        ajax({
            url: cfg.endpoints.decide.replace('__id__', String(activeId)),
            method: 'POST',
            data: payload
        }).done(function (res) {
            toast(res.message || 'Decision recorded.');
            closeConfirm();
            if (res.stats) {
                renderStats(res.stats);
            }
            if (res.status_counts) {
                renderChips(res.status_counts);
            }
            if (res.record) {
                renderRecord(res.record);
            }
            load();
            if (activeId) {
                var $item = $list.find('[data-id="' + String(activeId) + '"]');
                if ($item.length) {
                    $item.removeClass('is-busy');
                }
            }
        }).fail(function (xhr) {
            $confirmError.text(xhrMessage(xhr, 'The decision could not be recorded.')).prop('hidden', false);
        }).always(function () {
            $confirmSubmit.prop('disabled', false);
        });
    }

    // -------------------------------------------------------------------- events

    $search.on('input', function () {
        var value = $(this).val();
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            state.q = $.trim(value || '');
            state.page = 1;
            load();
        }, 280);
    });

    $chips.on('click', '.mq-chip', function () {
        state.status = $(this).data('status');
        state.page = 1;
        load();
    });

    $filters.on('change', '[data-mq-filter]', function () {
        var key = $(this).data('mq-filter');
        var value = $(this).val();
        if (key === 'sort') {
            state.sort = value;
        } else {
            state[key] = value;
        }
        state.page = 1;
        load();
    });

    $reset.on('click', function () {
        state.q = '';
        state.sort = 'oldest';
        state.status = firstStatus;
        state.page = 1;
        extraFilters.forEach(function (key) {
            state[key] = '';
            $('#mqFilter-' + key).val('');
        });
        $('#mqFilter-sort').val('oldest');
        $search.val('');
        load();
    });

    $perPage.on('change', function () {
        state.per_page = parseInt($(this).val(), 10) || 12;
        state.page = 1;
        load();
    });

    $refresh.on('click', function () {
        load();
        if (activeId) {
            openDrawer(activeId);
        }
    });

    $list.on('click', '.mq-item', function () {
        openDrawer($(this).data('id'));
    });

    $list.on('keydown', '.mq-item', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            openDrawer($(this).data('id'));
        }
    });

    $('[data-mq-page]').on('click', function () {
        var direction = $(this).data('mq-page');
        if (direction === 'prev' && state.page > 1) {
            state.page -= 1;
            load();
        } else if (direction === 'next' && state.page < meta.last_page) {
            state.page += 1;
            load();
        }
    });

    $drawer.on('click', '[data-mq-close]', closeDrawer);
    $approve.on('click', function () {
        openConfirm('approved');
    });
    $reject.on('click', function () {
        openConfirm('rejected');
    });
    $confirm.on('click', '[data-mq-cancel]', closeConfirm);
    $confirmSubmit.on('click', submitDecision);

    $(document).on('keydown', function (event) {
        if (event.key === 'Escape') {
            if (!$confirm.prop('hidden')) {
                closeConfirm();
            } else if (!$drawer.prop('hidden')) {
                closeDrawer();
            }
        }
    });

    // Extra filters declared by the page (currency, channel, …).
    $filters.find('[data-mq-filter]').each(function () {
        var key = $(this).data('mq-filter');
        if (key !== 'sort') {
            extraFilters.push(key);
            state[key] = '';
        }
    });

    renderStats(cfg.initial_stats || []);
    load();
})(window.jQuery);
