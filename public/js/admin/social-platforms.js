/**
 * TL Store admin — social reward platforms.
 *
 * Cards, filters, the create/edit drawer, the availability switch and delete all
 * talk to the JSON endpoints over jQuery AJAX. Rewards are typed in major units
 * and the currency comes from a picker, so the page never asks for minor units.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_SOCIAL;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var state = { q: '', status: 'all', currency: '', sort: 'order' };
    var meta = { current_page: 1, last_page: 1, total: 0, from: null, to: null };
    var statusCounts = {};
    var rowsById = {};
    var editing = null;
    var pendingRequest = null;
    var searchTimer = null;
    var toastTimer = null;
    var deleteTarget = null;

    var $cards = $('#optCards'),
        $empty = $('#optEmpty'),
        $stats = $('#optStats'),
        $count = $('#optCount'),
        $chips = $('#optStatusChips'),
        $filters = $('#optFilters'),
        $reset = $('#optReset'),
        $search = $('#optSearch'),
        $pager = $('#optPager'),
        $range = $('#optRange'),
        $pageLabel = $('#optPageLabel'),
        $drawer = $('#optDrawer'),
        $drawerTitle = $('#optDrawerTitle'),
        $drawerSubtitle = $('#optDrawerSubtitle'),
        $formError = $('#optFormError'),
        $footNote = $('#optFootNote'),
        $save = $('#optSave'),
        $confirm = $('#optConfirm'),
        $confirmCopy = $('#optConfirmCopy'),
        $confirmError = $('#optConfirmError'),
        $confirmSubmit = $('#optConfirmSubmit'),
        $toast = $('#optToast'),
        $active = $('#optActive'),
        $activeToggle = $('#optActiveToggle'),
        $activeLabel = $('#optActiveLabel'),
        $reward = $('#optReward'),
        $currency = $('#optRewardCurrency');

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

    function toast(message, isError) {
        window.clearTimeout(toastTimer);
        $toast.text(message).toggleClass('is-error', !!isError).prop('hidden', false);
        toastTimer = window.setTimeout(function () {
            $toast.prop('hidden', true);
        }, 4600);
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
        $chips.html(Object.keys(cfg.statuses).map(function (key) {
            var count = statusCounts[key];
            return '<button type="button" class="opt-chip' + (state.status === key ? ' is-active' : '') + '"'
                + ' data-status="' + esc(key) + '">'
                + esc(cfg.statuses[key])
                + (count === undefined ? '' : ' <b>' + Number(count) + '</b>')
                + '</button>';
        }).join(''));
    }

    function card(row) {
        var facts = ''
            + '<div class="opt-facts">'
            + '<div class="opt-fact"><span>Reward</span><strong>' + esc(row.reward) + ' ' + esc(row.currency) + '</strong></div>'
            + '<div class="opt-fact"><span>Follows</span><strong>' + Number(row.followers).toLocaleString() + '</strong></div>'
            + '<div class="opt-fact"><span>Order</span><strong>#' + Number(row.sort_order) + '</strong></div>'
            + '<div class="opt-fact"><span>Key</span><strong>' + esc(row.key) + '</strong></div>'
            + '</div>';

        var channel = row.channel_url
            ? '<a class="opt-desc" href="' + esc(row.channel_url) + '" target="_blank" rel="noopener" style="color:var(--green);font-weight:700;text-decoration:none;overflow-wrap:anywhere">'
                + esc(row.channel_url) + '</a>'
            : '';

        return ''
            + '<article class="card opt-card' + (row.active ? '' : ' is-paused') + '" data-id="' + Number(row.id) + '">'
            + '<div class="opt-card-head">'
            + '<span class="opt-logo opt-avatar">' + esc(row.icon || '◈') + '</span>'
            + '<div style="flex:1;min-width:0"><h3>' + esc(row.name) + '</h3>'
            + '<div class="opt-key"><span class="' + badgeClass(row.status_tone) + '">' + esc(row.status_label) + '</span>'
            + '<code>' + esc(row.currency) + '</code></div></div>'
            + '</div>'
            + facts
            + channel
            + '<div class="opt-card-foot">'
            + '<button type="button" class="opt-switch' + (row.active ? ' is-on' : '') + '" data-opt-toggle title="Toggle availability">'
            + '<span class="opt-switch-track"></span><span class="opt-switch-label">' + esc(row.status_label) + '</span>'
            + '</button>'
            + '<div class="opt-card-actions">'
            + '<button type="button" class="button secondary small" data-opt-edit>Edit</button>'
            + (row.can_delete ? '<button type="button" class="button danger small" data-opt-delete>Delete</button>' : '')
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
        $count.text(total === 1 ? '1 platform' : total.toLocaleString() + ' platforms');

        var lastPage = Math.max(1, Number(meta.last_page || 1));
        var currentPage = Math.min(lastPage, Math.max(1, Number(meta.current_page || 1)));

        $pager.prop('hidden', lastPage <= 1);
        $pageLabel.text('Page ' + currentPage + ' of ' + lastPage);
        $range.text(meta.from && meta.to ? 'Showing ' + meta.from + '–' + meta.to + ' of ' + total.toLocaleString() : '');
        $pager.find('[data-opt-page="prev"]').prop('disabled', currentPage <= 1);
        $pager.find('[data-opt-page="next"]').prop('disabled', currentPage >= lastPage);
    }

    function renderFilterState() {
        var dirty = state.q !== '' || state.currency !== '' || state.sort !== 'order';
        $reset.prop('hidden', !dirty);
        $filters.find('[data-filter-wrap]').each(function () {
            var key = $(this).data('filter-wrap');
            $(this).toggleClass('is-set', String(state[key] || '') !== '');
        });
    }

    function renderPreview() {
        var amount = Number($reward.val()) || 0;
        var option = $currency.find('option:selected');
        var code = String($currency.val() || 'USD');
        var symbol = option.length ? String(option.data('symbol') || '') : '';

        $('#optRewardPreview').text(
            'Each verified follow credits ' + amount.toFixed(2) + ' ' + code
            + (symbol ? ' (' + symbol + ')' : '') + ' to the user\'s bonus wallet.'
        );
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
                renderRows(response.rows || []);
                renderMeta();
                renderFilterState();
            })
            .fail(function (xhr) {
                if (xhr.statusText === 'abort') {
                    return;
                }
                toast(firstError(xhr) || 'Could not load the platforms.', true);
            })
            .always(function () {
                pendingRequest = null;
            });
    }

    // ---------------------------------------------------------------- editor

    function setActive(active) {
        $active.prop('checked', !!active);
        $activeToggle.toggleClass('is-on', !!active);
        $activeLabel.text(active ? 'Live' : 'Paused');
    }

    function openEditor(row) {
        editing = row ? Number(row.id) : null;

        $formError.prop('hidden', true).text('');
        $drawer.prop('hidden', false);
        $('body').css('overflow', 'hidden');
        $drawerTitle.text(row ? 'Edit ' + row.name : 'New platform');
        $drawerSubtitle.text(row ? (row.key + ' · ' + row.currency) : 'Channel, reward and currency');
        $footNote.text(row
            ? 'Saving updates the reward card immediately.'
            : 'The platform appears in the app as soon as it is saved.');
        $save.text(row ? 'Save changes' : 'Create platform');

        $('#optName').val(row ? row.name : '');
        $('#optKey').val(row ? row.key : '');
        $('#optIcon').val(row ? row.icon : '');
        $('#optChannel').val(row ? row.channel_url : '');
        $('#optOrder').val(row ? row.sort_order : 0);
        $reward.val(row ? row.reward_amount : 0.5);

        if (row && $currency.find('option[value="' + row.currency + '"]').length) {
            $currency.val(row.currency);
        }

        setActive(row ? row.active : true);
        renderPreview();
    }

    function closeEditor() {
        $drawer.prop('hidden', true);
        $('body').css('overflow', '');
        editing = null;
    }

    function payload() {
        return {
            name: String($('#optName').val() || '').trim(),
            handle_key: String($('#optKey').val() || '').trim(),
            icon: String($('#optIcon').val() || '').trim(),
            channel_url: String($('#optChannel').val() || '').trim(),
            reward_amount: Number($reward.val()),
            currency: String($currency.val() || '').toUpperCase(),
            sort_order: Number($('#optOrder').val()) || 0,
            is_active: $active.prop('checked')
        };
    }

    function save() {
        var body = payload();

        if (!body.name) {
            $formError.prop('hidden', false).text('Give the platform a name.');
            return;
        }
        if (!body.handle_key) {
            $formError.prop('hidden', false).text('Platform key is required.');
            return;
        }
        if (!body.channel_url) {
            $formError.prop('hidden', false).text('Add the channel URL users should follow.');
            return;
        }

        var label = editing ? 'Save changes' : 'Create platform';

        $save.prop('disabled', true).text('Saving…');
        $formError.prop('hidden', true).text('');

        var url = editing ? cfg.endpoints.update.replace('__id__', editing) : cfg.endpoints.store;

        ajax({ url: url, method: editing ? 'PATCH' : 'POST', contentType: 'application/json', data: JSON.stringify(body) })
            .done(function (response) {
                closeEditor();
                toast(response.message || 'Saved.');
                load();
            })
            .fail(function (xhr) {
                $formError.prop('hidden', false).text(firstError(xhr) || 'Could not save that platform.');
            })
            .always(function () {
                $save.prop('disabled', false).text(label);
            });
    }

    // -------------------------------------------------------------- toggle/delete

    function toggle(id) {
        if (!rowsById[id]) {
            return;
        }

        ajax({ url: cfg.endpoints.toggle.replace('__id__', id), method: 'POST' })
            .done(function (response) {
                toast(response.message || 'Availability updated.');
                load();
            })
            .fail(function (xhr) {
                toast(firstError(xhr) || 'Could not change availability.', true);
            });
    }

    function askDelete(id) {
        var row = rowsById[id];
        if (!row) {
            return;
        }

        deleteTarget = id;
        $confirmError.prop('hidden', true).text('');
        $confirmCopy.text('“' + row.name + '” and its channel link are removed from the reward screen. This only works while no user has claimed its reward.');
        $confirm.prop('hidden', false);
    }

    function confirmDelete() {
        if (!deleteTarget) {
            return;
        }

        $confirmSubmit.prop('disabled', true).text('Deleting…');

        ajax({ url: cfg.endpoints.destroy.replace('__id__', deleteTarget), method: 'DELETE' })
            .done(function (response) {
                $confirm.prop('hidden', true);
                toast(response.message || 'Platform removed.');
                deleteTarget = null;
                load();
            })
            .fail(function (xhr) {
                $confirmError.prop('hidden', false).text(firstError(xhr) || 'Could not delete that platform.');
            })
            .always(function () {
                $confirmSubmit.prop('disabled', false).text('Delete platform');
            });
    }

    // ---------------------------------------------------------------- events

    $search.on('input', function () {
        var value = String($(this).val() || '');
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(function () {
            state.q = value.trim();
            load();
        }, 260);
    });

    $chips.on('click', '[data-status]', function () {
        var status = $(this).data('status');
        if (state.status === status) {
            return;
        }
        state.status = status;
        load();
    });

    $('#optCurrency').on('change', function () {
        state.currency = String($(this).val() || '');
        load();
    });

    $('#optSort').on('change', function () {
        state.sort = String($(this).val() || 'order');
        load();
    });

    $reset.on('click', function () {
        state.q = '';
        state.currency = '';
        state.sort = 'order';
        $search.val('');
        $('#optCurrency').val('');
        $('#optSort').val('order');
        load();
    });

    $pager.on('click', '[data-opt-page]', function () {
        if ($(this).prop('disabled')) {
            return;
        }
        var direction = $(this).data('opt-page');
        if (direction === 'prev' && meta.current_page > 1) {
            state.page = Number(meta.current_page) - 1;
            load();
        } else if (direction === 'next' && meta.current_page < meta.last_page) {
            state.page = Number(meta.current_page) + 1;
            load();
        }
    });

    $('#optCreate').on('click', function () {
        openEditor(null);
    });

    $cards.on('click', '[data-opt-edit]', function () {
        var id = $(this).closest('.opt-card').data('id');
        ajax({ url: cfg.endpoints.show.replace('__id__', id) })
            .done(function (response) {
                openEditor(response.record);
            })
            .fail(function (xhr) {
                toast(firstError(xhr) || 'Could not load that platform.', true);
            });
    });

    $cards.on('click', '[data-opt-toggle]', function () {
        toggle($(this).closest('.opt-card').data('id'));
    });

    $cards.on('click', '[data-opt-delete]', function () {
        askDelete($(this).closest('.opt-card').data('id'));
    });

    $save.on('click', save);
    $('[data-opt-close]').on('click', closeEditor);
    $('[data-opt-cancel]').on('click', function () {
        $confirm.prop('hidden', true);
        deleteTarget = null;
    });
    $confirmSubmit.on('click', confirmDelete);

    $activeToggle.on('click', function (event) {
        // The switch is a <label>; stop the native toggle so setActive() owns the state.
        event.preventDefault();
        setActive(!$active.prop('checked'));
    });

    $reward.on('input', renderPreview);
    $currency.on('change', renderPreview);

    $(document).on('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        if (!$confirm.prop('hidden')) {
            $confirm.prop('hidden', true);
            deleteTarget = null;
        } else if (!$drawer.prop('hidden')) {
            closeEditor();
        }
    });

    // ----------------------------------------------------------------- start

    load();

    if (cfg.editId) {
        ajax({ url: cfg.endpoints.show.replace('__id__', cfg.editId) })
            .done(function (response) {
                openEditor(response.record);
            });
    }
}(window.jQuery));
