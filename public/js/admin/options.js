/**
 * TL Store admin — deposit methods + withdrawal methods.
 *
 * One catalog shell serves both pages: the kind comes from `window.TL_OPTIONS`
 * ('payment' | 'withdrawal'). Cards, filters, the create/edit drawer, the quick
 * availability switch and delete all talk to the JSON endpoints over jQuery
 * AJAX — nothing reloads the page.
 *
 * The two JSON columns are edited as real UI: deposit methods get a repeatable
 * list of accounts, withdrawal methods get a payout-field builder. The server
 * still stores the same arrays the app already reads.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_OPTIONS;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var isPayment = cfg.kind === 'payment';

    var state = { q: '', status: 'all', currency: '', sort: 'order', page: 1 };
    var meta = { current_page: 1, last_page: 1, total: 0, from: null, to: null };
    var statusCounts = {};
    var rowsById = {};
    var editing = null;
    var pendingRequest = null;
    var searchTimer = null;
    var toastTimer = null;
    var deleteTarget = null;

    // Builders
    var accounts = [];
    var selectedFields = [];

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
        $activeLabel = $('#optActiveLabel');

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

    function facts(list) {
        return '<div class="opt-facts">' + list.map(function (fact) {
            return '<div class="opt-fact"><span>' + esc(fact[0]) + '</span><strong>' + esc(fact[1]) + '</strong></div>';
        }).join('') + '</div>';
    }

    function paymentCard(row) {
        var logo = row.logo_url
            ? '<img src="' + esc(row.logo_url) + '" alt="">'
            : esc(row.symbol || '⇩');

        var addresses = (row.addresses || []).slice(0, 3).map(function (address) {
            return '<li>' + esc(address) + '</li>';
        }).join('');
        if ((row.addresses || []).length > 3) {
            addresses += '<li>+' + (row.addresses.length - 3) + ' more account(s)</li>';
        }

        return ''
            + '<article class="card opt-card' + (row.active ? '' : ' is-paused') + '" data-id="' + Number(row.id) + '">'
            + '<div class="opt-card-head">'
            + '<span class="opt-logo">' + logo + '</span>'
            + '<div style="flex:1;min-width:0"><h3>' + esc(row.name) + '</h3>'
            + '<div class="opt-key"><code>' + esc(row.key) + '</code><code>#' + Number(row.method_code) + '</code>'
            + '<span class="' + badgeClass(row.status_tone) + '">' + esc(row.status_label) + '</span></div></div>'
            + '</div>'
            + (row.description ? '<p class="opt-desc">' + esc(row.description) + '</p>' : '')
            + facts([
                ['Currency', row.currency + (row.symbol ? ' ' + row.symbol : '')],
                ['Rate', row.rate_label],
                ['Charge', row.charge_label],
                ['Order', '#' + Number(row.order)],
            ])
            + '<ul class="opt-addresses">' + (addresses || '<li>No deposit accounts yet</li>') + '</ul>'
            + cardFoot(row)
            + '</article>';
    }

    function withdrawalCard(row) {
        var chips = (row.field_labels || []).map(function (label) {
            return '<span class="opt-tag">' + esc(label) + '</span>';
        }).join('');

        return ''
            + '<article class="card opt-card' + (row.available ? '' : ' is-paused') + '" data-id="' + Number(row.id) + '">'
            + '<div class="opt-card-head">'
            + '<span class="opt-logo">' + esc(row.icon || '⇧') + '</span>'
            + '<div style="flex:1;min-width:0"><h3>' + esc(row.name) + '</h3>'
            + '<div class="opt-key"><code>' + esc(row.key) + '</code>'
            + '<span class="' + badgeClass(row.status_tone) + '">' + esc(row.status_label) + '</span></div></div>'
            + '</div>'
            + (row.description ? '<p class="opt-desc">' + esc(row.description) + '</p>' : '')
            + facts([
                ['Service fee', row.tax_label],
                ['Minimum', row.min_label],
                ['Payout fields', String((row.fields || []).length)],
                ['Requests', Number(row.usage).toLocaleString()],
            ])
            + '<p class="opt-preview">' + esc(row.fee_example) + '</p>'
            + '<div class="opt-tags">' + (chips || '<span class="opt-tag">No payout fields</span>') + '</div>'
            + cardFoot(row)
            + '</article>';
    }

    function cardFoot(row) {
        var label = isPayment ? (row.active ? 'Accepting deposits' : 'Paused') : (row.available ? 'Available' : 'Paused');
        var on = isPayment ? row.active : row.available;

        return ''
            + '<div class="opt-card-foot">'
            + '<button type="button" class="opt-switch' + (on ? ' is-on' : '') + '" data-opt-toggle title="Toggle availability">'
            + '<span class="opt-switch-track"></span><span class="opt-switch-label">' + esc(label) + '</span>'
            + '</button>'
            + '<div class="opt-card-actions">'
            + '<button type="button" class="button secondary small" data-opt-edit>Edit</button>'
            + (row.can_delete ? '<button type="button" class="button danger small" data-opt-delete>Delete</button>' : '')
            + '</div></div>';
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
        $cards.prop('hidden', false).html(rows.map(isPayment ? paymentCard : withdrawalCard).join(''));
    }

    function renderMeta() {
        var total = Number(meta.total || 0);
        $count.text(total === 1 ? '1 method' : total.toLocaleString() + ' methods');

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
                toast(firstError(xhr) || 'Could not load the methods.', true);
            })
            .always(function () {
                pendingRequest = null;
            });
    }

    // ---------------------------------------------------------------- editor

    function setField(id, value) {
        $(id).val(value === null || value === undefined ? '' : value);
    }

    function renderAccounts() {
        var html = accounts.map(function (value, index) {
            return '<div class="opt-builder-row" data-index="' + index + '">'
                + '<input class="input" data-account-input value="' + esc(value) + '" placeholder="Account number - Account name - Bank">'
                + '<button type="button" data-remove-account aria-label="Remove">✕</button>'
                + '</div>';
        }).join('');

        $('#optAccounts').html(html || '<p class="opt-hint" style="margin:0">No accounts yet — add at least one.</p>');
    }

    function renderFieldPicker() {
        if (isPayment) {
            return;
        }

        var known = cfg.knownFields || {};
        $('#optFieldPicker').html(Object.keys(known).map(function (key) {
            return '<button type="button" class="opt-chip-toggle' + (selectedFields.indexOf(key) !== -1 ? ' is-on' : '') + '"'
                + ' data-field="' + esc(key) + '">' + esc(known[key]) + '</button>';
        }).join(''));

        $('#optFieldSelected').html(selectedFields.map(function (field) {
            var label = known[field] || field.replace(/_/g, ' ');
            return '<span class="opt-tag">' + esc(label) + ' <button type="button" data-remove-field="' + esc(field)
                + '" style="border:0;background:none;cursor:pointer;color:#8a5a58;font-weight:900">✕</button></span>';
        }).join(''));
    }

    function updateChargePreview() {
        var currency = String($('#optNewCurrency').val() || 'USD').toUpperCase();
        var rate = Number($('#optRate').val()) || 0;
        var percent = Number($('#optPercent').val()) || 0;
        var fixed = Number($('#optFixed').val()) || 0;
        var base = 100 * rate;
        var charge = base * percent / 100 + fixed;

        $('#optChargePreview').text(
            'USD 100.00 → ' + base.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + currency
            + ' + ' + charge.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + currency
            + ' charge = ' + (base + charge).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + currency
        );
    }

    function updateFeePreview() {
        var currency = String($('#optNewCurrency').val() || 'USD').toUpperCase();
        var tax = Number($('#optTax').val()) || 0;
        var fee = 100 * tax / 100;

        $('#optFeePreview').text(
            'A 100.00 ' + currency + ' withdrawal pays out ' + (100 - fee).toFixed(2) + ' ' + currency
            + ' after the ' + tax + '% fee'
        );
    }

    function setActive(active) {
        $active.prop('checked', !!active);
        $activeToggle.toggleClass('is-on', !!active);
        $activeLabel.text(isPayment
            ? (active ? 'Accepting deposits' : 'Paused')
            : (active ? 'Available to users' : 'Paused'));
    }

    function openEditor(row) {
        editing = row ? Number(row.id) : null;

        $formError.prop('hidden', true).text('');
        $drawer.prop('hidden', false);
        $('body').css('overflow', 'hidden');
        $drawerTitle.text(row ? 'Edit ' + row.name : (isPayment ? 'New deposit method' : 'New withdrawal method'));
        $drawerSubtitle.text(row
            ? (row.key + ' · ' + row.currency)
            : (isPayment ? 'Manual transfers users make outside a gateway' : 'Payout route, fee and the details it asks users for'));
        $footNote.text(row
            ? 'Saving updates the method everywhere immediately.'
            : 'The method is live as soon as it is saved.');
        $save.text(row ? 'Save changes' : 'Create method');

        if (isPayment) {
            setField('#optName', row ? row.name : '');
            setField('#optKey', row ? row.key : '');
            setField('#optCode', row ? row.method_code : '');
            setField('#optNewCurrency', row ? row.currency : '');
            setField('#optSymbol', row ? row.symbol : '');
            setField('#optRate', row ? row.rate : '');
            setField('#optOrder', row ? row.order : '');
            setField('#optPercent', row ? row.percent_charge : 0);
            setField('#optFixed', row ? row.fixed_charge : 0);
            setField('#optDescription', row ? row.description : '');
            setField('#optLogo', row ? row.logo : '');
            accounts = row ? (row.addresses || []).slice() : [''];
            renderAccounts();
            updateChargePreview();
        } else {
            setField('#optName', row ? row.name : '');
            setField('#optKey', row ? row.key : '');
            setField('#optIcon', row ? row.icon : '');
            setField('#optNewCurrency', row ? row.currency : '');
            setField('#optOrder', row ? row.order : '');
            setField('#optTax', row ? row.tax : '');
            setField('#optMin', row ? row.min_withdrawal : '');
            setField('#optDescription', row ? row.description : '');
            selectedFields = row ? (row.fields || []).slice() : [];
            renderFieldPicker();
            updateFeePreview();
        }

        setActive(row ? (isPayment ? row.active : row.available) : true);
    }

    function closeEditor() {
        $drawer.prop('hidden', true);
        $('body').css('overflow', '');
        editing = null;
    }

    function readForm() {
        if (isPayment) {
            return {
                name: String($('#optName').val() || '').trim(),
                gateway_alias: String($('#optKey').val() || '').trim(),
                method_code: Number($('#optCode').val()),
                currency: String($('#optNewCurrency').val() || '').trim().toUpperCase(),
                symbol: String($('#optSymbol').val() || '').trim(),
                rate: Number($('#optRate').val()),
                order: Number($('#optOrder').val()) || 0,
                percent_charge: Number($('#optPercent').val()) || 0,
                fixed_charge: Number($('#optFixed').val()) || 0,
                description: String($('#optDescription').val() || '').trim(),
                logo: String($('#optLogo').val() || '').trim(),
                status: $active.prop('checked'),
                addresses: accounts.map(function (value) {
                    return String(value || '').trim();
                }).filter(function (value) {
                    return value !== '';
                })
            };
        }

        return {
            name: String($('#optName').val() || '').trim(),
            option_id: String($('#optKey').val() || '').trim(),
            icon: String($('#optIcon').val() || '').trim(),
            currency: String($('#optNewCurrency').val() || '').trim().toUpperCase(),
            order: Number($('#optOrder').val()) || 0,
            tax: Number($('#optTax').val()),
            min_withdrawal: Number($('#optMin').val()),
            description: String($('#optDescription').val() || '').trim(),
            is_available: $active.prop('checked'),
            fields: selectedFields.slice()
        };
    }

    function clientGuard(payload) {
        if (!payload.name) {
            return 'Give the method a name.';
        }
        if (!payload.currency || !/^[A-Z]{2,10}$/.test(payload.currency)) {
            return 'Currency must be 2–10 letters, e.g. NGN.';
        }
        if (isPayment) {
            if (!payload.gateway_alias) {
                return 'Method key is required.';
            }
            if (!payload.addresses.length) {
                return 'Add at least one deposit account — users need somewhere to pay.';
            }
            if (!payload.rate) {
                return 'Exchange rate is required.';
            }
        } else {
            if (!payload.option_id) {
                return 'Method key is required.';
            }
            if (!payload.fields.length) {
                return 'Pick at least one payout field the user must provide.';
            }
        }

        return null;
    }

    function save() {
        var payload = readForm();
        var problem = clientGuard(payload);

        if (problem) {
            $formError.prop('hidden', false).text(problem);
            return;
        }

        var label = editing ? 'Save changes' : 'Create method';

        $save.prop('disabled', true).text('Saving…');
        $formError.prop('hidden', true).text('');

        var url = editing ? cfg.endpoints.update.replace('__id__', editing) : cfg.endpoints.store;
        var method = editing ? 'PATCH' : 'POST';

        ajax({ url: url, method: method, contentType: 'application/json', data: JSON.stringify(payload) })
            .done(function (response) {
                closeEditor();
                toast(response.message || 'Saved.');
                load();
            })
            .fail(function (xhr) {
                $formError.prop('hidden', false).text(firstError(xhr) || 'Could not save that method.');
            })
            .always(function () {
                $save.prop('disabled', false).text(label);
            });
    }

    // -------------------------------------------------------------- toggle/delete

    function toggle(id) {
        var row = rowsById[id];
        if (!row) {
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
        $confirmCopy.text(isPayment
            ? ('“' + row.name + '” and its ' + row.addresses.length + ' deposit account(s) are removed from the funding screen. Users will not be able to pay into them.')
            : ('“' + row.name + '” is removed from the withdrawal screen. This only works while no withdrawal request or saved payout profile uses it.'));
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
                toast(response.message || 'Method removed.');
                deleteTarget = null;
                load();
            })
            .fail(function (xhr) {
                $confirmError.prop('hidden', false).text(firstError(xhr) || 'Could not delete that method.');
            })
            .always(function () {
                $confirmSubmit.prop('disabled', false).text('Delete method');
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
                toast(firstError(xhr) || 'Could not load that method.', true);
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

    $activeToggle.on('click', function () {
        setActive(!$active.prop('checked'));
    });

    if (isPayment) {
        $('#optAddAccount').on('click', function () {
            accounts.push('');
            renderAccounts();
            $('#optAccounts [data-account-input]').last().trigger('focus');
        });

        $('#optAccounts').on('input', '[data-account-input]', function () {
            accounts[$(this).closest('.opt-builder-row').data('index')] = String($(this).val() || '');
        });

        $('#optAccounts').on('click', '[data-remove-account]', function () {
            accounts.splice($(this).closest('.opt-builder-row').data('index'), 1);
            renderAccounts();
        });

        $('#optRate, #optPercent, #optFixed, #optNewCurrency').on('input change', updateChargePreview);
    } else {
        $('#optTax, #optNewCurrency').on('input change', updateFeePreview);

        $('#optFieldPicker').on('click', '[data-field]', function () {
            var field = String($(this).data('field'));
            var index = selectedFields.indexOf(field);
            if (index === -1) {
                selectedFields.push(field);
            } else {
                selectedFields.splice(index, 1);
            }
            renderFieldPicker();
        });

        $('#optFieldSelected').on('click', '[data-remove-field]', function () {
            var field = String($(this).data('remove-field'));
            var index = selectedFields.indexOf(field);
            if (index !== -1) {
                selectedFields.splice(index, 1);
            }
            renderFieldPicker();
        });

        $('#optAddField').on('click', function () {
            var input = $('#optCustomField');
            var field = String(input.val() || '').trim().toLowerCase().replace(/\s+/g, '_');

            if (!field) {
                return;
            }
            if (!/^[a-z0-9_]+$/.test(field)) {
                $formError.prop('hidden', false).text('Field keys may only use letters, numbers and underscores.');
                return;
            }
            if (selectedFields.indexOf(field) === -1) {
                selectedFields.push(field);
            }
            input.val('');
            $formError.prop('hidden', true);
            renderFieldPicker();
        });

        $('#optCustomField').on('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                $('#optAddField').trigger('click');
            }
        });
    }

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
