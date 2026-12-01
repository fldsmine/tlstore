/**
 * TL Store admin — proof / attachment preview.
 *
 * Moderation queues used to open uploads with `target="_blank"`, and because the
 * streamed proof route answered `Content-Disposition: attachment` the browser
 * downloaded the image instead of showing it. Proofs are now served inline and
 * opened here, in the same dialog shell the rest of the backend uses, so the
 * admin can look at the screenshot without leaving the record they are deciding.
 *
 * Usage
 * -----
 * Declarative — put the attributes on anything clickable (link or button):
 *
 *   <button data-proof-url="/admin/ad-shares/12/proof"
 *           data-proof-download="/admin/ad-shares/12/proof?download=1"
 *           data-proof-label="Screenshot"
 *           data-proof-type="image">View proof</button>
 *
 * `data-proof-download` is optional: without it the dialog has no "Save image"
 * button. `data-proof-type="file"` (or an image that fails to load) shows a
 * message with the same save/open actions instead of a broken <img>.
 *
 * Programmatic:
 *
 *   TLProof.open({ url, downloadUrl, label, meta, type });
 *
 * Requires public/js/admin/dialogs.js (loaded by the admin layout) for the
 * dialog itself.
 */
(function (window, document) {
    'use strict';

    // 0 fits the image to the frame; the rest are relative widths that make the
    // frame scroll so the admin can inspect a small detail.
    var ZOOM_STEPS = [0, 100, 150, 200, 300];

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

    function link(label, href, newTab) {
        var node = element('a', 'button secondary small', label);
        node.href = href;
        if (newTab) {
            node.target = '_blank';
            node.rel = 'noopener';
        }
        return node;
    }

    function toolButton(label, title, onClick) {
        var node = element('button', 'button secondary small', label);
        node.type = 'button';
        node.title = title;
        node.setAttribute('aria-label', title);
        node.addEventListener('click', onClick);
        return node;
    }

    function open(options) {
        var settings = options || {};
        var url = String(settings.url || '');

        if (!url || !window.TLDialog) {
            return null;
        }

        var label = String(settings.label || 'Proof');
        var zoom = 0;

        var wrap = element('div', 'tl-proof');
        var toolbar = element('div', 'tl-proof-toolbar');
        var frame = element('div', 'tl-proof-frame');
        var image = element('img', 'tl-proof-img');
        var fallback = element('p', 'tl-proof-fallback', 'This file cannot be previewed here. Save it, or open it in a new tab.');
        var zoomLabel = element('span', 'tl-proof-zoom', 'Fit');

        var isImage = String(settings.type || 'image') === 'image';
        var broken = false;

        image.alt = label === '' ? 'Proof preview' : label + ' preview';
        image.decoding = 'async';
        fallback.hidden = true;

        if (isImage) {
            image.src = url;
        } else {
            image.hidden = true;
        }

        var zoomOut = toolButton('−', 'Zoom out', function () {
            setZoom(zoom - 1);
        });
        var zoomIn = toolButton('+', 'Zoom in', function () {
            setZoom(zoom + 1);
        });
        var fit = toolButton('Fit', 'Fit the image to the dialog', function () {
            setZoom(0);
        });

        function setZoom(next) {
            if (broken) {
                return;
            }

            zoom = Math.max(0, Math.min(ZOOM_STEPS.length - 1, next));

            if (ZOOM_STEPS[zoom] === 0) {
                image.style.width = 'auto';
                image.style.maxWidth = '100%';
                image.style.maxHeight = '68vh';
                zoomLabel.textContent = 'Fit';
            } else {
                image.style.width = ZOOM_STEPS[zoom] + '%';
                image.style.maxWidth = 'none';
                image.style.maxHeight = 'none';
                zoomLabel.textContent = ZOOM_STEPS[zoom] + '%';
            }

            zoomOut.disabled = zoom === 0;
            zoomIn.disabled = zoom === ZOOM_STEPS.length - 1;
            fit.disabled = zoom === 0;
        }

        function showFallback() {
            broken = true;
            image.hidden = true;
            fallback.hidden = false;
            zoomOut.disabled = true;
            zoomIn.disabled = true;
            fit.disabled = true;
        }

        image.addEventListener('error', showFallback);

        if (!isImage) {
            showFallback();
        }

        frame.appendChild(image);
        frame.appendChild(fallback);

        toolbar.appendChild(fit);
        toolbar.appendChild(zoomOut);
        toolbar.appendChild(zoomLabel);
        toolbar.appendChild(zoomIn);

        var actions = element('div', 'tl-proof-actions');
        actions.appendChild(link('Open in new tab ↗', url, true));

        if (settings.downloadUrl) {
            var save = link('Save image', String(settings.downloadUrl));
            save.setAttribute('download', '');
            save.setAttribute('data-proof-save', '');
            actions.appendChild(save);
        }

        toolbar.appendChild(actions);

        wrap.appendChild(toolbar);
        wrap.appendChild(frame);

        if (settings.meta) {
            wrap.appendChild(element('p', 'tl-proof-caption', String(settings.meta)));
        }

        setZoom(0);

        return window.TLDialog.open({
            title: label,
            message: settings.message || '',
            content: wrap,
            wide: true,
            confirmLabel: null,
            cancelLabel: 'Close'
        });
    }

    // One delegated handler covers every queue/page that marks a trigger.
    document.addEventListener('click', function (event) {
        var trigger = event.target && event.target.closest ? event.target.closest('[data-proof-url]') : null;

        if (!trigger || trigger.disabled) {
            return;
        }

        event.preventDefault();

        open({
            url: trigger.getAttribute('data-proof-url'),
            downloadUrl: trigger.getAttribute('data-proof-download') || '',
            label: trigger.getAttribute('data-proof-label') || 'Proof',
            meta: trigger.getAttribute('data-proof-meta') || '',
            type: trigger.getAttribute('data-proof-type') || 'image'
        });
    });

    window.TLProof = { open: open };
})(window, document);
