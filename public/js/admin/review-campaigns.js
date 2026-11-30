/**
 * TL Store admin — review campaigns.
 *
 * The card grid, the filters and the availability switch talk to the JSON data
 * endpoint. Opening "Report" pulls the campaign report as an HTML fragment over
 * jQuery/AJAX and shows it in a dialog; every review inside that report opens
 * its own detail dialog the same way.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_REVIEW_CAMPAIGNS;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var CHIP_ORDER = ['all', 'draft', 'active', 'paused', 'ended', 'archived'];

    var state = { q: '', status: 'all', currency: '', app_id: '', sort: 'newest', page: 1, per_page: 12 };
    var meta = { current_page: 1, last_page: 1, total: 0, from: null, to: null };
    var statusCounts = {};
    var rowsById = {};
    var pendingRequest = null;
    var searchTimer = null;
    var toastTimer = null;
    var currencyOptionsLoaded = false;
    var reportCampaignId = null;

    var $cards = $('#rcCards'),
        $empty = $('#rcEmpty'),
        $stats = $('#rcStats'),
        $count = $('#rcCount'),
        $chips = $('#rcStatusChips'),
        $filters = $('#rcFilters'),
        $reset = $('#rcReset'),
        $search = $('#rcSearch'),
        $pager = $('#rcPager'),
        $range = $('#rcRange'),
        $pageLabel = $('#rcPageLabel'),
        $toast = $('#rcToast'),
        $report = $('#rcReport'),
        $reportBody = $('#rcReportBody'),
        $reportTitle = $('#rcReportTitle'),
        $reportSubtitle = $('#rcReportSubtitle'),
        $reportIcon = $('#rcReportIcon'),
        $reportEdit = $('#rcReportEdit'),
        $review = $('#rcReview'),
        $reviewBody = $('#rcReviewBody'),
        $reviewTitle = $('#rcReviewTitle'),
        $reviewSubtitle = $('#rcReviewSubtitle');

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

    function firstError(xhr) {
        var body = xhr && xhr.responseJSON;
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

    function toast(message, isError) {
        window.clearTimeout(toastTimer);
        $toast.text(message).toggleClass('is-error', !!isError).prop('hidden', false);
        toastTimer = window.setTimeout(function () {
            $toast.prop('hidden', true);
        }, 4800);
    }

    function badgeClass(tone) {
        return tone === 'green' ? 'badge green' : tone === 'red' ? 'badge red' : tone === 'gold' ? 'badge gold' : 'badge';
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

    function chipKeys() {
        var keys = CHIP_ORDER.slice();
        Object.keys(statusCounts).forEach(function (key) {
            if (key !== 'all' && CHIP_ORDER.indexOf(key) === -1 && Number(statusCounts[key]) > 0) {
                keys.push(key);
            }
        });

        return keys;
    }

    function renderChips() {
        $chips.html(chipKeys().map(function (key) {
            var count = statusCounts[key];
            var label = key === 'all' ? 'All' : (cfg.statuses[key] || key);

            return '<button type="button" class="opt-chip' + (state.status === key ? ' is-active' : '') + '"'
                + ' data-status="' + esc(key) + '">' + esc(label)
                + (count === undefined ? '' : ' <b>' + Number(count) + '</b>')
                + '</button>';
        }).join(''));
    }

    function renderCurrencies(currencies) {
        if (currencyOptionsLoaded || !currencies) {
            return;
        }

        var options = ['<option value="">Any currency</option>'];
        (currencies || []).forEach(function (currency) {
            options.push('<option value="' + esc(currency.code) + '">' + esc(currency.label) + '</option>');
        });

        $('#rcCurrency').html(options.join(''));
        currencyOptionsLoaded = true;
    }

    function card(row) {
        var icon = row.app_icon
            ? '<img src="' + esc(row.app_icon) + '" alt="">'
            : '▣';

        var progressFull = row.maximum_review !== null && row.slots_left === 0;
        var toggleLabel = row.live ? 'Active' : (row.status === 'paused' ? 'Paused' : row.status_label);

        return ''
            + '<article class="card opt-card' + (row.live ? '' : ' is-paused') + '" data-id="' + Number(row.id) + '">'
            + '<div class="opt-card-head">'
            + '<span class="opt-logo">' + icon + '</span>'
            + '<div style="flex:1;min-width:0">'
            + '<h3>' + esc(row.app_name) + '</h3>'
            + '<div class="opt-key">'
            + '<span class="' + badgeClass(row.status_tone) + '">' + esc(row.status_label) + '</span>'
            + '<code>' + esc(row.campaign_key) + '</code>'
            + '</div></div></div>'
            + '<div class="opt-desc">' + esc(row.developer || 'Independent listing') + ' · ' + esc(row.app_store || 'Store unknown') + '</div>'
            + '<div class="opt-facts">'
            + '<div class="opt-fact"><span>Budget</span><strong>' + esc(row.budget) + ' ' + esc(row.currency) + '</strong></div>'
            + '<div class="opt-fact"><span>Reward / review</span><strong>' + esc(row.reward) + ' ' + esc(row.currency) + '</strong></div>'
            + '<div class="opt-fact"><span>Reviews</span><strong>' + Number(row.reviews_count).toLocaleString() + '</strong></div>'
            + '<div class="opt-fact"><span>Location</span><strong>' + esc(row.location_label) + '</strong></div>'
            + '</div>'
            + '<div>'
            + '<div class="rc-progress' + (progressFull ? ' is-full' : '') + '"><span style="width:' + Number(row.progress_pct) + '%"></span></div>'
            + '<div class="rc-progress-meta"><span>' + esc(row.progress_label) + '</span><span>' + esc(row.spent) + ' paid</span></div>'
            + '</div>'
            + '<div class="rc-meta">'
            + '<span>' + (row.live ? '<i class="rc-live-dot"></i>' : '◷') + ' ' + esc(row.schedule_label) + '</span>'
            + (row.owner ? '<span>♙ ' + esc(row.owner.name) + '</span>' : '<span>♙ Platform-owned</span>')
            + (row.template ? '<span>☑ ' + esc(row.template.label) + '</span>' : '<span>☑ Newest published questionnaire</span>')
            + '</div>'
            + '<div class="opt-card-foot">'
            + (row.can_toggle
                ? '<button type="button" class="opt-switch' + (row.live ? ' is-on' : '') + '" data-rc-toggle title="Pause or resume">'
                    + '<span class="opt-switch-track"></span><span class="opt-switch-label">' + esc(toggleLabel) + '</span></button>'
                : '<span class="opt-switch-label muted">' + esc(row.status_label) + '</span>')
            + '<div class="opt-card-actions">'
            + '<button type="button" class="button small" data-rc-report>Report</button>'
            + (row.can_edit ? '<a class="button secondary small" href="' + esc(cfg.endpoints.edit.replace('__id__', row.id)) + '">Edit</a>' : '')
            + '</div></div>'
            + '</article>';
    }

    function renderRows(rows) {
        rowsById = {};
        rows.forEach(function (row) {
            rowsById[row.id] = row;
        });

        if (!rows.length) {
            $cards.empty().prop('hidden', true);
            $empty.prop('hidden', false);
            return;
        }

        $empty.prop('hidden', true);
        $cards.prop('hidden', false).html(rows.map(card).join(''));
    }

    function renderMeta() {
        var total = Number(meta.total || 0);
        $count.text(total === 1 ? '1 campaign' : total.toLocaleString() + ' campaigns');

        var lastPage = Math.max(1, Number(meta.last_page || 1));
        var currentPage = Math.min(lastPage, Math.max(1, Number(meta.current_page || 1)));

        $pager.prop('hidden', total === 0);
        $pageLabel.text('Page ' + currentPage + ' of ' + lastPage);
        $range.text(meta.from && meta.to ? 'Showing ' + meta.from + '–' + meta.to + ' of ' + total.toLocaleString() : '');
        $pager.find('[data-rc-page="prev"]').prop('disabled', currentPage <= 1);
        $pager.find('[data-rc-page="next"]').prop('disabled', currentPage >= lastPage);
    }

    function renderFilterState() {
        var dirty = state.q !== '' || state.status !== 'all' || state.currency !== '' || state.app_id !== '' || state.sort !== 'newest';
        $reset.prop('hidden', !dirty);

        $filters.find('[data-filter-wrap]').each(function () {
            var key = $(this).data('filter-wrap');
            var value = key === 'sort' ? (state.sort === 'newest' ? '' : state.sort) : String(state[key] || '');
            $(this).toggleClass('is-set', value !== '');
        });
    }

    // ------------------------------------------------------------------ data

    function load() {
        if (pendingRequest) {
            pendingRequest.abort();
        }

        pendingRequest = ajax({ url: cfg.endpoints.data, data: state })
            .done(function (response) {
                meta = response.meta || meta;
                statusCounts = response.status_counts || {};
                renderStats(response.stats || []);
                renderChips();
                renderCurrencies(response.currencies || []);
                renderRows(response.rows || []);
                renderMeta();
                renderFilterState();
            })
            .fail(function (xhr) {
                if (xhr.statusText === 'abort') {
                    return;
                }
                toast(firstError(xhr) || 'Could not load the campaigns.', true);
            })
            .always(function () {
                pendingRequest = null;
            });
    }

    // ---------------------------------------------------------------- dialogs

    function openReport(id) {
        var row = rowsById[id];
        reportCampaignId = Number(id);

        $reportTitle.text(row ? row.app_name + ' · campaign report' : 'Campaign report');
        $reportSubtitle.text(row ? row.campaign_key + ' · ' + row.status_label + ' · ' + row.currency : '');
        $reportIcon.html(row && row.app_icon ? '<img src="' + esc(row.app_icon) + '" alt="">' : '◈');
        $reportEdit.attr('href', cfg.endpoints.edit.replace('__id__', id));
        $reportBody.html('<div class="rc-loading"><span class="rc-spinner"></span>Loading the report…</div>');
        $report.prop('hidden', false);
        $('body').css('overflow', 'hidden');

        $.ajax({
            url: cfg.endpoints.report.replace('__id__', id),
            method: 'GET',
            dataType: 'html',
            headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .done(function (html) {
                $reportBody.html(html);
            })
            .fail(function (xhr) {
                $reportBody.html('<p class="rc-loading">' + esc(firstError(xhr) || 'Could not load that report.') + '</p>');
            });
    }

    function closeReport() {
        $report.prop('hidden', true);
        if ($review.prop('hidden')) {
            $('body').css('overflow', '');
        }
    }

    function openReview(campaignId, reviewId) {
        $reviewTitle.text('Review #' + reviewId);
        $reviewSubtitle.text('Answers, decision and risk signals');
        $reviewBody.html('<div class="rc-loading"><span class="rc-spinner"></span>Loading the review…</div>');
        $review.prop('hidden', false);

        $.ajax({
            url: cfg.endpoints.review.replace('__id__', campaignId).replace('__review__', reviewId),
            method: 'GET',
            dataType: 'html',
            headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .done(function (html) {
                $reviewBody.html(html);
            })
            .fail(function (xhr) {
                $reviewBody.html('<p class="rc-loading">' + esc(firstError(xhr) || 'Could not load that review.') + '</p>');
            });
    }

    function closeReview() {
        $review.prop('hidden', true);
        if ($report.prop('hidden')) {
            $('body').css('overflow', '');
        }
    }

    // ---------------------------------------------------------------- toggle

    function toggle(id) {
        var row = rowsById[id];
        if (!row) {
            return;
        }

        ajax({ url: cfg.endpoints.toggle.replace('__id__', id), method: 'POST' })
            .done(function (response) {
                toast(response.message || 'Campaign updated.');
                load();
            })
            .fail(function (xhr) {
                toast(firstError(xhr) || 'Could not change that campaign.', true);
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
        }, 260);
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

    $('#rcApp').on('change', function () {
        state.app_id = String($(this).val() || '');
        state.page = 1;
        load();
    });

    $('#rcCurrency').on('change', function () {
        state.currency = String($(this).val() || '');
        state.page = 1;
        load();
    });

    $('#rcSort').on('change', function () {
        state.sort = String($(this).val() || 'newest');
        state.page = 1;
        load();
    });

    $('#rcPerPage').on('change', function () {
        state.per_page = Number($(this).val()) || 12;
        state.page = 1;
        load();
    });

    $reset.on('click', function () {
        state.q = '';
        state.status = 'all';
        state.currency = '';
        state.app_id = '';
        state.sort = 'newest';
        state.page = 1;
        $search.val('');
        $('#rcApp').val('');
        $('#rcCurrency').val('');
        $('#rcSort').val('newest');
        load();
    });

    $pager.on('click', '[data-rc-page]', function () {
        if ($(this).prop('disabled')) {
            return;
        }
        var direction = $(this).data('rc-page');
        if (direction === 'prev' && meta.current_page > 1) {
            state.page = Number(meta.current_page) - 1;
            load();
        } else if (direction === 'next' && meta.current_page < meta.last_page) {
            state.page = Number(meta.current_page) + 1;
            load();
        }
    });

    $cards.on('click', '[data-rc-report]', function () {
        openReport($(this).closest('.opt-card').data('id'));
    });

    $cards.on('click', '[data-rc-toggle]', function () {
        toggle($(this).closest('.opt-card').data('id'));
    });

    $reportBody.on('click', '[data-rc-review]', function () {
        openReview(reportCampaignId, $(this).data('rc-review'));
    });

    $('[data-rc-close-report]').on('click', closeReport);
    $('[data-rc-close-review]').on('click', closeReview);

    $(document).on('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        if (! $review.prop('hidden')) {
            closeReview();
        } else if (! $report.prop('hidden')) {
            closeReport();
        }
    });

    // ----------------------------------------------------------------- start

    load();
}(window.jQuery));
