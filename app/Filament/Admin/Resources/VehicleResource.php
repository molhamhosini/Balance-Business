<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Resources\VehicleResource\Pages;
use App\Filament\Admin\Support\DocumentFields;
use App\Filament\Admin\Support\Options;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\ProCharge;
use App\Models\Vehicle;
use App\Support\Expiry;
use App\Support\Money;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

/** Company vehicles: registration and insurance renewals, driver, fines and fees. */
class VehicleResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = Vehicle::class;
    protected static ?string $navigationIcon = 'heroicon-o-truck';
    protected static ?int $navigationSort = 2;
    protected static ?string $recordTitleAttribute = 'plate_no';
    protected static ?string $viewPermission = Perm::PRO_VIEW;
    protected static ?string $createPermission = Perm::PRO_MANAGE;

    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getModelLabel(): string { return __('Vehicle'); }
    public static function getPluralModelLabel(): string { return __('Vehicles'); }
    public static function getGloballySearchableAttributes(): array { return ['plate_no', 'chassis_no', 'make', 'model']; }

    public static function getNavigationBadge(): ?string
    {
        $n = Vehicle::where('company_id', Filament::getTenant()?->id)->where('status', 'active')->withExpiringDocuments()->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string { return 'warning'; }

    public static function getNavigationBadgeTooltip(): ?string { return __('Vehicles with documents to renew'); }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make(__('Plate'))->columns(4)->schema([
                Forms\Components\Select::make('plate_emirate')->label(__('Emirate'))->required()->default('AUH')
                    ->options(fn () => collect(Branch::EMIRATES)->map(fn ($l) => __($l))->all()),
                Forms\Components\TextInput::make('plate_code')->label(__('Plate code / color'))->maxLength(10),
                Forms\Components\TextInput::make('plate_no')->label(__('Plate number'))->required()->maxLength(20)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Forms\Get $get) => $rule->where('company_id', Options::companyId())
                        ->where('plate_emirate', $get('plate_emirate'))->where('plate_code', $get('plate_code'))),
                Forms\Components\Select::make('status')->label(__('Status'))->required()->default('active')
                    ->options(fn () => collect(Vehicle::STATUSES)->map(fn ($l) => __($l))->all()),
            ]),
            Forms\Components\Section::make(__('Vehicle'))->columns(4)->schema([
                Forms\Components\TextInput::make('kind')->label(__('Type'))->maxLength(60)->datalist([__('Refrigerated truck'), __('Pickup'), __('Van'), __('Car'), __('Motorcycle')]),
                Forms\Components\TextInput::make('make')->label(__('Make'))->maxLength(60),
                Forms\Components\TextInput::make('model')->label(__('Model'))->maxLength(60),
                Forms\Components\TextInput::make('year')->label(__('Year'))->numeric()->integer()->minValue(1950)->maxValue((int) date('Y') + 1),
                Forms\Components\TextInput::make('color')->label(__('Color'))->maxLength(30),
                Forms\Components\TextInput::make('chassis_no')->label(__('Chassis number'))->maxLength(40),
                Forms\Components\Select::make('branch_id')->label(__('Branch'))->options(fn () => Options::branches()),
                Forms\Components\Select::make('driver_id')->label(__('Driver'))->searchable()
                    ->options(fn () => Employee::where('company_id', Options::companyId())->where('status', 'active')->orderBy('code')->get()->mapWithKeys(fn ($e) => [$e->id => $e->label])->all())
                    ->helperText(__('Suggested as the responsible employee on its fines.')),
                Forms\Components\Select::make('asset_id')->label(__('Fixed asset'))->searchable()->columnSpan(2)
                    ->options(fn () => \App\Models\Asset::where('company_id', Options::companyId())->orderBy('code')->get()->mapWithKeys(fn ($a) => [$a->id => $a->label])->all())
                    ->helperText(__('Optional: the vehicle in the fixed asset register.')),
            ]),
            Forms\Components\Section::make(__('Official documents'))->schema([
                DocumentFields::for(Vehicle::class, 'registration'),
                DocumentFields::for(Vehicle::class, 'insurance', [
                    Forms\Components\TextInput::make('insurance_company')->label(__('Insurance company'))->maxLength(100),
                ]),
            ]),
            Forms\Components\Section::make()->schema([
                Forms\Components\Textarea::make('notes')->label(__('Notes'))->rows(2),
            ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\ViewEntry::make('smart')->hiddenLabel()->view('filament.components.smart-buttons')->state(function (Vehicle $record) {
                $unpaid = $record->charges()->where('status', 'unpaid');
                $year = $record->charges()->where('status', 'paid')->whereYear('date', now()->year)->get()->filter->voucherIsLive();

                return [
                    ['icon' => 'heroicon-o-exclamation-triangle', 'label' => __('Unpaid fines and fees'), 'value' => (clone $unpaid)->count().' · '.Money::format((float) (clone $unpaid)->sum('amount')),
                        'url' => ProChargeResource::getUrl('index', ['tableFilters' => ['vehicle_id' => ['value' => $record->id]], 'activeTab' => 'unpaid'])],
                    ['icon' => 'heroicon-o-receipt-percent', 'label' => __('Paid this year'), 'value' => Money::format((float) $year->sum('amount')),
                        'url' => ProChargeResource::getUrl('index', ['tableFilters' => ['vehicle_id' => ['value' => $record->id]], 'activeTab' => 'all'])],
                    ...($record->driver ? [['icon' => 'heroicon-o-identification', 'label' => __('Driver'), 'value' => $record->driver->name, 'url' => EmployeeResource::getUrl('view', ['record' => $record->driver])]] : []),
                ];
            }),
            Infolists\Components\Section::make(fn (Vehicle $r) => $r->plate)->columns(4)->schema([
                Infolists\Components\TextEntry::make('kind')->label(__('Type'))->placeholder('—'),
                Infolists\Components\TextEntry::make('make')->label(__('Make'))->formatStateUsing(fn (Vehicle $record) => trim($record->make.' '.$record->model.' '.$record->year))->placeholder('—'),
                Infolists\Components\TextEntry::make('color')->label(__('Color'))->placeholder('—'),
                Infolists\Components\TextEntry::make('chassis_no')->label(__('Chassis number'))->placeholder('—'),
                Infolists\Components\TextEntry::make('branch.name')->label(__('Branch'))->placeholder('—'),
                Infolists\Components\TextEntry::make('insurance_company')->label(__('Insurance company'))->placeholder('—'),
                Infolists\Components\TextEntry::make('asset.label')->label(__('Fixed asset'))->placeholder('—'),
                Infolists\Components\TextEntry::make('status')->label(__('Status'))->badge()->color(fn ($state) => $state === 'active' ? 'success' : 'gray')
                    ->formatStateUsing(fn ($state) => __(Vehicle::STATUSES[$state] ?? $state)),
                Infolists\Components\TextEntry::make('notes')->label(__('Notes'))->placeholder('—')->columnSpanFull(),
            ]),
            EmployeeResource::documentsEntry('vehicle'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('plate_no')
            ->columns([
                Tables\Columns\TextColumn::make('plate_no')->label(__('Plate'))->weight('bold')->searchable(['plate_no', 'chassis_no', 'make', 'model'])->sortable()
                    ->formatStateUsing(fn (Vehicle $record) => $record->plate)->description(fn (Vehicle $record) => trim($record->make.' '.$record->model.' '.$record->year) ?: null),
                Tables\Columns\TextColumn::make('kind')->label(__('Type'))->toggleable(),
                Tables\Columns\TextColumn::make('driver.name_ar')->label(__('Driver'))->formatStateUsing(fn (Vehicle $record) => $record->driver?->name)->placeholder('—'),
                Tables\Columns\TextColumn::make('registration_expiry')->label(__('Registration'))->date('Y-m-d')->sortable()->badge()
                    ->color(fn (Vehicle $record) => Expiry::color($record->registration_expiry))->tooltip(fn (Vehicle $record) => Expiry::describe($record->registration_expiry))->placeholder('—'),
                Tables\Columns\TextColumn::make('insurance_expiry')->label(__('Insurance'))->date('Y-m-d')->sortable()->badge()
                    ->color(fn (Vehicle $record) => Expiry::color($record->insurance_expiry))->tooltip(fn (Vehicle $record) => Expiry::describe($record->insurance_expiry))->placeholder('—'),
                Tables\Columns\TextColumn::make('unpaid')->label(__('Unpaid fines and fees'))->alignEnd()
                    ->state(fn (Vehicle $record) => ($s = (float) $record->charges()->where('status', 'unpaid')->sum('amount')) > 0 ? Money::format($s) : null)
                    ->color('danger')->placeholder('—'),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->color(fn ($state) => $state === 'active' ? 'success' : 'gray')
                    ->formatStateUsing(fn ($state) => __(Vehicle::STATUSES[$state] ?? $state))->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label(__('Status'))->default('active')
                    ->options(fn () => collect(Vehicle::STATUSES)->map(fn ($l) => __($l))->all()),
                Tables\Filters\Filter::make('expiring')->label(__('Documents to renew'))->toggle()
                    ->query(fn (Builder $query) => $query->withExpiringDocuments()),
                Tables\Filters\SelectFilter::make('driver_id')->label(__('Driver'))->searchable()
                    ->options(fn () => Employee::where('company_id', Options::companyId())->orderBy('code')->get()->mapWithKeys(fn ($e) => [$e->id => $e->label])->all()),
            ])
            ->actions([Tables\Actions\EditAction::make()->iconButton()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVehicles::route('/'),
            'create' => Pages\CreateVehicle::route('/create'),
            'view' => Pages\ViewVehicle::route('/{record}'),
            'edit' => Pages\EditVehicle::route('/{record}/edit'),
        ];
    }
}
