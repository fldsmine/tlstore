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

    // The list can be opened pre-filtered — a sponsored task links here with
    // ?task=<id> — but only for a value the filter actually offers.
    var initialQuery = new URLSearchParams(window.location.search);

    cfg.filters.forEach(function (filter) {
        var requested = initialQuery.get(filter.key);
        state[filter.key] = requested
            && filter.options
            && Object.prototype.hasOwnProperty.call(filter.options, requested)
            ? String(requested)
            : '';
    });

    if (initialQuery.get('sort') && Object.prototype.hasOwnProperty.call(cfg.sorts, initialQuery.get('sort'))) {
        state.sort = initialQuery.get('sort');
    }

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

    if (initialQuery.get('q')) {
        state.q = String(initialQuery.get('q'));
        $search.val(state.q);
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

    function truthy(value) {
        return value === true || value === 1 || value === '1' || value === 'true' || value === 'on';
    }

    /**
     * Random field values for create-only identity fields (a question key).
     *
     * The alphabet leaves out look-alike characters (i/l/1, o/0) so a key read
     * off the screen cannot be mistyped, and crypto.getRandomValues() is used
     * when the browser offers it.
     */
    var KEY_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    function randomKey(prefix) {
        var length = 8;
        var bytes = new Uint8Array(length);

        if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
            window.crypto.getRandomValues(bytes);
        } else {
            for (var index = 0; index < length; index++) {
                bytes[index] = Math.floor(Math.random() * 256);
            }
        }

        var suffix = '';
        for (var position = 0; position < length; position++) {
            suffix += KEY_ALPHABET.charAt(bytes[position] % KEY_ALPHABET.length);
        }

        return prefix + '-' + suffix;
    }

    // `generate` on a field definition names one of these. They run every time
    // the New dialog opens, so each new record starts from a fresh value.
    var generators = {
        'question-key': function () { return randomKey('q'); }
    };

    function initialValue(field, row) {
        if (!row && field.generate && generators[field.generate]) {
            return generators[field.generate]();
        }

        if (row && row.values) {
            return row.values[field.name];
        }

        return field.type === 'toggle' ? false : field.default;
    }

    function toast(message, isError) {
        window.clearTimeout(toastTimer);
        $toast.text(message).toggleClass('is-error', !!isError).prop('hidden', false);
        toastTimer = window.setTimeout(function () {
            $toast.prop('hidden', true);
        }, 3600);
    }

    // What to show when a request fails. Laravel answers with JSON we can pick
    // apart; a reverse proxy in front of it (an nginx 413 for an oversized
    // upload, a 502/504, a maintenance page) answers with HTML *before PHP
    // runs*, so the status code is the only thing to go on.
    function firstError(xhr) {
        var body = xhr.responseJSON;

        if (body) {
            if (body.errors) {
                var keys = Object.keys(body.errors);
                for (var i = 0; i < keys.length; i += 1) {
                    if (body.errors[keys[i]] && body.errors[keys[i]].length) {
                        return body.errors[keys[i]][0];
                    }
                }
            }
            if (body.message) {
                return body.message;
            }
        }

        if (xhr.status === 413) {
            return 'The server refused the upload (HTTP 413). The file is larger than the server accepts — raise client_max_body_size (nginx) / LimitRequestBody (Apache) and post_max_size, then try again.';
        }
        if (xhr.status === 0) {
            return 'The connection dropped before the server answered. Check your connection and try again.';
        }
        if (xhr.status >= 500) {
            return 'The server failed while handling that request (HTTP ' + xhr.status + '). Try again, and check the server log if it keeps happening.';
        }

        return null;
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

        // A status is a choice of three, not a switch: the card shows the
        // current label and opens a dialog with the options. A record that has
        // no options left (a decided verdict, for instance) keeps the label and
        // loses the button — a chip, not a control.
        var statusHasOptions = item.status && item.status.options && item.status.options.length > 0;
        var status = item.status
            ? '<div class="console-status-row">'
                + '<span class="console-status-label">' + esc(item.status.label || 'Availability') + '</span>'
                + (statusHasOptions
                    ? '<button type="button" class="console-status is-' + esc(item.status.tone || 'muted') + '"'
                        + ' data-console-status aria-haspopup="dialog" title="Change ' + esc((item.status.label || 'status').toLowerCase()) + '">'
                        + '<i></i>' + esc(item.status.value_label || '') + '<span aria-hidden="true">▾</span></button>'
                    : '<span class="console-status is-' + esc(item.status.tone || 'muted') + ' is-static">'
                        + '<i></i>' + esc(item.status.value_label || '') + '</span>')
                + '</div>'
            : '';

        // An uploaded proof opens the shared preview dialog (zoom, save, open
        // in a tab) instead of a bare new tab. The file is streamed from the
        // private disk by its own admin route, so `url` is never /storage/...;
        // `type` decides whether the dialog paints an <img> or offers the file
        // (a PDF proof, for instance).
        var proof = item.proof && item.proof.url
            ? '<button type="button" class="button secondary small"'
                + ' data-proof-url="' + esc(item.proof.url) + '"'
                + ' data-proof-download="' + esc(item.proof.download_url || '') + '"'
                + ' data-proof-type="' + esc(item.proof.type || 'image') + '"'
                + ' data-proof-label="' + esc(item.proof.label || 'Proof') + '"'
                + (item.proof.meta ? ' data-proof-meta="' + esc(item.proof.meta) + '"' : '')
                + '>' + esc(item.proof.label || 'View proof') + '</button>'
            : '';

        var links = (item.links || []).map(function (link) {
            return '<a class="button secondary small" href="' + esc(link.href) + '"'
                + (link.external ? ' target="_blank" rel="noopener"' : '') + '>'
                + esc(link.label) + (link.external ? ' ↗' : '') + '</a>';
        }).join('');

        // A row can refuse deletion on its own terms (a task whose proofs are
        // still open); the button stays visible but stops being clickable, and
        // says why on hover.
        var remove = cfg.deletable
            ? (item.delete_blocked
                ? '<button type="button" class="button danger small" disabled'
                    + ' title="' + esc(item.delete_blocked_reason || 'This record still has open work, so it cannot be deleted.') + '">Delete</button>'
                : '<button type="button" class="button danger small" data-console-delete>Delete</button>')
            : '';

        var edit = cfg.editable === false
            ? ''
            : '<button type="button" class="button secondary small" data-console-edit>Edit</button>';

        return '<article class="console-card" data-id="' + Number(item.id) + '" data-title="' + esc(item.title) + '">'
            + '<div class="console-card-top">' + media
            + '<div class="console-id"><h3>' + esc(item.title) + '</h3><p>' + esc(item.subtitle) + '</p></div>'
            + '<span class="' + badgeClass + '">' + esc(item.badge ? item.badge.label : '') + '</span></div>'
            + '<div class="console-facts">' + facts + '</div>'
            + progress
            + status
            + '<div class="console-card-foot"><div class="console-toggle-group">' + toggles + '</div>'
            + '<div class="row-actions">' + proof + links + edit + remove + '</div></div>'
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

    function optionRowHtml(value) {
        return '<div class="console-option-row">'
            + '<span class="console-option-index"></span>'
            + '<input class="input" type="text" data-repeater-input value="' + esc(value || '') + '" placeholder="Option">'
            + '<button type="button" class="console-option-remove" data-repeater-remove title="Remove option" aria-label="Remove option">✕</button>'
            + '</div>';
    }

    function fieldHtml(field, value) {
        var id = 'console-field-' + field.name;
        var name = esc(field.name);
        var label = '<label for="' + id + '">' + esc(field.label) + (field.required ? ' *' : '') + '</label>';
        var help = field.help ? '<span class="field-help">' + esc(field.help) + '</span>' : '';
        var attrs = ' data-field="' + name + '"' + (field.createOnly ? ' data-create-only="1"' : '')
            + (field.showWhen ? ' data-show-when="' + esc(JSON.stringify(field.showWhen)) + '"' : '');
        var options = field.options || {};

        if (field.type === 'toggle') {
            return '<div class="console-field-full console-switch"' + attrs + '>'
                + '<input type="checkbox" id="' + id + '" name="' + name + '"' + (truthy(value) ? ' checked' : '') + '>'
                + '<label for="' + id + '"><strong>' + esc(field.label) + '</strong>'
                + (field.help ? '<small>' + esc(field.help) + '</small>' : '') + '</label></div>';
        }

        // Answer type: a chip per option plus the hidden input the payload reads.
        if (field.type === 'choice') {
            var chosen = value === null || value === undefined || value === ''
                ? String(field.default || Object.keys(options)[0] || '')
                : String(value);
            var chips = Object.keys(options).map(function (key) {
                var on = String(chosen) === String(key);
                return '<button type="button" class="console-chip' + (on ? ' is-on' : '') + '"'
                    + ' data-console-chip="' + name + '" data-value="' + esc(key) + '"'
                    + ' aria-pressed="' + (on ? 'true' : 'false') + '">' + esc(options[key]) + '</button>';
            }).join('');

            return '<div class="field console-field-full"' + attrs + '>' + label
                + '<input type="hidden" name="' + name + '" value="' + esc(chosen) + '">'
                + '<div class="console-chips" data-console-chips>' + chips + '</div>'
                + help + '</div>';
        }

        // Repeatable text rows (answer options) that post as an array.
        if (field.type === 'repeater') {
            var rows = Array.isArray(value) ? value.slice() : [];
            if (!rows.length) {
                rows = [''];
            }

            return '<div class="field console-field-full"' + attrs + ' data-console-repeater>' + label
                + '<div class="console-option-rows" data-repeater-rows>'
                + rows.map(function (row) { return optionRowHtml(row); }).join('')
                + '</div>'
                + '<button type="button" class="console-add-option" data-repeater-add>+ Add option</button>'
                + help + '</div>';
        }

        // Weekday checks (plan withdrawal schedule): chips that post an array.
        if (field.type === 'days') {
            var picked = Array.isArray(value) ? value.map(function (item) { return String(item); }) : [];
            var loweredPicks = picked.map(function (item) { return item.toLowerCase(); });
            var anyToken = String(field.any || 'daily');
            var anyOn = loweredPicks.indexOf(anyToken.toLowerCase()) !== -1;
            var dayButtons = Object.keys(options).map(function (key) {
                var day = String(options[key]);
                var on = !anyOn && loweredPicks.indexOf(day.toLowerCase()) !== -1;
                return '<button type="button" class="console-day' + (on ? ' is-on' : '') + '"'
                    + ' data-console-day="' + esc(day) + '" aria-pressed="' + (on ? 'true' : 'false') + '">'
                    + esc(day) + '</button>';
            }).join('');
            var anyButton = '<button type="button" class="console-day is-any' + (anyOn ? ' is-on' : '') + '"'
                + ' data-console-day="' + esc(anyToken) + '" aria-pressed="' + (anyOn ? 'true' : 'false') + '">Any day</button>';

            // Schedules set elsewhere ("monthly 28th") stay visible and editable.
            var known = Object.keys(options).map(function (key) { return String(options[key]).toLowerCase(); });
            known.push(anyToken.toLowerCase());
            var extraButtons = picked.filter(function (token) {
                return known.indexOf(token.toLowerCase()) === -1;
            }).map(function (token) {
                return '<button type="button" class="console-day is-extra is-on"'
                    + ' data-console-day="' + esc(token) + '" aria-pressed="true">' + esc(token) + '</button>';
            }).join('');

            return '<div class="field console-field-full"' + attrs + ' data-console-days>' + label
                + '<div class="console-chips">' + dayButtons + anyButton + extraButtons + '</div>'
                + help + '</div>';
        }

        // Percentage grid (referral rates by generation): one input per level.
        if (field.type === 'rates') {
            var levels = field.levels || {};
            var rateDefaults = field.default && typeof field.default === 'object' ? field.default : {};
            var source = value && typeof value === 'object' ? value : rateDefaults;
            var rateInputs = Object.keys(levels).map(function (level) {
                var current = source[level];
                return '<label class="console-rate"><span>' + esc(levels[level]) + '</span>'
                    + '<span class="console-rate-input">'
                    + '<input class="input" type="number" min="0" max="100" step="0.01"'
                    + ' data-rate="' + esc(level) + '" value="' + esc(current === null || current === undefined ? '' : current) + '">'
                    + '<em>%</em></span></label>';
            }).join('');

            return '<div class="field console-field-full"' + attrs + ' data-console-rates>' + label
                + '<div class="console-rates">' + rateInputs + '</div>'
                + help + '</div>';
        }

        // The required-answer control is rendered by syncQuestionForm() once the
        // answer type and the option rows are known.
        if (field.type === 'attention') {
            return '<div class="field console-field-full"' + attrs + ' data-console-attention'
                + ' data-value="' + esc(value === null || value === undefined ? '' : value) + '" hidden>' + label
                + '<div data-console-attention-control></div>'
                + help + '</div>';
        }

        // File uploads (the APK attached to an Android release). The stored file
        // is listed with its size and public URL, a checkbox removes it, and the
        // picker replaces it. The submit handler switches to FormData for these.
        if (field.type === 'file') {
            var attached = value && typeof value === 'object' ? value : null;
            var removeName = field.removeField || ('remove_' + field.name);
            var attachedHtml = attached
                ? '<div class="console-file-current">'
                    + '<span class="console-file-icon" aria-hidden="true">⬇</span>'
                    + '<span class="console-file-meta">'
                    + '<strong>' + esc(attached.name || 'Attached file') + '</strong>'
                    + '<small>' + esc([
                        attached.sizeLabel || 'Size unavailable',
                        attached.path ? 'stored at ' + attached.path : '',
                    ].filter(Boolean).join(' · ')) + '</small>'
                    + '</span>'
                    + (attached.url
                        ? '<a class="console-file-link" href="' + esc(attached.url) + '" target="_blank" rel="noopener">Open</a>'
                        : '')
                    + '<label class="console-file-remove">'
                    + '<input type="checkbox" name="' + esc(removeName) + '" data-file-remove="' + name + '">'
                    + '<span>Remove attached file</span></label>'
                    + '</div>'
                : '<p class="console-file-empty">No file attached yet.</p>';

            return '<div class="field console-field-full"' + attrs + ' data-console-file="' + name + '">' + label
                + attachedHtml
                + '<input class="console-file-input" type="file" id="' + id + '"'
                + (field.accept ? ' accept="' + esc(field.accept) + '"' : '')
                + ' data-file-input="' + name + '">'
                + '<span class="console-file-note" data-file-note="' + name + '">'
                + (attached ? 'Choose a file to replace the attached one.' : 'Choose the file to attach.')
                + '</span>'
                + help + '</div>';
        }

        var control;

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
                    : field.type === 'date' ? 'date'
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

        return '<div class="field' + full + '"' + attrs + '>' + label + control + help + '</div>';
    }

    // ------------------------------------------------ review-question form
    // The question bank editor mirrors the Flutter admin screen: the answer
    // type swaps the option rows and the "required answer" control, a rating
    // question always uses the 1–5 scale, and a live preview shows the question
    // the way reviewers will meet it.
    var questionForm = cfg.key === 'review-questions';

    function isChoiceType(type) {
        return type === 'single_choice' || type === 'multiple_choice';
    }

    function questionType() {
        return String($fields.find('[data-console-chips]').closest('[data-field]')
            .find('input[type="hidden"]').val() || 'single_choice');
    }

    function optionValues() {
        return $fields.find('[data-repeater-input]').map(function () {
            return String($(this).val() || '').trim();
        }).get().filter(function (value) { return value !== ''; });
    }

    function typeLabels() {
        var field = null;
        cfg.fields.forEach(function (candidate) {
            if (candidate.name === 'type') {
                field = candidate;
            }
        });
        return (field && field.options) || {};
    }

    function attentionLabel(type) {
        if (type === 'multiple_choice') {
            return 'Required answer(s)';
        }
        if (type === 'confirmation') {
            return 'Required response';
        }
        if (type === 'rating') {
            return 'Required rating';
        }
        if (type === 'long_text') {
            return 'Required phrase';
        }
        return 'Required answer';
    }

    function attentionHint(type) {
        if (type === 'multiple_choice') {
            return 'Enter the exact option labels, separated by commas.';
        }
        if (type === 'rating') {
            return 'Enter a number inside the 1–5 rating scale.';
        }
        if (type === 'long_text') {
            return 'The reviewer\'s answer must include this phrase.';
        }
        return 'Choose the response the prompt requires.';
    }

    function attentionControl(type, options, current) {
        var name = 'attention_check_answer';
        var id = 'console-field-attention_check_answer';

        if (type === 'single_choice') {
            if (!options.length) {
                return '<p class="field-help">Add answer options first — the required answer is one of them.</p>';
            }
            var keep = options.indexOf(current) !== -1 ? current : '';
            return '<select class="select" id="' + id + '" name="' + name + '">'
                + '<option value="">—</option>'
                + options.map(function (option) {
                    return '<option value="' + esc(option) + '"' + (option === keep ? ' selected' : '') + '>'
                        + esc(option) + '</option>';
                }).join('')
                + '</select>';
        }

        if (type === 'confirmation') {
            var lowered = String(current).toLowerCase();
            var yes = lowered === 'true' || lowered === '1' || lowered === 'yes';
            var no = lowered === 'false' || lowered === '0' || lowered === 'no';
            return '<select class="select" id="' + id + '" name="' + name + '">'
                + '<option value="">—</option>'
                + '<option value="true"' + (yes ? ' selected' : '') + '>Yes / confirmed</option>'
                + '<option value="false"' + (no ? ' selected' : '') + '>No / not confirmed</option>'
                + '</select>';
        }

        if (type === 'rating') {
            var numeric = /^\d+(\.\d+)?$/.test(String(current)) ? String(current) : '';
            return '<input class="input" id="' + id + '" name="' + name + '" type="number" min="1" max="5" step="1"'
                + ' value="' + esc(numeric) + '" placeholder="1 – 5">';
        }

        if (type === 'multiple_choice') {
            return '<input class="input" id="' + id + '" name="' + name + '" type="text" value="' + esc(current)
                + '" placeholder="Option A, Option B">';
        }

        return '<input class="input" id="' + id + '" name="' + name + '" type="text" value="' + esc(current)
            + '" placeholder="Phrase the answer must contain">';
    }

    function answerPreview(type, options) {
        if (isChoiceType(type)) {
            if (!options.length) {
                return '<span class="console-preview-empty">Add options to preview the answer list.</span>';
            }
            var single = type === 'single_choice';
            return options.map(function (option) {
                return '<span class="console-preview-option">' + (single ? '◯' : '☐') + ' ' + esc(option) + '</span>';
            }).join('');
        }

        if (type === 'rating') {
            return '<span class="console-preview-stars">★★★★☆</span>';
        }

        if (type === 'confirmation') {
            return '<span class="console-preview-option">☐ I confirm this is my honest review</span>';
        }

        return '<div class="console-preview-textbox">Long answer…</div>';
    }

    function ensureQuestionPreview() {
        if (!questionForm || $fields.find('[data-console-preview]').length) {
            return;
        }

        $fields.append('<section class="console-fieldset">'
            + '<div class="console-fieldset-title">Preview</div>'
            + '<div class="console-preview" data-console-preview>'
            + '<div class="console-preview-head">Reviewer preview · <span data-preview-type></span></div>'
            + '<p class="console-preview-prompt" data-preview-prompt></p>'
            + '<p class="console-preview-hint" data-preview-hint hidden></p>'
            + '<div class="console-preview-answer" data-preview-answer></div>'
            + '</div></section>');
    }

    function syncQuestionForm() {
        if (!questionForm) {
            return;
        }

        var type = questionType();
        var options = optionValues();
        var choice = isChoiceType(type);

        $fields.find('[data-field="options"]').prop('hidden', !choice);

        var $attention = $fields.find('[data-console-attention]');
        var wantsAttention = $fields.find('[name="is_attention_check"]').is(':checked');
        $attention.prop('hidden', !wantsAttention);

        if (wantsAttention) {
            var $control = $attention.find('[data-console-attention-control]');
            var current = $control.find('[name="attention_check_answer"]').val();
            if (current === undefined) {
                current = String($attention.attr('data-value') || '');
            }
            $control.html(
                attentionControl(type, options, String(current))
                + '<p class="field-help">' + attentionHint(type) + '</p>'
            );
            $attention.find('label').first().text(attentionLabel(type));
            $attention.attr('data-value', String(current));
        }

        var prompt = String($fields.find('[name="prompt"]').val() || '').trim();
        var hint = String($fields.find('[name="hint"]').val() || '').trim();
        var labels = typeLabels();
        var $preview = $fields.find('[data-console-preview]');

        $preview.find('[data-preview-type]').text(labels[type] || type);
        $preview.find('[data-preview-prompt]')
            .toggleClass('is-empty', !prompt)
            .text(prompt || 'Your question prompt appears here');
        $preview.find('[data-preview-hint]').prop('hidden', !hint).text(hint);
        $preview.find('[data-preview-answer]').html(answerPreview(type, options));
    }

    function renumberOptions() {
        var total = $fields.find('.console-option-row').length;
        $fields.find('.console-option-row').each(function (index) {
            var $row = $(this);
            $row.find('.console-option-index').text(index + 1);
            $row.find('[data-repeater-remove]').prop('disabled', total <= 1);
        });
        // The server caps a question at 20 options; stop the form at the same
        // limit instead of letting the save fail.
        $fields.find('[data-repeater-add]').prop('disabled', total >= 20);
    }

    /**
     * Fields can be limited to some values of another field (`showWhen`, used by
     * the APK upload: Android only). Hidden fields are skipped when collecting,
     * so an iOS release never posts an APK or a removal flag for one.
     */
    function syncConditionalFields() {
        $fields.find('[data-show-when]').each(function () {
            var $wrapper = $(this);
            var condition = $wrapper.data('show-when');
            if (!condition || !condition.field) {
                return;
            }
            var current = String($fields.find('[name="' + condition.field + '"]').val() || '');
            var allowed = (condition.values || []).map(function (item) { return String(item); });
            $wrapper.prop('hidden', allowed.indexOf(current) === -1);
        });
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

        renumberOptions();
        ensureQuestionPreview();
        syncQuestionForm();
        syncConditionalFields();
    }

    function openEditor(row) {
        editingId = row ? row.id : null;

        // Every open regenerates the fields marked with `generate` (a fresh
        // question key), so two New clicks never share an identity.
        var values = {};
        cfg.fields.forEach(function (field) {
            values[field.name] = initialValue(field, row);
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

        // Create-only fields (an immutable key) are dropped when editing.
        if (row) {
            $fields.find('[data-create-only]').remove();
        }

        $error.prop('hidden', true).text('');
        $drawer.prop('hidden', false);
        $('body').css('overflow', 'hidden');

        // Focus the first field the admin still has to fill in: a generated key
        // is already complete, so landing in it would only invite a typo.
        window.setTimeout(function () {
            var $editable = $fields.find('input, select, textarea')
                .not('[type="checkbox"], [type="file"], [type="hidden"]')
                .filter(':visible');
            var $empty = $editable.filter(function () {
                return this.tagName !== 'SELECT' && String($(this).val() || '') === '';
            });

            ($empty.length ? $empty : $editable).first().trigger('focus');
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
            // A conditional field that does not apply (an APK on an iOS release)
            // is neither collected nor allowed to clear its column.
            var $wrapper = $fields.find('[data-field="' + field.name + '"]');
            if ($wrapper.length && $wrapper.prop('hidden')) {
                return;
            }

            // File fields post a File for FormData plus the removal flag.
            if (field.type === 'file') {
                var $picker = $fields.find('[data-file-input="' + field.name + '"]');
                var picked = $picker.length && $picker[0].files && $picker[0].files.length
                    ? $picker[0].files[0]
                    : null;
                payload[field.name] = picked;
                payload[field.removeField || ('remove_' + field.name)] =
                    $fields.find('[data-file-remove="' + field.name + '"]').is(':checked');
                return;
            }

            // Repeatable rows carry no name attribute: they post as an array.
            if (field.type === 'repeater') {
                payload[field.name] = optionValues();
                return;
            }

            // Day pickers and percentage grids post their own structured values.
            if (field.type === 'days') {
                var days = [];
                $fields.find('[data-field="' + field.name + '"] [data-console-day].is-on').each(function () {
                    days.push(String($(this).attr('data-console-day')));
                });
                payload[field.name] = days;
                return;
            }

            if (field.type === 'rates') {
                var rates = {};
                $fields.find('[data-field="' + field.name + '"] [data-rate]').each(function () {
                    var level = String($(this).attr('data-rate'));
                    var raw = String($(this).val() || '').trim();
                    rates[level] = raw === '' ? null : raw;
                });
                payload[field.name] = rates;
                return;
            }

            // A hidden attention answer has to clear the column on save.
            if (field.type === 'attention') {
                var $wrapper = $fields.find('[data-console-attention]');
                if (!$wrapper.length) {
                    return;
                }
                var answer = $wrapper.prop('hidden') ? '' : $wrapper.find('[name="attention_check_answer"]').val();
                payload[field.name] = answer === undefined || answer === '' ? null : answer;
                return;
            }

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

    // The platform picker decides whether the APK upload applies.
    $fields.on('change', 'select, input, textarea', function () {
        syncConditionalFields();
    });

    // Show the chosen file next to the picker (it cannot be prefilled).
    $fields.on('change', '[data-file-input]', function () {
        var name = String($(this).attr('data-file-input') || '');
        var $note = $fields.find('[data-file-note="' + name + '"]');
        var picked = this.files && this.files.length ? this.files[0] : null;

        if ($note.length) {
            $note.text(picked
                ? picked.name + (picked.size ? ' · ' + (picked.size / (1024 * 1024)).toFixed(1) + ' MB' : '') + ' will be uploaded when you save.'
                : 'Choose the file to attach.');
        }

        // Picking a file cancels a pending removal.
        if (picked) {
            $fields.find('[data-file-remove="' + name + '"]').prop('checked', false);
        }
    });

    // Withdrawal-day chips: weekdays stack, but "Any day" is exclusive.
    $fields.on('click', '[data-console-day]', function () {
        var $chip = $(this);
        var turningOn = !$chip.hasClass('is-on');

        if (turningOn && $chip.hasClass('is-any')) {
            $fields.find('[data-console-day]').not($chip).removeClass('is-on').attr('aria-pressed', 'false');
        } else if (turningOn) {
            $fields.find('[data-console-day].is-any').removeClass('is-on').attr('aria-pressed', 'false');
        }

        $chip.toggleClass('is-on', turningOn).attr('aria-pressed', turningOn ? 'true' : 'false');
    });

    if (questionForm) {
        $fields.on('click', '[data-console-chip]', function () {
            var $chip = $(this);
            var $group = $chip.closest('[data-console-chips]');
            $group.find('.console-chip').removeClass('is-on').attr('aria-pressed', 'false');
            $chip.addClass('is-on').attr('aria-pressed', 'true');
            $group.closest('[data-field]').find('input[type="hidden"]').val(String($chip.data('value')));
            syncQuestionForm();
        });

        $fields.on('input', '[data-repeater-input], [name="prompt"], [name="hint"]', syncQuestionForm);
        $fields.on('change', '[name="is_attention_check"]', syncQuestionForm);

        $fields.on('click', '[data-repeater-add]', function () {
            if ($fields.find('.console-option-row').length >= 20) {
                return;
            }
            var $rows = $fields.find('[data-repeater-rows]');
            $rows.append(optionRowHtml(''));
            renumberOptions();
            syncQuestionForm();
            $rows.find('[data-repeater-input]').last().trigger('focus');
        });

        $fields.on('click', '[data-repeater-remove]', function () {
            // The editor keeps one empty row instead of an empty list.
            if ($fields.find('.console-option-row').length <= 1) {
                return;
            }
            $(this).closest('.console-option-row').remove();
            renumberOptions();
            syncQuestionForm();
        });
    }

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

    /**
     * Availability dialog: one row per state, the current one preselected, and
     * the choice is posted to the console's action endpoint. Only the states
     * the definition offers are drawn, so the dialog cannot invent a value.
     */
    function openStatusDialog(id, status) {
        if (!status || !status.options || !status.options.length) {
            return;
        }

        var item = itemsById[id] || {};
        var chosen = status.value;
        var wrapper = document.createElement('div');
        wrapper.className = 'console-status-options';
        wrapper.setAttribute('role', 'radiogroup');
        wrapper.setAttribute('aria-label', status.label || 'Availability');

        status.options.forEach(function (option) {
            var label = document.createElement('label');
            label.className = 'console-status-option' + (option.value === chosen ? ' is-selected' : '');
            label.setAttribute('data-value', option.value);

            var input = document.createElement('input');
            input.type = 'radio';
            input.name = 'console-status-choice';
            input.value = option.value;
            input.checked = option.value === chosen;

            var body = document.createElement('span');
            var title = document.createElement('strong');
            title.textContent = option.label;
            var hint = document.createElement('small');
            hint.textContent = option.hint || '';
            body.appendChild(title);
            body.appendChild(hint);

            label.appendChild(input);
            label.appendChild(body);
            wrapper.appendChild(label);
        });

        wrapper.addEventListener('change', function (event) {
            if (!event.target || event.target.type !== 'radio') {
                return;
            }
            chosen = event.target.value;
            $(wrapper).find('.console-status-option').removeClass('is-selected')
                .filter(function () {
                    return this.getAttribute('data-value') === chosen;
                }).addClass('is-selected');
        });

        // A definition may bring its own words for the dialog, and a note box
        // beside the choice (a rejection reason, for instance). The note is
        // posted as `reason` and only sent when it is not empty.
        var dialog = status.dialog || {};
        var prompt = status.prompt || null;
        var noteInput = null;
        var content = wrapper;

        if (prompt) {
            content = document.createElement('div');
            content.appendChild(wrapper);

            var noteField = document.createElement('label');
            noteField.setAttribute('style', 'display:block;margin-top:14px');

            var noteLabel = document.createElement('span');
            noteLabel.textContent = prompt.label || 'Note';
            noteLabel.setAttribute('style', 'display:block;font-weight:700;font-size:12px;margin-bottom:6px');

            noteInput = document.createElement('textarea');
            noteInput.rows = Number(prompt.rows || 2);
            noteInput.maxLength = Number(prompt.max || 190);
            noteInput.placeholder = prompt.placeholder || '';
            noteInput.setAttribute('style', 'width:100%;box-sizing:border-box;resize:vertical;font:inherit;padding:10px 12px;border-radius:12px;border:1px solid rgba(0,0,0,.16)');

            noteField.appendChild(noteLabel);
            noteField.appendChild(noteInput);
            content.appendChild(noteField);
        }

        var label = (status.label || 'Status');
        var confirmLabel = dialog.confirm
            || (/availability/i.test(label)
                ? 'Save availability'
                : /decision/i.test(label) ? 'Save decision' : 'Save status');

        TLDialog.open({
            title: dialog.title || ('Change ' + label.toLowerCase()),
            message: dialog.message
                || ('What should “' + (item.title || 'this record') + '” show now?'),
            detail: dialog.detail
                || ('Pick the state this ' + (cfg.noun || 'record') +
                    ' should be in. The app and the public pages follow immediately.'),
            content: content,
            confirmLabel: confirmLabel,
            cancelLabel: dialog.cancel || 'Keep as is'
        }).then(function (confirmed) {
            if (!confirmed || chosen === status.value) {
                return;
            }

            var note = noteInput ? noteInput.value.trim() : '';

            if (prompt && prompt.required && !note) {
                toast('Please write a note first.', true);
                return;
            }

            var body = { action: status.key || 'status', value: chosen };
            if (note) {
                body.reason = note;
            }

            var $card = $grid.find('.console-card[data-id="' + Number(id) + '"]');
            $card.addClass('is-busy');

            ajax({
                url: cfg.endpoints.action.replace('__id__', id),
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify(body)
            })
                .done(function (response) {
                    if (response.row) {
                        replaceCard(response.row);
                    }
                    if (response.stats) {
                        renderStats(response.stats);
                    }
                    toast(response.message || 'Availability updated.');
                })
                .fail(function (xhr) {
                    $card.removeClass('is-busy');
                    toast(firstError(xhr) || 'Could not change that availability.', true);
                });
        });
    }

    $grid.on('click', '[data-console-status]', function () {
        var id = Number($(this).closest('.console-card').data('id'));
        var item = itemsById[id];

        if (item && item.status) {
            openStatusDialog(id, item.status);
        }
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

    function hasFileFields() {
        return cfg.fields.some(function (field) { return field.type === 'file'; });
    }

    /**
     * multipart/form-data version of the collected payload: needed whenever a
     * console has an upload, because a File cannot travel in JSON. Booleans
     * become 1/0 and empty values become an empty string, which the server
     * normalises back to null (that is how a cleared date or URL is sent).
     */
    function toFormData(payload, creating) {
        var body = new FormData();

        // PHP only fills $_POST/$_FILES for POST requests, so an upload update is
        // posted with method spoofing instead of a real PATCH.
        if (!creating) {
            body.append('_method', 'PATCH');
        }

        Object.keys(payload).forEach(function (key) {
            var value = payload[key];

            if (typeof File !== 'undefined' && value instanceof File) {
                body.append(key, value, value.name);
            } else if (typeof value === 'boolean') {
                body.append(key, value ? '1' : '0');
            } else if (value === null || value === undefined) {
                body.append(key, '');
            } else {
                body.append(key, String(value));
            }
        });

        return body;
    }

    $form.on('submit', function (event) {
        event.preventDefault();

        var creating = !editingId;
        var id = editingId;
        var url = creating ? cfg.endpoints.store : cfg.endpoints.update.replace('__id__', id);
        var payload = collect();

        $save.prop('disabled', true).text('Saving…');
        $error.prop('hidden', true).text('');

        ajax(hasFileFields()
            ? {
                url: url,
                method: 'POST',
                data: toFormData(payload, creating),
                processData: false,
                contentType: false
            }
            : {
                url: url,
                method: creating ? 'POST' : 'PATCH',
                contentType: 'application/json',
                data: JSON.stringify(payload)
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
