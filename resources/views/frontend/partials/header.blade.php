@php
    $home = url('/');
    $appName = $appName ?? config('app.name', 'TLStore');
    $webAppUrl = $webAppUrl ?? rtrim((string) config('app.web_url'), '/');
@endphp
<header class="site-header" id="siteHeader">
    <div class="wrap hdr">
        <a class="" href="{{ url('/') }}" aria-label="{{ $appName }} home">
            <img src="{{ asset('images/logo.png') }}" alt="{{ $appName }}" width="150" height="34">
        </a>
        <nav class="nav-links" aria-label="Primary">
            <a href="{{ url('/') }}#features">Features</a>
            <a href="{{ url('/') }}#app-tour">The app</a>
            <a href="{{ url('/') }}#how">How it works</a>
            <a href="{{ url('/') }}#wallet">Rewards</a>
            <a href="{{ url('/') }}#faq">FAQ</a>
        </nav>
        <div class="hdr-actions">
            <a class="login" href="{{ $webAppUrl }}/login">Sign in</a>
            <a class="btn btn--lime btn--sm desktop-btn" href="{{ $webAppUrl }}/register">Get started <svg aria-hidden="true"><use href="#i-arrow"/></svg></a>
            <button class="menu-btn" type="button" id="menuBtn" aria-expanded="false" aria-controls="mobileMenu" aria-label="Toggle menu">
                <span></span><span></span><span></span>
            </button>
        </div>
    </div>
    <div class="mobile-menu" id="mobileMenu">
        <a href="{{ url('/') }}#features">Features</a>
        <a href="{{ url('/') }}#app-tour">The app</a>
        <a href="{{ url('/') }}#how">How it works</a>
        <a href="{{ url('/') }}#wallet">Rewards</a>
        <a href="{{ url('/') }}#download">Download</a>
        <a href="{{ url('/') }}#faq">FAQ</a>
        <a href="{{ $webAppUrl }}/login">Sign in</a>
        <a class="btn btn--lime" href="{{ $webAppUrl }}/register">Create free account</a>
    </div>
</header>
