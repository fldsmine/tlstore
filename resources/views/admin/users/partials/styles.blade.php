<style>
    .user-head{display:flex;gap:15px;align-items:flex-start;flex-wrap:wrap}
    .user-avatar{position:relative;width:58px;height:58px;border-radius:18px;background:#e7f3eb;color:var(--green);display:grid;place-items:center;font-weight:900;font-size:18px;flex:none;overflow:hidden}
    .user-avatar img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;background:#e7f3eb}
    .user-badges{display:flex;gap:6px;flex-wrap:wrap;margin-top:7px}
    .user-meta{color:var(--muted);font-size:12px;margin-top:4px}
    .usertabs{display:flex;gap:4px;overflow:auto;border-bottom:1px solid var(--line);margin:16px 0;padding-bottom:0}
    .usertabs a{padding:10px 12px;font-size:12px;font-weight:800;color:#5d6e65;border-bottom:2px solid transparent;white-space:nowrap;display:flex;align-items:center;gap:6px}
    .usertabs a:hover{color:var(--green)}
    .usertabs a.active{color:var(--green);border-color:var(--green)}
    .usertabs .tab-count{background:#eff3f0;color:#58675f;border-radius:100px;padding:1px 7px;font-size:10px}
    .usertabs a.active .tab-count{background:#e6f5ec;color:#08734f}
    .stat-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
    .stat-tile{border:1px solid var(--line);border-radius:12px;padding:10px 12px;background:#fbfdfb}
    .stat-tile span{display:block;font-size:10px;text-transform:uppercase;letter-spacing:.6px;color:var(--muted);font-weight:800}
    .stat-tile strong{font-size:19px;font-weight:900;line-height:1.3}
    .stack{display:grid;gap:16px}
    .pill-list{display:flex;gap:6px;flex-wrap:wrap}
    .danger-zone{background:#fffafa}
    .action-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
    .uw-panel{position:relative;min-height:80px;transition:opacity .15s}
    .uw-panel.is-loading{opacity:.45;pointer-events:none}
    /* Only paint the shimmer while loading: an always-on absolutely positioned
       pseudo-element covers the tab and swallows every click in it. */
    .uw-panel.is-loading::after{content:"";position:absolute;inset:0;border-radius:16px;pointer-events:none;background:linear-gradient(90deg,rgba(255,255,255,0) 0%,rgba(255,255,255,.6) 50%,rgba(255,255,255,0) 100%);background-size:200% 100%;animation:uwShimmer 1s linear infinite}
    @keyframes uwShimmer{from{background-position:200% 0}to{background-position:-200% 0}}
    [hidden]{display:none !important}
    .uw-toast{position:fixed;right:20px;bottom:20px;z-index:60;max-width:min(420px,92vw);background:#0f3a2a;color:#eafaef;padding:13px 15px;border-radius:13px;box-shadow:0 18px 40px rgba(9,32,23,.3);font-size:12px;font-weight:700;display:flex;gap:10px;align-items:flex-start;animation:uwToastIn .18s ease-out}
    .uw-toast.is-error{background:#5d1a14;color:#ffeceb}
    .uw-toast code{background:rgba(255,255,255,.16);border-radius:6px;padding:2px 6px;font-size:12px;letter-spacing:.4px}
    .uw-toast button{background:none;border:0;color:inherit;font-size:15px;line-height:1;cursor:pointer;opacity:.7;padding:0}
    @keyframes uwToastIn{from{transform:translateY(8px);opacity:0}to{transform:none;opacity:1}}
    .uw-form-error{color:#ad2921;font-size:11px;font-weight:700;margin-top:6px}
    .button[disabled]{opacity:.55;cursor:not-allowed}
    @media(max-width:760px){.stat-list,.action-grid{grid-template-columns:1fr}.uw-toast{right:12px;left:12px;bottom:12px}}
</style>
