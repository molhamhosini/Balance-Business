<?php

namespace App\Filament\Admin\Resources\ChequeResource\Pages;

use App\Exceptions\AccountingException;
use App\Filament\Admin\Resources\ChequeResource;
use App\Filament\Admin\Resources\VoucherResource;
use App\Filament\Admin\Support\Options;
use App\Models\Voucher;
use App\Services\Accounting\VoucherService;
use App\Support\Perm;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;

class ListCheques extends ListRecords
{
    use \App\Filament\Admin\Support\RemembersListOrder;

    protected static string $resource = ChequeResource::class;

    protected function getHeaderActions(): array
    {
        return [static::newChequeAction('receipt'), static::newChequeAction('payment')];
    }

    /** New received / issued cheque in a window on this page: saves the voucher (and posts it when allowed) and stays on the cheque register. */
    public static function newChequeAction(string $type): CreateAction
    {
        $receipt = $type === 'receipt';

        return CreateAction::make($receipt ? 'newReceived' : 'newIssued')
            ->label($receipt ? __('New received cheque') : __('New issued cheque'))
            ->modalHeading($receipt ? __('New received cheque') : __('New issued cheque'))
            ->icon($receipt ? 'heroicon-o-arrow-down-tray' : 'heroicon-o-arrow-up-tray')->color($receipt ? 'success' : 'warning')
            ->authorize(fn () => VoucherResource::canCreate())
            ->model(Voucher::class)->modalWidth('7xl')
            ->form(fn (Form $form) => VoucherResource::form($form))
            ->fillForm(fn () => ['type' => $type, 'payment_method' => 'cheque', 'branch_id' => array_key_first(Options::branches()), 'date' => now()->toDateString(), 'post_now' => auth()->user()->can(Perm::VOUCHERS_POST)])
            ->mutateFormDataUsing(fn (array $data) => ['type' => $type, 'payment_method' => 'cheque'] + $data)
            ->using(function (array $data) {
                $post = (bool) ($data['post_now'] ?? false) && auth()->user()->can(Perm::VOUCHERS_POST);
                unset($data['post_now']);
                try {
                    $v = app(VoucherService::class)->saveDraft(new Voucher($data + ['company_id' => Filament::getTenant()->id]), auth()->user());

                    return $post ? app(VoucherService::class)->post($v, auth()->user()) : $v;
                } catch (AccountingException $e) {
                    Notification::make()->danger()->title(__('Rejected'))->body($e->getMessage())->send();
                    throw new Halt;
                }
            })
            ->successNotificationTitle(fn (Voucher $record) => $record->status === 'posted' ? __('Cheque saved and posted: :n', ['n' => $record->display_number]) : __('Cheque saved as draft. Post it from the vouchers page to list it here.'));
    }

    public function getTabs(): array
    {
        return [
            'open' => Tab::make(__('Open'))->modifyQueryUsing(fn (Builder $query) => $query->whereIn('cheque_status', ['in_box', 'issued'])),
            'due_received' => Tab::make(__('Received cheques due'))->modifyQueryUsing(fn (Builder $query) => \App\Filament\Admin\Widgets\DueTransactions::dueReceived($query)),
            'due_issued' => Tab::make(__('Issued cheques due'))->modifyQueryUsing(fn (Builder $query) => \App\Filament\Admin\Widgets\DueTransactions::dueIssued($query)),
            'returned' => Tab::make(__('Returned cheques'))->modifyQueryUsing(fn (Builder $query) => $query->whereIn('cheque_status', ['returned', 'handed_back'])),
            'received' => Tab::make(__('Received'))->modifyQueryUsing(fn (Builder $query) => $query->where('type', 'receipt')),
            'issued' => Tab::make(__('Issued'))->modifyQueryUsing(fn (Builder $query) => $query->where('type', 'payment')),
            'all' => Tab::make(__('All')),
        ];
    }
}
