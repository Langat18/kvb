<style nonce="<?= \VetBoard\Csp::nonce() ?>">
.pp { --ink:#1e293b; --muted:#64748b; --line:#e2e8f0; --soft:#f8fafc; --ok:#15803d; --ok-bg:#ecfdf3; --warn:#a16207; --warn-bg:#fffbeb; --warn-line:#fde68a; --bad:#b91c1c; --bad-bg:#fef2f2; --brand:var(--kvb-green-dark,#14532d); color:var(--ink); font-size:.9rem; line-height:1.5; max-width:1100px; }
.pp *, .pp *::before, .pp *::after { box-sizing:border-box; }
.pp-head { display:flex; justify-content:space-between; align-items:flex-start; gap:1rem; flex-wrap:wrap; margin-bottom:1.25rem; }
.pp-head h1 { margin:0; font-size:1.5rem; font-weight:700; letter-spacing:-.01em; }
.pp-sub { margin:.2rem 0 0; color:var(--muted); font-size:.85rem; }
.pp-sub b { color:var(--ink); font-weight:600; }
.pp-card { background:#fff; border:1px solid var(--line); border-radius:12px; margin-bottom:1rem; overflow:hidden; }
.pp-btn { display:inline-flex; align-items:center; gap:.4rem; padding:.5rem .95rem; border-radius:8px; border:1px solid var(--line); background:#fff; color:var(--ink); font:inherit; font-size:.85rem; font-weight:600; text-decoration:none; cursor:pointer; }
.pp-btn:hover { background:var(--soft); }
.pp-btn.primary { background:var(--brand); border-color:var(--brand); color:#fff; }
.pp-btn.primary:hover { filter:brightness(1.1); }
.pp-btn[disabled] { opacity:.5; cursor:not-allowed; }
.pp-note { color:var(--muted); font-size:.8rem; }
.pp-flash { padding:.75rem 1rem; border-radius:10px; margin-bottom:1rem; border:1px solid var(--line); }
.pp-flash.ok { background:var(--ok-bg); color:var(--ok); } .pp-flash.warn { background:var(--warn-bg); border-color:var(--warn-line); color:var(--warn); }
.pp-steps { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); }
.pp-step { padding:1.1rem 1.25rem; border-right:1px solid var(--line); display:flex; flex-direction:column; gap:.5rem; }
.pp-step:last-child { border-right:0; }
.pp-step .k { font-size:.7rem; font-weight:600; letter-spacing:.06em; text-transform:uppercase; color:var(--muted); }
.pp-step .big { font-size:1.35rem; font-weight:700; font-variant-numeric:tabular-nums; line-height:1.2; }
.pp-step .actions { margin-top:auto; display:flex; gap:.5rem; flex-wrap:wrap; align-items:center; }
.pp-bar { height:6px; background:#e2e8f0; border-radius:99px; overflow:hidden; } .pp-bar > i { display:block; height:100%; background:var(--brand); width:0; transition:width .2s; }
.pp-confirm { display:flex; gap:.5rem; align-items:flex-start; font-size:.8rem; color:#334155; }
.pp-confirm { font-weight:400; } .pp-confirm span { font-weight:400; } .pp-confirm input { margin-top:.2rem; width:auto; flex:none; }
.pp-blockers { margin:0; padding:0; list-style:none; color:var(--warn); font-size:.8rem; }
.pp-bar-t { display:flex; gap:.75rem; flex-wrap:wrap; align-items:center; justify-content:space-between; padding:.8rem 1.1rem; border-bottom:1px solid var(--line); background:var(--soft); }
.pp-chips { display:flex; gap:.4rem; flex-wrap:wrap; }
.pp-chip { text-decoration:none; padding:.3rem .7rem; border-radius:99px; border:1px solid var(--line); background:#fff; font:inherit; font-size:.78rem; font-weight:600; color:var(--muted); cursor:pointer; }
.pp-chip.on { background:var(--brand); border-color:var(--brand); color:#fff; }
.pp-find { display:flex; align-items:center; gap:.4rem; flex-wrap:wrap; }
.pp-search { width:min(260px,100%); padding:.42rem .7rem; border:1px solid var(--line); border-radius:8px; font:inherit; font-size:.85rem; }
.pp-scroll { max-height:560px; overflow:auto; }
.pp-table { width:100%; border-collapse:separate; border-spacing:0; font-size:.86rem; }
.pp-table th { position:sticky; top:0; background:#fff; text-align:left; padding:.55rem 1rem; font-size:.7rem; font-weight:600; letter-spacing:.06em; text-transform:uppercase; color:var(--muted); border-bottom:1px solid var(--line); }
.pp-table td { padding:.5rem 1rem; border-bottom:1px solid #f1f5f9; }
.pp-table .n { text-align:right; font-variant-numeric:tabular-nums; }
.pp-mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; }
.pp-badge { display:inline-block; padding:.1rem .55rem; border-radius:99px; font-size:.72rem; font-weight:600; background:var(--warn-bg); color:var(--warn); }
.pp-badge.st-ready, .pp-badge.st-sent { background:var(--ok-bg); color:var(--ok); } .pp-badge.st-excluded { background:var(--bad-bg); color:var(--bad); }
.pp-cands { margin-top:.35rem; display:flex; flex-direction:column; gap:.3rem; }
.pp-cand { display:flex; gap:.5rem; align-items:flex-start; font-weight:400; font-size:.82rem; cursor:pointer; }
.pp-cand input { width:auto; margin-top:.2rem; flex:none; }
.pp-cand em { font-style:normal; font-size:.72rem; font-weight:600; padding:.05rem .45rem; border-radius:99px; background:var(--warn-bg); color:var(--warn); margin-left:.25rem; }
.pp-cand em.g { background:var(--ok-bg); color:var(--ok); } .pp-cand em.r { background:var(--bad-bg); color:var(--bad); }
.pp-approve { display:flex; gap:.75rem; align-items:center; padding:.7rem 1.1rem; border-bottom:1px solid var(--line); background:#fffbeb; }
.pp [hidden] { display:none !important; }
.pp-man { display:flex; gap:.4rem; margin-top:.4rem; align-items:center; }
.pp-man input { width:9rem; padding:.3rem .55rem; border:1px solid var(--line); border-radius:6px; font:inherit; font-size:.8rem; }
.pp-man .pp-btn { padding:.3rem .65rem; font-size:.78rem; }
.pp-man .pp-note { font-size:.75rem; }
.pp-empty { padding:2rem; text-align:center; color:var(--muted); }
@media (max-width:760px) { .pp-steps { grid-template-columns:1fr; } .pp-step { border-right:0; border-bottom:1px solid var(--line); } .pp-table th:nth-child(3), .pp-table td:nth-child(3) { display:none; } }
@media print { .pp-steps, .pp-search, .pp-chips, .pp-head a { display:none; } .pp-scroll { max-height:none; } }
.pp-badge.st-retracted { background:#f1f5f9; color:var(--muted); }
.pp-row-link { margin-left:.5rem; font-size:.78rem; font-weight:600; color:var(--bad); text-decoration:none; }
.pp-row-link:hover { text-decoration:underline; }
.pp-form { padding:1.1rem 1.25rem; display:flex; flex-direction:column; gap:.75rem; border-bottom:1px solid var(--line); }
.pp-form label.pp-lab { font-weight:600; font-size:.82rem; }
.pp-form textarea { width:100%; min-height:3.6rem; padding:.55rem .7rem; border:1px solid var(--line); border-radius:8px; font:inherit; font-size:.88rem; }
.pp-btn.danger { background:var(--bad); border-color:var(--bad); color:#fff; }
.pp-btn.danger:hover { filter:brightness(1.1); }
.pp-check { width:2rem; }
.pp-check input { width:auto; }
</style>
