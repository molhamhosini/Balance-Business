<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Allocation;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\ExchangeRate;
use App\Models\InvoiceLine;
use App\Models\Item;
use App\Models\Warehouse;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Money;
use App\Support\Perm;
use Illuminate\Support\Facades\DB;

/**
 * Sales and purchase invoices and their returns. Posting produces the entries in
 * requirements §3, with VAT calculated and stored per line:
 *   Sale (credit)       Dr customer (gross)   Cr revenue lines (net) + Cr output VAT
 *   Sale (cash)         Dr cash / bank        Cr revenue lines + Cr output VAT
 *   Sales return / CN   the mirror of a sale (revenue lines usually 4114 returns or 4115 discounts)
 *   Purchase            Dr expense / inventory lines + Dr input VAT    Cr supplier or cash
 *   Purchase return     the mirror of a purchase
 *   Reverse charge      Dr input VAT and Cr output VAT on the same base (self-assessed; nets to 0)
 */
class InvoiceService
{
    /** Warnings raised while posting (e.g. credit limit exceeded in "warn" mode). */
    public array $warnings = [];

    /** A quotation is valid for this many days unless the user sets "valid until". */
    public const QUOTATION_VALID_DAYS = 30;

    public function __construct(private PostingService $posting, private SequenceService $sequences, private InventoryService $inventory) {}

    /** Line amounts in fils: [net, tax, total] (reverse-charge tax is not added to the total). */
    public function lineAmounts(string|float $qty, string|float $price, ?TaxCode $code): array
    {
        // qty has 3 decimals, price 4 → product in 1e-7; convert to fils (1e-2) with half-up rounding.
        $q = $this->scaled((string) $qty, 3);
        $p = $this->scaled((string) $price, 4);
        $raw = $q * $p;
        $net = intdiv(abs($raw) + 50000, 100000) * ($raw < 0 ? -1 : 1);
        $tax = $code && in_array($code->type, ['standard', 'reverse_charge'], true) ? Money::percent($net, (string) $code->rate) : 0;
        $added = $code && $code->type === 'standard' ? $tax : 0;

        return [$net, $tax, $net + $added];
    }

    private function scaled(string $v, int $dp): int
    {
        $v = trim(str_replace(',', '', $v));
        $neg = str_starts_with($v, '-');
        [$i, $f] = array_pad(explode('.', ltrim($v, '+-'), 2), 2, '');
        $n = (int) ($i ?: '0') * (10 ** $dp) + (int) str_pad(substr($f, 0, $dp), $dp, '0');

        return $neg ? -$n : $n;
    }

