<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PatientResource\Pages;
use App\Models\Patient;
use App\Filament\Support\RegistrationDirectoryAccess;
use Illuminate\Database\Eloquent\Model;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class PatientResource extends Resource
{
    protected static ?string $model = Patient::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';
    protected static ?string $navigationLabel = 'Пациенты';
    protected static ?string $navigationGroup = 'Пользователи';
    protected static ?string $modelLabel = 'пациента';
    protected static ?string $pluralModelLabel = 'пациенты';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    public static function canForceDeleteAny(): bool
    {
        return false;
    }

    public static function canRestore(Model $record): bool
    {
        return false;
    }

    public static function canRestoreAny(): bool
    {
        return false;
    }

    public static function canReplicate(Model $record): bool
    {
        return false;
    }

    public static function canReorder(): bool
    {
        return false;
    }

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin()
            && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin()
            && parent::canView($record);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('surname')->sortable()->searchable()->label('Фамилия'),
                Tables\Columns\TextColumn::make('name')->sortable()->searchable()->label('Имя'),
                Tables\Columns\TextColumn::make('patronym')->searchable()->label('Отчество'),
                Tables\Columns\TextColumn::make('birth_at')->date('d.m.Y')->sortable()->label('Дата рождения'),
            ])
            ->filters([])
            ->actions([])
            ->bulkActions([])
            ->recordUrl(null);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPatients::route('/'),
            'create' => Pages\CreatePatient::route('/create'),
            'edit' => Pages\EditPatient::route('/{record}/edit'),
        ];
    }
}
