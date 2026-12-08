<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Returning to TL Store…</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; background: #f4f7f4; color: #24332b; font: 16px system-ui, sans-serif; }
        main { width: min(100%, 390px); padding: 32px 24px; text-align: center; background: #fff; border-radius: 22px; box-shadow: 0 12px 42px #17241c18; }
        h1 { margin: 0 0 9px; font-size: 22px; }
        p { margin: 0 0 22px; color: #6c7870; line-height: 1.5; }
        .button { display: block; padding: 13px 18px; border-radius: 12px; font-weight: 700; text-decoration: none; }
        .primary { background: #145A3D; color: #fff; }
        .secondary { margin-top: 10px; border: 1px solid #d7e2da; color: #145A3D; }
        .note { margin: 18px 0 0; font-size: 12px; color: #8a968f; }
    </style>
</head>
<body>
<main>
    <h1>Payment received</h1>
    <p>We are opening TL Store so you can check your top-up. Nothing else is needed.</p>

    <a class="button primary" href="{{ $appLink }}" id="app-link">Open the app</a>
    <a class="button secondary" href="{{ $webLink }}" id="web-link">Continue in the browser</a>

    <p class="note">If nothing happens, the browser version keeps your checkout on this device.</p>
</main>
<script>
    (function () {
        var appLink = @json($appLink);
        var webLink = @json($webLink);

        // A phone answers the app scheme and the app takes over; a desktop
        // browser ignores it, so the page continues in the web app instead.
        window.location.href = appLink;

        window.setTimeout(function () {
            if (document.hidden) return; // the app took over
            window.location.replace(webLink);
        }, 1400);
    })();
</script>
</body>
</html>