    public function saveDraft(Invoice $inv, array $lines, User $user): Invoice
    {
        $this->posting->authorize($user, Perm::INVOICES_DRAFT);
        $editable = $inv->isQuotation() ? ['draft', 'sent'] : ['draft'];
        if (! Invoice::$amending && $inv->exists && ! in_array($inv->getOriginal('status'), $editable, true)) {
            throw new AccountingException($inv->isQuotation() ? __('A converted or cancelled quotation cannot be modified.') : __('A posted invoice cannot be modified. Issue a credit note instead.'));
        }
        $this->validateHeader($inv);
        if (! $lines) {
            throw new AccountingException(__('Add at least one line.'));
        }

        return DB::transaction(function () use ($inv, $lines, $user) {
            $before = $inv->exists ? $inv->getOriginal() : null;
            $inv->created_by ??= $user->id;
            $inv->status = Invoice::$amending ? 'posted' : ($inv->isQuotation() && $inv->exists ? $inv->getOriginal('status') : 'draft');
            $inv->currency = $inv->currency ?: 'AED';
            if ($inv->currency === 'AED') {
                $inv->fx_rate = 1;
            } elseif (! $inv->fx_rate || (float) $inv->fx_rate === 1.0) {
                $inv->fx_rate = ExchangeRate::rateFor($inv->company_id, $inv->currency, $inv->date->toDateString());
            }
            $rate = (float) $inv->fx_rate;
            $defaultWh = Warehouse::where('company_id', $inv->company_id)->where('branch_id', $inv->branch_id)->orderBy('id')->value('id')
                ?? Warehouse::where('company_id', $inv->company_id)->orderBy('id')->value('id');
            if (! $inv->due_date) {
                $inv->due_date = $inv->date->copy()->addDays($inv->isQuotation() ? self::QUOTATION_VALID_DAYS : $inv->party->payment_terms_days);
            }
            if ($inv->isQuotation() && blank($inv->number)) {
                $inv->number = $this->sequences->next($inv->company_id, Invoice::PREFIX[$inv->kind], (int) $inv->date->format('Y'));
            }
            if ($inv->kind === 'purchase' && blank($inv->supplier_invoice_number)) {
                $inv->supplier_invoice_number = $this->sequences->nextSupplierInvoice($inv->company_id, (int) $inv->date->format('Y'));
            }
            $inv->save();
            $inv->lines()->delete();
            $sub = $taxTotal = $base = 0;
            foreach (array_values($lines) as $i => $l) {
                $item = ! empty($l['item_id']) ? Item::where('company_id', $inv->company_id)->find($l['item_id']) : null;
                if ($item) {
                    $l['unit'] = ($l['unit'] ?? null) ?: $item->unit;
                    $l['description'] = ($l['description'] ?? null) ?: $item->name_ar;
                    $l['account_id'] = ($inv->isSale() || ! $item->isStock()) ? (($l['account_id'] ?? null) ?: $this->itemAccount($inv, $item)) : $this->itemAccount($inv, $item);
                    $l['warehouse_id'] = $item->isStock() ? (($l['warehouse_id'] ?? null) ?: $defaultWh) : null;
                    if (! array_key_exists('tax_code_id', $l)) {
                        $l['tax_code_id'] = $inv->party->tax_code_id ?? $item->tax_code_id;
                    }
                }
                if (empty($l['account_id'])) {
                    throw new AccountingException(__('Line :n: choose an item or an account.', ['n' => $i + 1]));
                }
                $l['tax_code_id'] = array_key_exists('tax_code_id', $l) ? $l['tax_code_id'] : $inv->party->tax_code_id; // party's tax classification by default
                $code = ! empty($l['tax_code_id']) ? TaxCode::find($l['tax_code_id']) : null;
                if ($code && $code->type === 'reverse_charge' && $inv->isSale()) {
                    throw new AccountingException(__('Reverse charge applies to purchases only.'));
                }
                [$net, $tax, $total] = $this->lineAmounts($l['quantity'] ?? 1, $l['unit_price'] ?? 0, $code);
                if ($net <= 0) {
                    throw new AccountingException(__('Line :n: quantity and price must be greater than zero.', ['n' => $i + 1]));
                }
                InvoiceLine::create([
                    'invoice_id' => $inv->id, 'item_id' => $item?->id, 'warehouse_id' => $l['warehouse_id'] ?? null,
                    'lot_id' => $item?->tracksLots() ? (($l['lot_id'] ?? null) ?: null) : null,
                    'lot_no' => $item?->tracksLots() ? (trim((string) ($l['lot_no'] ?? '')) ?: null) : null,
                    'production_date' => $item?->tracksLots() ? (($l['production_date'] ?? null) ?: null) : null,
                    'expiry_date' => $item?->tracksLots() ? (($l['expiry_date'] ?? null) ?: null) : null,
                    'account_id' => $l['account_id'], 'description' => ($l['description'] ?? null) ?: '-',
                    'quantity' => $l['quantity'] ?? 1, 'unit' => $l['unit'] ?? null, 'unit_factor' => $item ? $item->factorOf($l['unit'] ?? null) : 1,
                    'unit_price' => $l['unit_price'] ?? 0, 'cost_center_id' => $l['cost_center_id'] ?? null,
                    'tax_code_id' => $code?->id, 'net' => Money::fromCents($net), 'tax' => Money::fromCents($tax), 'total' => Money::fromCents($total), 'sort' => $i,
                ]);
                $sub += $net;
                $taxTotal += $total - $net;
                $base += (int) round($net * $rate) + (int) round(($total - $net) * $rate);
            }
            $inv->forceFill(['subtotal' => Money::fromCents($sub), 'tax_total' => Money::fromCents($taxTotal), 'total' => Money::fromCents($sub + $taxTotal), 'base_total' => Money::fromCents($base)])->saveQuietly();
            AuditLog::record($before ? (Invoice::$amending ? 'amended' : 'updated') : 'created', $inv, $before ? array_intersect_key($before, array_flip(['date', 'party_id', 'total'])) : null, $inv->only(['date', 'party_id', 'total']));

            return $inv->fresh();
        });
    }

    /** Account an item line posts to: sales account on sales, inventory (stock) or expense (service) on purchases. */
    private function itemAccount(Invoice $inv, Item $item): ?int
    {
        if ($inv->isSale()) {
            return $item->sales_account_id;
        }

        return $item->isStock() ? ($item->inventory_account_id ?? $inv->company->systemAccount('inventory')?->id) : $item->purchase_account_id;
    }

    private function validateHeader(Invoice $inv): void
    {
        $party = $inv->party;
        if (! $party || $party->company_id !== $inv->company_id) {
            throw new AccountingException(__('Choose a customer or supplier of this company.'));
        }
        if ($party->type !== $inv->partyType()) {
            throw new AccountingException($inv->isSale() ? __('Sales documents need a customer.') : __('Purchase documents need a supplier.'));
        }
        if ($party->has_branches) {
            throw new AccountingException(__(':p is a main account with branches. Choose one of its branches.', ['p' => $party->name]));
        }
        if ($inv->payment === 'cash') {
            $cash = $inv->cashAccount;
            if (! $cash || ! ($cash->is_cash || $cash->is_bank)) {
                throw new AccountingException(__('Choose a cash box or bank account.'));
            }
        }
        if ($inv->kind === 'purchase') {
            if (blank($inv->supplier_invoice_number)) {
                return; // numbered automatically when the draft is saved
            }
            $dup = Invoice::where('company_id', $inv->company_id)->where('party_id', $inv->party_id)->where('kind', 'purchase')
                ->where('supplier_invoice_number', $inv->supplier_invoice_number)->when($inv->exists, fn ($q) => $q->whereKeyNot($inv->id))->first();
            if ($dup) {
                throw new AccountingException(__('Supplier invoice :n is already recorded (:d).', ['n' => $inv->supplier_invoice_number, 'd' => $dup->display_number]));
            }
        }
        if ($inv->original_invoice_id) {
            $o = $inv->original;
            $expected = ['sale_return' => 'sale', 'purchase_return' => 'purchase'][$inv->kind] ?? null;
            if (! $o || $o->kind !== $expected || $o->party_id !== $inv->party_id || $o->status !== 'posted') {
                throw new AccountingException(__('The original invoice must be a posted invoice of the same party.'));
            }
        }
    }

