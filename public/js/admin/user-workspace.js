/**
 * TL Store admin — account workspace.
 *
 * The page renders the requested tab server-side so every tab URL still works
 * without JavaScript. This script upgrades it: tab clicks, in-panel links and
 * the ledger filter fetch the rendered tab from
 * /admin/users/{user}/panel/{tab} and swap it in, and every account action
 * (profile save, ban, wallet adjustment, notifications, devices, delete) posts
 * with `Accept: application/json` and gets the refreshed header + panel back, so
 * nothing reloads the page.
 */
(function ($) {
    'use strict';

    var cfg = window.TL_USER;
    if (!cfg || !cfg.endpoints || !cfg.endpoints.panel) {
        return;
    }

    var $header = $('#uwHeader');
    var $panel = $('#uwPanel');
    var $toast = $('#uwToast');
    var toastTimer = null;
    var panelRequest = null;
    var base = '/admin/users/' + cfg.user;

    function esc(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    function panelUrl(tab) {
        return cfg.endpoints.panel.replace('__tab__', encodeURIComponent(tab));
    }

    function toast(message, isError, extraHtml) {
        if (!message) {
            return;
        }
        $toast
            .toggleClass('is-error', !!isError)
            .html(
                '<span>' + esc(message) +
                (extraHtml ? ' ' + extraHtml : '') +
                '</span><button type="button" aria-label="Dismiss">×</button>'
            )
            .prop('hidden', false);

        clearTimeout(toastTimer);
        if (!extraHtml) {
            toastTimer = window.setTimeout(function () {
                $toast.prop('hidden', true);
            }, isError ? 9000 : 4200);
        }
    }

    $toast.on('click', 'button', function () {
        $toast.prop('hidden', true);
    });

    /**
     * Work out which tab a workspace URL points at. Returns null for anything
     * that is not this account (another user, a different console page).
     */
    function tabFor(url) {
        var parsed;
        try {
            parsed = new URL(url, window.location.origin);
        } catch (error) {
            return null;
        }
        if (parsed.origin !== window.location.origin) {
            return null;
        }
        var path = parsed.pathname.replace(/\/+$/, '');
        if (path !== base && path.indexOf(base + '/') !== 0) {
            return null;
        }
        var rest = path.slice(base.length).replace(/^\//, '');
        if (rest === '') {
            return 'overview';
        }
        return cfg.tabs.indexOf(rest) !== -1 ? rest : null;
    }

    function setBusy(busy) {
        $panel.toggleClass('is-loading', !!busy);
    }

    // ------------------------------------------------- wallet calculator
    // Manual adjustments are typed in the wallet's own currency. The box below
    // the form shows what the typed amount is worth in the counterpart
    // currency (Naira wallets show dollars, everything else shows Naira) using
    // the rate the server published with the panel.
    var currencySymbols = {
        NGN: '\u20a6', USD: '$', GBP: '\u00a3', EUR: '\u20ac', GHS: '\u20b5',
        KES: 'KSh ', ZAR: 'R', INR: '\u20b9', CAD: 'C$', AUD: 'A$'
    };

    function money(value, currency) {
        var prefix = currencySymbols[currency] || (currency ? currency + ' ' : '');
        return prefix + value.toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function refreshWalletCalculator() {
        var $calc = $panel.find('[data-wallet-calc]').first();
        if (!$calc.length) {
            return;
        }
        var $entered = $calc.find('[data-calc-entered]');
        var $value = $calc.find('[data-calc-value]');
        var currency = String($calc.attr('data-currency') || '');
        var target = String($calc.attr('data-target') || '');
        var rate = parseFloat($calc.attr('data-rate'));
        var typed = parseFloat(String($panel.find('input[name="amount"]').val() || ''));

        if (!isFinite(typed) || typed <= 0) {
            $entered.text('\u2014');
            $value.text('\u2014');
            return;
        }

        $entered.text(money(typed, currency));
        $value.text(isFinite(rate) && rate > 0 ? money(typed * rate, target) : 'No rate yet');
    }

    function apply(payload, pushUrl) {
        if (!payload) {
            return;
        }
        if (payload.header) {
            $header.html(payload.header);
        }
        // The panel endpoint answers with `html`; account actions answer with
        // `panel`. Replacing the body is what refreshes the lists below a form
        // and clears its inputs, so both shapes have to be honoured.
        var html = typeof payload.html === 'string'
            ? payload.html
            : (typeof payload.panel === 'string' ? payload.panel : null);
        if (html !== null) {
            $panel.html(html);
            refreshWalletCalculator();
        }
        var tab = payload.tab || $panel.data('tab') || 'overview';
        $panel.data('tab', tab);

        if (pushUrl !== false) {
            var url = base + (tab === 'overview' ? '' : '/' + tab);
            window.history.replaceState({}, '', url);
        }
    }

    function loadPanel(tab, params) {
        if (panelRequest) {
            panelRequest.abort();
        }
        setBusy(true);

        panelRequest = $.ajax({
            url: panelUrl(tab),
            method: 'GET',
            dataType: 'json',
            data: params || {}
        })
            .done(function (payload) {
                panelRequest = null;
                setBusy(false);
                apply(payload, true);
            })
            .fail(function (xhr, textStatus) {
                panelRequest = null;
                setBusy(false);
                if (textStatus === 'abort') {
                    return;
                }
                toast((xhr.responseJSON && xhr.responseJSON.message) || 'That tab could not be loaded.', true);
            });
    }

    function currentTab() {
        return $panel.data('tab') || cfg.tab || 'overview';
    }

    // Tab strip lives in the header, which is replaced after every action.
    $header.on('click', '[data-uw-tab]', function (event) {
        var tab = $(this).data('uw-tab');
        if (!tab || tab === currentTab()) {
            event.preventDefault();
            return;
        }
        event.preventDefault();
        loadPanel(tab, {});
    });

    // In-panel navigation: pagination, "full ledger" links, cross-tab links.
    $panel.on('click', 'a[href]', function (event) {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.which === 2) {
            return;
        }
        var tab = tabFor(this.href);
        if (!tab) {
            return;
        }
        event.preventDefault();
        var params = {};
        try {
            new URL(this.href).searchParams.forEach(function (value, key) {
                params[key] = value;
            });
        } catch (error) {
            params = {};
        }
        loadPanel(tab, params);
    });

    // In-panel GET forms (the ledger wallet filter).
    $panel.on('submit', 'form[data-uw-filter]', function (event) {
        event.preventDefault();
        var params = {};
        $.each($(this).serializeArray(), function (_, field) {
            if (field.value !== '' && field.name !== 'page') {
                params[field.name] = field.value;
            }
        });
        loadPanel(currentTab(), params);
    });

    function fieldErrors(errors) {
        if (!errors) {
            return '';
        }
        return $.map(errors, function (messages) {
            return $.isArray(messages) ? messages[0] : messages;
        }).join(' ');
    }

    // Account actions: everything that posts from the workspace.
    $panel.on('submit', 'form[data-uw-action]', function (event) {
        event.preventDefault();
        var form = this;
        var $form = $(form);
        // data-confirm / data-confirm-password forms are answered by
        // public/js/admin/dialogs.js before this handler is reached; the values
        // it collects (a new password, for instance) arrive as hidden inputs.
        $form.find('.uw-form-error').remove();

        var $submit = $form.find('button[type="submit"]');
        var label = $submit.first().text();
        $submit.prop('disabled', true).text('Working…');

        var body = new FormData(form);
        // jQuery cannot send FormData with $.param, so hand it over untouched.
        $.ajax({
            url: $form.attr('action'),
            method: 'POST',
            dataType: 'json',
            data: body,
            processData: false,
            contentType: false,
            headers: { Accept: 'application/json' }
        })
            .done(function (payload) {
                $submit.prop('disabled', false).text(label);
                toast(payload.message || 'Saved.', false, '');
                apply(payload, true);
            })
            .fail(function (xhr) {
                $submit.prop('disabled', false).text(label);
                var payload = xhr.responseJSON || {};
                var message = payload.message || 'That action could not be completed.';

                if (xhr.status === 422 && payload.errors) {
                    $.each(payload.errors, function (field, messages) {
                        var $input = $form.find('[name="' + field + '"]');
                        var text = $.isArray(messages) ? messages[0] : messages;
                        if ($input.length) {
                            $input.first().after('<div class="uw-form-error">' + esc(text) + '</div>');
                        }
                    });
                }

                toast(fieldErrors(payload.errors) || message, true);
            });
    });

    // Delegated so it survives the panel swaps that follow every action.
    $panel.on('input change', 'input[name="amount"]', refreshWalletCalculator);

    if (cfg.tab && cfg.tab !== 'overview') {
        $panel.data('tab', cfg.tab);
    }

    refreshWalletCalculator();
})(jQuery);
