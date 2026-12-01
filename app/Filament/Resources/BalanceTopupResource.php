<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\BalanceTopupResource\Pages;
use App\Models\BalanceTopup;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class BalanceTopupResource extends Resource
{
    protected static ?string $model = BalanceTopup::class;
    protected static ?string $navigationIcon = 'heroicon-o-credit-card';
    protected static ?string $navigationGroup = 'Монетизация';
    protected static ?string $navigationLabel = 'Пополнения баланса';
    protected static ?string $modelLabel = 'пополнение';
    protected static ?string $pluralModelLabel = 'пополнения баланса';
    protected static ?string $slug = 'balance-topups';
    protected static ?int $navigationSort = 20;

    public static function canViewAny(): bool
    {
        $panel = Filament::getCurrentPanel();
        if (!$panel || $panel->getId() !== 'admin') return false;
        $user = Filament::auth()->user();
        return $user instanceof User && $user->hasRole('admins') && $user->hasVerifiedEmail()
            && $user->canAccessPanel($panel) && Schema::hasTable('balance_topups');
    }

    public static function canView($record): bool { return static::canViewAny(); }
    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }
    public static function canDeleteAny(): bool { return false; }
    public static function canForceDelete($record): bool { return false; }
    public static function canForceDeleteAny(): bool { return false; }
    public static function canRestore($record): bool { return false; }
    public static function canRestoreAny(): bool { return false; }
    public static function canReplicate($record): bool { return false; }
    public static function canReorder(): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        abort_unless(static::canViewAny(), 403);
        return parent::getEloquentQuery()->select([
            'id','user_id','medical_organization_id','amount_minor','refunded_minor','is_test','provider_payment_id','status','credited_at','created_at',
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('created_at')->label('Создан')->dateTime('d.m.Y H:i')->sortable(),
            Tables\Columns\TextColumn::make('user_id')->label('ID пользователя')->sortable(),
            Tables\Columns\TextColumn::make('medical_organization_id')->label('ID организации')->placeholder('Личный')->sortable(),
            Tables\Columns\TextColumn::make('amount_minor')->label('Сумма')->formatStateUsing(fn (BalanceTopup $record) => $record->amountLabel())->sortable(),
            Tables\Columns\TextColumn::make('status')->label('Статус')->formatStateUsing(fn (BalanceTopup $record) => $record->label())->badge()->sortable(),
            Tables\Columns\TextColumn::make('refunded_minor')->label('Возвращено')->formatStateUsing(fn (int $state) => \App\Billing\Money::display($state).' ₽'),
            Tables\Columns\IconColumn::make('is_test')->label('Тест')->boolean(),
            Tables\Columns\TextColumn::make('provider_payment_id')->label('ID ЮKassa')->copyable(),
            Tables\Columns\TextColumn::make('id')->label('Номер операции')->copyable()->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('credited_at')->label('Зачислено')->dateTime('d.m.Y H:i')->sortable(),
        ])->filters([
            Tables\Filters\SelectFilter::make('status')->label('Статус')->options(['created'=>'Создание','pending'=>'Ожидает','waiting_for_capture'=>'Завершается','succeeded'=>'Зачислен','canceled'=>'Отменён']),
            Tables\Filters\TernaryFilter::make('is_test')->label('Тестовые платежи'),
        ])->defaultSort('created_at','desc')->actions([])->bulkActions([]);
    }

    public static function getPages(): array { return ['index' => Pages\ListBalanceTopups::route('/')]; }
}
