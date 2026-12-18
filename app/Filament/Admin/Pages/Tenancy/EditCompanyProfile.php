<?php

namespace App\Filament\Admin\Pages\Tenancy;

use App\Support\Perm;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Pages\Tenancy\EditTenantProfile;

class EditCompanyProfile extends EditTenantProfile
{
    public static function getLabel(): string { return __('Company settings'); }

    public static function canView(\Illuminate\Database\Eloquent\Model $tenant): bool
    {
        return auth()->user()->can(Perm::SETTINGS_MANAGE);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make(__('Company details'))->description(__('Shown on printed documents.'))->columns(2)->schema([
                Forms\Components\TextInput::make('name_ar')->label(__('Arabic name'))->required(),
                Forms\Components\TextInput::make('name_en')->label(__('English name')),
                Forms\Components\TextInput::make('trn')->label(__('TRN'))->length(15),
                Forms\Components\TextInput::make('phone')->label(__('Phone')),
                Forms\Components\TextInput::make('email')->label(__('Email'))->email(),
                Forms\Components\TextInput::make('address')->label(__('Address')),
                Forms\Components\FileUpload::make('logo_path')->label(__('Logo'))->image()->disk('public')->directory('logos')
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(4096), // no SVG: it can carry scripts
                \App\Support\DocImage::upload(Forms\Components\FileUpload::make('stamp_path')->label(__('Company stamp')), 'stamps'),
                Forms\Components\TextInput::make('base_currency')->label(__('Base currency'))->default('AED')->length(3)->disabled(),
                Forms\Components\Textarea::make('invoice_footer')->label(__('Invoice footer'))->rows(3)->columnSpanFull()
                    ->helperText(__('Printed at the bottom of every invoice, e.g. bank account / IBAN and payment terms.')),
            ]),
            Forms\Components\Section::make(__('Controls'))->columns(3)->schema([
                Forms\Components\Radio::make('inventory_system')->label(__('Inventory system'))->inline()->required()
                    ->options(fn () => collect(\App\Models\Company::INVENTORY_SYSTEMS)->map(fn ($l) => __($l))->all())
                    ->helperText(__('Perpetual: every sale posts its cost (Dr cost of sales / Cr inventory). Periodic: purchases are posted to the purchases account and the inventory account is updated by the closing stock adjustment at the end of each period (Inventory → Stock documents). Run the closing adjustment before switching.'))->columnSpanFull(),
                Forms\Components\Toggle::make('allow_negative_stock')->label(__('Allow selling or issuing more than the quantity in stock'))->inline(false),
                Forms\Components\TextInput::make('voucher_approval_limit')->label(__('Payment approval limit (chief accountant above)'))->numeric()->required(),
                Forms\Components\Toggle::make('allow_negative_cash')->label(__('Allow negative cash boxes'))->inline(false),
            ]),
            Forms\Components\Section::make(__('Salaries (WPS)'))->description(__('Used to make the salary file for the bank or exchange house.'))->columns(2)->collapsible()->schema([
                Forms\Components\TextInput::make('mohre_establishment_id')->label(__('MOHRE establishment number'))->maxLength(20)->regex('/^[0-9 ]*$/')
                    ->helperText(__('13 digits, from the Ministry of Human Resources.')),
                Forms\Components\TextInput::make('wps_bank_routing')->label(__('Routing code of the paying bank'))->maxLength(12)->regex('/^[0-9 ]*$/')
                    ->helperText(__('9 digits, given by the bank or exchange house that pays the salaries.')),
            ]),
        ]);
    }
}
