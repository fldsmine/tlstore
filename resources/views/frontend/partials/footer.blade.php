@php
    $appName = $appName ?? config('app.name', 'TLStore');
    $webAppUrl = $webAppUrl ?? rtrim((string) config('app.web_url'), '/');
@endphp
<footer class="site-footer">
    <div class="wrap">
        <div class="footer-grid">
            <div class="footer-brand">
                <img src="{{ asset('images/logo-long.png') }}" alt="{{ $appName }}" width="150" height="34">
                <p>The rewards platform for honest app reviews, sponsored campaigns and referrals — with a wallet you can audit line by line.</p>
            </div>
            <div class="footer-col">
                <h4>Platform</h4>
                <a href="{{ url('/') }}#features">Features</a>
                <a href="{{ url('/') }}#app-tour">App tour</a>
                <a href="{{ url('/') }}#wallet">Rewards</a>
                <a href="{{ url('/') }}#download">Download</a>
            </div>
            <div class="footer-col">
                <h4>Account</h4>
                <a href="{{ $webAppUrl }}/register">Create account</a>
                <a href="{{ $webAppUrl }}/login">Sign in</a>
                <a href="{{ $webAppUrl }}/help">Help centre</a>
                <a href="{{ url('/contact') }}">Contact us</a>
            </div>
            <div class="footer-col">
                <h4>Legal</h4>
                <a href="{{ route('legal.privacy') }}">Privacy policy</a>
                <a href="{{ route('legal.terms') }}">Terms of service</a>
                <a href="{{ $webAppUrl }}/help">Support</a>
            </div>
        </div>
        <div class="footer-bottom">
            <span>&copy; {{ date('Y') }} {{ $appName }}. All rights reserved.</span>
            <div class="footer-social">
                <a href="{{ $webAppUrl }}/help" aria-label="{{ $appName }} on X"><svg aria-hidden="true"><use href="#i-x"/></svg></a>
                <a href="{{ $webAppUrl }}/help" aria-label="{{ $appName }} on Instagram"><svg aria-hidden="true"><use href="#i-instagram"/></svg></a>
                <a href="{{ $webAppUrl }}/help" aria-label="{{ $appName }} on LinkedIn"><svg aria-hidden="true"><use href="#i-linkedin"/></svg></a>
            </div>
        </div>
    </div>
</footer>