    /** Enter an invoice and post it in one step; if posting is refused nothing is saved. Whoever may enter invoices may do this. */
    public function saveAndPost(Invoice $inv, array $lines, User $user): Invoice
    {
        return DB::transaction(fn () => $this->post($this->saveDraft($inv, $lines, $user), $user, onEntry: true));
    }

    public function post(Invoice $inv, User $user, bool $onEntry = false): Invoice
    {
        $this->posting->authorize($user, $onEntry ? Perm::INVOICES_DRAFT : Perm::INVOICES_POST);
        $this->warnings = [];

        return DB::transaction(function () use ($inv, $user) {
            $inv = Invoice::whereKey($inv->id)->lockForUpdate()->firstOrFail();
            if ($inv->isQuotation()) {
                throw new AccountingException(__('A quotation is not posted. Convert it to an invoice instead.'));
            }
            if ($inv->status !== 'draft') {
                throw new AccountingException(__('Only draft invoices can be posted.'));
            }
            if (! $user->canUseBranch($inv->branch)) {
                throw new AccountingException(__('You are not allowed to work on this branch.'));
            }
            $this->validateHeader($inv);
            if ($inv->lines()->count() === 0 || Money::toCents($inv->total) <= 0) {
                throw new AccountingException(__('Add at least one line.'));
            }
            $this->checkCreditLimit($inv, $user);
            if ($w = $inv->party->licenseWarning()) {
                $this->warnings[] = $w;
            }

            $entry = JournalEntry::create([
                'company_id' => $inv->company_id, 'branch_id' => $inv->branch_id, 'type' => 'invoice',
                'date' => $inv->date->toDateString(),
                'description' => __(Invoice::KINDS[$inv->kind]).' — '.$inv->party->name.($inv->supplier_invoice_number ? ' ('.$inv->supplier_invoice_number.')' : ''),
                'reference' => $inv->supplier_invoice_number,
                'source_type' => $inv->getMorphClass(), 'source_id' => $inv->id, 'created_by' => $inv->created_by,
            ]);
            $this->posting->replaceLines($entry, array_merge($this->journalLines($inv), $this->stockLines($inv, $entry->id)));
            $number = $this->sequences->next($inv->company_id, Invoice::PREFIX[$inv->kind], (int) $inv->date->format('Y'));
            $entry->forceFill(['number' => $number])->save();
            $this->posting->post($entry, $user, system: true);

            $inv->forceFill(['status' => 'posted', 'number' => $number, 'journal_entry_id' => $entry->id, 'posted_by' => $user->id, 'posted_at' => now()])->saveQuietly();
            AuditLog::record('posted', $inv, ['status' => 'draft'], ['status' => 'posted', 'number' => $number]);

            // A credit/debit note against a credit invoice settles it automatically.
            if ($inv->original && $inv->original->payment === 'credit' && $inv->payment === 'credit') {
                $amount = min($inv->baseTotalCents(), $inv->original->openCents());
                if ($amount > 0) {
                    Allocation::create(['company_id' => $inv->company_id, 'invoice_id' => $inv->original_invoice_id, 'credit_invoice_id' => $inv->id, 'amount' => Money::fromCents($amount), 'created_by' => $user->id]);
                    AuditLog::record('allocated', $inv->original, null, ['credit_note' => $number, 'amount' => Money::fromCents($amount)]);
                }
            }

            return $inv->fresh();
        });
    }

    /**
     * Edit a posted sales / purchase invoice (or return) in place: same number, and its journal entry and
     * stock moves are rebuilt from the new lines. Not allowed once sent electronically, when a posted return
     * refers to it, in a closed period, or when payments already allocated would exceed the new total.
     */
    public function amend(Invoice $inv, array $lines, User $user): Invoice
    {
        $this->posting->authorize($user, Perm::INVOICES_POST);
        $this->warnings = [];
        $orig = Invoice::findOrFail($inv->id);
        if ($orig->status !== 'posted' || $orig->isQuotation()) {
            throw new AccountingException(__('Only a posted invoice can be edited this way.'));
        }
        if (in_array($orig->einvoice_status, ['sent', 'accepted'], true)) {
            throw new AccountingException(__('This invoice was sent electronically and cannot be edited. Issue a credit note instead.'));
        }
        if (Invoice::where('original_invoice_id', $orig->id)->where('status', 'posted')->exists()) {
            throw new AccountingException(__('A return was issued against this invoice. Cancel the return before editing it.'));
        }
        $hasPayments = $orig->allocations()->whereNotNull('voucher_id')->exists();
        if ($hasPayments && ($inv->party_id != $orig->party_id || $inv->payment !== $orig->payment || $inv->currency !== $orig->currency)) {
            throw new AccountingException(__('Payments are allocated to this invoice: the party, payment method and currency cannot be changed.'));
        }
        $entry = $orig->journalEntry ?? throw new AccountingException(__('This invoice has no journal entry.'));
        if (! $user->canUseBranch($inv->branch)) {
            throw new AccountingException(__('You are not allowed to work on this branch.'));
        }

        return DB::transaction(function () use ($inv, $lines, $user, $entry, $orig) {
            Invoice::$amending = true;
            try {
                $this->inventory->removeMoves($orig);
                $inv = $this->saveDraft($inv, $lines, $user);
                if (Money::toCents($inv->total) <= 0) {
                    throw new AccountingException(__('Add at least one line.'));
                }
                if ($inv->settledCents() > $inv->baseTotalCents() && ! $inv->isReturn()) {
                    throw new AccountingException(__('Payments already allocated (:a) exceed the new total.', ['a' => Money::format($inv->settledCents())]));
                }
                $this->posting->amendPosted($entry, [
                    'date' => $inv->date->toDateString(), 'branch_id' => $inv->branch_id,
                    'description' => __(Invoice::KINDS[$inv->kind]).' — '.$inv->party->name.($inv->supplier_invoice_number ? ' ('.$inv->supplier_invoice_number.')' : ''),
                    'reference' => $inv->supplier_invoice_number,
                ], array_merge($this->journalLines($inv), $this->stockLines($inv, $entry->id)), $user, system: true);

                // A credit/debit note: its automatic settlement of the original follows the new amount.
                $auto = $inv->creditAllocations()->whereNull('voucher_id')->first();
                if ($auto && $inv->original) {
                    $auto->delete();
                    $amount = min($inv->baseTotalCents(), $inv->original->fresh()->openCents());
                    if ($amount > 0) {
                        Allocation::create(['company_id' => $inv->company_id, 'invoice_id' => $inv->original_invoice_id, 'credit_invoice_id' => $inv->id, 'amount' => Money::fromCents($amount), 'created_by' => $user->id]);
                    }
                }
            } finally {
                Invoice::$amending = false;
            }

            return $inv->fresh();
        });
    }

