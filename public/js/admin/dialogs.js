/**
 * Shared confirmation dialogs for the admin backend.
 *
 * Every destructive or irreversible action used to fall back on the browser's
 * `window.confirm()`, which reads differently on every platform, cannot carry a
 * title or a colour, and cannot collect a value (the password reset needs one).
 * This file replaces it with one dialog that every admin screen shares.
 *
 * JavaScript API
 * --------------
 *   TLDialog.open({...})     → Promise<values|null>   (null when cancelled)
 *   TLDialog.confirm({...})  → Promise<boolean>
 *   TLDialog.confirm('text') → Promise<boolean>
 *
 *   options = {
 *     title: 'Reset password',
 *     message: 'Set a new password for this account?',
 *     detail: 'Optional second paragraph.',
 *     confirmLabel: 'Reset password',
 *     cancelLabel: 'Cancel',
 *     tone: 'danger' | 'primary',
 *     fields: [{ name, label, type, placeholder, help, required, minLength, match, autocomplete }],
 *     content: Node,           // arbitrary body (the proof preview puts an <img> here)
 *     wide: true,              // roomier card for content, max ~1080px
 *     confirmLabel: null       // no confirm button: the dialog is informational
 *   }
 *
 * Declarative API
 * ---------------
 * Put the attributes on the <form> (preferred) or on a link:
 *
 *   <form data-confirm="Soft-delete this account?"
 *         data-confirm-title="Soft delete account"
 *         data-confirm-label="Soft delete"
 *         data-confirm-tone="danger">
 *
 *   <form data-confirm="Set a new password?" data-confirm-password>
 *     … adds "New password" + "Confirm new password" fields, posted as
 *       `password` and `password_confirmation`.
 *
 * The dialog confirms first, then lets the form submit normally, so both plain
 * POST forms and jQuery/AJAX handlers (form[data-uw-action], …) keep working:
 * the page's own submit handler still receives one submit event, with the
 * collected values already added as hidden inputs.
 */
