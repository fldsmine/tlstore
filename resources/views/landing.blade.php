<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#071f17">
    <title>{{ $appName }} — Review apps, share campaigns, get paid</title>
    <meta name="description" content="TLStore turns honest app reviews, sponsored social campaigns and referrals into simple, trackable tasks — with a wallet and ledger that show exactly where every reward comes from.">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $appName }}">
    <meta property="og:title" content="{{ $appName }} — Review apps, share campaigns, get paid">
    <meta property="og:description" content="Discover apps, complete simple tasks and track every reward in one clear wallet. Available on Android, iOS and the web.">
    <meta property="og:url" content="{{ url('/') }}">
    <meta property="og:image" content="{{ asset('images/logo-long.png') }}">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="icon" href="{{ asset('images/logo.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
    <style>
        :root{
            --ink:#071f17;--ink-2:#0b2a1f;--forest:#0b3b2c;--emerald:#0f8a5f;--emerald-2:#16b981;
            --lime:#c9f26a;--lime-soft:#e6f9b8;--mint:#eaf7f0;--paper:#fbfdfb;--wash:#f3f8f4;
            --line:#e1ebe4;--muted:#5d7168;--muted-2:#82958b;--white:#fff;
            --shadow-sm:0 6px 20px -10px rgba(7,31,23,.35);
            --shadow-md:0 24px 60px -28px rgba(7,31,23,.45);
            --shadow-lg:0 50px 110px -45px rgba(4,20,14,.65);
            --r-sm:12px;--r-md:18px;--r-lg:26px;--r-xl:34px;
            --font:"DM Sans",system-ui,-apple-system,"Segoe UI",sans-serif;
            --display:"Manrope","DM Sans",system-ui,sans-serif;
            --ease:cubic-bezier(.22,1,.36,1);
        }
        *,*::before,*::after{box-sizing:border-box}
        html{scroll-behavior:smooth;-webkit-text-size-adjust:100%}
        body{margin:0;background:var(--paper);color:var(--ink);font-family:var(--font);font-size:16px;line-height:1.6;overflow-x:hidden}
        h1,h2,h3,h4{font-family:var(--display);line-height:1.08;letter-spacing:-.035em;margin:0}
        p{margin:0}
        a{color:inherit;text-decoration:none}
        img{max-width:100%;height:auto;display:block}
        button{font:inherit;color:inherit}
        ::selection{background:var(--lime);color:var(--ink)}
        :focus-visible{outline:3px solid var(--emerald-2);outline-offset:3px;border-radius:6px}
        .skip{position:absolute;left:-9999px;top:0;z-index:100;background:var(--lime);color:var(--ink);padding:12px 18px;border-radius:0 0 12px 0;font-weight:700}
        .skip:focus{left:0}
        .wrap{width:min(1180px,calc(100% - 40px));margin-inline:auto}
        .section{padding:clamp(64px,8vw,112px) 0;position:relative}
        .eyebrow{display:inline-flex;align-items:center;gap:9px;padding:7px 14px 7px 10px;border-radius:99px;border:1px solid rgba(15,138,95,.22);background:rgba(15,138,95,.07);color:#0b6b49;font-size:11.5px;font-weight:700;letter-spacing:.12em;text-transform:uppercase}
        .eyebrow i{width:7px;height:7px;border-radius:50%;background:var(--emerald-2);box-shadow:0 0 0 4px rgba(22,185,129,.16);animation:pulseDot 2.6s ease-in-out infinite}
        .eyebrow--on-dark{border-color:rgba(201,242,106,.28);background:rgba(201,242,106,.1);color:var(--lime-soft)}
        .section-head{max-width:680px;margin:0 auto clamp(38px,5vw,58px);text-align:center}
        .section-head h2{font-size:clamp(30px,4.2vw,48px);margin:18px 0 14px;color:var(--ink)}
        .section-head p{color:var(--muted);font-size:17px}
        .on-dark h2,.on-dark .section-head h2{color:#fff}
        .on-dark .section-head p{color:#a9c4b7}

        /* ---------- buttons ---------- */
        .btn{display:inline-flex;align-items:center;justify-content:center;gap:10px;padding:15px 24px;border-radius:14px;border:1px solid transparent;font-family:var(--display);font-weight:800;font-size:14.5px;letter-spacing:-.01em;cursor:pointer;transition:transform .25s var(--ease),box-shadow .25s var(--ease),background .2s,color .2s,border-color .2s;white-space:nowrap}
        .btn svg{width:17px;height:17px;flex:none;transition:transform .25s var(--ease)}
        .btn:hover{transform:translateY(-2px)}
        .btn:hover svg{transform:translateX(3px)}
        .btn--primary{background:linear-gradient(140deg,var(--emerald-2),var(--emerald));color:#04231a;box-shadow:0 16px 34px -16px rgba(15,138,95,.85)}
        .btn--primary:hover{box-shadow:0 22px 44px -18px rgba(22,185,129,.9)}
        .btn--lime{background:var(--lime);color:#0b2a1f;box-shadow:0 16px 34px -18px rgba(201,242,106,.85)}
        .btn--lime:hover{background:var(--lime-soft)}
        .btn--ghost{background:rgba(255,255,255,.06);border-color:rgba(255,255,255,.22);color:#eafff4}
        .btn--ghost:hover{background:rgba(255,255,255,.12);border-color:rgba(255,255,255,.36)}
        .btn--outline{background:#fff;border-color:#cfdfd5;color:var(--forest);box-shadow:var(--shadow-sm)}
        .btn--outline:hover{border-color:var(--emerald);color:var(--emerald)}
        .btn--sm{padding:11px 17px;font-size:13.5px;border-radius:11px}
        .link-arrow{display:inline-flex;align-items:center;gap:7px;font-weight:700;color:var(--emerald);font-size:14px}
        .link-arrow span{transition:transform .25s var(--ease)}
        .link-arrow:hover span{transform:translateX(4px)}

        /* ---------- header ---------- */
        .site-header{position:fixed;inset:0 0 auto;z-index:60;transition:background .3s,box-shadow .3s,backdrop-filter .3s}
        .site-header.is-stuck{background:rgba(7,31,23,.82);backdrop-filter:blur(18px);box-shadow:0 1px 0 rgba(255,255,255,.08),0 18px 40px -30px rgba(0,0,0,.8)}
        .hdr{display:flex;align-items:center;justify-content:space-between;gap:22px;height:76px}
        .brand{display:flex;align-items:center;gap:11px;color:#fff;font-family:var(--display);font-weight:800;font-size:17px;letter-spacing:-.02em}
        .brand img{width:150px;filter:brightness(0) invert(1)}
        .nav-links{display:flex;align-items:center;gap:30px}
        .nav-links a{color:#c3d8cd;font-size:14px;font-weight:600;transition:color .2s}
        .nav-links a:hover{color:#fff}
        .hdr-actions{display:flex;align-items:center;gap:10px}
        .hdr-actions .login{color:#e7f4ec;font-size:14px;font-weight:700;padding:10px 8px}
        .menu-btn{display:none;width:42px;height:42px;border-radius:12px;border:1px solid rgba(255,255,255,.22);background:rgba(255,255,255,.06);color:#fff;cursor:pointer}
        .menu-btn span{display:block;width:17px;height:2px;background:currentColor;margin:3px auto;border-radius:2px;transition:.25s}
        .mobile-menu{display:none}

        /* ---------- hero ---------- */
        .hero{position:relative;padding:clamp(120px,15vw,168px) 0 clamp(70px,9vw,110px);background:
            radial-gradient(1000px 620px at 78% 8%,rgba(22,185,129,.24),transparent 62%),
            radial-gradient(760px 520px at 8% 92%,rgba(201,242,106,.14),transparent 60%),
            linear-gradient(165deg,#071f17 0%,#08301f 52%,#061a13 100%);
            color:#fff;overflow:hidden;isolation:isolate}
        .hero::before{content:"";position:absolute;inset:0;background-image:linear-gradient(rgba(255,255,255,.045) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.045) 1px,transparent 1px);background-size:64px 64px;-webkit-mask-image:radial-gradient(ellipse 75% 60% at 50% 40%,#000 30%,transparent 78%);mask-image:radial-gradient(ellipse 75% 60% at 50% 40%,#000 30%,transparent 78%);opacity:.55;z-index:-1}
        .hero-grid{display:grid;grid-template-columns:minmax(0,1.02fr) minmax(0,.98fr);gap:clamp(30px,4vw,60px);align-items:center}
        .hero-title{font-size:clamp(38px,5.4vw,68px);margin:24px 0 20px;color:#fff}
        .hero-title em{font-style:normal;display:inline-block;background:linear-gradient(100deg,var(--lime) 10%,#8df0c2 90%);-webkit-background-clip:text;background-clip:text;color:transparent}
        .hero-sub{font-size:clamp(15.5px,1.5vw,18.5px);color:#b6cdc2;max-width:560px}
        .hero-cta{display:flex;flex-wrap:wrap;gap:12px;margin:30px 0 0}
        .hero-proof{display:flex;flex-wrap:wrap;gap:10px 20px;margin-top:26px;padding-top:22px;border-top:1px solid rgba(255,255,255,.12)}
        .hero-proof span{display:inline-flex;align-items:center;gap:8px;color:#a9c4b7;font-size:12.5px;font-weight:600}
        .hero-proof svg{width:15px;height:15px;color:var(--lime)}
        .stores{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-top:26px}
        .store-badge{display:inline-flex;align-items:center;justify-content:center;height:52px;padding:7px 12px;border-radius:11px;background:#fff;border:1px solid rgba(255,255,255,.24);transition:transform .25s var(--ease),box-shadow .25s;box-shadow:0 10px 24px -16px rgba(0,0,0,.9)}
        .store-badge img{max-height:34px;width:auto}
        .store-badge:hover{transform:translateY(-2px)}
        .store-badge.is-soon{position:relative;opacity:.6;cursor:not-allowed;filter:grayscale(.2)}
        .store-badge.is-soon img{opacity:.7}
        .soon-tag{position:absolute;top:-9px;right:-7px;font-style:normal;font-size:9px;font-weight:800;letter-spacing:.1em;text-transform:uppercase;background:var(--lime);color:#0b2a1f;padding:3px 8px;border-radius:99px;box-shadow:0 8px 16px -8px rgba(0,0,0,.65);pointer-events:none}
        .store-note{flex-basis:100%;font-size:12px;color:#93ada1;margin-top:2px}
        .store-note a{color:var(--lime);font-weight:700;border-bottom:1px solid rgba(201,242,106,.35)}

        /* ---------- hero art ---------- */
        .hero-art{position:relative;min-height:600px;display:grid;place-items:center}
        .aurora{position:absolute;inset:-10% -6%;z-index:-1;filter:blur(6px)}
        .aurora i{position:absolute;display:block;border-radius:50%;opacity:.55}
        .aurora i:nth-child(1){width:330px;height:330px;left:2%;top:6%;background:radial-gradient(circle,rgba(22,185,129,.55),transparent 66%);animation:floaty 13s ease-in-out infinite}
        .aurora i:nth-child(2){width:280px;height:280px;right:-4%;top:34%;background:radial-gradient(circle,rgba(201,242,106,.4),transparent 66%);animation:floaty 17s ease-in-out infinite reverse}
        .aurora i:nth-child(3){width:250px;height:250px;left:24%;bottom:-6%;background:radial-gradient(circle,rgba(64,196,255,.22),transparent 68%);animation:floaty 15s ease-in-out infinite}
        .orbit{position:absolute;left:50%;top:50%;margin:-280px 0 0 -280px;width:560px;height:560px;border-radius:50%;border:1px dashed rgba(201,242,106,.18);animation:spin 46s linear infinite;pointer-events:none}
        .orbit::after{content:"";position:absolute;top:-5px;left:50%;width:10px;height:10px;border-radius:50%;background:var(--lime);box-shadow:0 0 18px 4px rgba(201,242,106,.55)}
        .orbit--inner{width:410px;height:410px;margin:-205px 0 0 -205px;border-color:rgba(255,255,255,.1);animation-duration:34s;animation-direction:reverse}

        /* device */
        .device{position:relative;width:288px;flex:none;border-radius:46px;padding:11px;background:linear-gradient(155deg,#1d4433,#0a2119 55%,#132f24);box-shadow:var(--shadow-lg),inset 0 0 0 1px rgba(255,255,255,.1);transform-style:preserve-3d}
        .device::after{content:"";position:absolute;inset:5px;border-radius:42px;border:1px solid rgba(255,255,255,.07);pointer-events:none}
        .device--front{transform:rotate(-3.5deg);animation:bob 8s ease-in-out infinite;z-index:2}
        .device--back{position:absolute;right:-16px;top:44px;width:246px;transform:rotate(6deg) scale(.94);opacity:.9;filter:saturate(.85) brightness(.92);animation:bob 10s ease-in-out infinite reverse;z-index:1}
        .screen{position:relative;border-radius:37px;overflow:hidden;background:#f7fbf8;color:#0d2a1f;height:100%}
        .statusbar{display:flex;align-items:center;justify-content:space-between;padding:11px 20px 5px;font-size:9.5px;font-weight:800;color:#28503f;letter-spacing:.02em}
        .statusbar .dots{display:flex;align-items:center;gap:3px}
        .statusbar .dots i{width:3px;height:6px;border-radius:2px;background:#3d6853;opacity:.55}
        .statusbar .dots i:nth-child(3){height:8px;opacity:.8}
        .statusbar .dots i:nth-child(4){height:10px;opacity:1}
        .statusbar .battery{width:16px;height:8px;border:1px solid #3d6853;border-radius:2px;position:relative;opacity:.75}
        .statusbar .battery::after{content:"";position:absolute;inset:1px;width:9px;background:#3d6853;border-radius:1px}
        .app{padding:0 15px 12px}
        .app-head{display:flex;align-items:center;justify-content:space-between;padding:7px 0 12px}
        .app-head b{display:block;font-family:var(--display);font-size:12.5px;letter-spacing:-.02em}
        .app-head small{display:block;font-size:8.5px;color:#7e9188;font-weight:600}
        .avatar{width:27px;height:27px;border-radius:50%;display:grid;place-items:center;font-family:var(--display);font-weight:800;font-size:9.5px;color:#0d2a1f;background:linear-gradient(145deg,var(--lime),#96d84f);flex:none}
        .avatar--lg{width:34px;height:34px;font-size:11px}
        .balance{position:relative;overflow:hidden;border-radius:17px;padding:13px 14px;background:linear-gradient(135deg,#128a60,#0a3628);color:#fff;box-shadow:0 16px 30px -20px rgba(10,54,40,.9)}
        .balance::after{content:"";position:absolute;top:-45%;right:-25%;width:160px;height:160px;border-radius:50%;background:radial-gradient(circle,rgba(201,242,106,.4),transparent 68%);animation:pulse 7s ease-in-out infinite}
        .balance small{display:block;font-size:8px;letter-spacing:.14em;text-transform:uppercase;opacity:.78;font-weight:700}
        .balance strong{display:block;font-family:var(--display);font-size:21px;letter-spacing:-.03em;margin:3px 0 1px}
        .balance em{font-style:normal;font-size:9px;color:var(--lime);font-weight:700}
        .balance .spark{position:absolute;right:12px;bottom:12px;width:54px;height:22px;opacity:.85}
        .balance .spark path{stroke:var(--lime);stroke-width:2;fill:none;stroke-linecap:round;stroke-linejoin:round;stroke-dasharray:120;stroke-dashoffset:120;animation:draw 2.4s .4s var(--ease) forwards}
        .pills{display:flex;gap:5px;margin:11px 0 9px}
        .pill{font-size:8.5px;font-weight:700;padding:5px 9px;border-radius:99px;background:#e8f2ec;color:#2f6350;white-space:nowrap}
        .pill.on{background:#0d3527;color:var(--lime)}
        .task{display:flex;align-items:center;gap:8px;padding:8px 9px;border:1px solid #e5efe8;border-radius:13px;background:#fff;margin-bottom:6px;box-shadow:0 8px 16px -14px rgba(9,40,29,.5);animation:rise .8s var(--ease) both}
        .task:nth-of-type(3){animation-delay:.06s}
        .task:nth-of-type(4){animation-delay:.12s}
        .task:nth-of-type(5){animation-delay:.18s}
        .task:nth-of-type(6){animation-delay:.24s}
        .task:nth-of-type(7){animation-delay:.3s}
        .task:nth-of-type(8){animation-delay:.36s}
        .task i{width:29px;height:29px;border-radius:9px;background:#eef7f1;display:grid;place-items:center;font-style:normal;font-size:12px;flex:none}
        .task b{display:block;font-size:10px;letter-spacing:-.01em}
        .task small{display:block;font-size:8px;color:#84978d;font-weight:600}
        .task .amt{margin-left:auto;font-family:var(--display);font-weight:800;font-size:9.5px;color:#0f8a5f}
        .task .amt.done{color:#93a49a}
        .app-foot{display:flex;justify-content:space-between;padding:9px 20px 3px;border-top:1px solid #e9f0eb;margin-top:8px;font-size:7.5px;font-weight:800;color:#9aaba1;letter-spacing:.01em}
        .app-foot .on{color:#0f8a5f}
        .toast{position:absolute;left:13px;right:13px;bottom:56px;display:flex;align-items:center;gap:8px;padding:9px 11px;border-radius:12px;background:rgba(8,38,27,.95);color:#e9fff4;font-size:9px;font-weight:600;box-shadow:0 18px 30px -18px rgba(0,0,0,.85);border:1px solid rgba(201,242,106,.28);animation:toastIn .9s 1.1s var(--ease) both,toastOut .9s 6.4s var(--ease) forwards;z-index:3}
        .toast b{color:var(--lime);font-family:var(--display)}
        .toast .tick{width:19px;height:19px;border-radius:50%;background:rgba(201,242,106,.18);display:grid;place-items:center;color:var(--lime);font-size:10px;flex:none}
        .chip{position:absolute;display:flex;align-items:center;gap:9px;padding:11px 14px;border-radius:14px;background:rgba(9,38,28,.86);border:1px solid rgba(255,255,255,.14);backdrop-filter:blur(14px);box-shadow:0 20px 44px -26px rgba(0,0,0,.9);color:#eafff4;font-size:11.5px;font-weight:600;line-height:1.25;z-index:4}
        .chip small{display:block;font-size:9.5px;color:#94b3a5;font-weight:500}
        .chip .ico{width:28px;height:28px;border-radius:9px;display:grid;place-items:center;background:rgba(201,242,106,.16);color:var(--lime);font-size:13px;flex:none}
        .chip .ico svg{width:15px;height:15px;display:block}
        .chip--a{left:-6px;top:52px;animation:floaty 7s ease-in-out infinite}
        .chip--b{right:-14px;bottom:88px;animation:floaty 9s ease-in-out .8s infinite reverse}
        .chip--c{left:14px;bottom:16px;animation:floaty 8s ease-in-out .4s infinite}

        /* ---------- trust strip ---------- */
        .trust{background:#fff;border-bottom:1px solid var(--line)}
        .trust-inner{display:grid;grid-template-columns:repeat(4,1fr);gap:18px;padding:24px 0}
        .trust-item{display:flex;align-items:center;gap:11px}
        .trust-item svg{width:22px;height:22px;color:var(--emerald);flex:none}
        .trust-item b{display:block;font-family:var(--display);font-size:13.5px;letter-spacing:-.015em}
        .trust-item small{display:block;font-size:11.5px;color:var(--muted-2);font-weight:600}

        /* ---------- features ---------- */
        .features{background:linear-gradient(180deg,#fff 0%,var(--wash) 100%)}
        .feature-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:18px}
        .feature-card{position:relative;padding:24px 24px 26px;border-radius:var(--r-lg);background:#fff;border:1px solid var(--line);box-shadow:0 10px 30px -26px rgba(7,31,23,.5);overflow:hidden;transition:transform .35s var(--ease),box-shadow .35s var(--ease),border-color .35s}
        .feature-card:hover{transform:translateY(-5px);box-shadow:0 30px 60px -34px rgba(7,31,23,.55);border-color:#cbe3d4}
        .feature-card::after{content:"";position:absolute;inset:auto -30% -60% auto;width:220px;height:220px;border-radius:50%;background:radial-gradient(circle,rgba(22,185,129,.1),transparent 70%);opacity:0;transition:opacity .4s}
        .feature-card:hover::after{opacity:1}
        .feature-art{height:112px;border-radius:16px;background:linear-gradient(150deg,#f0f8f3,#e7f4ec);display:grid;place-items:center;overflow:hidden;margin-bottom:18px}
        .feature-art svg{width:100%;height:100%}
        .feature-art svg *{transform-box:fill-box;transform-origin:center}
        .feature-card h3{font-size:17.5px;margin:0 0 7px;letter-spacing:-.02em}
        .feature-card p{color:var(--muted);font-size:13.8px;line-height:1.6}
        .feature-tag{display:inline-flex;align-items:center;gap:6px;margin-top:14px;font-size:11px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:var(--emerald)}
        .dash-line{stroke-dasharray:5 5;animation:march 3s linear infinite}
        .spinner{transform-origin:center;animation:spin 12s linear infinite}
        .blip{animation:blip 2.6s ease-in-out infinite}
        .blip-2{animation:blip 2.6s ease-in-out .5s infinite}
        .blip-3{animation:blip 2.6s ease-in-out 1s infinite}

        /* ---------- showcase ---------- */
        .showcase{background:
            radial-gradient(800px 500px at 82% 6%,rgba(22,185,129,.2),transparent 62%),
            radial-gradient(700px 480px at 6% 88%,rgba(201,242,106,.12),transparent 60%),
            linear-gradient(175deg,#071f17,#0a2a20 60%,#061a13);
            color:#fff;overflow:hidden}
        .showcase .wrap{position:relative;z-index:1}
        .showcase-grid{display:grid;grid-template-columns:minmax(0,.92fr) minmax(0,1.08fr);gap:clamp(30px,4vw,64px);align-items:center}
        .switcher{display:flex;gap:8px;flex-wrap:wrap;margin:26px 0 22px}
        .switch-btn{display:inline-flex;align-items:center;gap:8px;padding:10px 15px;border-radius:11px;border:1px solid rgba(255,255,255,.18);background:rgba(255,255,255,.05);color:#cfe4d9;font-size:12.5px;font-weight:700;cursor:pointer;transition:.25s}
        .switch-btn:hover{background:rgba(255,255,255,.1);color:#fff}
        .switch-btn[aria-pressed="true"]{background:var(--lime);border-color:var(--lime);color:#0b2a1f;box-shadow:0 14px 30px -18px rgba(201,242,106,.8)}
        .switch-btn svg{width:15px;height:15px}
        .panel{display:none}
        .panel.is-active{display:block;animation:fadeUp .55s var(--ease) both}
        .panel h3{font-size:clamp(22px,2.6vw,30px);margin:0 0 12px;color:#fff;letter-spacing:-.03em}
        .panel p{color:#a9c4b7;font-size:15.5px;max-width:460px}
        .panel ul{list-style:none;padding:0;margin:20px 0 0;display:grid;gap:11px}
        .panel li{display:flex;gap:10px;align-items:flex-start;color:#d3e6dc;font-size:14px}
        .panel li svg{width:17px;height:17px;color:var(--lime);flex:none;margin-top:3px}
        .stage{position:relative;display:grid;place-items:center;min-height:600px}
        .stage-glow{position:absolute;left:50%;top:50%;margin:-215px 0 0 -215px;width:430px;height:430px;border-radius:50%;background:radial-gradient(circle,rgba(22,185,129,.24),transparent 68%);filter:blur(8px)}
        .stage .device{width:296px}
        .stage .screen{min-height:560px;display:flex;flex-direction:column}
        .stage .screen .app{flex:1;display:flex;flex-direction:column;min-height:0}
        .stage .screen .app-foot{margin-top:auto}
        .phone-slot{position:absolute;inset:0;display:grid;place-items:center;opacity:0;transform:translateY(16px) scale(.97);transition:opacity .45s var(--ease),transform .45s var(--ease);pointer-events:none}
        .phone-slot.is-active{opacity:1;transform:none;pointer-events:auto}

        /* wallet screen extras */
        .wallet-head{padding:4px 0 10px}
        .wallet-head b{font-family:var(--display);font-size:13px}
        .wallet-head small{display:block;font-size:8.5px;color:#819489;font-weight:600}
        .wallet-total{border-radius:17px;padding:14px;background:#0d3527;color:#fff;position:relative;overflow:hidden}
        .wallet-total small{font-size:8px;text-transform:uppercase;letter-spacing:.13em;opacity:.7;font-weight:700}
        .wallet-total strong{display:block;font-family:var(--display);font-size:22px;letter-spacing:-.03em;margin:2px 0 4px}
        .wallet-total .delta{font-size:8.5px;color:var(--lime);font-weight:700}
        .wallet-split{display:grid;grid-template-columns:repeat(3,1fr);gap:5px;margin:9px 0 3px}
        .wallet-split div{background:#fff;border:1px solid #e5efe8;border-radius:10px;padding:7px 8px}
        .wallet-split span{display:block;font-size:7px;color:#8b9d93;font-weight:700;text-transform:uppercase;letter-spacing:.05em}
        .wallet-split b{font-family:var(--display);font-size:10px;letter-spacing:-.02em}
        .bars{display:flex;align-items:flex-end;gap:5px;height:62px;margin:12px 0 6px}
        .bars span{flex:1;border-radius:5px 5px 3px 3px;background:#dcefe3;transform-origin:bottom;animation:grow 1.1s var(--ease) both}
        .bars span.hot{background:linear-gradient(180deg,#1ec48b,#0f8a5f)}
        .bars span:nth-child(1){height:32%;animation-delay:.05s}
        .bars span:nth-child(2){height:52%;animation-delay:.1s}
        .bars span:nth-child(3){height:41%;animation-delay:.15s}
        .bars span:nth-child(4){height:74%;animation-delay:.2s}
        .bars span:nth-child(5){height:58%;animation-delay:.25s}
        .bars span:nth-child(6){height:92%;animation-delay:.3s}
        .bars span:nth-child(7){height:66%;animation-delay:.35s}
        .bars-label{display:flex;justify-content:space-between;font-size:6.5px;color:#9aaba1;font-weight:700;letter-spacing:.05em}
        .mini-row{display:flex;align-items:center;gap:8px;padding:8px 0;border-bottom:1px solid #eef4f0;font-size:9px;font-weight:600}
        .mini-row:last-child{border-bottom:0}
        .mini-row .dot{width:20px;height:20px;border-radius:7px;background:#eef7f1;display:grid;place-items:center;font-size:9px;flex:none}
        .mini-row .amt{margin-left:auto;font-family:var(--display);font-weight:800;font-size:9px}
        .mini-row .amt.up{color:#0f8a5f}
        .mini-row small{display:block;font-size:7px;color:#94a69c;font-weight:600}

        /* payout screen extras */
        .payout-amount{border-radius:16px;border:1px solid #dfece4;background:#fff;padding:14px;text-align:center;margin:6px 0 10px}
        .payout-amount small{display:block;font-size:7.5px;letter-spacing:.12em;text-transform:uppercase;color:#8b9d93;font-weight:700}
        .payout-amount strong{display:block;font-family:var(--display);font-size:23px;letter-spacing:-.03em;color:#0d2a1f;margin:3px 0}
        .payout-amount em{font-style:normal;font-size:8px;color:#0f8a5f;font-weight:700}
        .method{display:flex;align-items:center;gap:9px;border:1px solid #e6efe9;border-radius:12px;padding:9px 10px;background:#fff;margin-bottom:6px}
        .method .bank{width:26px;height:26px;border-radius:8px;background:#eef7f1;display:grid;place-items:center;font-size:9px;font-weight:800;color:#0f8a5f;flex:none}
        .method b{font-size:9px}
        .method small{display:block;font-size:7.5px;color:#94a69c;font-weight:600}
        .method .check{margin-left:auto;color:#0f8a5f;font-size:11px}
        .fee{display:flex;justify-content:space-between;font-size:8px;color:#8b9d93;font-weight:600;padding:2px 2px 8px}
        .fee b{color:#0d2a1f}
        .app-btn{display:block;width:100%;text-align:center;border:0;border-radius:11px;padding:10px;background:linear-gradient(135deg,#1ec48b,#0f8a5f);color:#04241a;font-family:var(--display);font-weight:800;font-size:9.5px;letter-spacing:.01em}
        .timeline{margin-top:12px;display:grid;gap:7px}
        .timeline .tl{display:flex;align-items:center;gap:8px;font-size:8px;color:#8b9d93;font-weight:600}
        .timeline .tl i{width:13px;height:13px;border-radius:50%;border:2px solid #d8e7de;display:grid;place-items:center;font-size:6.5px;font-style:normal;flex:none}
        .timeline .tl.done{color:#0f8a5f}
        .timeline .tl.done i{border-color:#0f8a5f;background:#0f8a5f;color:#fff}

        /* ---------- steps ---------- */
        .steps-wrap{background:#fff}
        .steps{display:grid;grid-template-columns:repeat(3,1fr);gap:20px;position:relative}
        .steps::before{content:"";position:absolute;top:56px;left:12%;right:12%;height:2px;background-image:linear-gradient(90deg,#cfe3d6 55%,transparent 0);background-size:14px 2px;background-repeat:repeat-x;z-index:0}
        .step{position:relative;z-index:1;background:#fff;border:1px solid var(--line);border-radius:var(--r-lg);padding:26px 24px;box-shadow:0 12px 32px -28px rgba(7,31,23,.5)}
        .step-num{width:46px;height:46px;border-radius:15px;display:grid;place-items:center;font-family:var(--display);font-weight:800;font-size:15px;color:#0b2a1f;background:linear-gradient(145deg,var(--lime),#a4df62);box-shadow:0 12px 24px -14px rgba(148,214,79,.8);margin-bottom:18px}
        .step h3{font-size:18px;margin:0 0 8px}
        .step p{color:var(--muted);font-size:13.8px}
        .step-meta{display:inline-flex;align-items:center;gap:6px;margin-top:14px;font-size:11px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:var(--emerald)}

        /* ---------- money / ledger ---------- */
        .money{background:linear-gradient(180deg,var(--paper),#eef6f1 70%,var(--paper))}
        .money-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.05fr);gap:clamp(28px,4vw,60px);align-items:center}
        .money h2{font-size:clamp(30px,4vw,46px);margin:18px 0 16px;color:var(--ink)}
        .money > .wrap p{color:var(--muted);font-size:16.5px;max-width:500px}
        .money-points{list-style:none;padding:0;margin:26px 0 0;display:grid;gap:16px}
        .money-points li{display:flex;gap:12px;align-items:flex-start}
        .money-points .pt{width:34px;height:34px;border-radius:11px;background:#e5f5ec;color:var(--emerald);display:grid;place-items:center;flex:none}
        .money-points .pt svg{width:17px;height:17px}
        .money-points b{display:block;font-family:var(--display);font-size:14.5px;letter-spacing:-.02em}
        .money-points span{display:block;color:var(--muted);font-size:13.5px}
        .ledger-card{border-radius:var(--r-xl);background:#fff;border:1px solid var(--line);box-shadow:var(--shadow-md);padding:22px;position:relative;overflow:hidden}
        .ledger-card::before{content:"";position:absolute;inset:0 0 auto;height:120px;background:linear-gradient(180deg,#effaf3,transparent);z-index:0}
        .ledger-top{position:relative;display:flex;align-items:center;justify-content:space-between;gap:12px;padding-bottom:16px;border-bottom:1px dashed #d9e8df}
        .ledger-top .left small{display:block;font-size:10px;letter-spacing:.12em;text-transform:uppercase;color:var(--muted-2);font-weight:800}
        .ledger-top .left strong{font-family:var(--display);font-size:26px;letter-spacing:-.03em}
        .ledger-top .left em{font-style:normal;display:inline-flex;align-items:center;gap:5px;font-size:11px;color:var(--emerald);font-weight:800;background:#e8f7ee;padding:4px 9px;border-radius:99px;margin-left:8px;vertical-align:middle}
        .ledger-top .stamp{font-size:10px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:var(--emerald);background:#effaf3;border:1px solid #d3ecdd;padding:7px 11px;border-radius:10px}
        .ledger-list{margin-top:6px}
        .ledger-row{display:flex;align-items:center;gap:12px;padding:13px 0;border-bottom:1px solid #f0f5f1;opacity:0;animation:fadeUp .7s var(--ease) forwards}
        .ledger-row:nth-child(1){animation-delay:.1s}
        .ledger-row:nth-child(2){animation-delay:.22s}
        .ledger-row:nth-child(3){animation-delay:.34s}
        .ledger-row:nth-child(4){animation-delay:.46s}
        .ledger-row:last-child{border-bottom:0}
        .ledger-row .badge{width:34px;height:34px;border-radius:11px;display:grid;place-items:center;font-size:15px;flex:none;background:#eef7f1}
        .ledger-row .who b{display:block;font-size:13px;font-family:var(--display);letter-spacing:-.01em}
        .ledger-row .who small{display:block;font-size:11px;color:var(--muted-2);font-weight:600}
        .ledger-row .val{margin-left:auto;text-align:right}
        .ledger-row .val b{display:block;font-family:var(--display);font-size:13px}
        .ledger-row .val small{display:block;font-size:10px;font-weight:700;color:var(--muted-2);letter-spacing:.03em}
        .ledger-row .val.up b{color:var(--emerald)}
        .ledger-row .val.down b{color:#b4453b}

        /* ---------- safety ---------- */
        .safety{background:#fff;border-top:1px solid var(--line);border-bottom:1px solid var(--line)}
        .safety-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:16px}
        .safety-card{padding:22px;border-radius:var(--r-md);background:var(--wash);border:1px solid #e6efe9}
        .safety-card .ico{width:38px;height:38px;border-radius:12px;background:#fff;border:1px solid #dbeee2;color:var(--emerald);display:grid;place-items:center;margin-bottom:14px}
        .safety-card .ico svg{width:18px;height:18px}
        .safety-card b{display:block;font-family:var(--display);font-size:14.5px;letter-spacing:-.02em;margin-bottom:5px}
        .safety-card p{color:var(--muted);font-size:13px}

        /* ---------- download ---------- */
        .download{padding:clamp(60px,7vw,96px) 0}
        .download-card{position:relative;overflow:hidden;border-radius:var(--r-xl);padding:clamp(32px,5vw,60px);background:
            radial-gradient(700px 420px at 88% 0%,rgba(201,242,106,.36),transparent 62%),
            linear-gradient(140deg,#0d3f2e,#0a2b20 70%);
            color:#fff;box-shadow:var(--shadow-lg);isolation:isolate}
        .download-card::after{content:"";position:absolute;right:-90px;bottom:-140px;width:420px;height:420px;border-radius:50%;border:1px solid rgba(255,255,255,.14);box-shadow:0 0 0 46px rgba(255,255,255,.04),0 0 0 92px rgba(255,255,255,.03);z-index:-1}
        .download-grid{display:grid;grid-template-columns:minmax(0,1.1fr) minmax(0,.9fr);gap:34px;align-items:center;position:relative;z-index:1}
        .download h2{font-size:clamp(30px,4vw,46px);margin:16px 0 14px;color:#fff}
        .download p{color:#b4cec1;font-size:16px;max-width:520px}
        .dl-badges{display:flex;flex-wrap:wrap;gap:10px;margin-top:26px}
        .dl-steps{display:grid;gap:12px;margin-top:26px}
        .dl-step{display:flex;align-items:center;gap:12px;color:#d5e8dd;font-size:13.5px}
        .dl-step i{width:26px;height:26px;border-radius:50%;display:grid;place-items:center;background:rgba(201,242,106,.16);color:var(--lime);font-style:normal;font-family:var(--display);font-weight:800;font-size:11px;flex:none}
        .app-tile{position:relative;display:grid;place-items:center}
        .app-tile .phone-mini{--tilt:-4deg;width:200px;border-radius:34px;padding:8px;background:linear-gradient(155deg,#1d4433,#0a2119);box-shadow:0 40px 80px -40px rgba(0,0,0,.9);transform:rotate(-4deg);animation:bob 9s ease-in-out infinite}
        .app-tile .phone-mini .screen{border-radius:28px;min-height:330px}
        .app-tile .code{position:absolute;right:4px;bottom:-6px;background:#fff;color:#0b2a1f;border-radius:16px;padding:12px 14px;text-align:center;box-shadow:0 20px 40px -22px rgba(0,0,0,.8);transform:rotate(3deg)}
        .app-tile .code img{width:58px;margin:0 auto 6px}
        .app-tile .code small{display:block;font-size:8.5px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:var(--muted-2)}
        .app-tile .code b{font-family:var(--display);font-size:10px}

        /* ---------- faq ---------- */
        .faq-list{max-width:820px;margin:0 auto;display:grid;gap:10px}
        .faq-item{border:1px solid var(--line);border-radius:16px;background:#fff;overflow:hidden;transition:border-color .25s,box-shadow .25s}
        .faq-item[open]{border-color:#c7e2d3;box-shadow:0 18px 40px -32px rgba(7,31,23,.6)}
        .faq-item summary{display:flex;align-items:center;gap:14px;padding:17px 20px;cursor:pointer;list-style:none;font-family:var(--display);font-weight:800;font-size:15px;letter-spacing:-.015em}
        .faq-item summary::-webkit-details-marker{display:none}
        .faq-item summary .plus{margin-left:auto;width:26px;height:26px;border-radius:8px;background:var(--wash);display:grid;place-items:center;color:var(--emerald);font-size:15px;transition:transform .3s var(--ease),background .3s;flex:none}
        .faq-item[open] summary .plus{transform:rotate(45deg);background:#e2f5e9}
        .faq-item .answer{padding:0 20px 19px 20px;color:var(--muted);font-size:14px;max-width:92%}

        /* ---------- final cta ---------- */
        .final{position:relative;overflow:hidden;background:linear-gradient(160deg,#071f17,#0a2a20);color:#fff;text-align:center;padding:clamp(64px,8vw,110px) 0}
        .final::before{content:"";position:absolute;inset:0;background:radial-gradient(600px 340px at 50% 0%,rgba(201,242,106,.18),transparent 65%),radial-gradient(600px 340px at 50% 120%,rgba(22,185,129,.22),transparent 65%)}
        .final .wrap{position:relative;z-index:1}
        .final h2{font-size:clamp(32px,4.6vw,54px);margin:20px auto 16px;max-width:760px;color:#fff}
        .final p{color:#aec9bc;font-size:17px;max-width:560px;margin:0 auto}
        .final-actions{display:flex;flex-wrap:wrap;gap:12px;justify-content:center;margin-top:30px}

        /* ---------- footer ---------- */
        .site-footer{background:#04140f;color:#a9c4b7;padding:56px 0 26px;font-size:13.5px}
        .footer-grid{display:grid;grid-template-columns:1.4fr repeat(3,minmax(0,.7fr));gap:34px;padding-bottom:34px;border-bottom:1px solid rgba(255,255,255,.1)}
        .footer-brand img{width:150px;filter:brightness(0) invert(1);margin-bottom:16px}
        .footer-brand p{max-width:320px;color:#8aa79a;font-size:13px}
        .footer-col h4{font-size:11px;letter-spacing:.14em;text-transform:uppercase;color:#e4f2ea;margin-bottom:14px;font-family:var(--display)}
        .footer-col a{display:block;padding:5px 0;color:#9fbcae;transition:color .2s}
        .footer-col a:hover{color:var(--lime)}
        .footer-bottom{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;padding-top:22px;color:#7d9a8c;font-size:12.5px}
        .footer-social{display:flex;gap:8px}
        .footer-social a{width:34px;height:34px;border-radius:10px;display:grid;place-items:center;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1);transition:.25s}
        .footer-social a:hover{background:rgba(201,242,106,.15);border-color:rgba(201,242,106,.35);color:var(--lime)}
        .footer-social svg{width:15px;height:15px}

        /* ---------- reveal + motion ---------- */
        .js .reveal{opacity:0;transform:translateY(26px);transition:opacity .7s var(--ease),transform .7s var(--ease)}
        .js .reveal.in{opacity:1;transform:none}
        @keyframes floaty{0%,100%{transform:translate3d(0,0,0)}50%{transform:translate3d(0,-26px,0)}}
        @keyframes bob{0%,100%{transform:translate3d(0,0,0) rotate(var(--tilt,-3.5deg))}50%{transform:translate3d(0,-12px,0) rotate(var(--tilt,-3.5deg))}}
        @keyframes spin{to{transform:rotate(360deg)}}
        @keyframes pulse{0%,100%{transform:scale(1);opacity:.55}50%{transform:scale(1.15);opacity:.85}}
        @keyframes pulseDot{0%,100%{box-shadow:0 0 0 4px rgba(22,185,129,.16)}50%{box-shadow:0 0 0 8px rgba(22,185,129,.05)}}
        @keyframes rise{from{opacity:0;transform:translateY(14px)}to{opacity:1;transform:none}}
        @keyframes fadeUp{from{opacity:0;transform:translateY(14px)}to{opacity:1;transform:none}}
        @keyframes draw{to{stroke-dashoffset:0}}
        @keyframes grow{from{transform:scaleY(.08)}to{transform:scaleY(1)}}
        @keyframes march{to{stroke-dashoffset:-40}}
        @keyframes blip{0%,100%{opacity:.25;transform:scale(.9)}45%{opacity:1;transform:scale(1)}}
        @keyframes toastIn{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}
        @keyframes toastOut{to{opacity:0;transform:translateY(10px);visibility:hidden}}

        /* ---------- responsive ---------- */
        @media (max-width:1080px){
            .feature-grid{grid-template-columns:repeat(2,1fr)}
            .safety-grid{grid-template-columns:repeat(2,1fr)}
            .trust-inner{grid-template-columns:repeat(2,1fr);gap:16px}
            .hero-art{min-height:560px;transform:scale(.94)}
        }
        @media (max-width:940px){
            .nav-links{display:none}
            .menu-btn{display:block}
            .hdr-actions .login{display:none}
            .mobile-menu.open{display:grid;position:absolute;top:76px;left:16px;right:16px;gap:4px;padding:14px;border-radius:18px;background:rgba(7,31,23,.97);border:1px solid rgba(255,255,255,.12);box-shadow:0 30px 60px -30px rgba(0,0,0,.9);backdrop-filter:blur(18px)}
            .mobile-menu a{padding:12px 14px;border-radius:11px;color:#dcefe4;font-weight:600;font-size:15px}
            .mobile-menu a:hover{background:rgba(255,255,255,.07)}
            .mobile-menu .btn{margin-top:6px;width:100%}
            .hero-grid{grid-template-columns:1fr;gap:16px}
            .hero-art{min-height:590px;margin-top:10px}
            .hero-sub{max-width:none}
            .showcase-grid,.money-grid,.download-grid{grid-template-columns:1fr}
            .stage{min-height:600px;margin-top:10px}
            .money-grid .ledger-card{order:-1}
            .download-grid .app-tile{order:-1;margin-bottom:8px}
            .steps{grid-template-columns:1fr;gap:14px}
            .steps::before{display:none}
            .footer-grid{grid-template-columns:1fr 1fr;gap:26px}
        }
        @media (max-width:620px){
            .wrap{width:calc(100% - 32px)}
            .section{padding:60px 0}
            .hero{padding-top:112px}
            .hero-cta .btn{flex:1 1 100%}
            .hero-proof{gap:8px 16px}
            .hero-art{transform:scale(.9);transform-origin:top center;min-height:530px;margin-bottom:-30px}
            .orbit,.orbit--inner{display:none}
            .device--back{display:none}
            .chip--c{display:none}
            .chip--b{right:-6px;bottom:70px}
            .feature-grid,.safety-grid{grid-template-columns:1fr}
            .trust-inner{grid-template-columns:1fr}
            .section-head h2{font-size:30px}
            .store-badge{flex:1}
            .store-badge img{max-height:30px}
            .footer-grid{grid-template-columns:1fr;gap:22px}
            .ledger-card{padding:16px}
            .ledger-top{flex-direction:column;align-items:flex-start;gap:8px}
            .download-card{padding:26px 20px}
            .app-tile .phone-mini{width:178px}
        }
        @media (prefers-reduced-motion:reduce){
            html{scroll-behavior:auto}
            *,*::before,*::after{animation-duration:.001ms!important;animation-iteration-count:1!important;transition-duration:.001ms!important}
            .js .reveal{opacity:1;transform:none}
            .toast{animation:none!important;opacity:1}
            .bars span{animation:none!important}
            .ledger-row{opacity:1;animation:none}
        }
    </style>
</head>
<body>
<script>document.documentElement.classList.add('js');</script>
<a class="skip" href="#main">Skip to content</a>
<svg width="0" height="0" aria-hidden="true" focusable="false" style="position:absolute">
    <symbol id="i-arrow" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h13M13 6l6 6-6 6"/></g></symbol>
    <symbol id="i-check" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12.5l5 5L20 6.5"/></g></symbol>
    <symbol id="i-star" viewBox="0 0 24 24"><path fill="currentColor" d="M12 3.4l2.6 5.4 5.9.8-4.3 4.2 1.1 5.9-5.3-2.9-5.3 2.9 1.1-5.9L3.5 9.6l5.9-.8z"/></symbol>
    <symbol id="i-shield" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5.5c0 4.4-2.9 7.9-7 9.5-4.1-1.6-7-5.1-7-9.5V6z"/><path d="M8.8 12.2l2.3 2.3 4.2-4.4"/></g></symbol>
    <symbol id="i-bolt" viewBox="0 0 24 24"><path fill="currentColor" d="M13.5 2.5L5 13.2h5l-1.5 8.3L18 10.4h-5.2z"/></symbol>
    <symbol id="i-wallet" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="6.5" width="18" height="13" rx="3.2"/><path d="M3 10.5h18M16.5 15h1.8"/><path d="M6.5 6.5V5a2 2 0 012-2h6"/></g></symbol>
    <symbol id="i-download" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v10M8 10.5l4 4 4-4M5 19.5h14"/></g></symbol>
    <symbol id="i-google-play" viewBox="0 0 24 24"><path fill="currentColor" d="M4.2 2.6a1.4 1.4 0 00-.6 1.2v16.4a1.4 1.4 0 00.6 1.2l9.1-9.4zM15 10.4l-2.3-2.3-8-4.4 10.3 6.7zM15 13.6l-10.3 6.7 8-4.4 2.3-2.3zM20.2 10.9l-3.4-1.8-2.5 2.9 2.5 2.9 3.4-1.8a1.6 1.6 0 000-2.2z"/></symbol>
    <symbol id="i-lock" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4.5" y="10.5" width="15" height="10" rx="3"/><path d="M8 10.5V8a4 4 0 018 0v2.5"/></g></symbol>
    <symbol id="i-chart" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5V4.5M4 19.5h16"/><path d="M8 16v-4M12.5 16V8M17 16v-6"/></g></symbol>
    <symbol id="i-users" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9.5" cy="8.5" r="3.4"/><path d="M3.5 19.5c0-3.1 2.7-5.2 6-5.2s6 2.1 6 5.2"/><path d="M16.5 6.2a3.2 3.2 0 010 6M18 14.6c2 .6 3.4 2.3 3.4 4.9"/></g></symbol>
    <symbol id="i-share" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="6" cy="12" r="2.6"/><circle cx="17.5" cy="6" r="2.6"/><circle cx="17.5" cy="18" r="2.6"/><path d="M8.3 10.8l7-3.5M8.3 13.2l7 3.5"/></g></symbol>
    <symbol id="i-globe" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.4 2.3 3.6 5.2 3.6 8.5s-1.2 6.2-3.6 8.5c-2.4-2.3-3.6-5.2-3.6-8.5s1.2-6.2 3.6-8.5z"/></g></symbol>
    <symbol id="i-bell" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 10.5a6 6 0 1112 0c0 3.4 1.2 4.6 1.2 4.6H4.8S6 13.9 6 10.5z"/><path d="M10 18.5a2.2 2.2 0 004 0"/></g></symbol>
    <symbol id="i-x" viewBox="0 0 24 24"><path fill="currentColor" d="M17.2 3h3.2l-7 8 8.2 10h-6.4l-5-6.1L4 21H.8l7.5-8.6L.4 3h6.6l4.5 5.6zM16 19.1h1.8L6.1 4.8H4.2z"/></symbol>
    <symbol id="i-instagram" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3.5" y="3.5" width="17" height="17" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17" cy="7" r="1.1" fill="currentColor" stroke="none"/></g></symbol>
    <symbol id="i-linkedin" viewBox="0 0 24 24"><path fill="currentColor" d="M4.5 3a2 2 0 110 4 2 2 0 010-4zM2.9 9h3.2v12H2.9zM9 9h3v1.7c.6-1 1.8-2 3.7-2 2.7 0 4.4 1.7 4.4 5V21h-3.2v-6.4c0-1.6-.6-2.6-2-2.6-1.2 0-1.9.8-2.2 1.6-.1.3-.1.7-.1 1.1V21H9z"/></symbol>
</svg>

<header class="site-header" id="siteHeader">
    <div class="wrap hdr">
        <a class="brand" href="{{ url('/') }}" aria-label="{{ $appName }} home">
            <img src="{{ asset('images/logo-long.png') }}" alt="{{ $appName }}" width="150" height="34">
        </a>
        <nav class="nav-links" aria-label="Primary">
            <a href="#features">Features</a>
            <a href="#app-tour">The app</a>
            <a href="#how">How it works</a>
            <a href="#wallet">Rewards</a>
            <a href="#faq">FAQ</a>
        </nav>
        <div class="hdr-actions">
            <a class="login" href="{{ $webAppUrl }}/login">Sign in</a>
            <a class="btn btn--lime btn--sm" href="{{ $webAppUrl }}/register">Get started <svg aria-hidden="true"><use href="#i-arrow"/></svg></a>
            <button class="menu-btn" type="button" id="menuBtn" aria-expanded="false" aria-controls="mobileMenu" aria-label="Toggle menu">
                <span></span><span></span><span></span>
            </button>
        </div>
    </div>
    <div class="mobile-menu" id="mobileMenu">
        <a href="#features">Features</a>
        <a href="#app-tour">The app</a>
        <a href="#how">How it works</a>
        <a href="#wallet">Rewards</a>
        <a href="#download">Download</a>
        <a href="#faq">FAQ</a>
        <a href="{{ $webAppUrl }}/login">Sign in</a>
        <a class="btn btn--lime" href="{{ $webAppUrl }}/register">Create free account</a>
    </div>
</header>

<main id="main">
    <section class="hero" aria-labelledby="heroTitle">
        <div class="wrap hero-grid">
            <div class="hero-copy">
                <span class="eyebrow eyebrow--on-dark"><i></i> Reviews · Campaigns · Referrals</span>
                <h1 class="hero-title" id="heroTitle">Review apps. Share campaigns. <em>Get paid.</em></h1>
                <p class="hero-sub">{{ $appName }} pays you for the work you already do online — installing and reviewing apps, sharing sponsored campaigns, completing surveys and inviting friends. Every task is tracked end to end, and every reward lands in a wallet you control.</p>
                <div class="hero-cta">
                    <a class="btn btn--lime" href="{{ $webAppUrl }}/register">Create free account <svg aria-hidden="true"><use href="#i-arrow"/></svg></a>
                    <a class="btn btn--ghost" href="#app-tour"><svg aria-hidden="true"><use href="#i-bolt"/></svg> Take the app tour</a>
                </div>
                @if ($androidUrl || $iosUrl)
                    <div class="stores">
                        @if ($androidUrl)
                            <a class="store-badge" href="{{ $androidUrl }}" target="_blank" rel="noopener noreferrer">
                                <img src="{{ asset('images/pdf/google-play-badge.png') }}" alt="Get {{ $appName }} on Google Play" width="140" height="42">
                            </a>
                        @else
                            <span class="store-badge is-soon" aria-disabled="true" title="Android app coming soon">
                                <img src="{{ asset('images/pdf/google-play-badge.png') }}" alt="Android app coming soon" width="140" height="42">
                                <em class="soon-tag">Soon</em>
                            </span>
                        @endif
                        @if ($iosUrl)
                            <a class="store-badge" href="{{ $iosUrl }}" target="_blank" rel="noopener noreferrer">
                                <img src="{{ asset('images/pdf/app-store-badge.png') }}" alt="Download {{ $appName }} on the App Store" width="140" height="42">
                            </a>
                        @else
                            <span class="store-badge is-soon" aria-disabled="true" title="iOS app coming soon">
                                <img src="{{ asset('images/pdf/app-store-badge.png') }}" alt="iOS app coming soon" width="140" height="42">
                                <em class="soon-tag">Soon</em>
                            </span>
                        @endif
                        @if (! $androidUrl || ! $iosUrl)
                            <span class="store-note">One store listing is still rolling out — <a href="{{ $webAppUrl }}/register">use the web app</a> in the meantime.</span>
                        @endif
                    </div>
                @else
                    <div class="stores">
                        <span class="store-badge is-soon" aria-disabled="true" title="Mobile apps coming soon">
                            <img src="{{ asset('images/pdf/google-play-badge.png') }}" alt="Android app coming soon" width="140" height="42">
                            <em class="soon-tag">Soon</em>
                        </span>
                        <span class="store-badge is-soon" aria-disabled="true" title="Mobile apps coming soon">
                            <img src="{{ asset('images/pdf/app-store-badge.png') }}" alt="iOS app coming soon" width="140" height="42">
                            <em class="soon-tag">Soon</em>
                        </span>
                        <span class="store-note">Mobile listings are being finalised — <a href="{{ $webAppUrl }}/register">start on the web app</a> today.</span>
                    </div>
                @endif
                <div class="hero-proof">
                    <span><svg aria-hidden="true"><use href="#i-shield"/></svg> KYC-verified payouts</span>
                    <span><svg aria-hidden="true"><use href="#i-bolt"/></svg> Tasks reviewed in 24h</span>
                    <span><svg aria-hidden="true"><use href="#i-wallet"/></svg> Withdraw to bank or mobile money</span>
                </div>
            </div>

            <div class="hero-art" aria-hidden="true">
                <div class="aurora"><i></i><i></i><i></i></div>
                <div class="orbit"></div>
                <div class="orbit orbit--inner"></div>

                <div class="chip chip--a">
                    <span class="ico"><svg><use href="#i-bell"/></svg></span>
                    <span>New campaign live<small>FitTrack Pro · 12 slots</small></span>
                </div>
                <div class="chip chip--b">
                    <span class="ico"><svg><use href="#i-check"/></svg></span>
                    <span>Task approved<small>+&#8358;1,500 to wallet</small></span>
                </div>
                <div class="chip chip--c">
                    <span class="ico"><svg><use href="#i-chart"/></svg></span>
                    <span>This week<small>&#8358;12,300 earned</small></span>
                </div>

                <div class="device device--back" style="height:496px">
                    <div class="screen">
                        <div class="statusbar"><span>9:41</span><span class="dots"><i></i><i></i><i></i><i></i></span><span class="battery"></span></div>
                        <div class="app">
                            <div class="wallet-head"><b>Wallet</b><small>Updated just now</small></div>
                            <div class="wallet-total">
                                <small>Total balance</small>
                                <strong>&#8358;128,450</strong>
                                <span class="delta">&#9650; 10.6% this month</span>
                            </div>
                            <div class="wallet-split">
                                <div><span>Reviews</span><b>&#8358;64k</b></div>
                                <div><span>Social</span><b>&#8358;38k</b></div>
                                <div><span>Referrals</span><b>&#8358;26k</b></div>
                            </div>
                            <div class="bars"><span></span><span></span><span></span><span class="hot"></span><span></span><span class="hot"></span><span></span></div>
                            <div class="bars-label"><span>M</span><span>T</span><span>W</span><span>T</span><span>F</span><span>S</span><span>S</span></div>
                            <div class="mini-row"><span class="dot">&#9733;</span><span>Review reward<small>Nova Bank</small></span><span class="amt up">+&#8358;1,500</span></div>
                            <div class="mini-row"><span class="dot">&#10148;</span><span>Campaign share<small>FitTrack Pro</small></span><span class="amt up">+&#8358;900</span></div>
                            <div class="mini-row"><span class="dot">&#8681;</span><span>Withdrawal<small>Bank transfer</small></span><span class="amt">-&#8358;20,000</span></div>
                        </div>
                    </div>
                </div>

                <div class="device device--front">
                    <div class="screen">
                        <div class="statusbar"><span>9:41</span><span class="dots"><i></i><i></i><i></i><i></i></span><span class="battery"></span></div>
                        <div class="app">
                            <div class="app-head">
                                <div><small>Good morning</small><b>Hi, Amaka &#128075;</b></div>
                                <span class="avatar">AM</span>
                            </div>
                            <div class="balance">
                                <small>Available balance</small>
                                <strong data-count-to="128450" data-count-prefix="&#8358;" data-count-decimals="2">&#8358;128,450.00</strong>
                                <em>+&#8358;12,300 this week</em>
                                <svg class="spark" viewBox="0 0 60 24" aria-hidden="true"><path d="M2 19l9-5 8 3 9-9 8 4 10-9"/></svg>
                            </div>
                            <div class="pills">
                                <span class="pill on">For you</span>
                                <span class="pill">Reviews</span>
                                <span class="pill">Social</span>
                                <span class="pill">Surveys</span>
                            </div>
                            <div class="task">
                                <i style="background:#e8f2ff">&#9733;</i>
                                <span><b>Review Nova Bank app</b><small>Finance · 2 min</small></span>
                                <span class="amt">+&#8358;1,500</span>
                            </div>
                            <div class="task">
                                <i style="background:#fdeee8">&#10148;</i>
                                <span><b>Share FitTrack campaign</b><small>Social · 3 min</small></span>
                                <span class="amt">+&#8358;900</span>
                            </div>
                            <div class="task">
                                <i style="background:#eaf7e6">&#9745;</i>
                                <span><b>Quick lifestyle survey</b><small>Survey · 5 min</small></span>
                                <span class="amt">+&#8358;2,400</span>
                            </div>
                            <div class="task">
                                <i style="background:#f2ecff">&#9825;</i>
                                <span><b>Follow sponsors</b><small>Social · 1 min</small></span>
                                <span class="amt done">Done</span>
                            </div>
                            <div class="app-foot"><span class="on">Home</span><span>Tasks</span><span>Wallet</span><span>Profile</span></div>
                        </div>
                        <div class="toast">
                            <span class="tick">&#10003;</span>
                            <span>Reward credited · <b>&#8358;1,500</b> added to your wallet</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <div class="trust">
        <div class="wrap trust-inner">
            <div class="trust-item"><svg aria-hidden="true"><use href="#i-star"/></svg><span><b>Real campaigns, real brands</b><small>App owners fund every reward</small></span></div>
            <div class="trust-item"><svg aria-hidden="true"><use href="#i-shield"/></svg><span><b>Verified before payout</b><small>Fraud checks on every task</small></span></div>
            <div class="trust-item"><svg aria-hidden="true"><use href="#i-chart"/></svg><span><b>Transparent ledger</b><small>Trailing balance on every entry</small></span></div>
            <div class="trust-item"><svg aria-hidden="true"><use href="#i-globe"/></svg><span><b>Built for your region</b><small>Local currency &amp; payout rails</small></span></div>
        </div>
    </div>

    <section class="section features" id="features" aria-labelledby="featuresTitle">
        <div class="wrap">
            <div class="section-head reveal">
                <span class="eyebrow"><i></i> Everything you can do</span>
                <h2 id="featuresTitle">One account. Several ways to earn.</h2>
                <p>Pick the work that fits your day — a two-minute app review, a quick campaign share, or a referral that keeps paying long after you send it.</p>
            </div>

            <div class="feature-grid">
                <article class="feature-card reveal">
                    <div class="feature-art">
                        <svg viewBox="0 0 240 112" role="img" aria-label="An app review being rated with five stars">
                            <rect x="14" y="10" width="58" height="92" rx="13" fill="#fff" stroke="#cfe3d6" stroke-width="1.5"/>
                            <rect x="24" y="22" width="38" height="5" rx="2.5" fill="#e4f0e8"/>
                            <rect x="24" y="32" width="24" height="5" rx="2.5" fill="#eff7f2"/>
                            <circle cx="43" cy="60" r="15" fill="#eaf7f0" class="pulse-soft"/>
                            <g fill="none" stroke="#0f8a5f" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M36.5 60l4.5 4.6 8.5-9.4"/></g>
                            <rect x="26" y="82" width="34" height="7" rx="3.5" fill="#dff0e6"/>
                            <use href="#i-star" x="88" y="22" width="22" height="22" style="color:#f5b93f"/>
                            <use href="#i-star" x="114" y="22" width="22" height="22" style="color:#f5b93f" class="blip-2"/>
                            <use href="#i-star" x="140" y="22" width="22" height="22" style="color:#f5b93f" class="blip-3"/>
                            <use href="#i-star" x="166" y="22" width="22" height="22" style="color:#f5b93f" class="blip"/>
                            <use href="#i-star" x="192" y="22" width="22" height="22" style="color:#dfe9e3"/>
                            <rect x="88" y="56" width="70" height="6" rx="3" fill="#d9eadf"/>
                            <rect x="88" y="68" width="104" height="6" rx="3" fill="#e8f2ec"/>
                            <rect x="88" y="80" width="84" height="6" rx="3" fill="#e8f2ec"/>
                            <g class="blip"><rect x="88" y="94" width="58" height="4" rx="2" fill="#c9f26a"/></g>
                            <circle cx="205" cy="82" r="16" fill="#0f8a5f" opacity=".1" class="pulse"/>
                            <use href="#i-check" x="196" y="73" width="18" height="18" style="color:#0f8a5f"/>
                        </svg>
                    </div>
                    <h3>App review tasks</h3>
                    <p>Install a partner app, use it for real, then leave an honest rating and review. Submissions are checked against the campaign brief before the reward clears.</p>
                    <span class="feature-tag">Most popular</span>
                </article>

                <article class="feature-card reveal">
                    <div class="feature-art">
                        <svg viewBox="0 0 240 112" role="img" aria-label="A campaign being shared to social networks">
                            <circle cx="60" cy="56" r="30" fill="#fff" stroke="#cfe3d6" stroke-width="1.5"/>
                            <circle cx="60" cy="56" r="20" fill="#eaf7f0" class="pulse-soft"/>
                            <use href="#i-share" x="47" y="43" width="26" height="26" style="color:#0f8a5f"/>
                            <path class="dash-line" d="M92 40h26M92 56h38M92 72h26" stroke="#b9d3c6" stroke-width="2" fill="none"/>
                            <g>
                                <rect x="122" y="26" width="98" height="28" rx="9" fill="#fff" stroke="#dbeae1" stroke-width="1.4"/>
                                <circle cx="138" cy="40" r="8" fill="#e8f2ff"/><use href="#i-globe" x="132" y="34" width="12" height="12" style="color:#2f6fb5"/>
                                <rect x="152" y="34" width="46" height="5" rx="2.5" fill="#e2eee7"/><rect x="152" y="43" width="30" height="4" rx="2" fill="#eef6f1"/>
                            </g>
                            <g>
                                <rect x="122" y="60" width="98" height="28" rx="9" fill="#fff" stroke="#dbeae1" stroke-width="1.4"/>
                                <circle cx="138" cy="74" r="8" fill="#fdeee8"/><use href="#i-users" x="132" y="68" width="12" height="12" style="color:#c9613f"/>
                                <rect x="152" y="68" width="52" height="5" rx="2.5" fill="#e2eee7"/><rect x="152" y="77" width="24" height="4" rx="2" fill="#eef6f1"/>
                            </g>
                            <g class="blip"><circle cx="222" cy="40" r="5" fill="#c9f26a"/><circle cx="222" cy="74" r="5" fill="#c9f26a"/></g>
                        </svg>
                    </div>
                    <h3>Sponsored campaigns</h3>
                    <p>Share an approved campaign to your audience, submit the post link, and get paid per verified share. Reach limits keep every campaign fair.</p>
                    <span class="feature-tag">Grow your influence</span>
                </article>

                <article class="feature-card reveal">
                    <div class="feature-art">
                        <svg viewBox="0 0 240 112" role="img" aria-label="Social accounts being followed for rewards">
                            <g>
                                <circle cx="72" cy="48" r="22" fill="#e9f4ff"/><circle cx="72" cy="42" r="8" fill="#7fb1e4"/><path d="M58 62c1-8 6-12 14-12s13 4 14 12" fill="#7fb1e4"/>
                                <rect x="44" y="78" width="56" height="16" rx="8" fill="#fff" stroke="#cfe3d6" stroke-width="1.4"/>
                                <rect x="52" y="84" width="26" height="4" rx="2" fill="#e2eee7"/>
                            </g>
                            <g>
                                <circle cx="150" cy="48" r="22" fill="#fdf1e6"/><circle cx="150" cy="42" r="8" fill="#e3a76d"/><path d="M136 62c1-8 6-12 14-12s13 4 14 12" fill="#e3a76d"/>
                                <rect x="122" y="78" width="56" height="16" rx="8" fill="#fff" stroke="#cfe3d6" stroke-width="1.4"/>
                                <rect x="130" y="84" width="26" height="4" rx="2" fill="#e2eee7"/>
                            </g>
                            <g class="blip-2">
                                <rect x="186" y="36" width="46" height="24" rx="12" fill="#0f8a5f"/>
                                <path d="M198 48h10M203 43v10" stroke="#c9f26a" stroke-width="2.4" stroke-linecap="round"/>
                                <rect x="212" y="45" width="14" height="6" rx="3" fill="#c9f26a" opacity=".55"/>
                            </g>
                            <path class="dash-line" d="M100 48h24M178 48h8" stroke="#b9d3c6" stroke-width="2" fill="none"/>
                            <use href="#i-check" x="88" y="86" width="14" height="14" style="color:#0f8a5f"/>
                        </svg>
                    </div>
                    <h3>Follow &amp; engagement rewards</h3>
                    <p>Follow verified sponsor handles on the platforms you already use. Each follow is confirmed once, then credited straight to your ledger.</p>
                    <span class="feature-tag">Quick wins</span>
                </article>

                <article class="feature-card reveal">
                    <div class="feature-art">
                        <svg viewBox="0 0 240 112" role="img" aria-label="A referral network of connected accounts">
                            <path class="dash-line" d="M120 56L60 26M120 56l60-30M120 56L60 88M120 56l60 32" stroke="#bcd6c9" stroke-width="1.8" fill="none"/>
                            <circle cx="120" cy="56" r="24" fill="#0f8a5f"/>
                            <use href="#i-users" x="108" y="44" width="24" height="24" style="color:#eafff4"/>
                            <circle cx="120" cy="56" r="29" fill="none" stroke="#c9f26a" stroke-width="1.5" class="pulse"/>
                            <g>
                                <circle cx="60" cy="26" r="14" fill="#fff" stroke="#cfe3d6" stroke-width="1.5"/><circle cx="60" cy="22" r="5" fill="#8cc6a6"/>
                                <circle cx="180" cy="26" r="14" fill="#fff" stroke="#cfe3d6" stroke-width="1.5"/><circle cx="180" cy="22" r="5" fill="#e0b184"/>
                                <circle cx="60" cy="88" r="14" fill="#fff" stroke="#cfe3d6" stroke-width="1.5"/><circle cx="60" cy="84" r="5" fill="#a8b7e0"/>
                                <circle cx="180" cy="88" r="14" fill="#fff" stroke="#cfe3d6" stroke-width="1.5"/><circle cx="180" cy="84" r="5" fill="#c9b6e6"/>
                            </g>
                            <g class="blip"><rect x="88" y="92" width="64" height="16" rx="8" fill="#0b3b2c"/><text x="120" y="103" text-anchor="middle" font-family="Manrope,sans-serif" font-size="8" font-weight="800" fill="#c9f26a">+ 4 joined</text></g>
                        </svg>
                    </div>
                    <h3>Referral programme</h3>
                    <p>Invite friends with your personal link. When they join and complete their first task, you both earn — with the reward attributed in your ledger.</p>
                    <span class="feature-tag">Passive income</span>
                </article>

                <article class="feature-card reveal">
                    <div class="feature-art">
                        <svg viewBox="0 0 240 112" role="img" aria-label="A wallet with payouts moving to a bank account">
                            <rect x="22" y="30" width="112" height="68" rx="14" fill="#0b3b2c"/>
                            <rect x="22" y="44" width="112" height="10" fill="#0f8a5f" opacity=".9"/>
                            <rect x="30" y="62" width="40" height="6" rx="3" fill="#1e6a51"/>
                            <rect x="30" y="76" width="64" height="5" rx="2.5" fill="#175640"/>
                            <rect x="96" y="74" width="28" height="12" rx="4" fill="#c9f26a"/>
                            <g class="blip">
                                <circle cx="170" cy="38" r="13" fill="#fff" stroke="#cfe3d6" stroke-width="1.5"/><text x="170" y="42" text-anchor="middle" font-family="Manrope,sans-serif" font-size="10" font-weight="800" fill="#0f8a5f">&#8358;</text>
                            </g>
                            <g class="blip-2">
                                <circle cx="196" cy="60" r="11" fill="#fff" stroke="#cfe3d6" stroke-width="1.5"/><text x="196" y="64" text-anchor="middle" font-family="Manrope,sans-serif" font-size="9" font-weight="800" fill="#0f8a5f">&#8358;</text>
                            </g>
                            <path class="dash-line" d="M138 62h22" stroke="#b9d3c6" stroke-width="2" fill="none"/>
                            <g>
                                <rect x="150" y="78" width="76" height="24" rx="8" fill="#fff" stroke="#dbeae1" stroke-width="1.4"/>
                                <path d="M162 90h8M166 86v8" stroke="#0f8a5f" stroke-width="2" stroke-linecap="round"/>
                                <rect x="176" y="87" width="40" height="5" rx="2.5" fill="#e2eee7"/>
                            </g>
                        </svg>
                    </div>
                    <h3>Wallet &amp; withdrawals</h3>
                    <p>Watch your balance grow in real time, then cash out to your bank or mobile money. Every entry keeps a trailing balance, so nothing is ambiguous.</p>
                    <span class="feature-tag">Instant visibility</span>
                </article>

                <article class="feature-card reveal">
                    <div class="feature-art">
                        <svg viewBox="0 0 240 112" role="img" aria-label="Fraud protection with verification layers">
                            <circle cx="76" cy="56" r="40" fill="none" stroke="#d7e9de" stroke-width="1.5" stroke-dasharray="4 6"/>
                            <circle cx="76" cy="56" r="30" fill="#eaf7f0"/>
                            <use href="#i-shield" x="58" y="38" width="36" height="36" style="color:#0f8a5f"/>
                            <circle cx="76" cy="56" r="30" fill="none" stroke="#0f8a5f" stroke-width="1.5" opacity=".35" class="pulse"/>
                            <g>
                                <rect x="130" y="22" width="94" height="24" rx="8" fill="#fff" stroke="#dbeae1" stroke-width="1.4"/>
                                <use href="#i-check" x="138" y="29" width="11" height="11" style="color:#0f8a5f"/>
                                <rect x="156" y="30" width="48" height="5" rx="2.5" fill="#e2eee7"/>
                                <rect x="130" y="52" width="94" height="24" rx="8" fill="#fff" stroke="#dbeae1" stroke-width="1.4"/>
                                <use href="#i-check" x="138" y="59" width="11" height="11" style="color:#0f8a5f"/>
                                <rect x="156" y="60" width="38" height="5" rx="2.5" fill="#e2eee7"/>
                                <rect x="130" y="82" width="94" height="24" rx="8" fill="#fff" stroke="#dbeae1" stroke-width="1.4"/>
                                <use href="#i-lock" x="138" y="89" width="11" height="11" style="color:#8aa79a"/>
                                <rect x="156" y="90" width="44" height="5" rx="2.5" fill="#eef6f1"/>
                            </g>
                        </svg>
                    </div>
                    <h3>Compliance &amp; anti-fraud</h3>
                    <p>Duplicate devices, recycled receipts and suspicious activity are flagged before payout — so genuine reviewers keep the rewards pool healthy.</p>
                    <span class="feature-tag">Trust by design</span>
                </article>
            </div>
        </div>
    </section>

    <section class="section showcase on-dark" id="app-tour" aria-labelledby="tourTitle">
        <div class="wrap showcase-grid">
            <div>
                <span class="eyebrow eyebrow--on-dark"><i></i> Inside the app</span>
                <h2 id="tourTitle" style="font-size:clamp(30px,4vw,46px);margin:18px 0 8px;color:#fff">A tour of what you see on your phone.</h2>
                <div class="switcher" aria-label="App screens">
                    <button class="switch-btn" type="button" aria-pressed="true" aria-controls="tour-feed" id="tab-feed" data-screen="feed">
                        <svg aria-hidden="true"><use href="#i-bolt"/></svg> Task feed
                    </button>
                    <button class="switch-btn" type="button" aria-pressed="false" aria-controls="tour-wallet" id="tab-wallet" data-screen="wallet">
                        <svg aria-hidden="true"><use href="#i-wallet"/></svg> Wallet
                    </button>
                    <button class="switch-btn" type="button" aria-pressed="false" aria-controls="tour-payout" id="tab-payout" data-screen="payout">
                        <svg aria-hidden="true"><use href="#i-download"/></svg> Withdraw
                    </button>
                </div>

                <div class="panel is-active" id="tour-feed">
                    <h3>Today's tasks, ranked for you</h3>
                    <p>New campaigns appear the moment a brand funds them. Filter by review, social or survey, see the reward and the time it takes before you commit — no surprises afterwards.</p>
                    <ul>
                        <li><svg aria-hidden="true"><use href="#i-check"/></svg> Reward and effort shown on every card</li>
                        <li><svg aria-hidden="true"><use href="#i-check"/></svg> Progress tracked from install to approval</li>
                        <li><svg aria-hidden="true"><use href="#i-check"/></svg> Clear reason if a submission is rejected</li>
                    </ul>
                </div>
                <div class="panel" id="tour-wallet">
                    <h3>Every naira, accounted for</h3>
                    <p>Your wallet splits earnings by source, tracks pending rewards and shows a full transaction ledger — with the running balance beside each movement.</p>
                    <ul>
                        <li><svg aria-hidden="true"><use href="#i-check"/></svg> Pending vs available balance, always separate</li>
                        <li><svg aria-hidden="true"><use href="#i-check"/></svg> Weekly earnings chart and streak tracking</li>
                        <li><svg aria-hidden="true"><use href="#i-check"/></svg> Filter by reviews, social, surveys, referrals</li>
                    </ul>
                </div>
                <div class="panel" id="tour-payout">
                    <h3>Cash out on your terms</h3>
                    <p>Choose a saved payout method, confirm the amount, and follow the request through every stage — submitted, approved, paid — from the same screen.</p>
                    <ul>
                        <li><svg aria-hidden="true"><use href="#i-check"/></svg> Bank transfer or mobile money</li>
                        <li><svg aria-hidden="true"><use href="#i-check"/></svg> Fees and minimums shown before you submit</li>
                        <li><svg aria-hidden="true"><use href="#i-check"/></svg> Downloadable receipts for every payout</li>
                    </ul>
                </div>
            </div>

            <div class="stage" aria-hidden="true">
                <div class="stage-glow"></div>

                <div class="phone-slot is-active" data-slot="feed">
                    <div class="device">
                        <div class="screen">
                            <div class="statusbar"><span>9:41</span><span class="dots"><i></i><i></i><i></i><i></i></span><span class="battery"></span></div>
                            <div class="app">
                                <div class="app-head">
                                    <div><small>Available tasks</small><b>Discover</b></div>
                                    <span class="avatar">AM</span>
                                </div>
                                <div class="pills">
                                    <span class="pill on">All</span>
                                    <span class="pill">Reviews</span>
                                    <span class="pill">Social</span>
                                    <span class="pill">Surveys</span>
                                </div>
                                <div class="task">
                                    <i style="background:#e8f2ff">&#9733;</i>
                                    <span><b>Review Nova Bank app</b><small>Finance · 2 min · 1,500 slots</small></span>
                                    <span class="amt">+&#8358;1,500</span>
                                </div>
                                <div class="task">
                                    <i style="background:#fdeee8">&#10148;</i>
                                    <span><b>Share FitTrack campaign</b><small>Social · 3 min · 800 slots</small></span>
                                    <span class="amt">+&#8358;900</span>
                                </div>
                                <div class="task">
                                    <i style="background:#eaf7e6">&#9745;</i>
                                    <span><b>Lifestyle survey</b><small>Survey · 5 min · 2,000 slots</small></span>
                                    <span class="amt">+&#8358;2,400</span>
                                </div>
                                <div class="task">
                                    <i style="background:#f2ecff">&#9825;</i>
                                    <span><b>Follow @lenspay</b><small>Social · 1 min · 1,200 slots</small></span>
                                    <span class="amt">+&#8358;600</span>
                                </div>
                                <div class="task">
                                    <i style="background:#fff4d9">&#9993;</i>
                                    <span><b>Install TrailKit</b><small>Utility · 4 min · 400 slots</small></span>
                                    <span class="amt">+&#8358;1,200</span>
                                </div>
                                <div class="task">
                                    <i style="background:#eaf7f0">&#9873;</i>
                                    <span><b>Test a checkout flow</b><small>Research · 6 min · 150 slots</small></span>
                                    <span class="amt">+&#8358;3,000</span>
                                </div>
                                <div class="app-foot"><span>Home</span><span class="on">Tasks</span><span>Wallet</span><span>Profile</span></div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="phone-slot" data-slot="wallet">
                    <div class="device">
                        <div class="screen">
                            <div class="statusbar"><span>9:41</span><span class="dots"><i></i><i></i><i></i><i></i></span><span class="battery"></span></div>
                            <div class="app">
                                <div class="wallet-head"><b>Wallet</b><small>Updated just now</small></div>
                                <div class="wallet-total">
                                    <small>Available to withdraw</small>
                                    <strong>&#8358;128,450.00</strong>
                                    <span class="delta">&#9650; &#8358;12,300 added this week</span>
                                </div>
                                <div class="wallet-split">
                                    <div><span>Reviews</span><b>&#8358;64k</b></div>
                                    <div><span>Social</span><b>&#8358;38k</b></div>
                                    <div><span>Referrals</span><b>&#8358;26k</b></div>
                                </div>
                                <div class="bars"><span></span><span></span><span></span><span class="hot"></span><span></span><span class="hot"></span><span></span></div>
                                <div class="bars-label"><span>MON</span><span>TUE</span><span>WED</span><span>THU</span><span>FRI</span><span>SAT</span><span>SUN</span></div>
                                <div class="mini-row"><span class="dot">&#9733;</span><span>Review reward<small>Nova Bank · today</small></span><span class="amt up">+&#8358;1,500</span></div>
                                <div class="mini-row"><span class="dot">&#10148;</span><span>Campaign share<small>FitTrack Pro · today</small></span><span class="amt up">+&#8358;900</span></div>
                                <div class="mini-row"><span class="dot">&#9825;</span><span>Follow reward<small>@lenspay · yesterday</small></span><span class="amt up">+&#8358;600</span></div>
                                <div class="mini-row"><span class="dot">&#8681;</span><span>Withdrawal<small>Bank transfer · Mon</small></span><span class="amt">-&#8358;20,000</span></div>
                                <div class="app-foot"><span>Home</span><span>Tasks</span><span class="on">Wallet</span><span>Profile</span></div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="phone-slot" data-slot="payout">
                    <div class="device">
                        <div class="screen">
                            <div class="statusbar"><span>9:41</span><span class="dots"><i></i><i></i><i></i><i></i></span><span class="battery"></span></div>
                            <div class="app">
                                <div class="wallet-head"><b>Withdraw funds</b><small>Available &#8358;128,450.00</small></div>
                                <div class="payout-amount">
                                    <small>You are sending</small>
                                    <strong>&#8358;50,000</strong>
                                    <em>Balance after: &#8358;78,450</em>
                                </div>
                                <div class="method">
                                    <span class="bank">GTB</span>
                                    <span><b>Guaranty Trust Bank</b><small>0123456789 · Amaka O.</small></span>
                                    <span class="check">&#10003;</span>
                                </div>
                                <div class="method">
                                    <span class="bank" style="background:#fdf1e6;color:#b06a2c">M</span>
                                    <span><b>Mobile money</b><small>Add a wallet number</small></span>
                                    <span class="check" style="color:#b9c9c0">&#9675;</span>
                                </div>
                                <div class="fee"><span>Processing fee</span><b>&#8358;0</b></div>
                                <div class="fee"><span>Arrival</span><b>within 24 hours</b></div>
                                <div class="app-btn">Confirm withdrawal</div>
                                <div class="timeline">
                                    <div class="tl done"><i>&#10003;</i> Request submitted</div>
                                    <div class="tl done"><i>&#10003;</i> Compliance check passed</div>
                                    <div class="tl"><i></i> Payout queued to bank</div>
                                    <div class="tl"><i></i> Funds delivered</div>
                                </div>
                                <div class="app-foot"><span>Home</span><span>Tasks</span><span>Wallet</span><span class="on">Payouts</span></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="section steps-wrap" id="how" aria-labelledby="howTitle">
        <div class="wrap">
            <div class="section-head reveal">
                <span class="eyebrow"><i></i> How it works</span>
                <h2 id="howTitle">Three steps from sign-up to payout.</h2>
                <p>No interviews, no schedules, no hidden steps. Create your account, complete verified work, and withdraw what you earned.</p>
            </div>
            <div class="steps">
                <article class="step reveal">
                    <div class="step-num">01</div>
                    <h3>Create your account</h3>
                    <p>Sign up with your email or phone number, verify it once, and complete a short profile. Your region sets your currency and payout options automatically.</p>
                    <span class="step-meta"><svg width="13" height="13" aria-hidden="true"><use href="#i-bolt"/></svg> Takes about 2 minutes</span>
                </article>
                <article class="step reveal">
                    <div class="step-num">02</div>
                    <h3>Complete a task</h3>
                    <p>Browse live campaigns and pick what suits you: install and review an app, share a sponsored post, follow a sponsor, or finish a survey. Submit your proof in the app.</p>
                    <span class="step-meta"><svg width="13" height="13" aria-hidden="true"><use href="#i-check"/></svg> Reviewed within 24 hours</span>
                </article>
                <article class="step reveal">
                    <div class="step-num">03</div>
                    <h3>Get paid</h3>
                    <p>Approved rewards land in your wallet instantly and appear in your ledger. Withdraw to your bank account or mobile money whenever you hit the minimum.</p>
                    <span class="step-meta"><svg width="13" height="13" aria-hidden="true"><use href="#i-wallet"/></svg> Bank or mobile money</span>
                </article>
            </div>
        </div>
    </section>

    <section class="section money" id="wallet" aria-labelledby="walletTitle">
        <div class="wrap money-grid">
            <div class="reveal">
                <span class="eyebrow"><i></i> Rewards &amp; ledger</span>
                <h2 id="walletTitle">Rewards you can trace, from campaign to cash.</h2>
                <p>Most reward apps show a number and nothing else. {{ $appName }} shows the story behind the number: which campaign funded the reward, when it cleared, and what your balance became afterwards.</p>
                <ul class="money-points">
                    <li>
                        <span class="pt"><svg aria-hidden="true"><use href="#i-wallet"/></svg></span>
                        <span><b>Pending and available, kept apart</b><span>Know exactly what has cleared and what is still being reviewed.</span></span>
                    </li>
                    <li>
                        <span class="pt"><svg aria-hidden="true"><use href="#i-chart"/></svg></span>
                        <span><b>Trailing balance on every entry</b><span>Each ledger row carries the balance after that movement — auditable at a glance.</span></span>
                    </li>
                    <li>
                        <span class="pt"><svg aria-hidden="true"><use href="#i-download"/></svg></span>
                        <span><b>Receipts for payouts</b><span>Download a statement or a payout receipt whenever you need one.</span></span>
                    </li>
                </ul>
                <div style="margin-top:26px"><a class="link-arrow" href="{{ $webAppUrl }}/register">Open your wallet <span aria-hidden="true">&rarr;</span></a></div>
            </div>

            <div class="ledger-card reveal">
                <div class="ledger-top">
                    <div class="left">
                        <small>Wallet balance</small>
                        <div><strong>&#8358;128,450.00</strong><em>&#9650; 10.6%</em></div>
                    </div>
                    <span class="stamp">Ledger</span>
                </div>
                <div class="ledger-list">
                    <div class="ledger-row">
                        <span class="badge" style="background:#e8f2ff">&#9733;</span>
                        <span class="who"><b>Review reward</b><small>Nova Bank · campaign #4821</small></span>
                        <span class="val up"><b>+&#8358;1,500</b><small>&#8358;128,450</small></span>
                    </div>
                    <div class="ledger-row">
                        <span class="badge" style="background:#fdeee8">&#10148;</span>
                        <span class="who"><b>Campaign share</b><small>FitTrack Pro · campaign #4790</small></span>
                        <span class="val up"><b>+&#8358;900</b><small>&#8358;126,950</small></span>
                    </div>
                    <div class="ledger-row">
                        <span class="badge" style="background:#f2ecff">&#9825;</span>
                        <span class="who"><b>Referral bonus</b><small>@tunde joined · first task cleared</small></span>
                        <span class="val up"><b>+&#8358;2,000</b><small>&#8358;126,050</small></span>
                    </div>
                    <div class="ledger-row">
                        <span class="badge" style="background:#eef7f1">&#8681;</span>
                        <span class="who"><b>Withdrawal</b><small>GTBank · 0123456789 · paid</small></span>
                        <span class="val down"><b>&#8722;&#8358;20,000</b><small>&#8358;124,050</small></span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="section safety" aria-labelledby="safetyTitle">
        <div class="wrap">
            <div class="section-head reveal">
                <span class="eyebrow"><i></i> Built on trust</span>
                <h2 id="safetyTitle">A rewards platform that protects both sides.</h2>
                <p>Brands get genuine feedback; you get paid for genuine work. Verification runs quietly in the background so the honest majority never waits long.</p>
            </div>
            <div class="safety-grid">
                <div class="safety-card reveal">
                    <span class="ico"><svg aria-hidden="true"><use href="#i-lock"/></svg></span>
                    <b>Identity verification</b>
                    <p>Payouts are only released to verified accounts, protecting your balance and the reward pool.</p>
                </div>
                <div class="safety-card reveal">
                    <span class="ico"><svg aria-hidden="true"><use href="#i-shield"/></svg></span>
                    <b>Duplicate detection</b>
                    <p>Device, receipt and account signals are checked so one person can't farm the same campaign.</p>
                </div>
                <div class="safety-card reveal">
                    <span class="ico"><svg aria-hidden="true"><use href="#i-bell"/></svg></span>
                    <b>Clear review outcomes</b>
                    <p>If a submission is declined you get a reason and, where the brief allows, a chance to retry.</p>
                </div>
                <div class="safety-card reveal">
                    <span class="ico"><svg aria-hidden="true"><use href="#i-globe"/></svg></span>
                    <b>Regional payout rails</b>
                    <p>Local bank transfers and mobile money, priced in your currency with fees shown upfront.</p>
                </div>
            </div>
        </div>
    </section>

    <section class="download" id="download" aria-labelledby="downloadTitle">
        <div class="wrap">
            <div class="download-card">
                <div class="download-grid">
                    <div>
                        <span class="eyebrow eyebrow--on-dark"><i></i> Get the app</span>
                        <h2 id="downloadTitle">Download {{ $appName }} and start earning today.</h2>
                        <p>Install the mobile app for push notifications when new campaigns drop, or use the full web app in any browser — your wallet, tasks and ledger stay in sync.</p>

                        <div class="dl-badges">
                            @if ($androidUrl)
                                <a class="store-badge" href="{{ $androidUrl }}" target="_blank" rel="noopener noreferrer">
                                    <img src="{{ asset('images/pdf/google-play-badge.png') }}" alt="Get {{ $appName }} on Google Play" width="140" height="42">
                                </a>
                            @else
                                <span class="store-badge is-soon" aria-disabled="true" title="Android app coming soon">
                                    <img src="{{ asset('images/pdf/google-play-badge.png') }}" alt="Android app coming soon" width="140" height="42">
                                    <em class="soon-tag">Soon</em>
                                </span>
                            @endif
                            @if ($iosUrl)
                                <a class="store-badge" href="{{ $iosUrl }}" target="_blank" rel="noopener noreferrer">
                                    <img src="{{ asset('images/pdf/app-store-badge.png') }}" alt="Download {{ $appName }} on the App Store" width="140" height="42">
                                </a>
                            @else
                                <span class="store-badge is-soon" aria-disabled="true" title="iOS app coming soon">
                                    <img src="{{ asset('images/pdf/app-store-badge.png') }}" alt="iOS app coming soon" width="140" height="42">
                                    <em class="soon-tag">Soon</em>
                                </span>
                            @endif
                            <a class="btn btn--ghost" href="{{ $webAppUrl }}">
                                <svg aria-hidden="true"><use href="#i-globe"/></svg> Open the web app
                            </a>
                        </div>
                        @if (! $androidUrl || ! $iosUrl)
                            <p style="margin-top:14px;font-size:13.5px;color:#93b3a5">Mobile listings are rolling out region by region. The web app has every feature — you can start there right away.</p>
                        @endif

                        <div class="dl-steps">
                            <div class="dl-step"><i>1</i> Install from your store or open the web app</div>
                            <div class="dl-step"><i>2</i> Create your free account and verify your email</div>
                            <div class="dl-step"><i>3</i> Pick your first task and watch your wallet grow</div>
                        </div>
                    </div>

                    <div class="app-tile" aria-hidden="true">
                        <div class="phone-mini">
                            <div class="screen">
                                <div class="statusbar"><span>9:41</span><span class="dots"><i></i><i></i><i></i><i></i></span><span class="battery"></span></div>
                                <div class="app">
                                    <div class="app-head">
                                        <div><small>{{ $appName }}</small><b>Welcome back</b></div>
                                        <span class="avatar avatar--lg">AM</span>
                                    </div>
                                    <div class="balance">
                                        <small>Wallet balance</small>
                                        <strong>&#8358;128,450</strong>
                                        <em>+&#8358;12,300 this week</em>
                                    </div>
                                    <div class="pills"><span class="pill on">For you</span><span class="pill">Reviews</span><span class="pill">Social</span></div>
                                    <div class="task"><i style="background:#e8f2ff">&#9733;</i><span><b>Review Nova Bank</b><small>2 min</small></span><span class="amt">+&#8358;1,500</span></div>
                                    <div class="task"><i style="background:#fdeee8">&#10148;</i><span><b>Share FitTrack</b><small>3 min</small></span><span class="amt">+&#8358;900</span></div>
                                    <div class="app-foot"><span class="on">Home</span><span>Tasks</span><span>Wallet</span></div>
                                </div>
                            </div>
                        </div>
                        <div class="code">
                            <img src="{{ asset('images/logo.png') }}" alt="" width="58" height="58">
                            <small>Web app</small>
                            <b>{{ parse_url($webAppUrl, PHP_URL_HOST) ?: $webAppUrl }}</b>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="section" id="faq" aria-labelledby="faqTitle">
        <div class="wrap">
            <div class="section-head reveal">
                <span class="eyebrow"><i></i> Questions</span>
                <h2 id="faqTitle">Good to know before you start.</h2>
                <p>Still curious? Our team replies to support messages through the web app.</p>
            </div>
            <div class="faq-list">
                <details class="faq-item reveal" open>
                    <summary>Is {{ $appName }} free to join? <span class="plus" aria-hidden="true">+</span></summary>
                    <div class="answer">Completely free. Creating an account, browsing campaigns and receiving rewards costs nothing — the brands running campaigns fund every reward you earn.</div>
                </details>
                <details class="faq-item reveal">
                    <summary>How much can I realistically earn? <span class="plus" aria-hidden="true">+</span></summary>
                    <div class="answer">Each task shows its reward before you start: reviews typically pay the most, followed by surveys, campaign shares and follows. Earnings depend on how many eligible campaigns your region and profile unlock, so we never promise a fixed figure — you always see the exact amount on the card.</div>
                </details>
                <details class="faq-item reveal">
                    <summary>How fast do payouts arrive? <span class="plus" aria-hidden="true">+</span></summary>
                    <div class="answer">Approved tasks credit your wallet immediately. Withdrawal requests are reviewed for compliance, then sent to your bank or mobile money — usually within 24 hours, with the status visible on your payout screen.</div>
                </details>
                <details class="faq-item reveal">
                    <summary>Do you support my country? <span class="plus" aria-hidden="true">+</span></summary>
                    <div class="answer">{{ $appName }} operates across a growing list of supported countries, each with its own currency and payout methods. Available countries are listed during sign-up, so you can confirm support before you invest any time.</div>
                </details>
                <details class="faq-item reveal">
                    <summary>How does the referral programme work? <span class="plus" aria-hidden="true">+</span></summary>
                    <div class="answer">Share your personal invite link. When a friend signs up and completes their first qualifying task, both of you receive a referral bonus, attributed to your ledger so you can see exactly which invite paid out.</div>
                </details>
                <details class="faq-item reveal">
                    <summary>What if my review is rejected? <span class="plus" aria-hidden="true">+</span></summary>
                    <div class="answer">Reviews are checked against the campaign brief — for example a missing screenshot or a review that doesn't match the app. You'll see the reason, and where the campaign allows it you can resubmit once with the fix.</div>
                </details>
            </div>
        </div>
    </section>

    <section class="final" aria-labelledby="finalTitle">
        <div class="wrap">
            <span class="eyebrow eyebrow--on-dark"><i></i> Ready when you are</span>
            <h2 id="finalTitle">Your next app review could pay for itself.</h2>
            <p>Join {{ $appName }}, pick your first campaign, and watch your wallet update in real time.</p>
            <div class="final-actions">
                <a class="btn btn--lime" href="{{ $webAppUrl }}/register">Create free account <svg aria-hidden="true"><use href="#i-arrow"/></svg></a>
                <a class="btn btn--ghost" href="{{ $webAppUrl }}/login">I already have an account</a>
            </div>
            <p style="margin-top:22px;font-size:12.5px;color:#7f9d8e">Free to join · No card required · Rewards in your local currency</p>
        </div>
    </section>
</main>

<footer class="site-footer">
    <div class="wrap">
        <div class="footer-grid">
            <div class="footer-brand">
                <img src="{{ asset('images/logo-long.png') }}" alt="{{ $appName }}" width="150" height="34">
                <p>The rewards platform for honest app reviews, sponsored campaigns and referrals — with a wallet you can audit line by line.</p>
            </div>
            <div class="footer-col">
                <h4>Platform</h4>
                <a href="#features">Features</a>
                <a href="#app-tour">App tour</a>
                <a href="#wallet">Rewards</a>
                <a href="#download">Download</a>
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
                <a href="{{ $webAppUrl }}/privacy">Privacy policy</a>
                <a href="{{ $webAppUrl }}/terms">Terms of service</a>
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

<style>
    main [id]{scroll-margin-top:92px}
    .pulse-soft{animation:pulse 5.5s ease-in-out infinite}
    @keyframes bobBack{0%,100%{transform:rotate(6deg) scale(.94)}50%{transform:translate3d(0,-10px,0) rotate(6deg) scale(.94)}}
    .device--back{animation:bobBack 10s ease-in-out infinite}
    @media (prefers-reduced-motion:reduce){.device--back{animation:none}}
</style>

<script>
    (function () {
        var header = document.getElementById('siteHeader');
        var onScroll = function () {
            header.classList.toggle('is-stuck', window.scrollY > 12);
        };
        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });

        var menuBtn = document.getElementById('menuBtn');
        var mobileMenu = document.getElementById('mobileMenu');
        if (menuBtn && mobileMenu) {
            var setMenu = function (open) {
                mobileMenu.classList.toggle('open', open);
                menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            };
            menuBtn.addEventListener('click', function () {
                setMenu(!mobileMenu.classList.contains('open'));
            });
            mobileMenu.addEventListener('click', function (event) {
                if (event.target.closest('a')) { setMenu(false); }
            });
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') { setMenu(false); }
            });
        }

        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var reveals = document.querySelectorAll('.reveal');
        if (reduce || !('IntersectionObserver' in window)) {
            for (var i = 0; i < reveals.length; i++) { reveals[i].classList.add('in'); }
        } else {
            var observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        entry.target.classList.add('in');
                        observer.unobserve(entry.target);
                    }
                });
            }, { rootMargin: '0px 0px -8% 0px', threshold: 0.12 });
            for (var j = 0; j < reveals.length; j++) { observer.observe(reveals[j]); }
        }

        var counters = document.querySelectorAll('[data-count-to]');
        if (!reduce) {
            for (var m = 0; m < counters.length; m++) {
                (function (el) {
                    var target = parseFloat(el.getAttribute('data-count-to')) || 0;
                    var prefix = el.getAttribute('data-count-prefix') || '';
                    var decimals = parseInt(el.getAttribute('data-count-decimals') || '0', 10);
                    var started = null;
                    var format = function (value) {
                        return prefix + value.toLocaleString('en-US', {
                            minimumFractionDigits: decimals,
                            maximumFractionDigits: decimals
                        });
                    };
                    var tick = function (stamp) {
                        if (started === null) { started = stamp; }
                        var progress = Math.min((stamp - started) / 1500, 1);
                        var eased = 1 - Math.pow(1 - progress, 3);
                        el.textContent = format(target * eased);
                        if (progress < 1) { window.requestAnimationFrame(tick); }
                    };
                    window.setTimeout(function () {
                        window.requestAnimationFrame(tick);
                    }, 600);
                })(counters[m]);
            }
        }

        var buttons = document.querySelectorAll('[data-screen]');
        var slots = document.querySelectorAll('[data-slot]');
        var panels = document.querySelectorAll('.panel');
        for (var k = 0; k < buttons.length; k++) {
            buttons[k].addEventListener('click', function () {
                var target = this.getAttribute('data-screen');
                for (var a = 0; a < buttons.length; a++) {
                    buttons[a].setAttribute('aria-pressed', buttons[a] === this ? 'true' : 'false');
                }
                for (var b = 0; b < slots.length; b++) {
                    slots[b].classList.toggle('is-active', slots[b].getAttribute('data-slot') === target);
                }
                for (var c = 0; c < panels.length; c++) {
                    panels[c].classList.toggle('is-active', panels[c].id === 'tour-' + target);
                }
            });
        }
    })();
</script>
</body>
</html>
