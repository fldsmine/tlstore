/**
 * TL Store admin — subscription groups workspace.
 *
 * The page is the group CRUD plus the overview report (plans per group,
 * activation, members, monthly recurring value). Plans stay in the
 * subscription-plans console and only reference their group by id.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_GROUPS;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var state = { q: '', status: 'all', sort: 'order' };
    var rowsById = {};
    var editingId = null;
    var deletingId = null;
    var searchTimer = null;
    var toastTimer = null;

    var $stats = $('#sgStats'),
        $grid = $('#sgGrid'),
        $empty = $('#sgEmpty'),
        $chips = $('#sgChips'),
        $search = $('#sgSearch'),
        $sort = $('#sgSort'),
        $reset = $('#sgReset'),
        $refresh = $('#sgRefresh'),
        $new = $('#sgNew'),
        $form = $('#sgForm'),
        $formTitle = $('#sgFormTitle'),
        $formCopy = $('#sgFormCopy'),
        $formError = $('#sgFormError'),
        $save = $('#sgSave'),
        $key = $('#sgKey'),
        $name = $('#sgName'),
        $description = $('#sgDescription'),
        $color = $('#sgColor'),
        $colorValue = $('#sgColorValue'),
        $sortOrder = $('#sgSortOrder'),
        $active = $('#sgActive'),
        $confirm = $('#sgConfirm'),
        $confirmCopy = $('#sgConfirmCopy'),
        $confirmError = $('#sgConfirmError'),
        $confirmDelete = $('#sgConfirmDelete'),
        $toast = $('#sgToast');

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

    function renderStats(stats) {
        if (!stats || !stats.length) {
            $stats.html('');
            return;
        }
        $stats.html(stats.map(function (stat) {
            return '<div class="card metric-card">' +
                '<span class="metric-icon" aria-hidden="true">' + esc(stat.icon || '•') + '</span>' +
                '<div><div class="metric-label">' + esc(stat.label) + '</div>' +
                '<div class="metric-value">' + esc(stat.value) + '</div>' +
                '<div class="field-help">' + esc(stat.hint || '') + '</div></div></div>';
        }).join(''));
    }

    function renderChips(counts) {
        counts = counts || {};
        var items = [
            { key: 'all', label: 'All groups', count: counts.all },
            { key: 'active', label: 'Active', count: counts.active },
            { key: 'inactive', label: 'Inactive', count: counts.inactive }
        ];
        $chips.html(items.map(function (item) {
            return '<button type="button" class="sg-chip' + (state.status === item.key ? ' is-active' : '') + '" data-status="' + item.key + '">' +
                esc(item.label) + ' <b>' + esc(item.count || 0) + '</b></button>';
        }).join(''));
    }

    function planRows(plans) {
        if (!plans || !plans.length) {
            return '<div class="sg-plans-empty">No plans point at this group yet.</div>';
        }
        return plans.map(function (plan) {
            return '<div class="sg-plan' + (plan.is_active ? '' : ' is-off') + '">' +
                '<strong>' + esc(plan.name) + '</strong>' +
                (plan.special ? '<span class="badge gold">Special</span>' : '') +
                (plan.is_active ? '' : '<span class="badge">Off</span>') +
                '<span class="sg-plan-interval">' + esc(plan.interval) + '</span>' +
                '<span class="sg-plan-price">' + esc(plan.price) + '</span>' +
                '</div>';
        }).join('');
    }

    function renderCards(rows) {
        rowsById = {};
        (rows || []).forEach(function (row) {
            rowsById[String(row.id)] = row;
        });

        if (!rows || !rows.length) {
            $grid.prop('hidden', true);
            $empty.prop('hidden', false);
            return;
        }
        $empty.prop('hidden', true);
        $grid.prop('hidden', false);

        $grid.html(rows.map(function (row) {
            var mark = (row.name || '?').substring(0, 2).toUpperCase();
            var color = String(row.color_tag || '145A3D').replace(/^#/, '').toUpperCase();
            if (!/^[0-9A-F]{6}$/.test(color)) color = '145A3D';
            return '<article class="card sg-card" data-id="' + esc(row.id) + '">' +
                '<header class="sg-card-head">' +
                '<span class="sg-mark" style="background:#' + color + ';color:#fff" aria-hidden="true">' + esc(mark) + '</span>' +
                '<div><h3>' + esc(row.name) + '</h3>' +
                '<p><code>' + esc(row.group_key) + '</code> · <span class="sg-color-swatch" style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#' + color + '" title="#' + color + '"></span> ' + (row.description ? ' · ' + esc(row.description) : '') + '</p></div>' +
                '<div class="sg-head-badges">' +
                '<span class="badge ' + (row.is_active ? 'green' : '') + '">' + esc(row.status_label) + '</span>' +
                '<span class="badge">#' + esc(row.sort_order) + '</span>' +
                '</div></header>' +
                '<div class="sg-facts">' + (row.facts || []).map(function (fact) {
                    return '<div class="sg-fact"><span>' + esc(fact.label) + '</span><strong>' + esc(fact.value) + '</strong></div>';
                }).join('') + '</div>' +
                '<div class="sg-plans"><h4>Plans in this group</h4>' + planRows(row.plans) + '</div>' +
                '<footer class="sg-card-foot">' +
                '<button type="button" class="button small" data-sg-edit="' + esc(row.id) + '">Edit</button>' +
                '<button type="button" class="button secondary small" data-sg-toggle="' + esc(row.id) + '">' +
                (row.is_active ? 'Deactivate' : 'Activate') + '</button>' +
                (cfg.canDelete ? '<button type="button" class="button danger small" data-sg-delete="' + esc(row.id) + '">Delete</button>' : '') +
                '</footer></article>';
        }).join(''));
    }

    function load() {
        ajax({
            url: cfg.endpoints.data,
            method: 'GET',
            data: { q: state.q, status: state.status, sort: state.sort }
        }).done(function (res) {
            renderStats(res.stats);
            renderChips(res.status_counts);
            renderCards(res.rows);
            $reset.prop('hidden', !state.q && state.status === 'all' && state.sort === 'order');
            $sort.val(state.sort);
        }).fail(function (xhr) {
            toast(xhrMessage(xhr, 'The groups could not be loaded.'), true);
        });
    }

    // -------------------------------------------------------------------- form

    function openCreate() {
        editingId = null;
        $formTitle.text('New group');
        $formCopy.text('Groups label a band of plans in the mobile catalog. Plans keep pointing at their group when you rename it.');
        $formError.prop('hidden', true).text('');
        $key.val('').prop('readonly', false);
        $name.val('');
        $description.val('');
        $color.val('#145A3D');
        $colorValue.val('145A3D');
        $sortOrder.val('0');
        $active.val('1');
        $save.text('Create group');
        $form.prop('hidden', false);
        setTimeout(function () {
            $key.trigger('focus');
        }, 30);
    }

    function fillForm(record) {
        editingId = record.id;
        $formTitle.text('Edit ' + record.name);
        $formCopy.text('Plans in this group stay linked by id; renaming is safe.');
        $formError.prop('hidden', true).text('');
        $key.val(record.group_key).prop('readonly', false);
        $name.val(record.name);
        $description.val(record.description || '');
        var colorTag = String(record.color_tag || '145A3D').replace(/^#/, '').toUpperCase();
        if (!/^[0-9A-F]{6}$/.test(colorTag)) colorTag = '145A3D';
        $color.val('#' + colorTag);
        $colorValue.val(colorTag);
        $sortOrder.val(String(record.sort_order));
        $active.val(record.is_active ? '1' : '0');
        $save.text('Save changes');
        $form.prop('hidden', false);
    }

    function editGroup(id) {
        if (rowsById[String(id)]) {
            fillForm(rowsById[String(id)]);
            return;
        }
        ajax({ url: cfg.endpoints.show.replace('__id__', String(id)), method: 'GET' })
            .done(function (res) {
                if (res && res.record) {
                    fillForm(res.record);
                }
            })
            .fail(function (xhr) {
                toast(xhrMessage(xhr, 'This group could not be loaded.'), true);
            });
    }

    function closeForm() {
        $form.prop('hidden', true);
        editingId = null;
    }

    function save() {
        var payload = {
            group_key: $.trim($key.val() || '').toLowerCase(),
            name: $.trim($name.val() || ''),
            description: $.trim($description.val() || '') || null,
            color_tag: $.trim($colorValue.val() || '').replace(/^#/, '').toUpperCase(),
            sort_order: parseInt($sortOrder.val(), 10) || 0,
            is_active: $active.val() === '1'
        };

        if (!payload.group_key || !payload.name || !/^[0-9A-F]{6}$/.test(payload.color_tag)) {
            $formError.text('A group key, name, and valid six-digit color are required.').prop('hidden', false);
            return;
        }

        $save.prop('disabled', true);
        $formError.prop('hidden', true);

        var isEdit = !!editingId;
        ajax({
            url: isEdit ? cfg.endpoints.update.replace('__id__', String(editingId)) : cfg.endpoints.store,
            method: isEdit ? 'PATCH' : 'POST',
            data: payload
        }).done(function (res) {
            toast(res.message || 'Saved.');
            closeForm();
            load();
        }).fail(function (xhr) {
            $formError.text(xhrMessage(xhr, 'The group could not be saved.')).prop('hidden', false);
        }).always(function () {
            $save.prop('disabled', false);
        });
    }

    // ---------------------------------------------------------------- actions

    function toggleGroup(id) {
        ajax({ url: cfg.endpoints.toggle.replace('__id__', String(id)), method: 'POST' })
            .done(function (res) {
                toast(res.message || 'Updated.');
                load();
            })
            .fail(function (xhr) {
                toast(xhrMessage(xhr, 'The group could not be updated.'), true);
            });
    }

    function askDelete(id) {
        deletingId = id;
        var row = rowsById[String(id)];
        $confirmCopy.text(row
            ? 'Delete "' + row.name + '"? This only works while no plans point at it.'
            : 'Delete this group? This only works while no plans point at it.');
        $confirmError.prop('hidden', true).text('');
        $confirmDelete.prop('disabled', false);
        $confirm.prop('hidden', false);
    }

    function closeConfirm() {
        $confirm.prop('hidden', true);
        deletingId = null;
    }

    function deleteGroup() {
        if (!deletingId) {
            return;
        }
        $confirmDelete.prop('disabled', true);
        ajax({ url: cfg.endpoints.destroy.replace('__id__', String(deletingId)), method: 'DELETE' })
            .done(function (res) {
                toast(res.message || 'Deleted.');
                closeConfirm();
                load();
            })
            .fail(function (xhr) {
                $confirmError.text(xhrMessage(xhr, 'The group could not be deleted.')).prop('hidden', false);
                $confirmDelete.prop('disabled', false);
            });
    }

    // ----------------------------------------------------------------- events

    $search.on('input', function () {
        var value = $(this).val();
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            state.q = $.trim(value || '');
            load();
        }, 280);
    });

    $chips.on('click', '.sg-chip', function () {
        state.status = $(this).data('status');
        load();
    });

    $sort.on('change', function () {
        state.sort = $(this).val();
        load();
    });

    $reset.on('click', function () {
        state = { q: '', status: 'all', sort: 'order' };
        $search.val('');
        $sort.val('order');
        load();
    });

    $refresh.on('click', load);
    $new.on('click', openCreate);
    $color.on('input change', function () {
        $colorValue.val(String($(this).val() || '#145A3D').replace(/^#/, '').toUpperCase());
    });
    $colorValue.on('input', function () {
        var value = String($(this).val() || '').replace(/^#/, '');
        if (/^[0-9A-Fa-f]{6}$/.test(value)) $color.val('#' + value);
    });
    $save.on('click', save);
    $form.on('click', '[data-sg-close]', closeForm);
    $form.on('submit', function (event) {
        event.preventDefault();
        save();
    });
    $grid.on('click', '[data-sg-edit]', function () {
        editGroup($(this).data('sg-edit'));
    });
    $grid.on('click', '[data-sg-toggle]', function () {
        toggleGroup($(this).data('sg-toggle'));
    });
    $grid.on('click', '[data-sg-delete]', function () {
        askDelete($(this).data('sg-delete'));
    });
    $confirm.on('click', '[data-sg-cancel]', closeConfirm);
    $confirmDelete.on('click', deleteGroup);

    $(document).on('keydown', function (event) {
        if (event.key === 'Escape') {
            if (!$confirm.prop('hidden')) {
                closeConfirm();
            } else if (!$form.prop('hidden')) {
                closeForm();
            }
        }
    });

    load();

    if (cfg.openId) {
        editGroup(cfg.openId);
    }
})(window.jQuery);
