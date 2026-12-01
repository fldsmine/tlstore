/**
 * TL Store admin — new/edit review campaign.
 *
 * A real page, not a dialog. The app and the owner are looked up over jQuery/AJAX
 * only when the administrator presses Search (never while typing), the money
 * fields preview the budget maths in the chosen currency, and the form itself
 * saves over AJAX and then returns to the campaign list.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_REVIEW_CAMPAIGN_FORM;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var state = {
        app: cfg.selectedApp || null,
        owner: cfg.selectedOwner || null
    };

    var $errors = $('#rfErrors'),
        $warning = $('#rfWarning'),
        $submit = $('#rfSubmit'),
        $appSearch = $('#rfAppSearch'),
        $appResults = $('#rfAppResults'),
        $appSelected = $('#rfAppSelected'),
        $ownerSearch = $('#rfOwnerSearch'),
        $ownerResults = $('#rfOwnerResults'),
        $ownerSelected = $('#rfOwnerSelected'),
        $currency = $('#rfCurrency'),
        $budget = $('#rfBudget'),
        $reward = $('#rfReward'),
        $maximum = $('#rfMaximum'),
        $startsAt = $('#rfStartsAt'),
        $endsAt = $('#rfEndsAt'),
        $status = $('#rfStatus'),
        $template = $('#rfTemplateVersion'),
        $location = $('#rfLocation');

    function csrf() {
        return $('meta[name="csrf-token"]').attr('content') || '';
    }

    function esc(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function iconHtml(icon, fallback) {
        return icon ? '<img src="' + esc(icon) + '" alt="">' : esc(fallback);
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

    function showErrors(messages) {
        if (!messages || !messages.length) {
            $errors.prop('hidden', true).empty();
            return;
        }

        $errors.prop('hidden', false).html(
            '<strong>Check these fields:</strong><ul>'
            + messages.map(function (message) { return '<li>' + esc(message) + '</li>'; }).join('')
            + '</ul>'
        );
    }

    function currencyMeta() {
        var option = $currency.find('option:selected');

        return {
            code: String($currency.val() || 'USD'),
            symbol: option.length ? String(option.data('symbol') || '') : '',
            precision: option.length ? Number(option.data('precision') || 2) : 2
        };
    }

    function formatMoney(value) {
        var meta = currencyMeta();
        var number = Number(value);

        return (isFinite(number) ? number.toFixed(meta.precision) : '0.00') + ' ' + meta.code;
    }

    // --------------------------------------------------------------- pickers

    function renderAppSelection() {
        if (!state.app) {
            $appSelected.prop('hidden', true);
            $('#rfSummaryApp').text('Not selected');
            // The server renders the available listings; keep them in view.
            $appResults.prop('hidden', false);
            return;
        }

        $appSelected.prop('hidden', false);
        $('#rfAppSelectedIcon').html(iconHtml(state.app.icon, '▣'));
        $('#rfAppSelectedName').text(state.app.name);
        $('#rfAppSelectedMeta').text([state.app.developer, state.app.store].filter(Boolean).join(' · '));
        $appSearch.val(state.app.name);
        $('#rfSummaryApp').text(state.app.name);
    }

    function renderOwnerSelection() {
        if (!state.owner) {
            $ownerSelected.prop('hidden', true);
            $('#rfSummaryOwner').text('Platform');
            return;
        }

        $ownerSelected.prop('hidden', false);
        $('#rfOwnerSelectedName').text(state.owner.name);
        $('#rfOwnerSelectedMeta').text(['@' + state.owner.username, state.owner.email].filter(Boolean).join(' · '));
        $('#rfSummaryOwner').text(state.owner.name);
    }

    function searchApps() {
        var term = String($appSearch.val() || '').trim();

        $appResults.prop('hidden', false).html('<div class="rf-result-note">Searching the app catalog…</div>');

        $.ajax({
            url: cfg.endpoints.apps,
            method: 'GET',
            data: { q: term },
            dataType: 'json',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .done(function (response) {
                var apps = response.apps || [];

                if (!apps.length) {
                    $appResults.html('<div class="rf-result-note">'
                        + esc(response.message || 'No live app listing matches that search.')
                        + ' Add the listing in the app catalog first.</div>');
                    return;
                }

                $appResults.html(apps.map(function (app) {
                    return '<div class="rf-result" data-app-id="' + Number(app.id) + '">'
                        + '<span class="rf-result-icon">' + iconHtml(app.icon, '▣') + '</span>'
                        + '<span><strong>' + esc(app.name) + '</strong>'
                        + '<small>' + esc([app.developer, app.store].filter(Boolean).join(' · ')) + '</small></span>'
                        + '</div>';
                }).join(''));
            })
            .fail(function (xhr) {
                $appResults.html('<div class="rf-result-note">'
                    + esc(firstError(xhr) || 'Could not search the app catalog.') + '</div>');
            });
    }

    function searchOwners() {
        var term = String($ownerSearch.val() || '').trim();

        if (term === '') {
            $ownerResults.prop('hidden', false).html('<div class="rf-result-note">Type a name, username or email first.</div>');
            return;
        }

        $ownerResults.prop('hidden', false).html('<div class="rf-result-note">Searching registered users…</div>');

        $.ajax({
            url: cfg.endpoints.owners,
            method: 'GET',
            data: { q: term },
            dataType: 'json',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .done(function (response) {
                var users = response.users || [];

                if (!users.length) {
                    $ownerResults.html('<div class="rf-result-note">'
                        + esc(response.message || 'No registered user matches that search.') + '</div>');
                    return;
                }

                $ownerResults.html(users.map(function (user) {
                    return '<div class="rf-result" data-owner-id="' + Number(user.id) + '">'
                        + '<span class="rf-result-icon">' + esc((user.name || '?').slice(0, 1).toUpperCase()) + '</span>'
                        + '<span><strong>' + esc(user.name) + '</strong>'
                        + '<small>' + esc(['@' + user.username, user.email].filter(Boolean).join(' · ')) + '</small></span>'
                        + '</div>';
                }).join(''));
            })
            .fail(function (xhr) {
                $ownerResults.html('<div class="rf-result-note">'
                    + esc(firstError(xhr) || 'Could not search users.') + '</div>');
            });
    }

    // ----------------------------------------------------------------- maths

    function refreshSummary() {
        var meta = currencyMeta();
        var budget = Number($budget.val()) || 0;
        var reward = Number($reward.val()) || 0;
        var maximum = Number($maximum.val()) || 0;

        var needed = reward * maximum;
        var leftover = budget - needed;
        var possible = reward > 0 ? Math.floor(budget / reward) : 0;

        $('#rfNeeded').text(formatMoney(needed));
        $('#rfLeftover').text(formatMoney(leftover));
        $('#rfSlots').text(reward > 0 ? possible.toLocaleString() + ' at this reward' : '—');

        $('#rfSummaryCurrency').text(meta.code);
        $('#rfSummaryBudget').text(formatMoney(budget));
        $('#rfSummaryReward').text(formatMoney(reward));
        $('#rfSummaryMaximum').text(maximum > 0 ? maximum.toLocaleString() : 'Not set');
        $('#rfSummaryStatus').text($status.find('option:selected').text());
        $('#rfSummaryOwner').text(state.owner ? state.owner.name : 'Platform');
        $('#rfSummaryApp').text(state.app ? state.app.name : 'Not selected');

        // Field labels follow the currency.
        $('label[for="rfBudget"]').contents().filter(function () { return this.nodeType === 3; }).first().replaceWith('Budget (' + meta.code + ') ');
        $('label[for="rfReward"]').contents().filter(function () { return this.nodeType === 3; }).first().replaceWith('Reward per review (' + meta.code + ') ');

        toggle('rfCheckApp', !!state.app, 'An available app listing is selected.', 'Choose an app listing.');
        toggle('rfCheckBudget', maximum > 0 && budget > 0 && budget + 0.000001 >= needed, 'The budget covers every slot.', 'The budget does not cover every slot.');
        toggle('rfCheckReward', reward > 0, 'The reward is greater than zero.', 'Set a reward above zero.');
        toggle('rfCheckSchedule', scheduleOk(), 'The end date comes after the start date.', 'The end date must come after the start date.');

        var warnings = collectProblems();
        $warning.prop('hidden', warnings.length === 0).text(warnings[0] || '');

        return warnings;
    }

    function toggle(id, ok, okText, badText) {
        var $check = $('#' + id);

        $check.toggleClass('is-ok', !!ok).toggleClass('is-bad', !ok);
        $check.find('span').text(ok ? okText : badText);
        $check.find('i').text(ok ? '✓' : '!');
    }

    function scheduleOk() {
        var starts = $startsAt.val();
        var ends = $endsAt.val();

        if (!starts || !ends) {
            return true;
        }

        return String(ends) > String(starts);
    }

    function collectProblems() {
        var problems = [];
        var budget = Number($budget.val()) || 0;
        var reward = Number($reward.val()) || 0;
        var maximum = Number($maximum.val()) || 0;

        if (!state.app) {
            problems.push('Choose an available app listing before saving.');
        }
        if (reward <= 0) {
            problems.push('Set a reward per review above zero.');
        }
        if (maximum < 1) {
            problems.push('Set the maximum number of reviews.');
        }
        if (budget < reward * maximum) {
            problems.push('The budget must cover ' + maximum + ' reviews at ' + formatMoney(reward) + '.');
        }
        if (!scheduleOk()) {
            problems.push('The end date must come after the start date.');
        }
        if (cfg.limits && cfg.limits.claimed > 0 && maximum < cfg.limits.claimed) {
            problems.push('This campaign already has ' + cfg.limits.claimed + ' claimed slot(s); the maximum cannot go lower.');
        }

        return problems;
    }

    // ------------------------------------------------------------------ save

    function payload() {
        return {
            app_id: state.app ? state.app.id : null,
            owner_id: state.owner ? state.owner.id : null,
            review_template_version_id: $template.val() || null,
            currency: currencyMeta().code,
            location: $location.val() || null,
            paid_amount: Number($budget.val()) || 0,
            review_reward: Number($reward.val()) || 0,
            maximum_review: Number($maximum.val()) || 0,
            starts_at: $startsAt.val() || null,
            ends_at: $endsAt.val() || null,
            status: $status.val()
        };
    }

    function save() {
        var problems = refreshSummary();

        if (problems.length) {
            showErrors(problems);
            return;
        }

        showErrors([]);
        var label = $submit.text();
        $submit.prop('disabled', true).text('Saving…');

        var url = cfg.mode === 'edit'
            ? cfg.endpoints.update.replace('__id__', cfg.campaignId)
            : cfg.endpoints.store;

        $.ajax({
            url: url,
            method: cfg.mode === 'edit' ? 'PATCH' : 'POST',
            contentType: 'application/json',
            dataType: 'json',
            data: JSON.stringify(payload()),
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() }
        })
            .done(function (response) {
                // The controller always answers with the URL; the fallback goes
                // through the console base so ADMIN_PATH is never hard-coded.
                window.location.href = response.redirect || ((window.TL_ADMIN_PATH || '') + '/review-campaigns');
            })
            .fail(function (xhr) {
                var messages = [];
                var body = xhr.responseJSON;

                if (body && body.errors) {
                    Object.keys(body.errors).forEach(function (key) {
                        messages = messages.concat(body.errors[key]);
                    });
                } else if (body && body.message) {
                    messages.push(body.message);
                } else {
                    messages.push('Could not save that campaign.');
                }

                showErrors(messages);
                $submit.prop('disabled', false).text(label);
            });
    }

    // ----------------------------------------------------------------- events

    $('#rfAppSearchButton').on('click', searchApps);
    $appSearch.on('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            searchApps();
        }
    });

    $appResults.on('click', '[data-app-id]', function () {
        var id = Number($(this).data('app-id'));
        var $result = $(this);

        state.app = {
            id: id,
            name: $result.find('strong').text(),
            developer: ($result.find('small').text().split(' · ')[0] || ''),
            store: ($result.find('small').text().split(' · ')[1] || ''),
            icon: $result.find('img').attr('src') || ''
        };

        $appResults.prop('hidden', true).empty();
        renderAppSelection();
        refreshSummary();
    });

    $('#rfAppClear').on('click', function () {
        state.app = null;
        $appSearch.val('').trigger('focus');
        renderAppSelection();
        searchApps();
        refreshSummary();
    });

    $('#rfOwnerSearchButton').on('click', searchOwners);
    $ownerSearch.on('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            searchOwners();
        }
    });

    $ownerResults.on('click', '[data-owner-id]', function () {
        var id = Number($(this).data('owner-id'));
        var $result = $(this);
        var meta = $result.find('small').text().split(' · ');

        state.owner = {
            id: id,
            name: $result.find('strong').text(),
            username: (meta[0] || '').replace('@', ''),
            email: meta[1] || ''
        };

        $ownerResults.prop('hidden', true).empty();
        $ownerSearch.val('');
        renderOwnerSelection();
        refreshSummary();
    });

    $('#rfOwnerClear').on('click', function () {
        state.owner = null;
        $ownerSearch.val('').trigger('focus');
        renderOwnerSelection();
        refreshSummary();
    });

    $budget.add($reward).add($maximum).on('input change', refreshSummary);
    $currency.on('change', refreshSummary);
    $status.on('change', refreshSummary);
    $startsAt.add($endsAt).on('change', refreshSummary);
    $submit.on('click', save);

    $(document).on('click', function (event) {
        if (!$(event.target).closest('.rf-picker').length) {
            $appResults.prop('hidden', true);
            $ownerResults.prop('hidden', true);
        }
    });

    // ----------------------------------------------------------------- start

    if (cfg.selectedApp) {
        $appSearch.val(cfg.selectedApp.name);
    }
    if (cfg.selectedOwner) {
        $ownerSearch.val('');
    }

    // Currency and reward freeze once reviewers have claimed slots: the API and
    // the payouts already reference them.
    if (cfg.limits && cfg.limits.claimed > 0) {
        $currency.prop('disabled', true);
        $reward.prop('disabled', true).attr('title', 'Locked: ' + cfg.limits.claimed + ' review slot(s) already claimed');
    }

    renderAppSelection();
    renderOwnerSelection();
    refreshSummary();
}(window.jQuery));
