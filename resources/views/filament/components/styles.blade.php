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
.bb-ok{color:rgb(5 150 105);font-weight:700}.bb-bad{color:rgb(225 29 72);font-weight:700}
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
</style>