    private function checkCreditLimit(Invoice $inv, User $user): void
    {
        $party = $inv->party;
        $limit = Money::toCents($party->credit_limit);
        if ($inv->kind !== 'sale' || $inv->payment !== 'credit' || $limit <= 0) {
            return;
        }
        $after = $party->balance() + $inv->baseTotalCents();
        if ($after <= $limit) {
            return;
        }
        $msg = __('Credit limit of :p exceeded: balance after this invoice :b, limit :l.', ['p' => $party->name, 'b' => Money::format($after), 'l' => Money::format($limit)]);
        if ($party->credit_limit_action === 'block' && ! $user->can(Perm::CREDIT_LIMIT_OVERRIDE)) {
            throw new AccountingException($msg);
        }
        $this->warnings[] = $msg;
        AuditLog::record('credit_limit', $inv, null, ['balance_after' => Money::fromCents($after), 'limit' => $party->credit_limit]);
    }

    /** The journal lines an invoice generates. */
    public function journalLines(Invoice $inv): array
    {
        $sale = $inv->isSale();
        // +1: party side is debit (sale, purchase return); -1: party side is credit (purchase, sales return)
        $partyDebit = in_array($inv->kind, ['sale', 'purchase_return'], true);
        $dir = $sale ? 'sale' : 'purchase';
        $side = fn (int $cents, bool $debit) => $debit ? ['debit' => Money::fromCents($cents), 'credit' => 0] : ['debit' => 0, 'credit' => Money::fromCents($cents)];

        // Amounts in AED; a foreign-currency document keeps the original amount on the party line.
        $rate = (float) ($inv->fx_rate ?: 1);
        $fc = $inv->currency && $inv->currency !== 'AED' ? ['currency' => $inv->currency, 'fx_rate' => $inv->fx_rate] : [];
        $aed = fn (int $cents) => (int) round($cents * $rate);
        $lines = [];
        $total = $inv->baseTotalCents();
        $lines[] = ($inv->payment === 'cash'
            ? ['account_id' => $inv->cash_account_id]
            : ['account_id' => $inv->party->account_id, 'party_id' => $inv->party_id])
            + $side($total, $partyDebit) + ['description' => $inv->party->name] + ($fc ? $fc + ['amount_fc' => $inv->total] : []);

        $vat = []; // tax_code_id => [base, tax]
        $periodicAccount = $this->periodicPurchaseAccount($inv);
        foreach ($inv->lines()->with(['taxCode', 'item'])->get() as $l) {
            $net = $aed(Money::toCents($l->net));
            $lines[] = ['account_id' => $periodicAccount($l) ?? $l->account_id, 'description' => $l->description, 'cost_center_id' => $l->cost_center_id, 'tax_code_id' => $l->tax_code_id, 'tax_direction' => $l->tax_code_id ? $dir : null]
                + $side($net, ! $partyDebit) + ($fc ? $fc + ['amount_fc' => $l->net] : []);
            if ($l->taxCode && in_array($l->taxCode->type, ['standard', 'reverse_charge'], true)) {
                $vat[$l->tax_code_id] ??= [0, 0, $l->taxCode];
                $vat[$l->tax_code_id][0] += $net;
                $vat[$l->tax_code_id][1] += $aed(Money::toCents($l->tax));
            }
        }
        foreach ($vat as $codeId => [$base, $tax, $code]) {
            if ($tax === 0) {
                continue;
            }
            if ($code->type === 'standard') {
                $acc = $sale ? $code->output_account_id : $code->input_account_id;
                if (! $acc) {
                    throw new AccountingException(__('Tax code :c has no VAT account configured.', ['c' => $code->code]));
                }
                $lines[] = ['account_id' => $acc, 'description' => $sale ? __('Output VAT') : __('Input VAT'), 'tax_code_id' => $codeId, 'is_tax_line' => true, 'tax_base' => Money::fromCents($base), 'tax_direction' => $dir] + $side($tax, ! $partyDebit);
            } else { // reverse charge: self-assess output and recover input
                $lines[] = ['account_id' => $code->input_account_id, 'description' => __('Input VAT (reverse charge)'), 'tax_code_id' => $codeId, 'is_tax_line' => true, 'tax_base' => Money::fromCents($base), 'tax_direction' => 'purchase'] + $side($tax, ! $partyDebit);
                $lines[] = ['account_id' => $code->output_account_id, 'description' => __('Output VAT (reverse charge)'), 'tax_code_id' => $codeId, 'is_tax_line' => true, 'tax_base' => Money::fromCents($base), 'tax_direction' => 'sale'] + $side($tax, $partyDebit);
            }
        }

        return $lines;
    }

