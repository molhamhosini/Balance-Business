<?php

namespace App\Filament\Admin\Resources\Base\PartyPages;

use App\Exceptions\AccountingException;
use App\Services\Accounting\PartyService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

abstract class CreateParty extends CreateRecord
{
    protected function handleRecordCreation(array $data): Model
    {
        try {
            $data['type'] = static::getResource()::partyType();

            return app(PartyService::class)->create(Filament::getTenant(), $data, auth()->user());
        } catch (AccountingException $e) {
            Notification::make()->danger()->title(__('Rejected'))->body($e->getMessage())->send();
            throw new Halt;
        }
    }

    /** "Add branch" opens this page with ?parent=: start from the main account's terms. */
    protected function afterFill(): void
    {
        $parent = request()->query('parent') ? \App\Models\Party::where('company_id', Filament::getTenant()->id)->where('has_branches', true)->find(request()->query('parent')) : null;
        if ($parent) {
            foreach (['tax_code_id', 'trn', 'email', 'payment_terms_days', 'credit_limit_action', 'is_related_party'] as $f) {
                $this->data[$f] = $parent->{$f};
            }
            $this->data['parent_id'] = $parent->id;
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
