@push('head')
<style>
    .mq-hero{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;margin-bottom:16px}
    .mq-hero-actions{display:flex;gap:8px;flex-wrap:wrap}
    .mq-toolbar{display:flex;flex-direction:column;gap:12px;padding:14px;margin-bottom:14px}
    .mq-search{display:flex;align-items:center;gap:9px;background:#f7faf8;border:1px solid var(--line);border-radius:12px;padding:2px 12px}
    .mq-search span{color:#7d9086;font-size:15px}
    .mq-search input{border:0;background:transparent;padding:10px 0;flex:1;outline:0}
    .mq-chips{display:flex;flex-wrap:wrap;gap:7px}
    .mq-chip{border:1px solid var(--line);background:#fff;color:var(--muted);border-radius:999px;padding:6px 12px;font-size:11px;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
    .mq-chip b{font-variant-numeric:tabular-nums;background:#eef3ef;border-radius:999px;padding:1px 6px;font-size:10px}
    .mq-chip:hover{border-color:#a9cfbb;color:var(--ink)}
    .mq-chip.is-active{background:var(--green);border-color:var(--green);color:#fff}
    .mq-chip.is-active b{background:rgba(255,255,255,.22);color:#fff}
    .mq-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .mq-filters label{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 10px;font-size:11px;font-weight:800;color:var(--muted)}
    .mq-filters select{border:0;background:transparent;font-size:12px;font-weight:700;color:var(--ink);padding:5px 2px;max-width:190px}
    .mq-filters select:focus{outline:0}
    .mq-filters label.is-set{border-color:#87bea1;background:#f2faf6;color:var(--green)}
    .mq-summary{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:0 2px 10px;font-size:12px;color:var(--muted)}
    .mq-summary label{display:flex;align-items:center;gap:7px;font-size:11px;font-weight:700}
    .mq-summary select{width:auto;padding:5px 8px;border-radius:8px;font-size:11px;border:1px solid var(--line);background:#fff}
    .mq-list{display:flex;flex-direction:column;gap:0}
    .mq-item{display:grid;grid-template-columns:44px minmax(0,1fr) auto;gap:14px;align-items:center;padding:14px 16px;border-bottom:1px solid #edf1ee;cursor:pointer;transition:background .12s}
    .mq-item:last-child{border-bottom:0}
    .mq-item:hover{background:#f7fbf8}
    .mq-item.is-busy{opacity:.55;pointer-events:none}
    .mq-avatar{width:44px;height:44px;border-radius:13px;background:linear-gradient(135deg,#0d7a55,#3aa87c);color:#fff;display:grid;place-items:center;font-weight:900;font-size:14px;letter-spacing:.4px}
    .mq-item-main{min-width:0}
    .mq-item-title{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
    .mq-item-title strong{font-size:13px;letter-spacing:-.2px}
    .mq-item-sub{color:var(--muted);font-size:11px;font-weight:600;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .mq-facts{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}
    .mq-fact{background:#f5f9f6;border:1px solid #e6eee9;border-radius:8px;padding:3px 8px;font-size:10px;font-weight:700;color:#38594a;white-space:nowrap}
    .mq-fact b{color:#0d5138;font-weight:900}
    .mq-item-side{display:flex;flex-direction:column;align-items:flex-end;gap:7px;text-align:right;white-space:nowrap}
    .mq-amount{font-weight:900;font-variant-numeric:tabular-nums;font-size:13px;letter-spacing:-.2px}
    .mq-wait{font-size:10px;color:var(--muted);font-weight:700}
    .mq-empty{text-align:center;padding:48px 18px;color:var(--muted)}
    .mq-empty-icon{display:inline-grid;place-items:center;width:52px;height:52px;border-radius:16px;background:#eef6f1;color:var(--green);font-size:21px;margin-bottom:10px}
    .mq-empty h3{margin:0;color:var(--ink);font-size:15px}
    .mq-empty p{margin:6px 0 0;font-size:12px}
    .mq-drawer{position:fixed;inset:0;z-index:40;display:flex;justify-content:flex-end}
    .mq-drawer-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.42);backdrop-filter:blur(2px)}
    .mq-drawer-panel{position:relative;width:min(660px,100%);background:#fff;height:100%;display:flex;flex-direction:column;box-shadow:-18px 0 40px rgba(12,40,28,.22);animation:mq-slide .18s ease-out}
    @keyframes mq-slide{from{transform:translateX(24px);opacity:.4}to{transform:none;opacity:1}}
    .mq-drawer-head{display:flex;align-items:flex-start;gap:12px;padding:18px 18px 14px;border-bottom:1px solid var(--line)}
    .mq-drawer-icon{width:44px;height:44px;border-radius:14px;background:linear-gradient(135deg,#0a8659,#39a97a);color:#fff;display:grid;place-items:center;font-size:15px;font-weight:900;flex:0 0 auto}
    .mq-drawer-head h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .mq-drawer-head p{margin:3px 0 0;font-size:11px;color:var(--muted)}
    .mq-icon-button{margin-left:auto;width:32px;height:32px;border-radius:9px;border:1px solid var(--line);background:#f7faf8;color:var(--muted);cursor:pointer;flex:0 0 auto}
    .mq-drawer-body{flex:1;overflow:auto;padding:16px 18px 26px;display:flex;flex-direction:column;gap:16px}
    .mq-panel{border:1px solid var(--line);border-radius:13px;padding:13px 14px;background:#fff}
    .mq-panel h4{margin:0 0 9px;font-size:10px;letter-spacing:1.1px;text-transform:uppercase;color:var(--green);font-weight:900}
    .mq-kv{display:grid;grid-template-columns:140px minmax(0,1fr);gap:8px;font-size:12px;padding:5px 0;border-bottom:1px solid #edf1ee}
    .mq-kv:last-child{border-bottom:0}
    .mq-kv span{color:var(--muted);font-weight:700;font-size:10px;padding-top:2px;overflow-wrap:anywhere}
    .mq-kv strong{font-weight:700;overflow-wrap:anywhere}
    .mq-evidence{display:flex;flex-wrap:wrap;gap:8px}
    .mq-evidence a,.mq-evidence-btn{font-size:11px;font-weight:800;color:var(--green);text-decoration:none;border:1px solid #cfe6d9;border-radius:9px;padding:7px 11px;background:#f4faf7;cursor:pointer;font-family:inherit}
    .mq-evidence a:hover,.mq-evidence-btn:hover{border-color:var(--green);background:#eef8f2}
    .mq-answers{display:flex;flex-direction:column;gap:10px}
    .mq-answer{border:1px solid #e8efe9;border-radius:11px;padding:10px 12px;background:#fbfdfb}
    .mq-answer.is-risk{border-color:#f0c9a8;background:#fff8f1}
    .mq-answer.is-empty{opacity:.7}
    .mq-answer-ph{font-size:11px;color:var(--muted);font-weight:700;display:flex;gap:7px;flex-wrap:wrap;align-items:center}
    .mq-answer-value{font-size:12.5px;font-weight:700;margin-top:5px;overflow-wrap:anywhere;white-space:pre-wrap}
    .mq-answer-flag{font-size:9px;font-weight:900;letter-spacing:.5px;text-transform:uppercase;border-radius:999px;padding:2px 7px;background:#fdeccd;color:#8a5a09}
    .mq-drawer-foot{display:flex;justify-content:flex-end;align-items:center;gap:9px;padding:13px 18px;border-top:1px solid var(--line);background:#fbfdfb;flex-wrap:wrap}
    .mq-drawer-foot .mq-foot-note{margin-right:auto;font-size:10px;color:var(--muted);max-width:300px;line-height:1.45}
    .mq-modal{position:fixed;inset:0;z-index:50;display:grid;place-items:center;padding:18px}
    .mq-modal-backdrop{position:absolute;inset:0;background:rgba(11,32,23,.5);backdrop-filter:blur(3px)}
    .mq-modal-card{position:relative;width:min(460px,100%);background:#fff;border-radius:16px;padding:18px;box-shadow:0 24px 60px rgba(9,34,23,.3);display:flex;flex-direction:column;gap:12px}
    .mq-modal-card h3{margin:0;font-size:16px;letter-spacing:-.3px}
    .mq-modal-card p{margin:0;font-size:12px;color:var(--muted);line-height:1.55}
    .mq-modal-card .field{gap:5px}
    .mq-modal-card select,.mq-modal-card textarea,.mq-modal-card input{width:100%}
    .mq-modal-foot{display:flex;justify-content:flex-end;gap:8px;margin-top:4px}
    .mq-toast{position:fixed;right:20px;bottom:20px;z-index:60;background:#0f3b29;color:#eaf7ef;padding:11px 16px;border-radius:12px;font-size:12px;font-weight:700;box-shadow:0 14px 30px rgba(10,40,27,.28);max-width:360px}
    .mq-toast.is-error{background:#7d1d18}
    [hidden]{display:none !important}
    @media(max-width:760px){
        .mq-item{grid-template-columns:38px minmax(0,1fr);gap:10px}
        .mq-avatar{width:38px;height:38px;border-radius:11px;font-size:12px}
        .mq-item-side{grid-column:1/-1;flex-direction:row;justify-content:space-between;align-items:center;text-align:left}
        .mq-kv{grid-template-columns:1fr;gap:2px}
        .mq-drawer-panel{width:100%}
        .mq-filters{width:100%}
        .mq-filters label{flex:1 1 44%}
    }
</style>
@endpush
