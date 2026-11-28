<?php

namespace App\Filament\Resources;

use App\Filament\Resources\NurseResource\Pages;
use App\Models\Nurse;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use App\Filament\Support\PlatformReadOnlyResource;
use Filament\Tables;
use Filament\Tables\Table;

class NurseResource extends Resource
{
    use PlatformReadOnlyResource;

    protected static bool $isGloballySearchable = false;
    protected static ?string $model = Nurse::class;

    protected static ?string $navigationIcon = 'heroicon-o-heart';

    protected static ?string $navigationGroup = 'Пользователи';

    protected static ?string $navigationLabel = 'Медсестры';

    protected static ?string $modelLabel = 'медсестру';

    protected static ?string $pluralModelLabel = 'медсестры';

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('surname')
                    ->label('Фамилия')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('name')
                    ->label('Имя')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('patronym')
                    ->label('Отчество')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('clinic.name')
                    ->label('Клиника')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('user.login')
                    ->label('Пользователь')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('profession')
                    ->label('Профессия')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Дата создания')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                // возможные фильтры
            ])
            ->actions([])
            ->bulkActions([])
            ->recordUrl(null);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNurses::route('/'),
            'create' => Pages\CreateNurse::route('/create'),
            'edit' => Pages\EditNurse::route('/{record}/edit'),
        ];
    }
}
