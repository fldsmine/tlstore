/**
 * TL Store admin — generic module form helpers.
 *
 * The only thing here today is the repeatable **section editor** used by
 * Privacy & terms (`/admin/modules/legal-documents/{id}/edit`). That module's
 * `sections` column — the list of `{heading, body, items}` blocks the public
 * `/privacy` and `/terms` pages render — used to be a raw JSON textarea. The
 * form now renders one row per section and this script makes the rows behave
 * like a list: add, remove, move up / down, with the numbering and the
 * `sections[i][...]` input names kept in step.
 *
 * Usage (rendered by resources/views/admin/modules/partials/sections.blade.php):
 *
 *   <div data-sections-editor data-field-name="sections">
 *       <div data-sections-list>
 *           <article data-section-row>
 *               ... <input data-section-input="heading">
 *                   <textarea data-section-input="body">
 *                   <textarea data-section-input="items">
 *           </article>
 *       </div>
 *       <p data-sections-empty>…</p>
 *       <button data-sections-add>+ Add section</button>
 *       <span data-sections-count>2 sections</span>
 *       <template data-sections-template>…a row with __INDEX__ in the names…</template>
 *   </div>
 *
 * Degrades gracefully: without this file the rendered rows are still editable
 * and saveable (the server accepts sparse indexes), only add / remove / move
 * need the script. The server drops blank rows and rejects over-long fields, so
 * nothing here is load-bearing for correctness — it is the friendly part.
 */
(function (window, document) {
    'use strict';

    var PLACEHOLDER = '__INDEX__';

    function rowsIn(list) {
        return Array.prototype.slice.call(list.querySelectorAll('[data-section-row]'));
    }

    function inputsIn(row) {
        return Array.prototype.slice.call(row.querySelectorAll('[data-section-input]'));
    }

    function fieldName(editor) {
        return editor.getAttribute('data-field-name') || 'sections';
    }

    /**
     * Renumber the rows and rewrite every input name to match the new order, so
     * `sections[0]`, `sections[1]`, … is what reaches the server whatever the
     * admin did to the list.
     */
    function reindex(editor) {
        var base = fieldName(editor);
        var list = editor.querySelector('[data-sections-list]');
        if (!list) {
            return;
        }

        var rows = rowsIn(list);

        rows.forEach(function (row, index) {
            inputsIn(row).forEach(function (input) {
                input.name = base + '[' + index + '][' + input.getAttribute('data-section-input') + ']';
            });

            var title = row.querySelector('[data-section-title]');
            if (title) {
                title.textContent = 'Section ' + (index + 1);
            }

            var up = row.querySelector('[data-section-move="up"]');
            var down = row.querySelector('[data-section-move="down"]');
            if (up) {
                up.disabled = index === 0;
            }
            if (down) {
                down.disabled = index === rows.length - 1;
            }
        });

        var count = editor.querySelector('[data-sections-count]');
        if (count) {
            count.textContent = rows.length + (rows.length === 1 ? ' section' : ' sections');
        }

        var empty = editor.querySelector('[data-sections-empty]');
        if (empty) {
            empty.hidden = rows.length > 0;
        }
    }

    function addRow(editor) {
        var list = editor.querySelector('[data-sections-list]');
        var template = editor.querySelector('template[data-sections-template]');
        if (!list || !template) {
            return;
        }

        var index = rowsIn(list).length;
        var wrapper = document.createElement('div');
        wrapper.innerHTML = template.innerHTML.split(PLACEHOLDER).join(String(index));

        var row = wrapper.querySelector('[data-section-row]');
        if (!row) {
            return;
        }

        list.appendChild(row);
        reindex(editor);

        var heading = row.querySelector('[data-section-input="heading"]');
        if (heading) {
            heading.focus();
        }
        if (row.scrollIntoView) {
            row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }
    }

    function rowIsBlank(row) {
        return inputsIn(row).every(function (input) {
            if (input.getAttribute('data-section-input') === 'extra') {
                return true;
            }

            return String(input.value || '').trim() === '';
        });
    }

    function dropRow(editor, row) {
        if (row.parentNode) {
            row.parentNode.removeChild(row);
        }
        reindex(editor);

        var add = editor.querySelector('[data-sections-add]');
        if (add) {
            add.focus();
        }
    }

    function removeRow(editor, row) {
        // Unsaved form data: an empty row goes without a question, anything the
        // admin typed is confirmed first so a stray click cannot lose a section.
        if (rowIsBlank(row) || !window.TLDialog) {
            dropRow(editor, row);

            return;
        }

        window.TLDialog.confirm({
            title: 'Remove section',
            message: 'Remove this section? Its heading and text are deleted when you save the document.',
            confirmLabel: 'Remove section',
            tone: 'danger'
        }).then(function (confirmed) {
            if (confirmed) {
                dropRow(editor, row);
            }
        });
    }

    function moveRow(editor, row, direction) {
        var list = editor.querySelector('[data-sections-list]');
        if (!list) {
            return;
        }

        if (direction === 'up') {
            var previous = row.previousElementSibling;
            if (previous && previous.hasAttribute('data-section-row')) {
                list.insertBefore(row, previous);
            }
        } else {
            var next = row.nextElementSibling;
            if (next && next.hasAttribute('data-section-row')) {
                list.insertBefore(next, row);
            }
        }

        reindex(editor);

        var button = row.querySelector('[data-section-move="' + (direction === 'up' ? 'up' : 'down') + '"]');
        if (button) {
            if (!button.disabled) {
                button.focus();
            } else {
                var other = row.querySelector('[data-section-move]');
                if (other) {
                    other.focus();
                }
            }
        }
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || typeof target.closest !== 'function') {
            return;
        }

        var editor = target.closest('[data-sections-editor]');
        if (!editor) {
            return;
        }

        if (target.closest('[data-sections-add]')) {
            event.preventDefault();
            addRow(editor);

            return;
        }

        var row = target.closest('[data-section-row]');
        if (!row) {
            return;
        }

        if (target.closest('[data-section-remove]')) {
            event.preventDefault();
            removeRow(editor, row);

            return;
        }

        var move = target.closest('[data-section-move]');
        if (move) {
            event.preventDefault();
            moveRow(editor, row, move.getAttribute('data-section-move'));
        }
    });

    function boot() {
        Array.prototype.slice.call(document.querySelectorAll('[data-sections-editor]')).forEach(reindex);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})(window, document);
