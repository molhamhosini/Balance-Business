<?php

namespace App\Filament\Admin\Resources\FiscalYearResource\Pages;

use App\Exceptions\AccountingException;
use App\Filament\Admin\Resources\FiscalYearResource;
use App\Services\Accounting\PeriodService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class EditFiscalYear extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = FiscalYearResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ($record->isClosed()) {
            $record->update(['name' => $data['name'] ?? $record->name]);

            return $record;
        }
        try {
            return app(PeriodService::class)->updateYearDates($record, $data['start_date'], $data['end_date'], $data['name'] ?? null, auth()->user());
        } catch (AccountingException $e) {
            Notification::make()->danger()->title(__('Rejected'))->body($e->getMessage())->persistent()->send();
            throw new Halt;
        }
    }
}
