<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UserResource\Pages;
use App\Filament\Support\PlatformReadOnlyResource;
use App\Models\User;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class UserResource extends Resource
{
    use PlatformReadOnlyResource;

    protected static ?string $model = User::class;
    protected static ?string $navigationIcon = 'heroicon-o-users';
    protected static ?string $navigationLabel = 'Пользователи';
    protected static ?string $navigationGroup = 'Пользователи';
    protected static ?string $modelLabel = 'пользователя';
    protected static ?string $pluralModelLabel = 'пользователи';
    protected static bool $isGloballySearchable = false;

    public static function form(Form $form): Form
    {
        // Display only: no mutable input, uploaded file or relationship field.
        return $form->schema([
            Section::make('Учётная запись — только просмотр')->schema([
                Placeholder::make('account_login')->label('Логин')
                    ->content(fn (?User $record): string => (string) ($record?->login ?? '—')),
                Placeholder::make('account_email')->label('Email')
                    ->content(fn (?User $record): string => (string) ($record?->email ?? '—')),
                Placeholder::make('account_roles')->label('Роли')
                    ->content(fn (?User $record): string => $record?->getRoleNames()->implode(', ') ?: '—'),
                Placeholder::make('account_verification')->label('Подтверждение email')
                    ->content(fn (?User $record): string => $record?->email_verified_at?->format('d.m.Y H:i') ?? 'Не подтверждён'),
                Placeholder::make('account_balance')->label('Баланс')
                    ->content(fn (?User $record): string => $record ? $record->balance . ' ₽' : '—'),
                Placeholder::make('account_notice')->label('Управление учётной записью')
                    ->content('Роли и медицинские профили назначаются через предусмотренные процедуры регистрации и проверки. Пароль восстанавливается через штатную форму.'),
            ])->columns(2),
        ]);
    }

    // Explicitly disable the old public helper, including any stale caller.
    public static function saveDoctorProfile(User $user, array $profile): void
    {
        abort(403);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('login')->label('Логин')->searchable(),
                TextColumn::make('email')->label('Email')->searchable(),
                TextColumn::make('roles.name')->label('Роли')->badge(),
                TextColumn::make('balance')->label('Баланс')->money('RUB'),
                TextColumn::make('created_at')->label('Создано')->dateTime(),
            ])
            ->filters([])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Action::make('balanceHistory')
                    ->label('История транзакций')
                    ->authorize(fn (User $record): bool => static::canView($record))
                    ->action(fn (User $record) => static::showBalanceHistory($record)),
            ])
            ->bulkActions([]);
    }

    public static function showBalanceHistory(User $user): void
    {
        abort_unless(static::canView($user), 403);

        redirect()->to(BalanceTransactionResource::getUrl('index', [
            'tableFilters[user_id][value]' => $user->id,
        ]));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'view' => Pages\ViewUser::route('/{record}'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