    /**
     * Stock moves of the item lines and their cost entries (requirements §3 "فاتورة بيع مع مخزون"):
     *   sale            Dr cost of sales / Cr inventory (at average cost)
     *   sales return    Dr inventory / Cr cost of sales (at the cost of the original sale)
     *   purchase        stock in at the net bill value (the line itself is posted to inventory)
     *   purchase return stock out at the bill price (the line itself credits inventory)
     */
    /**
     * Periodic inventory: a stock item bought or returned is posted to purchases / purchase returns
     * instead of the inventory account (the inventory account only moves with the closing adjustment).
     */
    private function periodicPurchaseAccount(Invoice $inv): \Closure
    {
        $c = $inv->company;
        if (! $c->isPeriodic() || $inv->isSale()) {
            return fn ($l) => null;
        }
        $inventory = \App\Models\Account::where('company_id', $c->id)->where(fn ($q) => $q->where('system_key', 'inventory')->orWhereIn('id', \App\Models\Item::where('company_id', $c->id)->whereNotNull('inventory_account_id')->select('inventory_account_id')))->pluck('id')->all();
        $target = $inv->kind === 'purchase_return' ? ($c->systemAccount('purchase_returns') ?? $c->systemAccount('cogs')) : $c->systemAccount('cogs');

        return fn ($l) => $l->item?->isStock() && $target && in_array($l->account_id, $inventory, true) ? $target->id : null;
    }

    private function stockLines(Invoice $inv, int $entryId): array
    {
        $periodic = $inv->company->isPeriodic(); // quantities and average cost still tracked; no cost entry per sale
        $out = [];
        $rate = (float) ($inv->fx_rate ?: 1);
        $date = $inv->date->toDateString();
        foreach ($inv->lines()->with(['item.company', 'warehouse'])->get() as $l) {
            if (! $l->item?->isStock()) {
                continue;
            }
            $milli = InventoryService::baseMilli($l->quantity, $l->unit_factor);
            $wh = $l->warehouse ?? throw new AccountingException(__('Choose a warehouse for :i.', ['i' => $l->item->label]));
            $invAcc = $l->item->inventory_account_id ?? $inv->company->systemAccount('inventory')?->id;
            $cogsAcc = $l->item->cogs_account_id ?? $inv->company->systemAccount('cogs')?->id;
            $desc = $l->item->name_ar.' × '.rtrim(rtrim((string) $l->quantity, '0'), '.');
            $netAed = (int) round(Money::toCents($l->net) * $rate);
            switch ($inv->kind) {
                case 'sale':
                    $cost = -Money::toCents($this->inventory->issue($l->item, $wh, $milli, $date, $inv, $entryId, $desc, null, $l->lot_id, skipExpired: true)->value);
                    $l->forceFill(['cost' => Money::fromCents($cost)])->saveQuietly();
                    if ($cost === 0 || $periodic) {
                        break;
                    }
                    $out[] = ['account_id' => $cogsAcc, 'debit' => Money::fromCents($cost), 'credit' => 0, 'description' => __('Cost of sales').' — '.$desc, 'cost_center_id' => $l->cost_center_id];
                    $out[] = ['account_id' => $invAcc, 'debit' => 0, 'credit' => Money::fromCents($cost), 'description' => __('Cost of sales').' — '.$desc];
                    $l->forceFill(['cost' => Money::fromCents($cost)])->saveQuietly();
                    break;
                case 'sale_return':
                    $orig = $inv->original?->lines()->where('item_id', $l->item_id)->whereNotNull('cost')->first();
                    $unit = $orig ? Money::toCents($orig->cost) / max(1, InventoryService::baseMilli($orig->quantity, $orig->unit_factor)) : (float) $l->item->avg_cost / 10;
                    $cost = (int) round($milli * $unit);
                    if ($cost > 0) {
                        $this->inventory->receive($l->item, $wh, $milli, $cost, $date, $inv, $entryId, $desc, $l->lot_id ?: ($l->item->tracksLots() ? $inv->original?->lines()->where('item_id', $l->item_id)->first()?->moveLotId() : null));
                    }
                    if ($cost > 0 && ! $periodic) {
                        $out[] = ['account_id' => $invAcc, 'debit' => Money::fromCents($cost), 'credit' => 0, 'description' => __('Returned to stock').' — '.$desc];
                        $out[] = ['account_id' => $cogsAcc, 'debit' => 0, 'credit' => Money::fromCents($cost), 'description' => __('Returned to stock').' — '.$desc, 'cost_center_id' => $l->cost_center_id];
                    }
                    $l->forceFill(['cost' => Money::fromCents($cost)])->saveQuietly();
                    break;
                case 'purchase':
                    $lot = $this->inventory->lotFor($l->item, $l->lot_no, $l->production_date?->toDateString(), $l->expiry_date?->toDateString(), $inv->party_id, (string) ($inv->supplier_invoice_number ?: $inv->number ?: 'P'.$inv->id), $date);
                    if ($lot && $lot !== $l->lot_id) {
                        $l->forceFill(['lot_id' => $lot])->saveQuietly();
                    }
                    $this->inventory->receive($l->item, $wh, $milli, $netAed, $date, $inv, $entryId, $desc, $lot);
                    break;
                case 'purchase_return':
                    $this->inventory->issue($l->item, $wh, $milli, $date, $inv, $entryId, $desc, $netAed, $l->lot_id);
                    break;
            }
        }

        return $out;
    }

