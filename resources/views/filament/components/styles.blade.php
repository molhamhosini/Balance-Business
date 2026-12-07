<style>
/* Current fiscal year badge in the top bar */
.bb-fy{display:inline-flex;align-items:center;gap:6px;border-radius:8px;padding:4px 10px;font-size:12px;font-weight:600;background:rgb(240 253 250);color:rgb(15 118 110);border:1px solid rgb(153 209 203);white-space:nowrap}
.bb-fy.closed{background:rgb(249 250 251);color:rgb(75 85 99);border-color:rgb(229 231 235)}
@media (max-width:640px){.bb-fy{display:none}}
/* Document status bar (draft → posted → cancelled), shown at the top right of every document */
.bb-statusbar{display:flex;flex-wrap:wrap;gap:0;justify-content:flex-end}
.bb-statusbar span{position:relative;padding:6px 18px 6px 22px;font-size:13px;font-weight:600;background:rgb(241 245 249);color:rgb(100 116 139);clip-path:polygon(0 0,calc(100% - 10px) 0,100% 50%,calc(100% - 10px) 100%,0 100%,10px 50%);margin-inline-start:-6px}
[dir=rtl] .bb-statusbar span{clip-path:polygon(10px 0,100% 0,calc(100% - 10px) 50%,100% 100%,10px 100%,0 50%)}
.bb-statusbar span.on{background:rgb(15 118 110);color:#fff}
.bb-statusbar span.bad{background:rgb(225 29 72);color:#fff}
.dark .bb-statusbar span{background:rgb(30 41 59);color:rgb(148 163 184)}
.dark .bb-statusbar span.on{background:rgb(20 184 166);color:#042f2e}
/* Smart buttons */
.bb-smart{display:flex;flex-wrap:wrap;gap:8px}
.bb-smart a{display:flex;align-items:center;gap:8px;border:1px solid rgb(226 232 240);border-radius:8px;padding:6px 12px;font-size:13px;color:inherit;min-width:140px}
.bb-smart a:hover{background:rgb(240 253 250);border-color:rgb(15 118 110)}
.bb-smart b{display:block;font-size:15px}
.dark .bb-smart a{border-color:rgb(51 65 85)}
.dark .bb-smart a:hover{background:rgb(4 47 46)}
/* Chatter-style activity log */
.bb-chatter{display:flex;flex-direction:column;gap:14px}
.bb-chatter .msg{display:grid;grid-template-columns:34px 1fr;gap:10px}
.bb-chatter .av{width:34px;height:34px;border-radius:50%;background:rgb(204 251 241);color:rgb(15 118 110);display:grid;place-items:center;font-weight:700}
.bb-chatter .meta{font-size:12px;color:rgb(100 116 139)}
.bb-chatter .what{font-size:14px}
.bb-chatter .chg{font-size:12px;color:rgb(71 85 105);margin-top:2px}
/* Report tables */
.bb-report{width:100%;border-collapse:collapse;font-size:14px;font-variant-numeric:tabular-nums}
.bb-report th,.bb-report td{padding:7px 10px;border-bottom:1px solid rgb(226 232 240);text-align:start;white-space:nowrap}
.bb-report th{font-weight:600;color:rgb(71 85 105);background:rgb(248 250 252)}
.bb-report td.n,.bb-report th.n{text-align:end}
.bb-report tr.total td{font-weight:700;border-top:2px solid currentColor}
.bb-report tr.head td{font-weight:700;background:rgb(240 253 250)}
.bb-report a{color:rgb(15 118 110)}
.dark .bb-report th{background:rgb(15 23 42);color:rgb(148 163 184)}
.dark .bb-report th,.dark .bb-report td{border-color:rgb(51 65 85)}
.dark .bb-report tr.head td{background:rgb(4 47 46)}
.bb-scroll{overflow-x:auto}
.bb-ok{color:rgb(5 150 105);font-weight:700}.bb-bad{color:rgb(225 29 72);font-weight:700}.bb-warn{color:rgb(217 119 6);font-weight:700}
/* Denser lists, closer to a classic ERP */
.fi-ta-text{padding-top:.45rem!important;padding-bottom:.45rem!important}
.fi-ta-header-cell{padding-top:.6rem!important;padding-bottom:.6rem!important}
/* Invoice totals (Odoo-like, aligned to the end) */
.bb-totals{margin-inline-start:auto;max-width:340px;display:flex;flex-direction:column;gap:4px;font-variant-numeric:tabular-nums}
.bb-totals div{display:flex;justify-content:space-between;gap:24px;font-size:14px}
.bb-totals .grand{border-top:2px solid currentColor;padding-top:6px;font-size:17px}
.bb-totals .due b{color:rgb(225 29 72)}
.bb-aging td.late{color:rgb(225 29 72)}
/* Letterhead (logo + company) shown only when a page is printed; panel chrome hidden on paper. */
.bb-letterhead{display:none}
@media print{
  .bb-letterhead{display:flex;align-items:center;gap:14px;border-bottom:3px solid #0f766e;padding-bottom:10px;margin-bottom:14px;font-size:12px;color:#111}
  .bb-letterhead img{max-height:64px;max-width:170px}
  .bb-letterhead-name{font-size:18px;font-weight:700}
  .fi-sidebar,.fi-topbar,.fi-header-actions,.fi-breadcrumbs,.fi-sidebar-close-overlay{display:none!important}
  .fi-main-ctn{margin:0!important;padding:0!important}
  .fi-main{max-width:none!important;padding:0!important}
}
/* page title (e.g. "Sales invoice INV-2026-00004") stays on one line; the buttons wrap below it when space is short */
@media (min-width:768px){ .fi-header{flex-wrap:wrap;row-gap:.75rem} }
.fi-header-heading{white-space:nowrap}
.fi-header .fi-ac{flex-wrap:wrap}
.fi-header > .shrink-0{flex-shrink:1;min-width:0;max-width:100%}
.fi-breadcrumbs li{white-space:nowrap}
.bb-chat{display:flex;gap:1rem;height:calc(100vh - 13rem);min-height:26rem}
.bb-chat-list{width:16rem;flex-shrink:0;overflow-y:auto;background:#fff;border-radius:.75rem;box-shadow:0 1px 2px rgba(0,0,0,.06);padding:.5rem;border:1px solid rgb(var(--gray-200))}
.bb-chat-conv{display:flex;align-items:center;gap:.5rem;width:100%;padding:.6rem .7rem;border-radius:.5rem;text-align:start;font-size:.9rem;color:rgb(var(--gray-800))}
.bb-chat-conv:hover{background:rgb(var(--gray-50))}
.bb-chat-conv.active{background:rgb(var(--primary-50));color:rgb(var(--primary-700));font-weight:600}
.bb-chat-conv.muted{color:rgb(var(--gray-500))}
.bb-chat-badge{margin-inline-start:auto;background:rgb(var(--danger-600));color:#fff;border-radius:999px;font-size:.7rem;padding:0 .45rem;line-height:1.3rem;min-width:1.3rem;text-align:center}
.bb-chat-sep{font-size:.75rem;color:rgb(var(--gray-500));padding:.75rem .7rem .25rem}
.bb-chat-main{flex:1;display:flex;flex-direction:column;min-width:0;background:#fff;border-radius:.75rem;border:1px solid rgb(var(--gray-200));overflow:hidden}
.bb-chat-head{padding:.8rem 1rem;font-weight:700;border-bottom:1px solid rgb(var(--gray-200))}
.bb-chat-msgs{flex:1;overflow-y:auto;padding:1rem;display:flex;flex-direction:column;gap:.5rem;background:rgb(var(--gray-50))}
.bb-chat-row{display:flex;justify-content:flex-start}
.bb-chat-row.mine{justify-content:flex-end}
.bb-chat-bubble{max-width:70%;background:#fff;border:1px solid rgb(var(--gray-200));border-radius:.9rem;padding:.5rem .8rem}
.bb-chat-row.mine .bb-chat-bubble{background:rgb(var(--primary-50));border-color:rgb(var(--primary-200))}
.bb-chat-author{font-size:.75rem;font-weight:700;color:rgb(var(--primary-700));margin-bottom:.15rem}
.bb-chat-text{white-space:normal;word-break:break-word;font-size:.95rem}
.bb-chat-link{color:rgb(var(--primary-600));text-decoration:underline;word-break:break-all}
.bb-chat-img{max-width:16rem;max-height:14rem;border-radius:.5rem;margin-top:.3rem}
.bb-chat-file{display:inline-flex;align-items:center;gap:.3rem;color:rgb(var(--primary-700));font-size:.85rem;margin-top:.3rem}
.bb-chat-time{font-size:.68rem;color:rgb(var(--gray-500));margin-top:.2rem;text-align:end}
.bb-chat-form{display:flex;align-items:flex-start;gap:.5rem;padding:.6rem;border-top:1px solid rgb(var(--gray-200))}
.bb-chat-attach{cursor:pointer;padding:.55rem;color:rgb(var(--gray-500))}
.bb-chat-input{width:100%;resize:none;border:1px solid rgb(var(--gray-300));border-radius:.5rem;padding:.5rem .7rem;font-size:.95rem;min-height:2.5rem;max-height:8rem}
.bb-chat-top{position:relative;display:inline-flex;padding:.4rem;color:rgb(var(--gray-500))}
.bb-chat-top .bb-chat-badge{position:absolute;top:-.1rem;inset-inline-end:-.2rem;font-size:.62rem;line-height:1.05rem;min-width:1.05rem;padding:0 .25rem}
@media (max-width: 768px){.bb-chat{flex-direction:column;height:auto}.bb-chat-list{width:100%;max-height:12rem}.bb-chat-main{height:70vh}.bb-chat-bubble{max-width:88%}}
.dark .bb-chat-list,.dark .bb-chat-main,.dark .bb-chat-bubble{background:rgb(var(--gray-900));border-color:rgb(var(--gray-700))}
.dark .bb-chat-msgs{background:rgb(var(--gray-950))}
.bb-chatter .av.sys{background:rgb(var(--gray-100));color:rgb(var(--gray-600))}
.bb-chatter .msg.note .bb-note{background:rgb(var(--primary-50));border:1px solid rgb(var(--primary-100));border-radius:.6rem;padding:.4rem .7rem}
.bb-note-form{display:flex;align-items:flex-start;gap:.5rem;margin-bottom:.4rem}
.bb-mention{color:rgb(var(--primary-700));font-weight:600}
.bb-mention-list{position:absolute;z-index:20;inset-inline-start:0;top:100%;background:#fff;border:1px solid rgb(var(--gray-200));border-radius:.5rem;box-shadow:0 4px 12px rgba(0,0,0,.08);min-width:12rem;padding:.25rem}
.bb-mention-list button{display:block;width:100%;text-align:start;padding:.35rem .6rem;border-radius:.35rem;font-size:.9rem}
.bb-mention-list button:hover{background:rgb(var(--primary-50))}
.bb-chat-mentions{border-bottom:1px solid rgb(var(--gray-200));margin-bottom:.4rem;padding-bottom:.4rem}
/* side calculator */
[x-cloak]{display:none!important}
.bb-calc{position:fixed;z-index:45;top:4.5rem;inset-inline-end:1rem;width:19rem;max-width:calc(100vw - 2rem);max-height:calc(100vh - 5.5rem);overflow:auto;background:#fff;border:1px solid rgb(var(--gray-200));border-radius:.9rem;box-shadow:0 12px 32px rgba(15,23,42,.18);padding:.75rem}
.bb-calc-head{display:flex;align-items:center;justify-content:space-between;font-weight:600;margin-bottom:.5rem}
.bb-calc-head-actions{display:flex;gap:.25rem}
.bb-calc-head-actions button{font-size:.8rem;padding:.2rem .55rem;border-radius:.4rem;color:rgb(var(--gray-500))}
.bb-calc-head-actions button:hover{background:rgb(var(--gray-100))}
.bb-calc-screen{background:rgb(var(--gray-50));border-radius:.6rem;padding:.5rem .7rem;text-align:right;margin-bottom:.6rem}
.bb-calc-expr{font-size:.8rem;color:rgb(var(--gray-500));min-height:1.1rem;overflow-wrap:anywhere}
.bb-calc-value{font-size:1.7rem;font-weight:600;font-variant-numeric:tabular-nums;overflow-wrap:anywhere;line-height:1.25}
.bb-calc-note{font-size:.75rem;color:rgb(var(--primary-600));min-height:1rem}
.bb-calc-keys{display:grid;grid-template-columns:repeat(4,1fr);gap:.4rem}
.bb-calc-keys button{height:2.6rem;border-radius:.55rem;background:rgb(var(--gray-100));font-size:1.05rem;font-weight:500;font-variant-numeric:tabular-nums}
.bb-calc-keys button:hover{filter:brightness(.95)}
.bb-calc-keys button:active{transform:scale(.97)}
.bb-calc-keys .fn{background:rgb(var(--gray-200));font-size:.85rem}
.bb-calc-keys .fn.on{color:rgb(var(--primary-600));font-weight:700}
.bb-calc-keys .op{background:rgb(var(--primary-100));color:rgb(var(--primary-700))}
.bb-calc-keys .vat{background:rgb(var(--warning-100));color:rgb(var(--warning-700));font-size:.8rem}
.bb-calc-keys .eq{background:rgb(var(--primary-600));color:#fff}
.bb-calc-keys .wide{grid-column:span 2}
.bb-calc-history{display:flex;flex-direction:column;gap:.3rem;max-height:20rem;overflow:auto}
.bb-calc-history>button{display:flex;flex-direction:column;align-items:flex-end;padding:.4rem .6rem;border-radius:.5rem;background:rgb(var(--gray-50))}
.bb-calc-history>button:hover{background:rgb(var(--primary-50))}
.bb-calc-history .e{font-size:.78rem;color:rgb(var(--gray-500))}
.bb-calc-history .r{font-weight:600;font-variant-numeric:tabular-nums}
.bb-calc-history p{font-size:.85rem;color:rgb(var(--gray-500));padding:.5rem}
.bb-calc-history .clear{font-size:.8rem;color:rgb(var(--danger-600));padding:.3rem}
.bb-calc-expr,.bb-calc-value,.bb-calc-history .e,.bb-calc-history .r{direction:ltr;unicode-bidi:isolate}
.bb-calc-hint{font-size:.7rem;color:rgb(var(--gray-400));margin-top:.5rem;line-height:1.4}
.dark .bb-calc{background:rgb(var(--gray-900));border-color:rgb(var(--gray-700))}
.dark .bb-calc-screen,.dark .bb-calc-history>button{background:rgb(var(--gray-800))}
.dark .bb-calc-keys button{background:rgb(var(--gray-800))}
.dark .bb-calc-keys .fn{background:rgb(var(--gray-700))}
.dark .bb-calc-keys .op{background:rgb(var(--primary-950));color:rgb(var(--primary-300))}
.dark .bb-calc-keys .vat{background:rgb(var(--warning-950));color:rgb(var(--warning-300))}
.dark .bb-calc-keys .eq{background:rgb(var(--primary-600))}
.dark .bb-calc-head-actions button:hover{background:rgb(var(--gray-800))}
@media print{.bb-calc{display:none!important}}
</style>
