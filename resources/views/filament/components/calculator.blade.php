{{-- Side calculator: opened from the top bar button, kept open and filled across page changes (@persist). --}}
@php
    $vatRate = (float) (\App\Models\TaxCode::where('company_id', \Filament\Facades\Filament::getTenant()?->id)->where('type', 'standard')->where('is_active', true)->value('rate') ?? 5);
@endphp
@persist('bb-calculator')
<script>
    window.bbCalc ??= function (vatRate) {
        const OPS = '+-*/';
        const round = (x) => Math.round(x * 1e10) / 1e10;
        return {
            open: false, tab: 'keys', tokens: [], cur: '', result: null, last: '', note: '', copied: false,
            memory: 0, history: [], vatRate,
            init() {
                try { this.history = JSON.parse(localStorage.getItem('bb-calc-history') || '[]'); } catch (e) { this.history = []; }
                try { this.memory = parseFloat(localStorage.getItem('bb-calc-memory') || '0') || 0; } catch (e) {}
            },
            save() {
                try { localStorage.setItem('bb-calc-history', JSON.stringify(this.history.slice(0, 30))); localStorage.setItem('bb-calc-memory', String(this.memory)); } catch (e) {}
            },
            toggle() { this.open = ! this.open; },
            fmt(n) {
                if (n === null || n === undefined || n === '' || ! isFinite(n)) return n === Infinity || n === -Infinity ? '∞' : (n ?? '');
                return Number(n).toLocaleString('en-US', { maximumFractionDigits: 10 });
            },
            fmtCur(s) {
                if (s === '' || s === '-') return s;
                const [i, d] = s.split('.');
                const neg = i.startsWith('-');
                const int = Number(neg ? i.slice(1) : i || '0').toLocaleString('en-US');
                return (neg ? '-' : '') + int + (d !== undefined ? '.' + d : '');
            },
            exprText() {
                if (! this.tokens.length && this.cur === '' && this.result !== null) return this.last;
                return this.tokens.map(t => typeof t === 'object' ? this.fmt(t.n) + (t.p ? '%' : '') : { '*': '×', '/': '÷', '-': '−', '+': '+' }[t]).join(' ');
            },
            valueText() {
                if (this.cur !== '') return this.fmtCur(this.cur);
                if (this.result !== null) return this.fmt(this.result);
                const live = this.evaluate(this.tokens, true);
                return live === null ? '0' : this.fmt(live);
            },
            // the number being typed, or the last result, as a value
            current() { return this.cur !== '' && this.cur !== '-' ? parseFloat(this.cur) : this.result; },
            pushCur() {
                if (this.cur !== '' && this.cur !== '-') this.tokens.push({ n: parseFloat(this.cur) });
                this.cur = '';
            },
            digit(d) {
                if (this.result !== null && this.cur === '') { this.tokens = []; this.result = null; this.note = ''; }
                if (this.cur === '0') this.cur = '';
                if (this.cur.replace(/[-.]/g, '').length >= 15) return;
                this.cur += d;
            },
            dot() {
                if (this.result !== null && this.cur === '') { this.tokens = []; this.result = null; }
                if (! this.cur.includes('.')) this.cur = (this.cur === '' || this.cur === '-' ? this.cur + '0' : this.cur) + '.';
            },
            op(o) {
                this.note = '';
                if (this.cur === '' && this.result !== null && ! this.tokens.length) { this.tokens = [{ n: this.result }]; }
                this.result = null;
                this.pushCur();
                if (! this.tokens.length) { if (o === '-') this.cur = '-'; return; }
                const last = this.tokens[this.tokens.length - 1];
                if (typeof last === 'string') this.tokens[this.tokens.length - 1] = o; else this.tokens.push(o);
            },
            percent() {
                if (this.cur === '' && this.result !== null && ! this.tokens.length) this.tokens = [{ n: this.result }], this.result = null;
                this.pushCur();
                const last = this.tokens[this.tokens.length - 1];
                if (last && typeof last === 'object') last.p = true;
            },
            negate() {
                if (this.cur !== '') { this.cur = this.cur.startsWith('-') ? this.cur.slice(1) : '-' + this.cur; return; }
                if (this.result !== null) { this.result = -this.result; }
            },
            back() {
                if (this.cur !== '') { this.cur = this.cur.slice(0, -1); return; }
                if (this.result !== null) { this.result = null; this.tokens = []; this.note = ''; return; }
                const last = this.tokens.pop();
                if (last && typeof last === 'object' && ! last.p) this.cur = String(last.n);
            },
            clearAll() { this.tokens = []; this.cur = ''; this.result = null; this.note = ''; this.last = ''; },
            // × and ÷ before + and −. "a + b%" adds b percent of a; a lone "b%" is b ÷ 100.
            evaluate(tokens, partial = false) {
                const t = [...tokens];
                if (partial && typeof t[t.length - 1] === 'string') t.pop();
                if (! t.length) return null;
                const terms = [{ sign: 1, f: [] }];
                let mul = '*';
                for (const x of t) {
                    if (x === '+' || x === '-') { terms.push({ sign: x === '-' ? -1 : 1, f: [] }); mul = '*'; }
                    else if (typeof x === 'string') mul = x;
                    else terms[terms.length - 1].f.push({ n: x.n, p: !! x.p, op: mul });
                }
                let sum = 0;
                terms.forEach((m, i) => {
                    if (! m.f.length) return;
                    if (m.f.length === 1 && m.f[0].p) { sum += m.sign * (i === 0 ? m.f[0].n / 100 : sum * m.f[0].n / 100); return; }
                    let v = null;
                    for (const f of m.f) {
                        const n = f.p ? f.n / 100 : f.n;
                        v = v === null ? n : (f.op === '/' ? v / n : v * n);
                    }
                    sum += m.sign * v;
                });
                return round(sum);
            },
            equals() {
                this.pushCur();
                if (! this.tokens.length) return;
                if (typeof this.tokens[this.tokens.length - 1] === 'string') this.tokens.pop();
                const r = this.evaluate(this.tokens);
                if (r === null) return;
                const e = this.exprText();
                this.log(e, r);
                this.result = r; this.tokens = []; this.note = ''; this.last = e + ' =';
            },
            vat(dir) {
                this.pushCur();
                let base = this.tokens.length ? this.evaluate(this.tokens, true) : this.result;
                if (base === null) return;
                const rate = this.vatRate / 100;
                const r = round(dir > 0 ? base * (1 + rate) : base / (1 + rate));
                const tax = round(Math.abs(r - base));
                const label = this.fmt(base) + (dir > 0 ? ' + ' : ' − ') + '\u2068' + @js(__('VAT')) + '\u2069 ' + this.vatRate + '%';
                this.log(label, r);
                this.last = label + ' =';
                this.note = (dir > 0 ? @js(__('VAT added')) : @js(__('VAT included'))) + ': ' + this.fmt(tax) + (dir > 0 ? '' : ' · ' + @js(__('Before VAT')) + ': ' + this.fmt(r));
                this.result = r; this.tokens = []; this.cur = '';
            },
            log(e, r) { this.history.unshift({ e, r }); this.history = this.history.slice(0, 30); this.save(); },
            reuse(h) { this.clearAll(); this.result = h.r; this.last = h.e + ' ='; this.tab = 'keys'; },
            memValue() { const c = this.current(); return c ?? this.evaluate(this.tokens, true) ?? 0; },
            memAdd(s) { this.memory = round(this.memory + s * this.memValue()); this.note = 'M = ' + this.fmt(this.memory); this.save(); },
            memRecall() { if (this.result !== null && this.cur === '' && ! this.tokens.length) this.result = null; this.cur = String(this.memory); },
            memClear() { this.memory = 0; this.note = ''; this.save(); },
            copy() {
                const v = this.cur !== '' ? this.cur : String(this.result ?? this.evaluate(this.tokens, true) ?? 0);
                try { navigator.clipboard.writeText(v); this.copied = true; setTimeout(() => this.copied = false, 1200); } catch (e) {}
            },
            key(e) {
                if (! this.open || e.ctrlKey || e.metaKey || e.altKey) return;
                const a = document.activeElement;
                if (a && a !== document.body && ! this.$root.contains(a) && (a.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(a.tagName))) return;
                const k = e.key;
                if (k === 'Escape') { this.open = false; }
                else if (/^[0-9]$/.test(k)) this.digit(k);
                else if (k === '.' || k === ',') this.dot();
                else if (OPS.includes(k)) this.op(k);
                else if (k === 'x' || k === 'X') this.op('*');
                else if (k === '%') this.percent();
                else if (k === 'Enter' || k === '=') this.equals();
                else if (k === 'Backspace') this.back();
                else if (k === 'Delete') this.clearAll();
                else return;
                e.preventDefault();
            },
        };
    };
