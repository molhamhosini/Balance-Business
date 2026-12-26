<?php

namespace App\Filament\Admin\Resources\Base\PartyPages;

use App\Models\AuditLog;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

abstract class EditParty extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ($record->has_branches && empty($data['has_branches']) && $record->branches()->exists()) {
            \Filament\Notifications\Notification::make()->danger()->title(__('Rejected'))->body(__('This main account still has branches.'))->send();
            throw new \Filament\Support\Exceptions\Halt;
        }
        if ($record->parent_id) {
            $data['has_branches'] = false;
        }
        $before = $record->only(array_keys($data));
        $record->update($data);
        AuditLog::record('updated', $record, $before, $record->only(array_keys($data)));

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [Actions\ViewAction::make()];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
