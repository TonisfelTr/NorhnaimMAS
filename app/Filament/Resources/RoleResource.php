<?php

namespace App\Filament\Resources;

use Filament\Forms\Form;
use Filament\Resources\Resource;
use App\Filament\Support\PlatformReadOnlyResource;
use Filament\Tables;
use Filament\Tables\Table;
use Spatie\Permission\Models\Role;
use App\Filament\Resources\RoleResource\Pages;

class RoleResource extends Resource
{
    use PlatformReadOnlyResource;

    protected static bool $isGloballySearchable = false;
    protected static ?string $model = Role::class;

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';
    protected static ?string $navigationLabel = 'Роли';
    protected static ?string $navigationGroup = 'Пользователи';
    protected static ?string $modelLabel = 'роль';
    protected static ?string $pluralModelLabel = 'роли';

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),

                Tables\Columns\TextColumn::make('name')
                    ->label('Название роли')
                    ->searchable(),

                Tables\Columns\TextColumn::make('permissions.name')
                    ->label('Права')
                    ->badge(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Создано')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
            ])
            ->filters([])
            ->actions([])
            ->bulkActions([])
            ->recordUrl(null);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRoles::route('/'),
            'create' => Pages\CreateRole::route('/create'),
            'edit' => Pages\EditRole::route('/{record}/edit'),
        ];
    }
}