    /** Cancel a posted invoice by reversing its entry. Not allowed once sent as an e-invoice (§5). */
    public function cancel(Invoice $inv, User $user, string $reason): Invoice
    {
        $this->posting->authorize($user, Perm::INVOICES_CANCEL);
        if (trim($reason) === '') {
            throw new AccountingException(__('A reason is required.'));
        }

        return DB::transaction(function () use ($inv, $user, $reason) {
            $inv = Invoice::whereKey($inv->id)->lockForUpdate()->firstOrFail();
            if ($inv->status !== 'posted') {
                throw new AccountingException(__('Only posted invoices can be cancelled.'));
            }
            if (in_array($inv->einvoice_status, ['sent', 'accepted'], true)) {
                throw new AccountingException(__('This invoice was sent electronically and cannot be cancelled. Issue a credit note instead.'));
            }
            if ($inv->allocations()->whereNotNull('voucher_id')->exists() || $inv->creditAllocations()->exists()) {
                throw new AccountingException(__('Remove the payments allocated to this invoice first.'));
            }
            $inv->allocations()->delete(); // credit-note links to it, if any
            $rev = $this->posting->reverse($inv->journalEntry, $user, $reason, null, system: true);
            $this->inventory->reverseMoves($inv, $rev->date->toDateString(), $rev->id);
            $inv->status = 'cancelled';
            $inv->save();
            AuditLog::record('cancelled', $inv, ['status' => 'posted'], ['status' => 'cancelled'], $reason);

            return $inv;
        });
    }

    /** Quotation: draft -> sent (also set automatically when it is emailed or sent by WhatsApp). */
    public function markQuotationSent(Invoice $q, User $user): Invoice
    {
        $this->posting->authorize($user, Perm::INVOICES_DRAFT);
        if (! $q->isQuotation() || $q->status !== 'draft') {
            return $q;
        }
        $q->status = 'sent';
        $q->save();
        AuditLog::record('quotation_sent', $q, ['status' => 'draft'], ['status' => 'sent']);

        return $q;
    }

    /** Turn a quotation into a draft sales invoice with the same lines; the quotation becomes "converted". */
    public function convertQuotation(Invoice $q, User $user): Invoice
    {
        $this->posting->authorize($user, Perm::INVOICES_DRAFT);
        if (! $q->isQuotation() || ! in_array($q->status, ['draft', 'sent'], true)) {
            throw new AccountingException(__('Only an open quotation can be converted to an invoice.'));
        }

        return DB::transaction(function () use ($q, $user) {
            $inv = $this->saveDraft(new Invoice([
                'company_id' => $q->company_id, 'branch_id' => $q->branch_id, 'kind' => $q->convertsTo(), 'payment' => $q->payment,
                'cash_account_id' => $q->payment === 'cash' ? $q->cash_account_id : null, 'currency' => $q->currency, 'fx_rate' => $q->fx_rate,
                'party_id' => $q->party_id, 'date' => now()->toDateString(), 'quotation_id' => $q->id,
                'description' => trim(($q->isPurchaseOrder() ? __('Purchase order :n', ['n' => $q->number]) : __('Quotation :n', ['n' => $q->number])).' '.($q->description ?? '')),
            ]), $q->lines->map(fn ($l) => [
                'account_id' => $l->account_id, 'description' => $l->description, 'quantity' => $l->quantity,
                'unit' => $l->unit, 'unit_price' => $l->unit_price, 'tax_code_id' => $l->tax_code_id,
                'item_id' => $l->item_id, 'warehouse_id' => $l->warehouse_id, 'cost_center_id' => $l->cost_center_id,
            ])->all(), $user);
            $before = $q->status;
            $q->status = 'converted';
            $q->save();
            AuditLog::record('converted', $q, ['status' => $before], ['status' => 'converted', 'invoice_id' => $inv->id]);

            return $inv;
        });
    }

    /** Quotations and purchase orders touch no account, so they may be deleted unless an invoice was made from them. The last number is used again. */
    public function deleteQuotation(Invoice $q, User $user): void
    {
        $this->posting->authorize($user, Perm::INVOICES_DRAFT);
        if (! $q->isQuotation()) {
            throw new AccountingException(__('A posted invoice cannot be deleted.'));
        }
        if ($q->convertedInvoices()->exists()) {
            throw new AccountingException(__('An invoice was made from this document. Delete or cancel the invoice first.'));
        }
        DB::transaction(function () use ($q) {
            AuditLog::record('deleted', $q, $q->only(['number', 'date', 'party_id', 'total', 'status']));
            $q->delete();
            $year = (int) $q->date->format('Y');
            $prefix = SequenceService::PREFIX[Invoice::PREFIX[$q->kind]].'-'.$year.'-';
            $last = (int) Invoice::where('company_id', $q->company_id)->where('kind', $q->kind)->where('number', 'like', $prefix.'%')->pluck('number')->map(fn ($n) => (int) substr($n, strlen($prefix)))->max();
            \App\Models\DocumentSequence::where(['company_id' => $q->company_id, 'doc_type' => Invoice::PREFIX[$q->kind], 'year' => $year])->update(['last_number' => $last]);
        });
    }

    public function cancelQuotation(Invoice $q, User $user, ?string $reason = null): Invoice
    {
        $this->posting->authorize($user, Perm::INVOICES_DRAFT);
        if (! $q->isQuotation() || ! in_array($q->status, ['draft', 'sent'], true)) {
            throw new AccountingException(__('Only an open quotation can be cancelled.'));
        }
        $before = $q->status;
        $q->status = 'cancelled';
        $q->save();
        AuditLog::record('cancelled', $q, ['status' => $before], ['status' => 'cancelled'], $reason);

        return $q;
    }

