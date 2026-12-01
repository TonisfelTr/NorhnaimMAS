<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\AccessPlanResource\Pages;
use App\Models\AccessPlan;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Schema;

class AccessPlanResource extends Resource
{
    protected static ?string $model = AccessPlan::class;
    protected static ?string $navigationIcon = 'heroicon-o-rectangle-group';
    protected static ?string $navigationGroup = 'Монетизация';
    protected static ?string $navigationLabel = 'Тарифы доступа';
    protected static ?string $modelLabel = 'тариф';
    protected static ?string $pluralModelLabel = 'тарифы доступа';
    protected static ?int $navigationSort = 10;
    protected static ?string $slug = 'access-plans';

    public static function allows(?User $user, ?Panel $panel): bool
    {
        return $panel?->getId() === 'admin'
            && $user !== null
            && $user->hasRole('admins')
            && $user->hasVerifiedEmail()
            && $user->canAccessPanel($panel);
    }

    private static function isPlatformAdmin(): bool
    {
        $panel = Filament::getCurrentPanel();
        if ($panel?->getId() !== 'admin') {
            return false;
        }
        $user = Filament::auth()->user();

        return $user instanceof User && static::allows($user, $panel);
    }

    public static function canViewAny(): bool
    {
        return static::isPlatformAdmin() && Schema::hasTable('access_plans');
    }

    public static function canCreate(): bool { return static::canViewAny(); }
    public static function canView($record): bool { return static::canViewAny(); }
    public static function canEdit($record): bool { return static::canViewAny(); }
    public static function canDelete($record): bool { return false; }
    public static function canDeleteAny(): bool { return false; }
    public static function canForceDelete($record): bool { return false; }
    public static function canForceDeleteAny(): bool { return false; }
    public static function canRestore($record): bool { return false; }
    public static function canRestoreAny(): bool { return false; }
    public static function canReplicate($record): bool { return false; }
    public static function canReorder(): bool { return false; }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Карточка тарифа')
                ->description('Публичный каталог. Изменения не назначают роли и не активируют подписку.')
                ->schema([
                    Forms\Components\TextInput::make('name')->label('Название')->required()->maxLength(80),
                    Forms\Components\TextInput::make('eyebrow')->label('Короткая надпись над названием')->required()->maxLength(80),
                    Forms\Components\TextInput::make('code')->label('Постоянный код')
                        ->required()->maxLength(64)->regex('/^[a-z][a-z0-9_-]{1,63}$/D')
                        ->unique(ignoreRecord: true)->disabled(fn (string $operation): bool => $operation === 'edit')
                        ->helperText('Латиница в нижнем регистре, цифры, дефис или подчёркивание. После создания не меняется.'),
                    Forms\Components\Select::make('account_type')->label('Для кого')
                        ->options(AccessPlan::ACCOUNT_TYPES)->required()->in(array_keys(AccessPlan::ACCOUNT_TYPES))
                        ->disabled(fn (string $operation): bool => $operation === 'edit')
                        ->helperText('Тип аккаунта определяет вкладку и сценарий регистрации, но не права пользователя.'),
                    Forms\Components\Textarea::make('description')->label('Описание')->required()->maxLength(500)->rows(3)->columnSpanFull(),
                    Forms\Components\Textarea::make('note')->label('Дополнительное пояснение')->maxLength(500)->rows(2)->columnSpanFull(),
                ])->columns(2),
            Forms\Components\Section::make('Цена и публикация')
                ->schema([
                    Forms\Components\TextInput::make('price_rub')->label('Стоимость за месяц')
                        ->integer()->minValue(0)->maxValue(1000000)->required()->suffix('₽')->default(0)
                        ->helperText('Целые рубли. 0 — бесплатно. Списание средств не выполняется.'),
                    Forms\Components\TextInput::make('sort_order')->label('Порядок в своей вкладке')
                        ->integer()->minValue(0)->maxValue(30000)->required()->default(100),
                    Forms\Components\Toggle::make('is_starting_price')->label('Показывать цену «от»')->default(false),
                    Forms\Components\Toggle::make('is_featured')->label('Выделить карточку цветом')->default(false),
                    Forms\Components\Toggle::make('is_published')->label('Показывать на главной')->default(false)
                        ->helperText('Выключите, чтобы скрыть тариф. Новые тарифы по умолчанию являются черновиками.'),
                ])->columns(2),
            Forms\Components\Section::make('Возможности')
                ->description('Планируемые функции приложения помечаются отдельно. Список можно переставлять.')
                ->schema([
                    Forms\Components\Repeater::make('features')->label('Пункты карточки')
                        ->schema([
                            Forms\Components\TextInput::make('label')->label('Возможность')->required()->maxLength(240),
                            Forms\Components\Select::make('status')->label('Статус')
                                ->options(AccessPlan::FEATURE_STATUSES)->required()->in(array_keys(AccessPlan::FEATURE_STATUSES))->default('planned'),
                        ])->columns(2)->required()->minItems(1)->maxItems(15)->defaultItems(1)
                        ->reorderable()->collapsible()->itemLabel(fn (array $state): ?string => $state['label'] ?? null)
                        ->addActionLabel('Добавить возможность')->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->label('Тариф')->description(fn (AccessPlan $record): string => $record->code)->searchable()->sortable(),
            Tables\Columns\TextColumn::make('account_type')->label('Тип аккаунта')
                ->formatStateUsing(fn (string $state): string => AccessPlan::ACCOUNT_TYPES[$state] ?? $state)->badge()->sortable(),
            Tables\Columns\TextColumn::make('price_rub')->label('В месяц')
                ->formatStateUsing(fn (AccessPlan $record): string => ($record->is_starting_price && $record->price_rub > 0 ? 'от ' : '').$record->displayPrice())->sortable(),
            Tables\Columns\IconColumn::make('is_published')->label('На сайте')->boolean()->sortable(),
            Tables\Columns\IconColumn::make('is_featured')->label('Акцент')->boolean(),
            Tables\Columns\TextColumn::make('sort_order')->label('Порядок')->sortable(),
            Tables\Columns\TextColumn::make('updated_at')->label('Обновлено')->dateTime('d.m.Y H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            Tables\Filters\SelectFilter::make('account_type')->label('Тип аккаунта')->options(AccessPlan::ACCOUNT_TYPES),
            Tables\Filters\TernaryFilter::make('is_published')->label('Публикация'),
        ])->defaultSort('sort_order')->actions([
            Tables\Actions\EditAction::make(),
        ])->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAccessPlans::route('/'),
            'create' => Pages\CreateAccessPlan::route('/create'),
            'edit' => Pages\EditAccessPlan::route('/{record}/edit'),
        ];
    }
}
