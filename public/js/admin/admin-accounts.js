/**
 * TL Store admin — administrator accounts.
 *
 * Super administrators list, invite, edit, activate/deactivate and delete
 * console accounts entirely over jQuery AJAX. The server enforces lockout
 * guards (no self-demotion, no self-deletion, last super admin stays); this
 * script only mirrors those rules in the UI.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_ADMINS;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var state = { q: '', status: 'all', role: '', sort: 'newest' };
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
        $name = $('#optName'),
        $email = $('#optEmail'),
        $password = $('#optPassword'),
        $passwordToggle = $('#optPasswordToggle'),
        $passwordHint = $('#optPasswordHint'),
        $role = $('#optRoleField');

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
        var role = '<span class="' + badgeClass(row.role_tone) + '">' + esc(row.role_label) + '</span>';
        var status = '<span class="' + badgeClass(row.status_tone) + '"' + (row.is_self ? ' title="This is you"' : '') + '>'
            + esc(row.status_label) + '</span>';
        var self = row.is_self ? '<span class="opt-self">You</span>' : '';

        var facts = ''
            + '<div class="opt-facts">'
            + '<div class="opt-fact"><span>Last sign-in</span><strong>' + esc(row.last_login_ago) + '</strong></div>'
            + '<div class="opt-fact"><span>Joined</span><strong>' + esc(row.created_at) + '</strong></div>'
            + '</div>';

        var email = row.email
            ? '<div class="opt-desc" style="overflow-wrap:anywhere">' + esc(row.email) + '</div>'
            : '';

        var rolePicker = '<div class="opt-role-pick">'
            + '<select data-opt-role-select aria-label="Role for ' + esc(row.name) + '"'
            + (row.is_self ? ' disabled title="You cannot change your own role"' : '')
            + '>' + Object.keys(cfg.roles).map(function (key) {
                return '<option value="' + esc(key) + '"' + (key === row.role ? ' selected' : '') + '>'
                    + esc(cfg.roles[key]) + '</option>';
            }).join('') + '</select>'
            + '<button type="button" class="button secondary small" data-opt-role-apply'
            + (row.is_self ? ' disabled' : '') + '>Apply</button>'
            + '</div>';

        var actions = '<button type="button" class="button secondary small" data-opt-edit>Edit</button>';
        if (row.can_delete) {
            actions += '<button type="button" class="button secondary small" data-opt-toggle>'
                + (row.active ? 'Deactivate' : 'Activate') + '</button>'
                + '<button type="button" class="button danger small" data-opt-delete>Delete</button>';
        }

        return ''
            + '<article class="card opt-card' + (row.active ? '' : ' is-paused') + '" data-id="' + Number(row.id) + '">'
            + '<div class="opt-card-head">'
            + '<span class="opt-logo opt-avatar">' + esc(row.initials) + '</span>'
            + '<div style="flex:1;min-width:0"><h3>' + esc(row.name) + ' ' + self + '</h3>'
            + '<div class="opt-key">' + role + status + '</div></div>'
            + '</div>'
            + email
            + facts
            + rolePicker
            + '<div class="opt-card-foot"><span class="opt-foot-note"></span>'
            + '<div class="opt-card-actions">' + actions + '</div></div>'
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
        $count.text(total === 1 ? '1 administrator' : total.toLocaleString() + ' administrators');

        var lastPage = Math.max(1, Number(meta.last_page || 1));
        var currentPage = Math.min(lastPage, Math.max(1, Number(meta.current_page || 1)));

        $pager.prop('hidden', lastPage <= 1);
        $pageLabel.text('Page ' + currentPage + ' of ' + lastPage);
        $range.text(meta.from && meta.to ? 'Showing ' + meta.from + '–' + meta.to + ' of ' + total.toLocaleString() : '');
        $pager.find('[data-opt-page="prev"]').prop('disabled', currentPage <= 1);
        $pager.find('[data-opt-page="next"]').prop('disabled', currentPage >= lastPage);
    }

    function renderFilterState() {
        var dirty = state.q !== '' || state.role !== '' || state.sort !== 'newest';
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
                toast(firstError(xhr) || 'Could not load the accounts.', true);
            })
            .always(function () {
                pendingRequest = null;
            });
    }

    // ---------------------------------------------------------------- editor

    function setActive(active) {
        $active.prop('checked', !!active);
        $activeToggle.toggleClass('is-on', !!active);
        $activeLabel.text(active ? 'Active' : 'Inactive');
    }

    function openEditor(row) {
        editing = row ? Number(row.id) : null;

        $formError.prop('hidden', true).text('');
        $drawer.prop('hidden', false);
        $('body').css('overflow', 'hidden');

        $drawerTitle.text(row ? 'Edit ' + row.name : 'New administrator');
        $drawerSubtitle.text(row ? row.email : 'Identity, role and console access');
        $footNote.text(row ? 'Password is optional when editing.' : 'A password of 14+ characters is required.');
        $save.text(row ? 'Save changes' : 'Create account');

        $name.val(row ? row.name : '');
        $email.val(row ? row.email : '');
        $role.val(row ? row.role : 'admin');
        $password.val('').attr('type', 'password');
        $passwordToggle.text('Show');
        $passwordHint.text(row
            ? 'Leave blank to keep the current password. A new password signs this administrator out everywhere.'
            : 'Required. Minimum 14 characters — the account is created with it.');

        setActive(row ? row.active : true);
    }

    function closeEditor() {
        $drawer.prop('hidden', true);
        $('body').css('overflow', '');
        editing = null;
        $password.val('');
    }

    function payload() {
        var body = {
            full_name: String($name.val() || '').trim(),
            email: String($email.val() || '').trim(),
            role: String($role.val() || ''),
            status: $active.prop('checked') ? 'active' : 'inactive'
        };

        var password = String($password.val() || '');
        if (password !== '') {
            body.password = password;
        }

        return body;
    }

    function save() {
        var body = payload();

        if (!body.full_name) {
            $formError.prop('hidden', false).text('Give the administrator a name.');
            return;
        }
        if (!body.email) {
            $formError.prop('hidden', false).text('An email address is required.');
            return;
        }
        if (!editing && !body.password) {
            $formError.prop('hidden', false).text('Set a password of at least 14 characters.');
            return;
        }
        if (body.password && body.password.length < 14) {
            $formError.prop('hidden', false).text('Passwords must be at least 14 characters.');
            return;
        }

        var label = editing ? 'Save changes' : 'Create account';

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
                $formError.prop('hidden', false).text(firstError(xhr) || 'Could not save that account.');
            })
            .always(function () {
                $save.prop('disabled', false).text(label);
            });
    }

    // -------------------------------------------------------- toggle / delete

    function toggle(id) {
        var row = rowsById[id];
        if (!row) {
            return;
        }

        ajax({ url: cfg.endpoints.toggle.replace('__id__', id), method: 'POST' })
            .done(function (response) {
                toast(response.message || 'Account updated.');
                load();
            })
            .fail(function (xhr) {
                toast(firstError(xhr) || 'Could not change that account.', true);
            });
    }

    function askDelete(id) {
        var row = rowsById[id];
        if (!row) {
            return;
        }

        deleteTarget = id;
        $confirmError.prop('hidden', true).text('');
        $confirmCopy.text('“' + row.name + '” loses access to this console and their API tokens are revoked. Audit entries keep their history.');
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
                toast(response.message || 'Account deleted.');
                deleteTarget = null;
                load();
            })
            .fail(function (xhr) {
                $confirmError.prop('hidden', false).text(firstError(xhr) || 'Could not delete that account.');
            })
            .always(function () {
                $confirmSubmit.prop('disabled', false).text('Delete account');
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

    $('#optRole').on('change', function () {
        state.role = String($(this).val() || '');
        load();
    });

    $('#optSort').on('change', function () {
        state.sort = String($(this).val() || 'newest');
        load();
    });

    $reset.on('click', function () {
        state.q = '';
        state.role = '';
        state.sort = 'newest';
        $search.val('');
        $('#optRole').val('');
        $('#optSort').val('newest');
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
                toast(firstError(xhr) || 'Could not load that account.', true);
            });
    });

    $cards.on('click', '[data-opt-role-apply]', function () {
        var $button = $(this);
        var $card = $button.closest('.opt-card');
        var id = $card.data('id');
        var row = rowsById[id];
        var role = String($card.find('[data-opt-role-select]').val() || '');

        if (!row || !role) {
            return;
        }
        if (role === row.role) {
            toast('That role is already applied.');
            return;
        }

        $button.prop('disabled', true);

        ajax({ url: cfg.endpoints.role.replace('__id__', id), method: 'PATCH', data: { role: role } })
            .done(function (response) {
                toast(response.message || 'Role updated.');
                if (response.stats) {
                    renderStats(response.stats);
                }
                load();
            })
            .fail(function (xhr) {
                toast(firstError(xhr) || 'Could not change that role.', true);
                $button.prop('disabled', false);
            });
    });

    $('#optRolesToggle').on('click', function () {
        var open = $('#optRolesPanel').prop('hidden');
        $('#optRolesPanel').prop('hidden', !open);
        $(this).attr('aria-expanded', open ? 'true' : 'false');
        var panel = $('#optRolesPanel')[0];
        if (open && panel && typeof panel.scrollIntoView === 'function') {
            panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });

    $('[data-opt-roles-close]').on('click', function () {
        $('#optRolesPanel').prop('hidden', true);
        $('#optRolesToggle').attr('aria-expanded', 'false');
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

    $passwordToggle.on('click', function () {
        var showing = $password.attr('type') === 'text';
        $password.attr('type', showing ? 'password' : 'text');
        $(this).text(showing ? 'Show' : 'Hide');
    });

    $(document).on('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        if (!$confirm.prop('hidden')) {
            $confirm.prop('hidden', true);
            deleteTarget = null;
        } else if (!$drawer.prop('hidden')) {
            closeEditor();
        } else if (!$('#optRolesPanel').prop('hidden')) {
            $('#optRolesPanel').prop('hidden', true);
            $('#optRolesToggle').attr('aria-expanded', 'false');
        }
    });

    // ----------------------------------------------------------------- start

    load();

    if (new URLSearchParams(window.location.search).get('view') === 'roles') {
        $('#optRolesToggle').trigger('click');
    }

    if (cfg.editId) {
        ajax({ url: cfg.endpoints.show.replace('__id__', cfg.editId) })
            .done(function (response) {
                openEditor(response.record);
            });
    }
}(window.jQuery));
