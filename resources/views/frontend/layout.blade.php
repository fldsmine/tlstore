@php
    $appName = $appName ?? config('app.name', 'TLStore');
    $webAppUrl = $webAppUrl ?? rtrim((string) config('app.web_url'), '/');
    $defaultTitle = $appName.' — Review apps, share campaigns, get paid';
    $defaultDescription = $appName.' turns honest app reviews, sponsored social campaigns and referrals into simple, trackable tasks — with a wallet and ledger that show exactly where every reward comes from.';
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#071f17">
    <meta name="asset-version" content="{{ $assetVersion }}">
    <title>@yield('title', $defaultTitle)</title>
    <meta name="description" content="@yield('description', $defaultDescription)">
    <meta name="robots" content="@yield('robots', 'index,follow')">
    <link rel="canonical" href="@yield('canonical', url()->current())">
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:site_name" content="{{ $appName }}">
    <meta property="og:title" content="@yield('title', $defaultTitle)">
    <meta property="og:description" content="@yield('description', $defaultDescription)">
    <meta property="og:url" content="@yield('canonical', url()->current())">
    <meta property="og:image" content="@yield('og_image', asset('images/tlstore.jpg'))">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="icon" href="{{ versioned_asset('images/favicon.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
    @include('frontend.partials.base-styles')
    @stack('head')
</head>
<body class="site @yield('body_class')">
<script>document.documentElement.classList.add('js');</script>
<a class="skip" href="#main">Skip to content</a>
@include('frontend.partials.icon-sprite')
@include('frontend.partials.header', ['appName' => $appName, 'webAppUrl' => $webAppUrl])

@yield('content')

@include('frontend.partials.footer', ['appName' => $appName, 'webAppUrl' => $webAppUrl])
@include('frontend.partials.scripts')
@stack('scripts')
</body>
</html>
