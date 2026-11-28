@extends('frontend.layout')

@php
    $isPrivacy = $document->slug === 'privacy';
    $label = $isPrivacy ? 'Privacy policy' : 'Terms of service';
    $siblingLabel = $isPrivacy ? 'Terms of service' : 'Privacy policy';
    $siblingRoute = $isPrivacy ? route('legal.terms') : route('legal.privacy');
    $updated = $document->last_updated?->format('j F Y');
@endphp

@section('title', $label.' — '.$appName)
@section('description', $description ?: ($label.' for '.$appName.'.'))

@push('head')
    <style>
        /* ---------- legal document ---------- */
        .legal-layout{display:grid;grid-template-columns:minmax(0,268px) minmax(0,1fr);gap:clamp(24px,3.4vw,52px);align-items:start}
        .legal-toc{position:sticky;top:104px;padding:20px;border-radius:var(--r-lg);background:#fff;border:1px solid var(--line);box-shadow:0 16px 40px -34px rgba(7,31,23,.5)}
        .toc-title{font-family:var(--display);font-size:11px;font-weight:800;letter-spacing:.14em;text-transform:uppercase;color:var(--muted-2);margin-bottom:12px}
        .legal-toc ol{list-style:none;margin:0;padding:0;display:grid;gap:2px;counter-reset:none}
        .legal-toc a{display:flex;gap:9px;padding:8px 9px;border-radius:10px;font-size:12.5px;font-weight:600;line-height:1.35;color:#4d6157;transition:background .2s,color .2s}
        .legal-toc a span{font-family:var(--display);font-size:10px;font-weight:800;color:#a9bcb1;padding-top:2px;min-width:16px}
        .legal-toc a:hover{background:var(--wash);color:var(--forest)}
        .legal-toc a[aria-current="true"]{background:#eaf7ef;color:var(--emerald);box-shadow:inset 3px 0 0 var(--emerald-2)}
        .legal-toc a[aria-current="true"] span{color:var(--emerald)}
        .toc-help{margin-top:16px;padding-top:16px;border-top:1px solid var(--line);font-size:12px;color:var(--muted)}
        .toc-help a{color:var(--emerald);font-weight:700;border-bottom:1px solid rgba(15,138,95,.3)}
        .legal-body{min-width:0}
        .legal-intro{position:relative;margin:0 0 clamp(22px,3vw,30px);padding:22px 24px 22px 26px;border-radius:var(--r-md);background:linear-gradient(140deg,#eefaf3,#e6f5ec);border:1px solid #cfe9db;font-size:16.5px;line-height:1.6;color:#22493a}
        .legal-intro::before{content:"";position:absolute;left:0;top:18px;bottom:18px;width:4px;border-radius:0 4px 4px 0;background:linear-gradient(180deg,var(--emerald-2),var(--emerald))}
        .legal-intro b{color:var(--forest)}
        .legal-section{padding:clamp(22px,3vw,30px) 0;border-bottom:1px solid var(--line);scroll-margin-top:104px}
        .legal-section:last-child{border-bottom:0}
        .legal-section h2{display:flex;gap:12px;align-items:baseline;font-size:clamp(19px,2.1vw,23px);letter-spacing:-.025em;color:var(--ink);margin:0 0 12px}
        .legal-num{flex:none;font-family:var(--display);font-size:11.5px;font-weight:800;letter-spacing:.06em;color:var(--emerald);background:#eaf7ef;border:1px solid #d6ecdf;border-radius:8px;padding:4px 7px;transform:translateY(-2px)}
        .legal-section p{margin:0 0 12px;color:#41564c;font-size:15.5px;line-height:1.72}
        .legal-section p:last-child{margin-bottom:0}
        .legal-section ul{margin:6px 0 0;padding:0;list-style:none;display:grid;gap:10px}
        .legal-section li{position:relative;padding-left:28px;color:#41564c;font-size:15.5px;line-height:1.65}
        .legal-section li::before{content:"";position:absolute;left:4px;top:9px;width:12px;height:12px;border-radius:4px;background:#dcf0e4;box-shadow:inset 0 0 0 1.5px #9fd3b5}
        .legal-section li::after{content:"";position:absolute;left:8px;top:12px;width:4px;height:6px;border-right:1.6px solid var(--emerald);border-bottom:1.6px solid var(--emerald);transform:rotate(38deg)}
        .legal-empty{padding:26px;border-radius:var(--r-md);background:var(--wash);border:1px dashed #cfe0d6;color:var(--muted);font-size:15px}
        .legal-meta-row{display:flex;flex-wrap:wrap;align-items:center;gap:10px;justify-content:space-between;margin-top:clamp(24px,3vw,34px);padding-top:20px;border-top:1px solid var(--line)}
        .legal-meta-row .note{font-size:12.5px;color:var(--muted-2)}
        .legal-actions{display:flex;flex-wrap:wrap;gap:8px}
        .legal-actions .btn{box-shadow:none}
        .legal-help{padding:0 0 clamp(56px,7vw,96px)}
        .legal-help-card{position:relative;overflow:hidden;display:grid;grid-template-columns:minmax(0,1fr) auto;gap:22px;align-items:center;padding:clamp(24px,3.4vw,34px);border-radius:var(--r-xl);background:linear-gradient(140deg,#0d3f2e,#0a2b20 72%);color:#fff;box-shadow:var(--shadow-md)}
        .legal-help-card::after{content:"";position:absolute;right:-70px;bottom:-120px;width:320px;height:320px;border-radius:50%;background:radial-gradient(circle,rgba(201,242,106,.22),transparent 66%)}
        .legal-help-card h2{font-size:clamp(20px,2.4vw,26px);color:#fff;margin:0 0 8px}
        .legal-help-card p{color:#b4cec1;font-size:14.5px;max-width:560px}
        .legal-help-card a{position:relative;z-index:1}
        @media (max-width:940px){
            .legal-layout{grid-template-columns:1fr}
            .legal-toc{position:static}
            .legal-toc ol{grid-template-columns:1fr 1fr;display:grid}
            .legal-help-card{grid-template-columns:1fr}
        }
        @media (max-width:620px){
            .legal-toc ol{grid-template-columns:1fr}
            .legal-section h2{flex-direction:column;gap:6px}
            .legal-num{transform:none}
            .legal-intro{padding:18px 18px 18px 20px}
        }
        @media print{
            .site-header,.site-footer,.legal-toc,.legal-help,.legal-actions,.legal-meta-row{display:none!important}
            .page-hero{background:#fff!important;color:#000!important;padding:0 0 16px!important}
            .page-hero h1,.page-hero .lede,.page-hero .meta > *{color:#000!important}
            .page-hero::before{display:none}
            .page-shell{padding:0!important}
            .legal-layout{display:block}
            .legal-section{break-inside:avoid;border-bottom:1px solid #ccc}
            .legal-intro{background:#f6f6f6;border-color:#ddd}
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
                <span style="color:#dcefe4;opacity:1">{{ $label }}</span>
            </nav>
            <span class="eyebrow eyebrow--on-dark"><i></i>{{ $document->eyebrow ?: 'Legal' }}</span>
            <h1>{{ $document->title }}</h1>
            @if ($document->subtitle)
                <p class="lede">{{ $document->subtitle }}</p>
            @endif
            <div class="meta">
                <span>Version <b>{{ $document->version }}</b></span>
                @if ($updated)
                    <span>Last updated <b>{{ $updated }}</b></span>
                @endif
                <span>{{ $sections->count() }} {{ Str::plural('section', $sections->count()) }}</span>
            </div>
        </div>
    </section>

    <section class="page-shell">
        <div class="wrap legal-layout">
            <aside class="legal-toc" aria-label="On this page">
                <p class="toc-title">On this page</p>
                @if ($sections->isNotEmpty())
                    <ol>
                        @foreach ($sections as $section)
                            <li>
                                <a href="#{{ $section['id'] }}" data-toc-link>
                                    <span aria-hidden="true">{{ $section['number'] }}</span>
                                    {{ $section['heading'] ?: 'Section '.$section['number'] }}
                                </a>
                            </li>
                        @endforeach
                    </ol>
                @else
                    <p style="font-size:12.5px;color:var(--muted)">Sections are being finalised.</p>
                @endif
                <p class="toc-help">Questions about this document? <a href="{{ route('contact.show') }}">Contact support</a>.</p>
            </aside>

            <article class="legal-body">
                @if ($document->hero_text)
                    <p class="legal-intro">{{ $document->hero_text }}</p>
                @endif

                @forelse ($sections as $section)
                    <section class="legal-section" id="{{ $section['id'] }}">
                        <h2><span class="legal-num" aria-hidden="true">{{ $section['number'] }}</span>{{ $section['heading'] ?: 'Section '.$section['number'] }}</h2>
                        @if ($section['body'])
                            <p>{{ $section['body'] }}</p>
                        @endif
                        @if ($section['items'] !== [])
                            <ul>
                                @foreach ($section['items'] as $item)
                                    <li>{{ $item }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                @empty
                    <p class="legal-empty">This document is published without sections yet. Please check back shortly or <a href="{{ route('contact.show') }}" style="color:var(--emerald);font-weight:700">contact support</a> for a copy.</p>
                @endforelse

                <div class="legal-meta-row">
                    <p class="note">
                        {{ $label }} · version {{ $document->version }}@if ($updated) · last updated {{ $updated }}@endif
                    </p>
                    <div class="legal-actions">
                        <a class="btn btn--outline btn--sm" href="{{ $siblingRoute }}">{{ $siblingLabel }}</a>
                        <button class="btn btn--outline btn--sm" type="button" onclick="window.print()">
                            <svg aria-hidden="true"><use href="#i-download"/></svg> Print
                        </button>
                    </div>
                </div>
            </article>
        </div>
    </section>

    <section class="legal-help">
        <div class="wrap">
            <div class="legal-help-card">
                <div>
                    <h2>Still have a question about this {{ $isPrivacy ? 'policy' : 'agreement' }}?</h2>
                    <p>Our support team answers questions from inside the app, and by email if you are not signed in yet. We usually reply within one business day.</p>
                </div>
                <a class="btn btn--lime" href="{{ route('contact.show') }}">Contact support <svg aria-hidden="true"><use href="#i-arrow"/></svg></a>
            </div>
        </div>
    </section>
</main>
@endsection
