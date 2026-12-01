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

        /* ---------- subpage hero (legal + contact) ---------- */
        .page-hero{position:relative;padding:clamp(112px,13vw,152px) 0 clamp(46px,6vw,70px);color:#fff;overflow:hidden;isolation:isolate;background:
            radial-gradient(920px 520px at 82% 0%,rgba(22,185,129,.22),transparent 62%),
            radial-gradient(700px 420px at 4% 96%,rgba(201,242,106,.12),transparent 60%),
            linear-gradient(165deg,#071f17 0%,#08301f 55%,#061a13 100%)}
        .page-hero::before{content:"";position:absolute;inset:0;z-index:-1;opacity:.5;background-image:linear-gradient(rgba(255,255,255,.045) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.045) 1px,transparent 1px);background-size:64px 64px;-webkit-mask-image:radial-gradient(ellipse 70% 62% at 50% 36%,#000 30%,transparent 78%);mask-image:radial-gradient(ellipse 70% 62% at 50% 36%,#000 30%,transparent 78%)}
        .crumbs{display:flex;align-items:center;gap:8px;font-size:12.5px;font-weight:700;color:#93ada1;letter-spacing:.01em}
        .crumbs a{color:#c3d8cd;transition:color .2s}
        .crumbs a:hover{color:#fff}
        .crumbs span{opacity:.5}
        .page-hero h1{font-size:clamp(31px,4.4vw,50px);margin:18px 0 14px;color:#fff;max-width:820px}
        .page-hero .lede{color:#b6cdc2;font-size:clamp(15px,1.4vw,17.5px);max-width:680px}
        .page-hero .meta{display:flex;flex-wrap:wrap;gap:8px;margin-top:24px}
        .page-hero .meta > *{display:inline-flex;align-items:center;gap:7px;padding:7px 13px;border-radius:99px;border:1px solid rgba(255,255,255,.16);background:rgba(255,255,255,.06);font-size:11.5px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#d8ebdf}
        .page-hero .meta svg{width:14px;height:14px;color:var(--lime)}
        .page-hero .meta b{color:#fff;font-weight:800;text-transform:none;letter-spacing:-.01em;font-size:12.5px}

        /* ---------- shared page shell ---------- */
        .page-shell{padding:clamp(48px,6vw,76px) 0 clamp(56px,7vw,96px)}
        .page-shell--wash{background:linear-gradient(180deg,var(--paper),var(--wash) 55%,var(--paper))}
        .surface{background:#fff;border:1px solid var(--line);border-radius:var(--r-lg);box-shadow:0 16px 44px -34px rgba(7,31,23,.55)}
        .pill-note{display:inline-flex;align-items:center;gap:7px;font-size:12px;font-weight:700;color:var(--emerald)}
        .pill-note svg{width:14px;height:14px}
        main [id]{scroll-margin-top:96px}

        /* ---------- responsive (shared chrome) ---------- */
        @media (max-width:940px){
            .nav-links{display:none}
            .menu-btn{display:block}
            .hdr-actions .login{display:none}
            .mobile-menu.open{display:grid;position:absolute;top:76px;left:16px;right:16px;gap:4px;padding:14px;border-radius:18px;background:rgba(7,31,23,.97);border:1px solid rgba(255,255,255,.12);box-shadow:0 30px 60px -30px rgba(0,0,0,.9);backdrop-filter:blur(18px)}
            .mobile-menu a{padding:12px 14px;border-radius:11px;color:#dcefe4;font-weight:600;font-size:15px}
            .mobile-menu a:hover{background:rgba(255,255,255,.07)}
            .mobile-menu .btn{margin-top:6px;width:100%;color: #000;font-weight: 800;}
            .footer-grid{grid-template-columns:1fr 1fr;gap:26px}
        }
        @media (max-width:620px){
            .wrap{width:calc(100% - 32px)}
            .section{padding:60px 0}
            .section-head h2{font-size:30px}
            .footer-grid{grid-template-columns:1fr;gap:22px}
        }
        @media (prefers-reduced-motion:reduce){
            html{scroll-behavior:auto}
            *,*::before,*::after{animation-duration:.001ms!important;animation-iteration-count:1!important;transition-duration:.001ms!important}
            .js .reveal{opacity:1;transform:none}
        }
    </style>