</script>
<div x-data="bbCalc({{ $vatRate }})" x-on:bb-calc-toggle.window="toggle()" x-on:keydown.window="key($event)" x-cloak>
    <div x-show="open" x-transition.opacity.duration.150ms class="bb-calc" role="dialog" aria-label="{{ __('Calculator') }}">
        <div class="bb-calc-head">
            <span>{{ __('Calculator') }}</span>
            <div class="bb-calc-head-actions">
                <button type="button" x-on:click="tab = tab === 'keys' ? 'history' : 'keys'" x-text="tab === 'keys' ? @js(__('History')) : @js(__('Calculator'))"></button>
                <button type="button" x-on:click="open = false" title="{{ __('Close calculator') }}" aria-label="{{ __('Close calculator') }}">✕</button>
            </div>
        </div>

        <div class="bb-calc-screen" dir="ltr">
            <div class="bb-calc-expr" x-text="exprText() || ' '"></div>
            <div class="bb-calc-value" x-text="valueText()"></div>
            <div class="bb-calc-note" x-text="note || ' '"></div>
        </div>

        <div x-show="tab === 'keys'" class="bb-calc-keys" dir="ltr">
            <button type="button" class="fn" x-on:click="memClear()" title="{{ __('Clear memory') }}">MC</button>
            <button type="button" class="fn" x-on:click="memRecall()" title="{{ __('Recall memory') }}" x-bind:class="memory !== 0 && 'on'">MR</button>
            <button type="button" class="fn" x-on:click="memAdd(1)" title="{{ __('Add to memory') }}">M+</button>
            <button type="button" class="fn" x-on:click="memAdd(-1)" title="{{ __('Subtract from memory') }}">M−</button>

            <button type="button" class="vat" x-on:click="vat(1)" title="{{ __('Add VAT') }}">+{{ __('VAT') }}</button>
            <button type="button" class="vat" x-on:click="vat(-1)" title="{{ __('Remove VAT from an amount that includes it') }}">−{{ __('VAT') }}</button>
            <button type="button" class="fn" x-on:click="copy()" title="{{ __('Copy the result') }}" x-text="copied ? '✓' : @js(__('Copy'))"></button>
            <button type="button" class="fn" x-on:click="negate()">±</button>

            <button type="button" class="fn" x-on:click="clearAll()">C</button>
            <button type="button" class="fn" x-on:click="back()">⌫</button>
            <button type="button" class="op" x-on:click="percent()">%</button>
            <button type="button" class="op" x-on:click="op('/')">÷</button>

            <template x-for="row in [['7','8','9','*'],['4','5','6','-'],['1','2','3','+']]">
                <template x-for="k in row">
                    <button type="button" x-bind:class="'0123456789'.includes(k) ? '' : 'op'" x-on:click="'0123456789'.includes(k) ? digit(k) : op(k)" x-text="{'*':'×','-':'−','+':'+'}[k] || k"></button>
                </template>
            </template>

            <button type="button" class="wide" x-on:click="digit('0')">0</button>
            <button type="button" x-on:click="dot()">.</button>
            <button type="button" class="eq" x-on:click="equals()">=</button>
        </div>

        <div x-show="tab === 'history'" class="bb-calc-history">
            <template x-for="(h, i) in history" x-bind:key="i">
                <button type="button" dir="ltr" x-on:click="reuse(h)" title="{{ __('Use this result') }}">
                    <span class="e" x-text="h.e"></span>
                    <span class="r" x-text="'= ' + fmt(h.r)"></span>
                </button>
            </template>
            <p x-show="! history.length">{{ __('No calculations yet.') }}</p>
            <button type="button" class="clear" x-show="history.length" x-on:click="history = []; save()">{{ __('Clear history') }}</button>
        </div>

        <div class="bb-calc-hint">{{ __('You can type on the keyboard: digits, + − * / %, Enter for the result, Esc to close.') }}</div>
    </div>
</div>
@endpersist