    /** Draft credit/debit note pre-filled from an invoice. */
    public function makeReturn(Invoice $inv, User $user): Invoice
    {
        if ($inv->status !== 'posted' || $inv->isReturn()) {
            throw new AccountingException(__('Credit notes are issued from posted invoices.'));
        }
        $return = new Invoice([
            'company_id' => $inv->company_id, 'branch_id' => $inv->branch_id,
            'kind' => $inv->kind === 'sale' ? 'sale_return' : 'purchase_return',
            'payment' => $inv->payment, 'cash_account_id' => $inv->cash_account_id, 'currency' => $inv->currency, 'fx_rate' => $inv->fx_rate,
            'party_id' => $inv->party_id, 'date' => now()->toDateString(), 'original_invoice_id' => $inv->id,
            'description' => __('Return of :n', ['n' => $inv->number]),
        ]);
        $returnsAccount = $inv->kind === 'sale' ? $inv->company->accounts()->where('code', '4114')->value('id') : null;

        return $this->saveDraft($return, $inv->lines->map(fn ($l) => [
            'account_id' => $returnsAccount ?? $l->account_id, 'description' => $l->description, 'quantity' => $l->quantity,
            'unit' => $l->unit, 'unit_price' => $l->unit_price, 'tax_code_id' => $l->tax_code_id,
            'item_id' => $l->item_id, 'warehouse_id' => $l->warehouse_id, 'cost_center_id' => $l->cost_center_id,
            'lot_id' => $l->lot_id ?: $l->moveLotId(),
        ])->all(), $user);
    }

    /**
     * Allocate a posted voucher to invoices: [invoice_id => amount]. Receipts settle sales invoices
     * (or supplier debit notes); payments settle purchase bills (or customer credit notes, i.e. refunds).
     */
    public function allocate(Voucher $v, array $amounts, User $user, bool $authorized = false): void
    {
        if (! $authorized) {
            $this->posting->authorize($user, Perm::VOUCHERS_POST);
        }
        DB::transaction(function () use ($v, $amounts, $user) {
            $v = Voucher::whereKey($v->id)->lockForUpdate()->firstOrFail();
            if ($v->status !== 'posted' || ! $v->party_id) {
                throw new AccountingException(__('Only posted vouchers of a customer or supplier can be allocated.'));
            }
            $used = $v->allocations()->get()->sum(fn ($a) => Money::toCents($a->amount));
            $allowedKinds = $v->type === 'receipt' ? ['sale', 'purchase_return'] : ['purchase', 'sale_return'];
            foreach ($amounts as $invoiceId => $amount) {
                $cents = Money::toCents($amount);
                if ($cents <= 0) {
                    continue;
                }
                $inv = Invoice::whereKey($invoiceId)->lockForUpdate()->firstOrFail();
                if ($inv->party_id !== $v->party_id || ! in_array($inv->kind, $allowedKinds, true)) {
                    throw new AccountingException(__('Invoice :n cannot be settled by this voucher.', ['n' => $inv->display_number]));
                }
                if ($cents > $inv->openCents()) {
                    throw new AccountingException(__('Amount exceeds the open balance of :n (:o).', ['n' => $inv->number, 'o' => Money::format($inv->openCents())]));
                }
                $used += $cents;
                if ($used > Money::toCents($v->total)) {
                    throw new AccountingException(__('Allocations exceed the voucher amount.'));
                }
                Allocation::create(['company_id' => $v->company_id, 'invoice_id' => $inv->id, 'voucher_id' => $v->id, 'amount' => Money::fromCents($cents), 'created_by' => $user->id]);
                AuditLog::record('allocated', $inv, null, ['voucher' => $v->number, 'amount' => Money::fromCents($cents)]);
            }
        });
    }

    public function unallocatedCents(Voucher $v): int
    {
        return Money::toCents($v->total) - $v->allocations()->get()->sum(fn ($a) => Money::toCents($a->amount));
    }

    /**
     * Register a payment for an invoice: a voucher linked to the invoice. It is posted right away when the
     * user may post it; otherwise it waits as a draft, and the
     * allocation happens when it is posted.
     */
    public function registerPayment(Invoice $inv, array $data, User $user, VoucherService $vouchers): Voucher
    {
        if ($inv->status !== 'posted' || $inv->payment !== 'credit') {
            throw new AccountingException(__('Only posted credit invoices can receive payments.'));
        }
        if (Money::toCents($data['amount']) > $inv->openCents()) {
            throw new AccountingException(__('Amount exceeds the open balance of :n (:o).', ['n' => $inv->number, 'o' => Money::format($inv->openCents())]));
        }

        return DB::transaction(function () use ($inv, $data, $user, $vouchers) {
            $receipt = in_array($inv->kind, ['sale', 'purchase_return'], true);
            $v = $vouchers->saveDraft(new Voucher([
                'company_id' => $inv->company_id, 'branch_id' => $inv->branch_id, 'type' => $receipt ? 'receipt' : 'payment',
                'date' => $data['date'], 'cash_account_id' => $data['cash_account_id'], 'counter_account_id' => $inv->party->account_id,
                'party_id' => $inv->party_id, 'pays_invoice_id' => $inv->id, 'party_name' => $inv->party->name, 'amount' => $data['amount'],
                'tax_code_id' => $inv->company->taxCodes()->where('code', 'OS')->value('id'),
                'payment_method' => $data['payment_method'] ?? 'cash', 'cheque_number' => $data['cheque_number'] ?? null,
                'description' => __('Payment of :n', ['n' => $inv->number]),
            ]), $user);
            if ($user->can(Perm::VOUCHERS_POST)) {
                $v = $vouchers->post($v, $user);
            }

            return $v;
        });
    }

