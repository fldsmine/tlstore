/**
 * TL Store admin — AI listing generator.
 *
 * The page is a list of configured agents. Each card owns its own options and
 * builds the exact command it would run, so an operator can read
 * `php artisan listings:generate --count=1 --agent=groq-llama` before pressing
 * anything:
 *
 *   POST …/listings-generator/run   one run for one agent (JSON)
 *   GET  …/listings-generator/runs  the last runs, for polling (JSON)
 *
 * Runs are queued, so the button only records the request. Everything else on
 * this page is the poll: the table is redrawn from the endpoint until no run is
 * still queued or generating, which is also how the command's console output
 * reaches the screen.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_LISTINGS;

    if (!cfg || !cfg.endpoints) {
        return;
    }

    var $tbody = $('#LgRunsBody');
    var template = document.getElementById('LgRunTemplate');
    var $pendingLine = $('#LgPendingLine');
    var $toast = $('#LgToast');
    var toastTimer = null;
    var pollTimer = null;
    var polling = false;
    var startedAt = Date.now();
    var maxWaitMs = 30 * 60 * 1000;

    function csrf() {
        return $('meta[name="csrf-token"]').attr('content') || '';
    }

    function ajax(options) {
        return $.ajax($.extend({
            dataType: 'json',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() }
        }, options));
    }

    // ---------------------------------------------------------------- toast

    function toast(message, bad) {
        if (!$toast.length) {
            return;
        }

        $toast.text(message || '').toggleClass('is-bad', !!bad).addClass('is-open');

        if (toastTimer) {
            clearTimeout(toastTimer);
        }

        toastTimer = setTimeout(function () {
            $toast.removeClass('is-open');
        }, bad ? 9000 : 6000);
    }

    // ------------------------------------------------------- command preview

    function commandFor(form) {
        var parts = [
            'php artisan listings:generate',
            '--count=' + form.elements.count.value,
            '--agent=' + form.getAttribute('data-agent')
        ];

        if (form.elements.artwork.value === 'keep') {
            parts.push('--no-images');
        } else if (form.elements.artwork.value === 'require') {
            parts.push('--require-images');
        }

        if (form.elements.dry_run && form.elements.dry_run.checked) {
            parts.push('--dry-run');
        }

        return parts.join(' ');
    }

    function refreshPreview(form) {
        var $command = $(form).find('[data-role="command"]');

        if ($command.length) {
            $command.text(commandFor(form));
        }
    }

    // ------------------------------------------------------------ run table

    function emptyRow() {
        var row = document.createElement('tr');
        var cell = document.createElement('td');
        cell.colSpan = 6;
        cell.className = 'muted';
        cell.textContent = 'No runs yet. Pick an agent above and press Generate.';
        row.appendChild(cell);

        return row;
    }

    function fillResult(cell, run) {
        cell.textContent = '';

        if (run.output) {
            var details = document.createElement('details');
            var summary = document.createElement('summary');
            summary.textContent = run.headline || 'Console output';

            var pre = document.createElement('pre');
            pre.className = 'lg-out';
            pre.textContent = run.output;

            details.appendChild(summary);
            details.appendChild(pre);
            cell.appendChild(details);

            // An unfinished run keeps its console output open, so the operator
            // sees progress without hunting for the toggle.
            details.open = !run.finished;

            return;
        }

        var note = document.createElement('span');
        note.className = 'muted';
        note.textContent = run.finished
            ? (run.headline || 'Finished with no output.')
            : 'Waiting for the worker…';
        cell.appendChild(note);
    }

    function buildRow(run) {
        var row = template.content.firstElementChild.cloneNode(true);
        row.setAttribute('data-run', run.id);

        var set = function (field, value) {
            var node = row.querySelector('[data-field="' + field + '"]');

            if (node) {
                node.textContent = value || '';
            }
        };

        set('agent', run.agent);
        set('actor', run.actor);
        set('request', run.count + (run.count === 1 ? ' listing' : ' listings'));
        set('artwork', run.artwork + (run.dry_run ? ' · dry run' : ''));
        set('command', run.command);
        set('started', run.created_at || '—');
        set('duration', run.duration || '—');

        var status = row.querySelector('[data-field="status"]');

        if (status) {
            status.textContent = run.status_label;
            status.className = 'badge' + (run.status_tone ? ' ' + run.status_tone : '');
        }

        fillResult(row.querySelector('[data-field="result"]'), run);

        return row;
    }

    function render(payload) {
        if (!$tbody.length || !template) {
            return;
        }

        $tbody.empty();

        if (!payload.runs || !payload.runs.length) {
            $tbody.append(emptyRow());
        } else {
            payload.runs.forEach(function (run) {
                $tbody.append(buildRow(run));
            });
        }

        if ($pendingLine.length) {
            $pendingLine.text(payload.pending > 0
                ? payload.pending + ' run(s) still working — this table refreshes itself.'
                : 'Every run has finished. New runs appear here immediately.');
        }
    }

    // ---------------------------------------------------------------- poll

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    function poll() {
        if (polling) {
            return;
        }

        if (Date.now() - startedAt > maxWaitMs) {
            stopPolling();
            toast('Stopped watching after 30 minutes. Reload the page to see the latest runs.', true);

            return;
        }

        polling = true;

        ajax({ url: cfg.endpoints.runs })
            .done(function (payload) {
                render(payload);

                if (!payload.pending) {
                    stopPolling();
                }
            })
            .fail(function () {
                stopPolling();
                toast('Could not read the run list. Reload the page.', true);
            })
            .always(function () {
                polling = false;
            });
    }

    function startPolling() {
        stopPolling();
        pollTimer = setInterval(poll, cfg.poll_ms || 3000);
    }

    // --------------------------------------------------------------- submit

    function submit(form) {
        var $form = $(form);
        var $button = $form.find('button[type="submit"]');
        var label = $button.text();

        $button.prop('disabled', true).text('Queueing…');

        ajax({
            url: cfg.endpoints.run,
            method: 'POST',
            data: {
                agent: form.getAttribute('data-agent'),
                count: form.elements.count.value,
                artwork: form.elements.artwork.value,
                dry_run: form.elements.dry_run && form.elements.dry_run.checked ? 1 : 0
            }
        })
            .done(function (payload) {
                toast(payload.message || 'Run queued.');

                // The fresh run is on the server now: read it back and keep
                // watching until the worker has finished it.
                poll();
                startPolling();
            })
            .fail(function (xhr) {
                var body = xhr.responseJSON || {};
                var first = body.errors ? body.errors[Object.keys(body.errors)[0]] : null;
                var message = first && first.length ? first[0] : (body.message || 'The run was refused.');

                toast(message, true);
            })
            .always(function () {
                $button.prop('disabled', false).text(label);
            });
    }

    // --------------------------------------------------------------- wiring

    $('.lg-form').each(function () {
        var form = this;

        refreshPreview(form);

        $(form).on('change', 'select, input', function () {
            refreshPreview(form);
        });

        $(form).on('submit', function (event) {
            event.preventDefault();
            submit(form);
        });
    });

    $('#LgRefresh').on('click', function () {
        poll();
    });

    // A page opened while a run is still queued or generating should watch it,
    // not sit on a stale "Queued" badge.
    if (cfg.pending > 0) {
        startPolling();
    }
})(jQuery);
