<?php

namespace App\Filament\Admin\Resources\EmployeeResource\Pages;

use App\Filament\Admin\Resources\EmployeeResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditEmployee extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = EmployeeResource::class;

    use \App\Filament\Admin\Support\WarnsAboutDuplicates;

    protected function duplicateWarnings(array $data): array
    {
        $out = [];
        foreach (['emirates_id_no' => 'Emirates ID no.', 'passport_no' => 'Passport'] as $field => $label) {
            $value = trim((string) ($data[$field] ?? ''));
            if ($value === '') {
                continue;
            }
            $same = \App\Models\Employee::where('company_id', \Filament\Facades\Filament::getTenant()->id)->where($field, $value)
                ->when($this->record?->exists, fn ($query) => $query->whereKeyNot($this->record->id))->get();
            foreach ($same as $e) {
                $out[] = __(':f :v is already used by :e.', ['f' => __($label), 'v' => $value, 'e' => $e->code.' '.$e->name]);
            }
        }

        return $out;
    }

    protected function getHeaderActions(): array { return [Actions\ViewAction::make()]; }

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
