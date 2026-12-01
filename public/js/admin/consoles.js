/**
 * TL Store admin — catalog consoles (apps, ads, subscription plans, add-ons).
 *
 * Loads the definition rendered by App\Features\Admin\Support\ModuleConsoles
 * from window.TL_CONSOLE and keeps the page in sync over JSON + jQuery AJAX:
 * search, filter chips, sorting, pagination, quick toggles, the slide-over
 * editor (create + edit) and delete. Nothing posts a full page reload.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_CONSOLE;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var state = { q: '', sort: cfg.defaultSort, page: 1, per_page: 12 };
    var meta = { current_page: 1, last_page: 1, total: 0, from: null, to: null };
    var itemsById = {};
    var editingId = null;
    var pending = null;
    var toastTimer = null;
    var searchTimer = null;
    var focusId = Number(window.TL_CONSOLE_FOCUS || 0);

    cfg.filters.forEach(function (filter) {
        state[filter.key] = '';
    });

    var $stats = $('#consoleStats'),
        $grid = $('#consoleGrid'),
        $empty = $('#consoleEmpty'),
        $pager = $('#consolePager'),
        $count = $('#consoleCount'),
        $pageLabel = $('#consolePageLabel'),
        $range = $('#consoleRange'),
        $toast = $('#consoleToast'),
        $drawer = $('#consoleDrawer'),
        $form = $('#consoleForm'),
        $fields = $('#consoleFormFields'),
        $error = $('#consoleFormError'),
        $save = $('#consoleSave'),
        $search = $('#consoleSearch'),
        $filters = $('#consoleFilters');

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

    function truthy(value) {
        return value === true || value === 1 || value === '1' || value === 'true' || value === 'on';
    }

    function toast(message, isError) {
        window.clearTimeout(toastTimer);
        $toast.text(message).toggleClass('is-error', !!isError).prop('hidden', false);
        toastTimer = window.setTimeout(function () {
            $toast.prop('hidden', true);
        }, 3600);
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

    // ---------------------------------------------------------------- render

    function renderStats(stats) {
        if (!stats || !stats.length) {
            $stats.empty();
            return;
        }
        $stats.html(stats.map(function (stat) {
            return '<div class="card metric-card">'
                + '<span class="metric-icon">' + esc(stat.icon) + '</span>'
                + '<div><div class="metric-label">' + esc(stat.label) + '</div>'
                + '<div class="metric-value">' + esc(stat.value) + '</div>'
                + '<div class="metric-label" style="font-weight:600">' + esc(stat.hint || '') + '</div></div>'
                + '</div>';
        }).join(''));
    }

    function cardHtml(item) {
        var media = item.media
            ? '<span class="console-media"><img src="' + esc(item.media) + '" alt="" loading="lazy"></span>'
            : '<span class="console-media">' + esc(item.initials || '•') + '</span>';

        var tone = item.badge && item.badge.tone ? item.badge.tone : '';
        var badgeClass = tone === 'green' ? 'badge green'
            : tone === 'gold' ? 'badge gold'
                : tone === 'red' ? 'badge red' : 'badge';

        var facts = (item.facts || []).map(function (fact) {
            return '<div class="console-fact"><span>' + esc(fact.label) + '</span>'
                + '<strong title="' + esc(fact.value) + '">' + esc(fact.value) + '</strong></div>';
        }).join('');

        var progress = item.progress === null || item.progress === undefined ? ''
            : '<div><div class="console-progress"><i style="width:' + Number(item.progress) + '%"></i></div>'
                + '<div class="console-progress-label"><span>Slots filled</span><span>' + Number(item.progress) + '%</span></div></div>';

        var toggles = (item.toggles || []).map(function (toggle) {
            return '<button type="button" class="console-toggle' + (toggle.on ? ' is-on' : '') + '"'
                + ' data-console-toggle="' + esc(toggle.key) + '"'
                + ' data-value="' + (toggle.on ? '0' : '1') + '"'
                + ' aria-pressed="' + (toggle.on ? 'true' : 'false') + '">'
                + '<i></i>' + esc(toggle.label) + '</button>';
        }).join('');

        var links = (item.links || []).map(function (link) {
            return '<a class="button secondary small" href="' + esc(link.href) + '"'
                + (link.external ? ' target="_blank" rel="noopener"' : '') + '>'
                + esc(link.label) + (link.external ? ' ↗' : '') + '</a>';
        }).join('');

        var remove = cfg.deletable
            ? '<button type="button" class="button danger small" data-console-delete>Delete</button>' : '';

        return '<article class="console-card" data-id="' + Number(item.id) + '" data-title="' + esc(item.title) + '">'
            + '<div class="console-card-top">' + media
            + '<div class="console-id"><h3>' + esc(item.title) + '</h3><p>' + esc(item.subtitle) + '</p></div>'
            + '<span class="' + badgeClass + '">' + esc(item.badge ? item.badge.label : '') + '</span></div>'
            + '<div class="console-facts">' + facts + '</div>'
            + progress
            + '<div class="console-card-foot"><div class="console-toggle-group">' + toggles + '</div>'
            + '<div class="row-actions">' + links + '<button type="button" class="button secondary small" data-console-edit>Edit</button>'
            + remove + '</div></div>'
            + '</article>';
    }

    function renderGrid(items) {
        itemsById = {};
        items.forEach(function (item) {
            itemsById[item.id] = item;
        });

        if (!items.length) {
            $grid.empty();
            $empty.prop('hidden', false);
            return;
        }

        $empty.prop('hidden', true);
        $grid.html(items.map(cardHtml).join(''));
    }

    function replaceCard(row) {
        itemsById[row.id] = row;
        var $card = $grid.find('.console-card[data-id="' + Number(row.id) + '"]');
        if ($card.length) {
            $card.replaceWith(cardHtml(row));
        }
    }

    function renderMeta() {
        var total = Number(meta.total || 0);
        $count.text(total === 1
            ? '1 record'
            : total.toLocaleString() + ' records');

        var lastPage = Math.max(1, Number(meta.last_page || 1));
        var currentPage = Math.min(lastPage, Math.max(1, Number(meta.current_page || 1)));

        $pager.prop('hidden', lastPage <= 1 && total === 0);
        $pageLabel.text('Page ' + currentPage + ' of ' + lastPage);
        $range.text(meta.from && meta.to ? 'Showing ' + meta.from + '–' + meta.to : '');

        $pager.find('[data-console-page="prev"]').prop('disabled', currentPage <= 1);
        $pager.find('[data-console-page="next"]').prop('disabled', currentPage >= lastPage);
    }

    function renderFilters() {
        var html = cfg.filters.map(function (filter) {
            var options = ['<option value="">All ' + esc(String(filter.label).toLowerCase()) + '</option>'];
            Object.keys(filter.options || {}).forEach(function (key) {
                options.push('<option value="' + esc(key) + '"'
                    + (state[filter.key] === String(key) ? ' selected' : '') + '>'
                    + esc(filter.options[key]) + '</option>');
            });

            return '<label class="console-filter' + (state[filter.key] ? ' is-set' : '') + '">'
                + '<span>' + esc(filter.label) + '</span>'
                + '<select data-console-filter="' + esc(filter.key) + '">' + options.join('') + '</select></label>';
        });

        html.push('<label class="console-filter"><span>Sort</span><select data-console-sort>'
            + Object.keys(cfg.sorts).map(function (key) {
                return '<option value="' + esc(key) + '"' + (state.sort === key ? ' selected' : '') + '>'
                    + esc(cfg.sorts[key]) + '</option>';
            }).join('') + '</select></label>');

        var dirty = state.q !== '' || cfg.filters.some(function (filter) { return state[filter.key] !== ''; });
        if (dirty) {
            html.push('<button type="button" class="button secondary small" data-console-reset>✕ Clear</button>');
        }

        $filters.html(html.join(''));
    }

    // ------------------------------------------------------------------ data

    function load() {
        if (pending) {
            pending.abort();
        }

        $grid.attr('aria-busy', 'true');

        var payload = $.extend({}, state);
        if (focusId) {
            payload.focus = focusId;
        }

        pending = ajax({ url: cfg.endpoints.data, data: payload })
            .done(function (response) {
                meta = response.meta || meta;
                renderStats(response.stats || []);
                renderGrid(response.items || []);
                renderMeta();

                if (focusId) {
                    var row = response.focus || itemsById[focusId];
                    focusId = 0;
                    if (row) {
                        openEditor(row);
                    }
                }
            })
            .fail(function (xhr) {
                if (xhr.statusText === 'abort') {
                    return;
                }
                toast(firstError(xhr) || 'Could not load records.', true);
            })
            .always(function () {
                pending = null;
                $grid.removeAttr('aria-busy');
            });
    }

    // ---------------------------------------------------------------- editor

    function fieldHtml(field, value) {
        var id = 'console-field-' + field.name;
        var name = esc(field.name);
        var label = '<label for="' + id + '">' + esc(field.label) + (field.required ? ' *' : '') + '</label>';
        var help = field.help ? '<span class="field-help">' + esc(field.help) + '</span>' : '';

        if (field.type === 'toggle') {
            return '<div class="console-field-full console-switch">'
                + '<input type="checkbox" id="' + id + '" name="' + name + '"' + (truthy(value) ? ' checked' : '') + '>'
                + '<label for="' + id + '"><strong>' + esc(field.label) + '</strong>'
                + (field.help ? '<small>' + esc(field.help) + '</small>' : '') + '</label></div>';
        }

        var control;
        var options = field.options || {};

        if (field.type === 'select') {
            control = '<select class="select" id="' + id + '" name="' + name + '">'
                + (field.required ? '' : '<option value="">—</option>')
                + Object.keys(options).map(function (key) {
                    var selected = value !== null && value !== undefined && String(value) === String(key) ? ' selected' : '';
                    return '<option value="' + esc(key) + '"' + selected + '>' + esc(options[key]) + '</option>';
                }).join('')
                + '</select>';
        } else if (field.type === 'textarea' || field.type === 'json' || field.type === 'list') {
            control = '<textarea class="textarea' + (field.type === 'json' ? ' console-code' : '') + '"'
                + ' id="' + id + '" name="' + name + '"'
                + (field.type === 'json' ? ' spellcheck="false"' : '') + '>'
                + esc(value === null || value === undefined ? '' : value) + '</textarea>';
        } else {
            var type = field.type === 'number' || field.type === 'decimal' ? 'number'
                : field.type === 'datetime' ? 'datetime-local'
                    : field.type === 'url' ? 'url'
                        : field.type === 'color' ? 'color' : 'text';
            var step = field.type === 'decimal' ? ' step="0.01"'
                : field.type === 'number' ? ' step="1"' : '';
            var inputValue = value === null || value === undefined ? '' : value;
            control = '<input class="input" type="' + type + '" id="' + id + '" name="' + name + '"'
                + ' value="' + esc(inputValue) + '"' + step + '>';
        }

        var full = field.type === 'textarea' || field.type === 'json' || field.type === 'list'
            ? ' console-field-full' : '';

        return '<div class="field' + full + '">' + label + control + help + '</div>';
    }

    function renderFields(values) {
        var groups = [];
        var index = {};

        cfg.fields.forEach(function (field) {
            var name = field.group || 'Details';
            if (!index[name]) {
                index[name] = { title: name, fields: [] };
                groups.push(index[name]);
            }
            index[name].fields.push(field);
        });

        $fields.html(groups.map(function (group) {
            return '<section class="console-fieldset">'
                + '<div class="console-fieldset-title">' + esc(group.title) + '</div>'
                + '<div class="console-field-grid">'
                + group.fields.map(function (field) { return fieldHtml(field, values[field.name]); }).join('')
                + '</div></section>';
        }).join(''));
    }

    function openEditor(row) {
        editingId = row ? row.id : null;

        var values = {};
        cfg.fields.forEach(function (field) {
            values[field.name] = row && row.values ? row.values[field.name] : (field.type === 'toggle' ? false : field.default);
        });

        $('#consoleDrawerTitle').text(row ? 'Edit ' + cfg.noun : 'New ' + cfg.noun);
        $('#consoleDrawerSubtitle').text(row ? (row.title + ' · #' + row.id) : 'Everything saves straight away — no page reloads.');
        $save.text(row ? 'Save changes' : 'Create ' + cfg.noun);

        var $advanced = $('#consoleAdvanced');
        if (row) {
            $advanced.attr('href', cfg.endpoints.advanced.replace('__id__', row.id)).prop('hidden', false);
        } else {
            $advanced.attr('href', '#').prop('hidden', true);
        }

        renderFields(values);
        $error.prop('hidden', true).text('');
        $drawer.prop('hidden', false);
        $('body').css('overflow', 'hidden');

        window.setTimeout(function () {
            $fields.find('input, select, textarea').not('[type="checkbox"]').first().trigger('focus');
        }, 80);
    }

    function closeEditor() {
        $drawer.prop('hidden', true);
        $('body').css('overflow', '');
        editingId = null;
        $fields.empty();
    }

    function collect() {
        var payload = {};

        cfg.fields.forEach(function (field) {
            var $input = $fields.find('[name="' + field.name + '"]');
            if (!$input.length) {
                return;
            }

            if (field.type === 'toggle') {
                payload[field.name] = $input.is(':checked');
                return;
            }

            var value = $input.val();
            payload[field.name] = value === '' ? null : value;
        });

        return payload;
    }

    // --------------------------------------------------------------- events

    $search.on('input', function () {
        var value = String($(this).val() || '');
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(function () {
            state.q = value.trim();
            state.page = 1;
            renderFilters();
            load();
        }, 280);
    });

    $filters.on('change', '[data-console-filter]', function () {
        state[$(this).data('console-filter')] = $(this).val() || '';
        state.page = 1;
        renderFilters();
        load();
    });

    $filters.on('change', '[data-console-sort]', function () {
        state.sort = $(this).val();
        state.page = 1;
        load();
    });

    $filters.on('click', '[data-console-reset]', function () {
        state.q = '';
        $search.val('');
        cfg.filters.forEach(function (filter) { state[filter.key] = ''; });
        state.page = 1;
        state.sort = cfg.defaultSort;
        renderFilters();
        load();
    });

    $('#consolePerPage').on('change', function () {
        state.per_page = Number($(this).val()) || 12;
        state.page = 1;
        load();
    });

    $pager.on('click', '[data-console-page]', function () {
        if ($(this).prop('disabled')) {
            return;
        }
        var direction = $(this).data('console-page');
        if (direction === 'prev' && meta.current_page > 1) {
            state.page = Number(meta.current_page) - 1;
            load();
        } else if (direction === 'next' && meta.current_page < meta.last_page) {
            state.page = Number(meta.current_page) + 1;
            load();
        }
    });

    $('[data-console-refresh]').on('click', function () {
        load();
        toast('Refreshed.');
    });

    $('[data-console-create]').on('click', function () {
        openEditor(null);
    });

    $('.console-drawer').on('click', '[data-console-close]', closeEditor);

    $(document).on('keydown', function (event) {
        if (event.key === 'Escape' && !$drawer.prop('hidden')) {
            closeEditor();
        }
    });

    $grid.on('click', '[data-console-edit]', function () {
        var id = Number($(this).closest('.console-card').data('id'));
        if (itemsById[id]) {
            openEditor(itemsById[id]);
        }
    });

    $grid.on('click', '[data-console-toggle]', function () {
        var $button = $(this);
        var $card = $button.closest('.console-card');
        var id = Number($card.data('id'));
        var attribute = $button.data('console-toggle');
        var value = Number($button.attr('data-value')) === 1;

        $card.addClass('is-busy');

        ajax({
            url: cfg.endpoints.toggle.replace('__id__', id),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ attribute: attribute, value: value })
        })
            .done(function (response) {
                if (response.row) {
                    replaceCard(response.row);
                }
                if (response.stats) {
                    renderStats(response.stats);
                }
                toast(response.message || 'Updated.');
            })
            .fail(function (xhr) {
                $card.removeClass('is-busy');
                toast(firstError(xhr) || 'Could not update that switch.', true);
            });
    });

    $grid.on('click', '[data-console-delete]', function () {
        var $card = $(this).closest('.console-card');
        var id = Number($card.data('id'));
        var title = String($card.data('title') || 'this record');

        TLDialog.confirm({
            title: 'Delete record',
            message: 'Delete “' + title + '”? This cannot be undone.',
            confirmLabel: 'Delete record',
            tone: 'danger'
        }).then(function (confirmed) {
            if (!confirmed) {
                return;
            }

            $card.addClass('is-busy');

            ajax({ url: cfg.endpoints.destroy.replace('__id__', id), method: 'DELETE' })
                .done(function (response) {
                    if (response.stats) {
                        renderStats(response.stats);
                    }
                    toast(response.message || 'Deleted.');
                    load();
                })
                .fail(function (xhr) {
                    $card.removeClass('is-busy');
                    toast(firstError(xhr) || 'Could not delete that record.', true);
                });
        });
    });

    $form.on('submit', function (event) {
        event.preventDefault();

        var creating = !editingId;
        var id = editingId;
        var url = creating ? cfg.endpoints.store : cfg.endpoints.update.replace('__id__', id);

        $save.prop('disabled', true).text('Saving…');
        $error.prop('hidden', true).text('');

        ajax({
            url: url,
            method: creating ? 'POST' : 'PATCH',
            contentType: 'application/json',
            data: JSON.stringify(collect())
        })
            .done(function (response) {
                closeEditor();
                toast(response.message || 'Saved.');
                load();
            })
            .fail(function (xhr) {
                $error.prop('hidden', false).text(firstError(xhr) || 'Could not save those changes.');
            })
            .always(function () {
                $save.prop('disabled', false).text(creating ? 'Create ' + cfg.noun : 'Save changes');
            });
    });

    // ----------------------------------------------------------------- start

    renderFilters();
    load();
}(window.jQuery));
