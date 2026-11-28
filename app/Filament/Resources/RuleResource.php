<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RuleResource\Pages;
use App\Filament\Support\RegistrationDirectoryAccess;
use App\Filament\Support\RuleDirectory;
use App\Models\Rule;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class RuleResource extends Resource
{
    protected static ?string $model = Rule::class;
    protected static ?string $navigationIcon = 'heroicon-o-list-bullet';
    protected static ?string $navigationLabel = 'Причины блокировки';
    protected static ?string $navigationGroup = 'Общие настройки';
    protected static ?string $pluralLabel = 'Причины блокировки';
    protected static ?string $modelLabel = 'причину блокировки';
    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin() && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny() && $record instanceof Rule && parent::canView($record);
    }

    public static function canCreate(): bool
    {
        return static::canViewAny() && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        return static::canViewAny() && $record instanceof Rule && $record->exists
            && parent::canEdit($record) && !$record->bans()->exists();
    }

    public static function canDelete(Model $record): bool
    {
        return static::canViewAny() && $record instanceof Rule && $record->exists
            && parent::canDelete($record) && !$record->bans()->exists();
    }

    public static function canDeleteAny(): bool { return false; }
    public static function canForceDelete(Model $record): bool { return false; }
    public static function canForceDeleteAny(): bool { return false; }
    public static function canRestore(Model $record): bool { return false; }
    public static function canRestoreAny(): bool { return false; }
    public static function canReplicate(Model $record): bool { return false; }
    public static function canReorder(): bool { return false; }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('point')
                ->label('Пункт правил')
                ->placeholder('Например, 2.1')
                ->maxLength(255)
                ->required(),
            Forms\Components\Textarea::make('text')
                ->label('Причина блокировки')
                ->rows(4)
                ->maxLength(4000)
                ->required()
                ->columnSpanFull()
                ->helperText('После использования причины её текст и пункт нельзя менять в справочнике.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('bans'))
            ->defaultSort('id', 'asc')
            ->columns([
                Tables\Columns\TextColumn::make('point')->label('Пункт')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('text')->label('Причина блокировки')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('bans_count')->label('Блокировок')->numeric()->sortable(),
                Tables\Columns\TextColumn::make('usage_state')->label('Статус')
                    ->state(fn (Rule $record): string => (int) $record->bans_count > 0 ? 'Используется в истории' : 'Не использовалась')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Используется в истории' ? 'warning' : 'gray'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->visible(fn (Rule $record): bool => static::canEdit($record)),
                Tables\Actions\Action::make('deleteUnusedReason')
                    ->label('Удалить')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Удалить неиспользованную причину?')
                    ->visible(fn (Rule $record): bool => static::canDelete($record))
                    ->action(function (Rule $record): void {
                        RuleDirectory::delete($record);
                        Notification::make()->success()->title('Причина удалена')->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRules::route('/'),
            'create' => Pages\CreateRule::route('/create'),
            'edit' => Pages\EditRule::route('/{record}/edit'),
        ];
    }
}
