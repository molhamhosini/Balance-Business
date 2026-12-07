<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\UserResource\Pages;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Role;

class UserResource extends Resource
{
    protected static ?string $model = User::class;
    protected static bool $isScopedToTenant = false;
    protected static ?string $navigationIcon = 'heroicon-o-users';
    protected static ?int $navigationSort = 5;

    public static function getNavigationGroup(): ?string { return __('Configuration'); }
    public static function getModelLabel(): string { return __('User'); }
    public static function getPluralModelLabel(): string { return __('Users'); }

    public static function canViewAny(): bool { return auth()->user()->can(Perm::USERS_MANAGE); }
    public static function canCreate(): bool { return static::canViewAny(); }
    /** An admin cannot change (e.g. the password of) a user who also works in a company the admin has no access to. */
    public static function canEdit(Model $record): bool
    {
        return static::canViewAny() && ! $record->companies()->whereNotIn('companies.id', static::myCompanyIds())->exists();
    }
    public static function canDelete(Model $record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereHas('companies', fn ($q) => $q->whereKey(Filament::getTenant()->id));
    }

    public static function form(Form $form): Form
    {
        return $form->columns(2)->schema([
            Forms\Components\TextInput::make('name')->label(__('Name'))->required(),
            Forms\Components\TextInput::make('name_en')->label(__('Name (English)'))->maxLength(255)->helperText(__('Shown on English documents (Printed by).')),
            Forms\Components\TextInput::make('email')->label(__('Email'))->email()->required()->unique(ignoreRecord: true),
            Forms\Components\TextInput::make('password')->label(__('Password'))->password()->revealable()
                ->required(fn (string $operation) => $operation === 'create')->dehydrated(fn ($state) => filled($state))
                ->rule(\Illuminate\Validation\Rules\Password::default())->helperText(__('At least 10 characters with letters and numbers.')),
            Forms\Components\Select::make('locale')->label(__('Language'))->options(['ar' => 'العربية', 'en' => 'English'])->default('ar'),
            Forms\Components\Select::make('roles')->label(__('Roles'))->multiple()->relationship('roles', 'name')->preload()
                ->getOptionLabelFromRecordUsing(fn (Role $record) => __(Perm::ROLES[$record->name]['label'] ?? $record->name)),
            // Only the companies the signed-in admin belongs to can be granted; links to other companies are kept as they are.
            Forms\Components\Select::make('companies')->label(__('Companies'))->multiple()->preload()
                ->relationship('companies', 'name_ar', fn (Builder $query) => $query->whereIn('companies.id', static::myCompanyIds()))
                ->saveRelationshipsUsing(fn (User $record, $state) => $record->companies()->sync(static::keepOutside($record->companies()->pluck('companies.id')->all(), (array) $state, static::myCompanyIds())))
                ->required()->default(fn () => [Filament::getTenant()->id]),
            \App\Support\DocImage::upload(Forms\Components\FileUpload::make('signature_path')->label(__('Signature')), 'signatures'),
            Forms\Components\Select::make('branches')->label(__('Restrict to branches'))->multiple()->preload()
                ->relationship('branches', 'name_ar', fn (Builder $query) => $query->whereIn('branches.company_id', static::myCompanyIds()))
                ->saveRelationshipsUsing(fn (User $record, $state) => $record->branches()->sync(static::keepOutside($record->branches()->pluck('branches.id')->all(), (array) $state, Branch::whereIn('company_id', static::myCompanyIds())->pluck('id')->all())))
                ->helperText(__('Leave empty to allow all branches.')),
            Forms\Components\Toggle::make('is_active')->label(__('Active'))->default(true)->inline(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->label(__('Name'))->searchable(['name', 'name_en'])->weight('bold')->description(fn ($record) => $record->name_en),
            Tables\Columns\TextColumn::make('email')->label(__('Email'))->searchable(),
            Tables\Columns\TextColumn::make('roles.name')->label(__('Roles'))->badge()->formatStateUsing(fn ($state) => __(Perm::ROLES[$state]['label'] ?? $state)),
            Tables\Columns\TextColumn::make('branches.name_ar')->formatStateUsing(\App\Support\Localized::name('branches'))->label(__('Branches'))->badge()->color('gray')->placeholder(__('All')),
            Tables\Columns\IconColumn::make('two_factor_confirmed_at')->label(__('Two-step'))->boolean()->getStateUsing(fn (User $record) => $record->hasTwoFactor())
                ->trueIcon('heroicon-o-shield-check')->falseIcon('heroicon-o-minus')->falseColor('gray'),
            Tables\Columns\IconColumn::make('is_active')->label(__('Active'))->boolean(),
        ])->actions([
            Tables\Actions\EditAction::make(),
            Tables\Actions\Action::make('reset2fa')->label(__('Reset two-step'))->icon('heroicon-o-shield-exclamation')->color('warning')
                ->visible(fn (User $record) => $record->hasTwoFactor() && static::canEdit($record))
                ->requiresConfirmation()->modalDescription(__('Use this when the user lost their phone. They sign in with the password only until they set it up again.'))
                ->form([Forms\Components\TextInput::make('current_password')->label(__('Your password'))->password()->required()->currentPassword()])
                ->action(function (User $record) {
                    $record->disableTwoFactor();
                    \App\Models\LoginLog::record('2fa_reset', $record);
                }),
            Tables\Actions\Action::make('endSessions')->label(__('Sign out everywhere'))->icon('heroicon-o-arrow-right-start-on-rectangle')->color('danger')
                ->visible(fn (User $record) => static::canEdit($record) && $record->id !== auth()->id() && \App\Support\Security\SingleSession::hasSessions($record))
                ->requiresConfirmation()->modalDescription(__('Ends the user\'s open sessions on every device, so they can sign in again (for example after leaving a computer signed in).'))
                ->action(function (User $record) {
                    \App\Support\Security\SingleSession::endAll($record);
                    \App\Models\LoginLog::record('sessions_ended', $record);
                    \Filament\Notifications\Notification::make()->title(__('The user was signed out everywhere.'))->success()->send();
                }),
        ]);
    }

    /** @return int[] companies the signed-in admin belongs to */
    public static function myCompanyIds(): array
    {
        return auth()->user()->companies()->pluck('companies.id')->all();
    }

    /** The chosen ids within the admin's reach, plus the record's existing ids outside it (which the admin cannot see or change). */
    public static function keepOutside(array $existing, array $chosen, array $reach): array
    {
        $reach = array_map('intval', $reach);
        $chosen = array_values(array_filter(array_map('intval', $chosen), fn ($id) => in_array($id, $reach, true)));
        $outside = array_values(array_filter(array_map('intval', $existing), fn ($id) => ! in_array($id, $reach, true)));

        return array_values(array_unique(array_merge($chosen, $outside)));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageUsers::route('/')];
    }
}
