<style>
    .opt-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .opt-hero-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
    .opt-toolbar{display:flex;flex-wrap:wrap;gap:12px;align-items:center;padding:14px;margin-bottom:14px}
    .opt-search{display:flex;align-items:center;gap:9px;background:#f7faf8;border:1px solid var(--line);border-radius:12px;padding:2px 12px;flex:1 1 280px;min-width:220px}
    .opt-search span{color:#7d9086;font-size:15px}
    .opt-search input{border:0;background:transparent;padding:10px 0;flex:1;outline:0}
    .opt-chips{display:flex;flex-wrap:wrap;gap:7px}
    .opt-chip{border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:999px;padding:6px 12px;font-size:11px;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
    .opt-chip b{font-variant-numeric:tabular-nums;background:#eef3ef;border-radius:999px;padding:1px 6px;font-size:10px}
    .opt-chip:hover{border-color:#a9cfbb;color:var(--ink)}
    .opt-chip.is-active{background:var(--green);border-color:var(--green);color:#fff}
    .opt-chip.is-active b{background:rgba(255,255,255,.22);color:#fff}
    .opt-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .opt-filters label{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 10px;font-size:11px;font-weight:800;color:var(--muted)}
    .opt-filters select{border:0;background:transparent;font-size:12px;font-weight:700;color:var(--ink);padding:5px 2px;max-width:190px}
    .opt-filters select:focus{outline:0}
    .opt-filters label.is-set{border-color:#87bea1;background:#f2faf6;color:var(--green)}
    .opt-summary{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:0 2px 10px;font-size:12px;color:var(--muted)}
    .opt-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(330px,1fr));gap:14px}
    .opt-card{display:flex;flex-direction:column;gap:11px;position:relative}
    .opt-card.is-paused{background:#fbfbfa}
    .opt-card-head{display:flex;gap:11px;align-items:flex-start}
    .opt-logo{width:42px;height:42px;border-radius:12px;background:#eef6f1;border:1px solid var(--line);display:grid;place-items:center;overflow:hidden;font-size:19px;flex:0 0 auto}
    .opt-logo img{width:100%;height:100%;object-fit:contain}
    .opt-card-head h3{margin:0;font-size:14px;letter-spacing:-.2px;line-height:1.3}
    .opt-key{margin-top:3px;display:flex;flex-wrap:wrap;gap:5px;align-items:center}
    .opt-key code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:10px;background:#f1f5f2;border:1px solid #e3eae5;border-radius:6px;padding:1px 5px;color:#3d564a}
    .opt-desc{margin:0;font-size:11px;color:var(--muted);line-height:1.5}
    .opt-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
    .opt-fact{background:#f8fbf9;border:1px solid #eaf0ec;border-radius:10px;padding:7px 9px}
    .opt-fact span{display:block;font-size:9px;letter-spacing:.7px;text-transform:uppercase;font-weight:900;color:#84968c}
    .opt-fact strong{display:block;margin-top:1px;font-size:12px;font-weight:800;overflow-wrap:anywhere}
    .opt-addresses{display:flex;flex-direction:column;gap:4px;margin:0;padding:0;list-style:none}
    .opt-addresses li{font-size:11px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;background:#f7faf8;border:1px dashed #dbe6df;border-radius:8px;padding:5px 8px;overflow-wrap:anywhere}
    .opt-tags{display:flex;flex-wrap:wrap;gap:5px}
    .opt-tag{font-size:10px;font-weight:800;background:#eef6f1;color:#2c6350;border:1px solid #d7e8de;border-radius:999px;padding:2px 8px}
    .opt-card-foot{margin-top:auto;display:flex;justify-content:space-between;align-items:center;gap:8px;border-top:1px solid var(--line);padding-top:10px}
    .opt-card-actions{display:flex;gap:6px;flex-wrap:wrap}
    .opt-switch{display:inline-flex;align-items:center;gap:7px;font-size:10px;font-weight:800;color:var(--muted);cursor:pointer;background:none;border:0;padding:0}
    .opt-switch-track{width:34px;height:19px;border-radius:999px;background:#cfd9d3;position:relative;transition:background .15s}
    .opt-switch-track::after{content:"";position:absolute;top:2px;left:2px;width:15px;height:15px;border-radius:50%;background:#fff;transition:transform .15s;box-shadow:0 1px 2px rgba(0,0,0,.2)}
    .opt-switch.is-on .opt-switch-track{background:var(--green)}
    .opt-switch.is-on .opt-switch-track::after{transform:translateX(15px)}
    .opt-empty{text-align:center;padding:52px 18px;color:var(--muted)}
    .opt-empty-icon{display:inline-grid;place-items:center;width:54px;height:54px;border-radius:16px;background:#eef6f1;color:var(--green);font-size:22px;margin-bottom:10px}
    .opt-empty h3{margin:0;color:var(--ink);font-size:15px}
    .opt-empty p{margin:6px 0 0;font-size:12px}
    .opt-drawer{position:fixed;inset:0;z-index:40;display:flex;justify-content:flex-end}
    .opt-drawer-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.42);backdrop-filter:blur(2px)}
    .opt-drawer-panel{position:relative;width:min(640px,100%);background:#fff;height:100%;display:flex;flex-direction:column;box-shadow:-18px 0 40px rgba(12,40,28,.22);animation:opt-slide .18s ease-out}
    @keyframes opt-slide{from{transform:translateX(24px);opacity:.4}to{transform:none;opacity:1}}
    .opt-drawer-head{display:flex;align-items:flex-start;gap:12px;padding:18px 18px 14px;border-bottom:1px solid var(--line)}
    .opt-drawer-icon{width:44px;height:44px;border-radius:14px;background:linear-gradient(135deg,#0a8659,#39a97a);color:#fff;display:grid;place-items:center;font-size:18px;font-weight:900;flex:0 0 auto}
    .opt-drawer-head h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .opt-drawer-head p{margin:3px 0 0;font-size:11px;color:var(--muted)}
    .opt-icon-button{margin-left:auto;width:32px;height:32px;border-radius:9px;border:1px solid var(--line);background:#f7faf8;color:var(--muted);cursor:pointer}
    .opt-drawer-body{flex:1;overflow:auto;padding:16px 18px 26px;display:flex;flex-direction:column;gap:15px}
    .opt-section{border:1px solid var(--line);border-radius:13px;padding:13px 14px;background:#fff}
    .opt-section h4{margin:0 0 10px;font-size:10px;letter-spacing:1.1px;text-transform:uppercase;color:var(--green);font-weight:900}
    .opt-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}
    .opt-form .field{display:flex;flex-direction:column;gap:4px;font-size:11px;font-weight:700;color:var(--muted)}
    .opt-form .field.full{grid-column:1 / -1}
    .opt-form input,.opt-form textarea,.opt-form select{font-size:12px}
    .opt-hint{margin:8px 0 0;font-size:10px;color:var(--muted);line-height:1.5}
    .opt-builder{display:flex;flex-direction:column;gap:7px}
    .opt-builder-row{display:flex;gap:7px;align-items:center}
    .opt-builder-row input{flex:1;font-size:12px}
    .opt-builder-row button{width:30px;height:30px;border-radius:8px;border:1px solid var(--line);background:#fff;color:#8a5a58;cursor:pointer;font-weight:900}
    .opt-builder-row button:hover{background:#fdf3f2;border-color:#e6c4c1}
    .opt-selected{display:flex;flex-wrap:wrap;gap:6px;margin-top:9px}
    .opt-chip-toggle{border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:999px;padding:5px 11px;font-size:10px;font-weight:800;cursor:pointer}
    .opt-chip-toggle.is-on{background:#eaf6ef;border-color:#9dcdb4;color:var(--green)}
    .opt-preview{font-size:11px;background:#f7faf8;border:1px dashed #dbe6df;border-radius:9px;padding:8px 10px;color:#3d564a}
    .opt-drawer-foot{display:flex;justify-content:flex-end;align-items:center;gap:9px;padding:13px 18px;border-top:1px solid var(--line);background:#fbfdfb;flex-wrap:wrap}
    .opt-drawer-foot .opt-foot-note{margin-right:auto;font-size:10px;color:var(--muted);max-width:280px;line-height:1.4}
    .opt-errors{margin:0;font-size:11px;color:#8a1f18;background:#fdf3f2;border:1px solid #f0cfcc;border-radius:9px;padding:8px 10px}
    .opt-modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:18px}
    .opt-modal-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.5);backdrop-filter:blur(3px)}
    .opt-modal-card{position:relative;width:min(430px,100%);background:#fff;border-radius:16px;padding:18px;box-shadow:0 24px 60px rgba(9,34,23,.3);display:flex;flex-direction:column;gap:12px}
    .opt-modal-card h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .opt-modal-card p{margin:0;font-size:12px;color:var(--muted);line-height:1.55}
    .opt-modal-foot{display:flex;justify-content:flex-end;gap:8px;margin-top:4px}
    .opt-toast{position:fixed;right:20px;bottom:20px;z-index:60;background:#0f3b29;color:#eaf7ef;padding:11px 16px;border-radius:12px;font-size:12px;font-weight:700;box-shadow:0 14px 30px rgba(10,40,27,.28);max-width:360px}
    .opt-toast.is-error{background:#7d1d18}
    [hidden]{display:none !important}
    @media(max-width:760px){.opt-grid{grid-template-columns:1fr}.opt-form{grid-template-columns:1fr}.opt-filters{width:100%}.opt-drawer-panel{width:100%}}
</style>
