<?php

namespace App\Filament\Admin\Support;

use App\Exceptions\AccountingException;
use App\Models\Voucher;
use App\Services\Pro\ProService;
use App\Support\Perm;
use Filament\Forms;
use Filament\Notifications\Notification;

/** Shared pieces of the payroll, leave and settlement screens. */
class HrUi
{
    /** Run a service call, then tell the user what happened to the voucher it made (if any). */
    public static function run(callable $fn, string $title, ?callable $voucher = null): mixed
    {
        try {
            $result = $fn();
        } catch (AccountingException $e) {
            Notification::make()->danger()->title(__('Rejected'))->body($e->getMessage())->persistent()->send();

            return null;
        }
        $v = $voucher ? $voucher($result) : null;
        $error = $v ? app(ProService::class)->postError : null;
        $body = match (true) {
            ! $v => null,
            $v->status === 'posted' => __('Voucher :n posted.', ['n' => $v->number]),
            (bool) $error => __('The voucher stays a draft and was not posted: :r', ['r' => $error]),
            default => __('A draft voucher was made for the accountants to post.'),
        };
        Notification::make()->status($error ? 'warning' : 'success')->title($title)->body($body)->send();

        return $result;
    }

    /** Payment date, method, cash / bank and "post now". */
    public static function paymentFields(): array
    {
        return [
            Forms\Components\DatePicker::make('paid_on')->label(__('Payment date'))->required(),
            Forms\Components\Select::make('payment_method')->label(__('Payment method'))->required()
                ->options(fn () => collect(Voucher::METHODS)->except('cheque')->map(fn ($l) => __($l))->all()),
            Forms\Components\Select::make('cash_account_id')->label(__('Paid from (cash / bank)'))->required()->options(fn () => Options::cashAndBank()),
            Forms\Components\Toggle::make('post')->label(__('Post the voucher now'))->helperText(__('Off: the voucher stays a draft for the accountants to post.'))
                ->visible(fn () => auth()->user()->can(Perm::VOUCHERS_POST)),
        ];
    }

    public static function paymentDefaults(int $companyId, string $method = 'cash'): array
    {
        $cash = $method === 'bank_transfer'
            ? (\App\Models\Account::where('company_id', $companyId)->postable()->where('is_bank', true)->orderBy('code')->value('id') ?? ProService::defaultCashAccountId($companyId))
            : ProService::defaultCashAccountId($companyId);

        return ['paid_on' => now()->toDateString(), 'payment_method' => $method, 'cash_account_id' => $cash, 'post' => auth()->user()->can(Perm::VOUCHERS_POST)];
    }

    /** A month list for pickers: [1 => 'January' …] in the user's language. */
    public static function months(): array
    {
        return collect(range(1, 12))->mapWithKeys(fn ($m) => [$m => sprintf('%02d', $m).' — '.\Illuminate\Support\Carbon::create(2000, $m, 1)->locale(app()->getLocale())->translatedFormat('F')])->all();
    }
}