(function (window, document) {
    'use strict';

    var FOCUSABLE = 'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [href], [tabindex]:not([tabindex="-1"])';
    var current = null;

    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = text;
        }
        return node;
    }

    function isPasswordRequest(target) {
        return target.hasAttribute('data-confirm-password');
    }

    function passwordFields() {
        return [
            {
                name: 'password',
                type: 'password',
                label: 'New password',
                help: 'At least 8 characters. The admin sets this password and shares it with the account holder.',
                autocomplete: 'new-password',
                required: true,
                minLength: 8
            },
            {
                name: 'password_confirmation',
                type: 'password',
                label: 'Confirm new password',
                autocomplete: 'new-password',
                required: true,
                minLength: 8,
                match: 'password',
                matchMessage: 'Both passwords must be the same.'
            }
        ];
    }

    function optionsFor(target) {
        var data = target.dataset || {};

        return {
            title: data.confirmTitle || 'Please confirm',
            message: data.confirm || '',
            detail: data.confirmDetail || '',
            confirmLabel: data.confirmLabel || 'Confirm',
            cancelLabel: data.confirmCancel || 'Cancel',
            tone: data.confirmTone || 'primary',
            fields: isPasswordRequest(target) ? passwordFields() : []
        };
    }

    function normalise(options) {
        var settings = options && typeof options === 'object' ? options : { message: String(options || '') };

        return {
            title: settings.title || 'Please confirm',
            message: settings.message || '',
            detail: settings.detail || '',
            // `confirmLabel: null` means the dialog only informs (no primary button).
            confirmLabel: settings.confirmLabel === null ? null : (settings.confirmLabel || 'Confirm'),
            cancelLabel: settings.cancelLabel || 'Cancel',
            tone: settings.tone === 'danger' ? 'danger' : 'primary',
            fields: Array.isArray(settings.fields) ? settings.fields : [],
            content: settings.content || null,
            wide: settings.wide === true
        };
    }

    function open(options) {
        var settings = normalise(options);

        if (current) {
            current.close(null);
        }

        return new Promise(function (resolve) {
            var previouslyFocused = document.activeElement;
            var inputs = {};
            var backdrop = element('div', 'tl-dialog-backdrop');
            var dialog = element('div', 'tl-dialog');
            dialog.setAttribute('role', settings.tone === 'danger' ? 'alertdialog' : 'dialog');
            dialog.setAttribute('aria-modal', 'true');
            dialog.setAttribute('aria-labelledby', 'tl-dialog-title');
            if (settings.wide) {
                dialog.classList.add('is-wide');
            }

            var title = element('h3', 'tl-dialog-title', settings.title);
            title.id = 'tl-dialog-title';

            var body = element('form', 'tl-dialog-body');

            if (settings.message) {
                body.appendChild(element('p', 'tl-dialog-message', settings.message));
            }
            if (settings.detail) {
                body.appendChild(element('p', 'tl-dialog-detail', settings.detail));
            }
            if (settings.content) {
                var content = element('div', 'tl-dialog-content');
                if (settings.content.nodeType === 1) {
                    content.appendChild(settings.content);
                } else {
                    content.textContent = String(settings.content);
                }
                body.appendChild(content);
            }

            settings.fields.forEach(function (field) {
                var wrapper = element('label', 'tl-dialog-field');
                wrapper.appendChild(element('span', 'tl-dialog-label', field.label || field.name));

                var input = element('input', 'input');
                input.type = field.type || 'text';
                input.name = field.name;
                input.id = 'tl-dialog-' + field.name;
                if (field.placeholder) input.placeholder = field.placeholder;
                if (field.autocomplete) input.autocomplete = field.autocomplete;
                if (field.minLength) input.minLength = field.minLength;
                if (field.required) input.required = true;

                var help = element('span', 'tl-dialog-help', field.help || '');
                if (!field.help) help.hidden = true;

                wrapper.appendChild(input);
                wrapper.appendChild(help);
                body.appendChild(wrapper);
                inputs[field.name] = { input: input, help: help, field: field };
            });

            var actions = element('div', 'tl-dialog-actions');
            var cancel = element('button', 'button secondary', settings.cancelLabel);
            cancel.type = 'button';
            cancel.setAttribute('data-tl-cancel', '');

            var confirm = null;

            if (settings.confirmLabel !== null) {
                confirm = element(
                    'button',
                    settings.tone === 'danger' ? 'button danger' : 'button',
                    settings.confirmLabel
                );
                confirm.type = 'submit';
                confirm.setAttribute('data-tl-confirm', '');
            }

            actions.appendChild(cancel);
            if (confirm) {
                actions.appendChild(confirm);
            }
            body.appendChild(actions);
            dialog.appendChild(title);
            dialog.appendChild(body);
            backdrop.appendChild(dialog);

            function close(value) {
                window.removeEventListener('keydown', onKeydown, true);
                if (backdrop.parentNode) {
                    backdrop.parentNode.removeChild(backdrop);
                }
                current = null;
                if (previouslyFocused && previouslyFocused.focus) {
                    previouslyFocused.focus();
                }
                resolve(value);
            }

            function collect() {
                var values = {};
                var valid = true;

                settings.fields.forEach(function (field) {
                    var entry = inputs[field.name];
                    var value = entry.input.value;
                    var problem = '';

                    if (field.required && value.trim() === '') {
                        problem = 'This field is required.';
                    } else if (field.minLength && value.length < field.minLength) {
                        problem = 'Use at least ' + field.minLength + ' characters.';
                    } else if (field.match && inputs[field.match] && value !== inputs[field.match].input.value) {
                        problem = field.matchMessage || 'The values must match.';
                    }

                    entry.help.textContent = problem || field.help || '';
                    entry.help.hidden = problem === '' && !field.help;
                    entry.help.classList.toggle('is-error', problem !== '');
                    entry.input.classList.toggle('is-invalid', problem !== '');
                    if (problem) {
                        valid = false;
                        if (entry.input.reportValidity) {
                            entry.input.setCustomValidity(problem);
                            entry.input.reportValidity();
                            entry.input.setCustomValidity('');
                        }
                    }

                    values[field.name] = value;
                });

                return valid ? values : null;
            }

            function onKeydown(event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    // The page may listen for Escape itself (moderation drawers do);
                    // the open dialog owns the key while it is up.
                    event.stopPropagation();
                    close(null);
                    return;
                }
                if (event.key !== 'Tab') {
                    return;
                }

                var focusable = Array.prototype.slice.call(dialog.querySelectorAll(FOCUSABLE));
                if (!focusable.length) {
                    return;
                }
                var first = focusable[0];
                var last = focusable[focusable.length - 1];

                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }

            body.addEventListener('submit', function (event) {
                event.preventDefault();
                var values = collect();
                if (values) {
                    close(values);
                }
            });

            cancel.addEventListener('click', function () {
                close(null);
            });

            backdrop.addEventListener('mousedown', function (event) {
                if (event.target === backdrop) {
                    close(null);
                }
            });

            window.addEventListener('keydown', onKeydown, true);
            document.body.appendChild(backdrop);

            current = { close: close };

            var firstField = settings.fields.length ? inputs[settings.fields[0].name].input : null;
            var focusTarget = firstField
                || (settings.content && dialog.querySelector('.tl-dialog-content [data-tl-autofocus]'))
                || confirm
                || cancel;
            focusTarget.focus();
        });
    }

    function confirm(options) {
        return open(options).then(function (values) {
            return values !== null;
        });
    }

    function rememberConfirmed(element_) {
        element_.dataset.tlConfirmed = '1';
    }

    function applyValues(form, fields, values) {
        if (!fields.length) {
            return;
        }

        fields.forEach(function (field) {
            Array.prototype.slice
                .call(form.querySelectorAll('input[data-tl-collected="' + field.name + '"]'))
                .forEach(function (stale) {
                    stale.parentNode.removeChild(stale);
                });

            var hidden = element('input');
            hidden.type = 'hidden';
            hidden.name = field.name;
            hidden.value = values[field.name];
            hidden.setAttribute('data-tl-collected', field.name);
            form.appendChild(hidden);
        });
    }

    function resubmit(form) {
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }

        // The page's submit handler has already serialized the form by now, so
        // the plaintext copies are dropped from the DOM on the next tick — a
        // password should not sit in a hidden input after it was sent.
        window.setTimeout(function () {
            Array.prototype.slice
                .call(form.querySelectorAll('input[data-tl-collected]'))
                .forEach(function (input) {
                    if (input.parentNode) {
                        input.parentNode.removeChild(input);
                    }
                });
        }, 0);
    }

    // Only one handler ever sees the intercept: it runs in the capture phase on
    // the document, so the page's own (bubbling) handlers stay silent until the
    // dialog has been answered.
    document.addEventListener(
        'submit',
        function (event) {
            var form = event.target;
            if (!form || form.tagName !== 'FORM') {
                return;
            }

            if (form.dataset.tlConfirmed === '1') {
                delete form.dataset.tlConfirmed;
                return;
            }

            if (!form.hasAttribute('data-confirm') && !isPasswordRequest(form)) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            var options = optionsFor(form);

            open(options).then(function (values) {
                if (values === null) {
                    return;
                }
                applyValues(form, options.fields, values);
                rememberConfirmed(form);
                resubmit(form);
            });
        },
        true
    );

    document.addEventListener(
        'click',
        function (event) {
            var target = event.target && event.target.closest
                ? event.target.closest('a[data-confirm], button[data-confirm]')
                : null;

            if (!target || target.disabled || target.dataset.tlConfirmed === '1') {
                return;
            }

            // Submit buttons inside a form are covered by the submit listener,
            // which also collects the form's fields.
            if (target.tagName === 'BUTTON' && target.type === 'submit' && target.form) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            open(optionsFor(target)).then(function (values) {
                if (values === null) {
                    return;
                }

                if (target.tagName === 'A') {
                    if (target.target === '_blank') {
                        window.open(target.href, '_blank');
                    } else {
                        window.location.href = target.href;
                    }
                    return;
                }

                rememberConfirmed(target);
                target.click();
            });
        },
        true
    );

    window.TLDialog = {
        open: open,
        confirm: confirm,
        passwordFields: passwordFields
    };
})(window, document);
