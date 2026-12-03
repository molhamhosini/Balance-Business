<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\LoginLogResource\Pages;
use App\Models\LoginLog;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Read-only sign-in history for the users of the current company (plus failed tries with unknown emails). */
class LoginLogResource extends Resource
{
    protected static ?string $model = LoginLog::class;
    protected static bool $isScopedToTenant = false;
    protected static ?string $navigationIcon = 'heroicon-o-key';
    protected static ?int $navigationSort = 10;
    protected static ?string $slug = 'sign-in-history';

    public static function getNavigationGroup(): ?string { return __('Configuration'); }
    public static function getModelLabel(): string { return __('Sign-in'); }
    public static function getPluralModelLabel(): string { return __('Sign-in history'); }

    public static function canViewAny(): bool { return auth()->user()->canAny([Perm::USERS_MANAGE, Perm::AUDIT_VIEW]); }
    public static function canCreate(): bool { return false; }
    public static function canEdit(Model $record): bool { return false; }
    public static function canDelete(Model $record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        $tenant = Filament::getTenant();

        return parent::getEloquentQuery()->with('user')->where(fn (Builder $q) => $q
            ->whereNull('user_id')
            ->orWhereHas('user.companies', fn (Builder $c) => $c->whereKey($tenant?->getKey())));
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')->columns([
            Tables\Columns\TextColumn::make('created_at')->label(__('Time'))->dateTime('Y-m-d H:i:s')->sortable(),
            Tables\Columns\TextColumn::make('event')->label(__('Event'))->badge()
                ->formatStateUsing(fn ($state) => __(LoginLog::EVENTS[$state] ?? $state))
                ->color(fn ($state) => in_array($state, LoginLog::ALERT, true) ? 'danger' : ($state === 'login' || $state === '2fa_passed' ? 'success' : 'gray')),
            Tables\Columns\TextColumn::make('user.name')->label(__('User'))->placeholder('—')->searchable(),
            Tables\Columns\TextColumn::make('email')->label(__('Email'))->searchable()->toggleable(),
            Tables\Columns\TextColumn::make('ip')->label('IP')->searchable()->fontFamily('mono'),
            Tables\Columns\TextColumn::make('user_agent')->label(__('Browser'))->limit(50)->tooltip(fn ($state) => $state)->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            Tables\Filters\SelectFilter::make('event')->label(__('Event'))->multiple()
                ->options(collect(LoginLog::EVENTS)->map(fn ($l) => __($l))->all()),
            Tables\Filters\Filter::make('alerts')->label(__('Warnings only'))->query(fn (Builder $query) => $query->whereIn('event', LoginLog::ALERT)),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListLoginLogs::route('/')];
    }
}
