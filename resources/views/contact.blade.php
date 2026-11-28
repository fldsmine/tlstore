@extends('frontend.layout')

@section('title', 'Contact support — '.$appName)
@section('description', 'Ask the '.$appName.' support team a question about tasks, rewards, payouts or your account. No account needed.')

@push('head')
    <style>
        /* ---------- contact ---------- */
        .contact-layout{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,.65fr);gap:clamp(20px,3vw,34px);align-items:start}
        .contact-form-card{padding:clamp(20px,3vw,30px);border-radius:var(--r-xl)}
        .contact-form-card h2{font-size:20px;letter-spacing:-.025em;margin:0 0 6px}
        .contact-form-card .sub{color:var(--muted);font-size:13.8px;margin-bottom:20px}
        .form-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
        .field{display:flex;flex-direction:column;gap:7px}
        .field.full{grid-column:1/-1}
        .field label{font-family:var(--display);font-size:12.5px;font-weight:800;letter-spacing:-.005em;color:var(--forest)}
        .field .hint{font-size:11.5px;color:var(--muted-2);font-weight:600;letter-spacing:0;text-transform:none}
        .field input,.field select,.field textarea{width:100%;padding:13px 15px;border:1px solid #dbe7e0;border-radius:13px;background:#fbfdfc;font:inherit;font-size:14.5px;color:var(--ink);transition:border-color .2s,box-shadow .2s,background .2s;appearance:none}
        .field select{background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%235d7168' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 14px center;padding-right:40px;cursor:pointer}
        .field textarea{min-height:168px;resize:vertical;line-height:1.6}
        .field input:hover,.field select:hover,.field textarea:hover{border-color:#c6dbcf}
        .field input:focus,.field select:focus,.field textarea:focus{outline:none;background:#fff;border-color:var(--emerald-2);box-shadow:0 0 0 4px rgba(22,185,129,.14)}
        .field [aria-invalid="true"]{border-color:#dc8a80;background:#fffafa}
        .field .error{font-size:11.5px;font-weight:700;color:#b23a2e}
        .form-foot{display:flex;flex-wrap:wrap;align-items:center;gap:14px;margin-top:20px;padding-top:18px;border-top:1px solid var(--line)}
        .form-foot .privacy-note{font-size:11.5px;color:var(--muted-2);max-width:320px;line-height:1.5}
        .form-foot .privacy-note a{color:var(--emerald);font-weight:700}
        .btn--submit{border:0;cursor:pointer;background:linear-gradient(140deg,var(--emerald-2),var(--emerald));color:#03241a;box-shadow:0 16px 32px -18px rgba(15,138,95,.8)}
        .btn--submit:hover{box-shadow:0 22px 40px -20px rgba(22,185,129,.85)}
        .btn--submit[disabled]{opacity:.65;cursor:progress}
        .banner{display:flex;gap:11px;align-items:flex-start;border-radius:14px;padding:14px 16px;margin-bottom:20px;font-size:13.5px;font-weight:600;line-height:1.55}
        .banner .mark{width:22px;height:22px;border-radius:50%;display:grid;place-items:center;flex:none;font-size:11px;font-weight:800}
        .banner.ok{background:#eafaf0;border:1px solid #bfe6cd;color:#14663f}
        .banner.ok .mark{background:#14663f;color:#eafaf0}
        .banner.bad{background:#fdf1ef;border:1px solid #f0c9c3;color:#8f211a}
        .banner.bad .mark{background:#8f211a;color:#fdf1ef}
        .banner ul{margin:8px 0 0;padding-left:18px;font-weight:500}
        .honeypot{position:absolute!important;left:-10000px!important;top:auto!important;width:1px;height:1px;overflow:hidden}
        .contact-aside{display:grid;gap:14px}
        .aside-card{padding:20px;border-radius:var(--r-lg);background:#fff;border:1px solid var(--line);box-shadow:0 14px 36px -32px rgba(7,31,23,.5)}
        .aside-card h3{font-size:14.5px;letter-spacing:-.02em;margin:0 0 8px;display:flex;align-items:center;gap:8px}
        .aside-card h3 svg{width:16px;height:16px;color:var(--emerald);flex:none}
        .aside-card p{font-size:13.2px;color:var(--muted);line-height:1.6}
        .aside-card a{color:var(--emerald);font-weight:700}
        .aside-list{list-style:none;margin:10px 0 0;padding:0;display:grid;gap:8px}
        .aside-list li{position:relative;padding-left:20px;font-size:12.8px;color:var(--muted);line-height:1.5}
        .aside-list li::before{content:"";position:absolute;left:3px;top:7px;width:9px;height:9px;border-radius:3px;background:#dcf0e4;box-shadow:inset 0 0 0 1.4px #9fd3b5}
        .aside-card--dark{background:linear-gradient(140deg,#0d3f2e,#0a2b20);border-color:transparent;color:#fff}
        .aside-card--dark h3{color:#fff}
        .aside-card--dark p{color:#aec9bc}
        .aside-card--dark .btn{margin-top:14px;width:100%}
        .response-pill{display:inline-flex;align-items:center;gap:7px;margin-top:12px;padding:6px 11px;border-radius:99px;background:#eaf7ef;color:#0b6b49;font-size:11.5px;font-weight:800}
        .response-pill i{width:6px;height:6px;border-radius:50%;background:var(--emerald-2);animation:pulseDot 2.6s ease-in-out infinite}
        @media (max-width:940px){
            .contact-layout{grid-template-columns:1fr}
            .contact-aside{grid-template-columns:1fr 1fr}
        }
        @media (max-width:620px){
            .form-grid{grid-template-columns:1fr}
            .contact-aside{grid-template-columns:1fr}
            .form-foot .btn{width:100%}
        }
    </style>
@endpush

@section('content')
<main id="main">
    <section class="page-hero">
        <div class="wrap">
            <nav class="crumbs" aria-label="Breadcrumb">
                <a href="{{ url('/') }}">Home</a>
                <span aria-hidden="true">/</span>
                <span style="color:#dcefe4;opacity:1">Contact support</span>
            </nav>
            <span class="eyebrow eyebrow--on-dark"><i></i>We reply by email</span>
            <h1>Contact support</h1>
            <p class="lede">Ask us anything — no account needed. Tell us what happened and we will pick it up from there. Most messages are answered within one business day.</p>
            <div class="meta">
                @if ($supportEmail)
                    <span>Email <b>{{ $supportEmail }}</b></span>
                @endif
                <span>Reply time <b>~1 business day</b></span>
                <span>No account <b>required</b></span>
            </div>
        </div>
    </section>

    <section class="page-shell page-shell--wash">
        <div class="wrap contact-layout">
            <div class="contact-form-card surface">
                @if (session('contact_status'))
                    <div class="banner ok" role="status">
                        <span class="mark" aria-hidden="true">&#10003;</span>
                        <span>{{ session('contact_status') }}</span>
                    </div>
                @endif

                @if ($errors->any())
                    <div class="banner bad" role="alert">
                        <span class="mark" aria-hidden="true">!</span>
                        <span>
                            Please check the highlighted fields.
                            <ul>
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </span>
                    </div>
                @endif

                <h2>Send us a message</h2>
                <p class="sub">Fields marked with an asterisk are required. If you have a ticket or payment reference, include it below.</p>

                <form method="POST" action="{{ route('contact.store') }}" novalidate>
                    @csrf
                    <div class="form-grid">
                        <div class="field">
                            <label for="name">Your name *</label>
                            <input id="name" name="name" type="text" value="{{ old('name') }}" maxlength="120" required autocomplete="name" placeholder="Ada Lovelace" @error('name') aria-invalid="true" @enderror>
                            @error('name')<span class="error">{{ $message }}</span>@enderror
                        </div>
                        <div class="field">
                            <label for="email">Email address *</label>
                            <input id="email" name="email" type="email" value="{{ old('email') }}" maxlength="191" required autocomplete="email" placeholder="you@example.com" @error('email') aria-invalid="true" @enderror>
                            @error('email')<span class="error">{{ $message }}</span>@enderror
                        </div>
                        <div class="field full">
                            <label for="subject">Subject *</label>
                            <input id="subject" name="subject" type="text" value="{{ old('subject') }}" maxlength="160" required placeholder="Short summary of the issue" @error('subject') aria-invalid="true" @enderror>
                            @error('subject')<span class="error">{{ $message }}</span>@enderror
                        </div>
                        <div class="field full">
                            <label for="category">What is it about? <span class="hint">(optional)</span></label>
                            <select id="category" name="category">
                                <option value="">Choose a topic</option>
                                @foreach ($categories as $category)
                                    <option value="{{ $category }}" @selected(old('category') === $category)>{{ str($category)->replace('_', ' ')->title() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field full">
                            <label for="message">Your message *</label>
                            <textarea id="message" name="message" maxlength="5000" required placeholder="What happened, what you expected, and anything you have already tried…" @error('message') aria-invalid="true" @enderror>{{ old('message') }}</textarea>
                            <span class="hint">Include the email address on your account, a ticket or payment reference, or a link to the task — it helps us answer faster.</span>
                            @error('message')<span class="error">{{ $message }}</span>@enderror
                        </div>
                    </div>

                    <div class="honeypot" aria-hidden="true">
                        <label for="website">Website</label>
                        <input id="website" name="website" type="text" tabindex="-1" autocomplete="off">
                    </div>

                    <div class="form-foot">
                        <button class="btn btn--submit" type="submit">Send message <svg aria-hidden="true"><use href="#i-arrow"/></svg></button>
                        <p class="privacy-note">We use your details only to answer this message. See our <a href="{{ route('legal.privacy') }}">privacy policy</a>.</p>
                    </div>
                </form>
            </div>

            <aside class="contact-aside">
                <div class="aside-card aside-card--dark">
                    <h3><svg aria-hidden="true"><use href="#i-wallet"/></svg> Already have an account?</h3>
                    <p>Open {{ $appName }} to see every ticket, reply and payment in one place — it is the fastest route for wallet and payout questions.</p>
                    <a class="btn btn--lime btn--sm" href="{{ $webAppUrl }}">Go to {{ $appName }} <svg aria-hidden="true"><use href="#i-arrow"/></svg></a>
                </div>

                <div class="aside-card">
                    <h3><svg aria-hidden="true"><use href="#i-bolt"/></svg> What to include</h3>
                    <ul class="aside-list">
                        <li>The email address on your account</li>
                        <li>Ticket, task or payment reference</li>
                        <li>What you expected and what happened</li>
                        <li>Screenshots described in words, if you have them</li>
                    </ul>
                    <span class="response-pill"><i></i> Usually answered in 1 business day</span>
                </div>

                <div class="aside-card">
                    <h3><svg aria-hidden="true"><use href="#i-shield"/></svg> Helpful links</h3>
                    <p>
                        <a href="{{ $webAppUrl }}/help">Help centre</a><br>
                        <a href="{{ route('legal.privacy') }}">Privacy policy</a><br>
                        <a href="{{ route('legal.terms') }}">Terms of service</a>
                    </p>
                    @if ($supportEmail)
                        <p style="margin-top:10px">Prefer email? Write to <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a>.</p>
                    @endif
                </div>
            </aside>
        </div>
    </section>
</main>
@endsection

@push('scripts')
    <script>
        // Prevent double submissions without hiding the button's label.
        (function () {
            var form = document.querySelector('.contact-form-card form');
            if (!form) { return; }
            form.addEventListener('submit', function () {
                var button = form.querySelector('button[type="submit"]');
                if (!button) { return; }
                button.disabled = true;
                button.textContent = 'Sending…';
            });
        })();
    </script>
@endpush