    /** Called by VoucherService after posting: settle the linked invoice and the invoices chosen on the voucher. */
    public function allocateLinked(Voucher $v, User $user): void
    {
        $inv = $v->paysInvoice;
        if ($inv) {
            $amount = min($inv->openCents(), $this->unallocatedCents($v));
            if ($amount > 0) {
                $this->allocate($v, [$inv->id => Money::fromCents($amount)], $user, authorized: true);
            }
        }
        foreach ($v->planned_allocations ?? [] as $p) {
            $target = Invoice::find($p['invoice_id'] ?? null);
            $amount = $target ? min(Money::toCents($p['amount'] ?? 0), $target->openCents(), $this->unallocatedCents($v)) : 0;
            if ($amount > 0) {
                $this->allocate($v, [$target->id => Money::fromCents($amount)], $user, authorized: true);
            }
        }
    }

    /** Open (unsettled) invoices a voucher of this type can settle for a party, oldest due first. */
    public function openInvoicesFor(?int $partyId, string $voucherType, ?int $exceptVoucherId = null)
    {
        if (! $partyId) {
            return collect();
        }

        return Invoice::where('party_id', $partyId)->where('status', 'posted')->where('payment', 'credit')
            ->whereIn('kind', $voucherType === 'payment' ? ['purchase', 'sale_return'] : ['sale', 'purchase_return'])
            ->orderBy('due_date')->orderBy('id')->get()->filter(fn ($i) => $i->openCents() > 0)->values();
    }

    /** Check the invoices chosen on a draft voucher: same party, right kind, within each open balance and the voucher total. */
    public function validatePlanned(Voucher $v): void
    {
        $planned = collect($v->planned_allocations ?? [])->filter(fn ($p) => Money::toCents($p['amount'] ?? 0) > 0)->values();
        if ($planned->isEmpty()) {
            $v->planned_allocations = null;

            return;
        }
        if (! $v->party_id) {
            throw new AccountingException(__('Choose the customer or supplier of the invoices.'));
        }
        $open = $this->openInvoicesFor($v->party_id, $v->type)->keyBy('id');
        $sum = 0;
        foreach ($planned as $p) {
            $inv = $open->get((int) $p['invoice_id']);
            if (! $inv) {
                throw new AccountingException(__('Invoice :n cannot be settled by this voucher.', ['n' => Invoice::find($p['invoice_id'])?->display_number ?? $p['invoice_id']]));
            }
            $cents = Money::toCents($p['amount']);
            if ($cents > $inv->openCents()) {
                throw new AccountingException(__('Amount exceeds the open balance of :n (:o).', ['n' => $inv->number, 'o' => Money::format($inv->openCents())]));
            }
            $sum += $cents;
        }
        if ($sum > Money::toCents($v->total)) {
            throw new AccountingException(__('Allocations exceed the voucher amount.'));
        }
        $v->planned_allocations = $planned->map(fn ($p) => ['invoice_id' => (int) $p['invoice_id'], 'amount' => Money::fromCents(Money::toCents($p['amount']))])->all();
    }

    /**
     * Close the remaining open amount of an invoice to exchange differences (foreign-currency invoices
     * settled at another rate, or small rounding left after payment).
     */
    public function writeOffDifference(Invoice $inv, User $user, string $reason): void
    {
        $this->posting->authorize($user, Perm::INVOICES_CANCEL);
        DB::transaction(function () use ($inv, $user, $reason) {
            $inv = Invoice::whereKey($inv->id)->lockForUpdate()->firstOrFail();
            $open = $inv->openCents();
            if ($open <= 0) {
                throw new AccountingException(__('Nothing is open on this invoice.'));
            }
            if ($inv->currency === 'AED' && $open > 500) {
                throw new AccountingException(__('Only small differences (up to 5.00) can be written off on AED invoices.'));
            }
            $receivable = in_array($inv->kind, ['sale', 'purchase_return'], true);
            $party = ['account_id' => $inv->party->account_id, 'party_id' => $inv->party_id];
            $amt = Money::fromCents($open);
            $lines = $receivable
                ? [['account_id' => $inv->company->systemAccount('fx_loss')->id, 'debit' => $amt, 'credit' => 0], $party + ['debit' => 0, 'credit' => $amt]]
                : [$party + ['debit' => $amt, 'credit' => 0], ['account_id' => $inv->company->systemAccount('fx_gain')->id, 'debit' => 0, 'credit' => $amt]];
            $desc = __('Exchange / rounding difference').' — '.$inv->number;
            $entry = $this->posting->postGenerated($inv, 'invoice', 'JV', ['company_id' => $inv->company_id, 'branch_id' => $inv->branch_id, 'date' => now()->toDateString(), 'description' => $desc],
                array_map(fn ($l) => $l + ['description' => $desc], $lines), $user);
            Allocation::create(['company_id' => $inv->company_id, 'invoice_id' => $inv->id, 'journal_entry_id' => $entry->id, 'amount' => $amt, 'created_by' => $user->id]);
            AuditLog::record('allocated', $inv, null, ['write_off' => $amt, 'entry' => $entry->number], $reason);
        });
    }
}
