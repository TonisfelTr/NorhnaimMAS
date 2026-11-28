<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ClinicResource\Pages;
use App\Models\Clinic;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use App\Filament\Support\RegistrationDirectoryAccess;
use Illuminate\Database\Eloquent\Model;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ClinicResource extends Resource
{
    protected static ?string $model = Clinic::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';
    protected static ?string $navigationGroup = 'Справочники';
    protected static ?string $navigationLabel = 'Клиники';
    protected static ?string $pluralLabel = 'Клиники';
    protected static ?string $modelLabel = 'Клиника';
    protected static ?string $recordTitleAttribute = 'name';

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

    public static function canEdit(Model $record): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin()
            && parent::canEdit($record);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Данные клиники — только просмотр')
                ->description('Статус, адрес, структура и полномочия клиники изменяются через предусмотренные процессы регистрации и управления организацией.')
                ->columns(3)
                ->schema([
                    TextInput::make('name')->label('Название')->disabled()->dehydrated(false),
                    TextInput::make('clinic_type')->label('Тип клиники')->disabled()->dehydrated(false),
                    TextInput::make('city')->label('Город')->disabled()->dehydrated(false),
                    Textarea::make('address')->label('Адрес')->disabled()->dehydrated(false)->columnSpanFull(),
                    TextInput::make('status')->label('Статус')->disabled()->dehydrated(false),
                    TextInput::make('parent_clinic_id')->label('ID головной клиники')->disabled()->dehydrated(false),
                    TextInput::make('headmaster_id')->label('ID главного врача')->disabled()->dehydrated(false),
                    TextInput::make('okato')->label('ОКАТО')->disabled()->dehydrated(false),
                    TextInput::make('inpatient_mode')->label('Режим стационара')->disabled()->dehydrated(false),
                ]),
            Section::make('Публичное описание')
                ->schema([
                    Textarea::make('description')->label('Описание')->rows(5)->maxLength(5000)->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                SpatieMediaLibraryImageColumn::make('photos')
                    ->label('Фото')
                    ->collection('photos')
                    ->square()
                    ->stacked()
                    ->limit(3)
                    ->limitedRemainingText(),

                TextColumn::make('name')
                    ->label('Название')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->wrap(),

                TextColumn::make('clinic_type')
                    ->label('Тип')
                    ->badge()
                    ->formatStateUsing(
                        static fn (?string $state): string =>
                            $state === 'inpatient'
                                ? 'Стационар'
                                : 'Амбулатория'
                    )
                    ->color(
                        static fn (?string $state): string =>
                            $state === 'inpatient'
                                ? 'warning'
                                : 'info'
                    )
                    ->sortable(),

                TextColumn::make('city')
                    ->label('Город')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—'),

                TextColumn::make('address')
                    ->label('Адрес')
                    ->searchable()
                    ->wrap(),

                TextColumn::make('phones')
                    ->label('Телефоны')
                    ->formatStateUsing(
                        static function (mixed $state): string {
                            if (is_string($state)) {
                                $decoded = json_decode($state, true);
                                $state = is_array($decoded) ? $decoded : [];
                            }

                            if (!is_array($state)) {
                                return '—';
                            }

                            $phones = collect($state)
                                ->pluck('phone')
                                ->filter(
                                    static fn ($phone): bool =>
                                        trim((string) $phone) !== ''
                                )
                                ->map(
                                    static fn ($phone): string =>
                                        trim((string) $phone)
                                )
                                ->values();

                            return $phones->isNotEmpty()
                                ? $phones->implode(', ')
                                : '—';
                        }
                    )
                    ->wrap()
                    ->toggleable(),

                TextColumn::make('services')
                    ->label('Форматы')
                    ->formatStateUsing(
                        static function (mixed $state): string {
                            if (is_string($state)) {
                                $decoded = json_decode($state, true);
                                $state = is_array($decoded) ? $decoded : [];
                            }

                            $items = is_array($state)
                                ? $state
                                : [];

                            $labels = [];

                            if (in_array('in_person', $items, true)) {
                                $labels[] = 'Очно';
                            }

                            if (in_array('telemedicine', $items, true)) {
                                $labels[] = 'Телемедицина';
                            }

                            return $labels !== []
                                ? implode(', ', $labels)
                                : '—';
                        }
                    )
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label('Добавлена')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('clinic_type')
                    ->label('Тип клиники')
                    ->options([
                        'outpatient' => 'Амбулатория',
                        'inpatient' => 'Стационар',
                    ]),

                SelectFilter::make('city')
                    ->label('Город')
                    ->options(
                        fn (): array => Clinic::query()
                            ->whereNotNull('city')
                            ->where('city', '<>', '')
                            ->select('city')
                            ->distinct()
                            ->orderBy('city')
                            ->pluck('city', 'city')
                            ->all()
                    ),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->label('Изменить описание'),
            ])
            ->bulkActions([])
            ->defaultSort('name')
            ->striped()
            ->persistFiltersInSession()
            ->persistSearchInSession();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('media');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClinics::route('/'),
            'create' => Pages\CreateClinic::route('/create'),
            'edit' => Pages\EditClinic::route('/{record}/edit'),
        ];
    }
}
