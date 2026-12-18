<?php

namespace App\Filament\Admin\Support;

use App\Support\Expiry;
use Filament\Forms;

/** Form fields for an official document: number, expiry date and a private copy (PDF or image). */
class DocumentFields
{
    /** @param class-string $model a model with DOCUMENTS */
    public static function for(string $model, string $key, array $extra = []): Forms\Components\Fieldset
    {
        [$label, $number, $expiry] = $model::DOCUMENTS[$key];

        return Forms\Components\Fieldset::make(__($label))->columns(3)->schema([
            ...($number ? [Forms\Components\TextInput::make($number)->label(__('Number'))->maxLength(40)] : []),
            ...$extra,
            Forms\Components\DatePicker::make($expiry)->label(__('Expiry date'))
                ->helperText(__('You are warned :n days before it expires.', ['n' => Expiry::WARN_DAYS])),
            static::file($key, __('Copy (PDF or image)')),
        ]);
    }

    public static function file(string $key, string $label): Forms\Components\FileUpload
    {
        return Forms\Components\FileUpload::make('files.'.$key)->label($label)
            ->disk('local')->directory(fn () => 'pro/'.Options::companyId())->visibility('private')
            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(10240)->downloadable()->openable();
    }
}
