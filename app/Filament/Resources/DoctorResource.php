<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DoctorResource\Pages;
use App\Models\Doctor;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use App\Filament\Support\RegistrationDirectoryAccess;
use Illuminate\Database\Eloquent\Model;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DoctorResource extends Resource
{
    protected static ?string $model = Doctor::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';
    protected static ?string $navigationGroup = 'Пользователи';
    protected static ?string $navigationLabel = 'Врачи';
    protected static ?string $pluralLabel = 'Врачи';
    protected static ?string $modelLabel = 'Врач';

    protected static ?string $recordTitleAttribute = 'surname';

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
            Section::make('Профиль врача — только просмотр')
                ->description('Квалификация, членство в клинике и связь с аккаунтом изменяются через предусмотренные процессы, а не через этот справочник.')
                ->columns(3)
                ->schema([
                    TextInput::make('surname')->label('Фамилия')->disabled()->dehydrated(false),
                    TextInput::make('name')->label('Имя')->disabled()->dehydrated(false),
                    TextInput::make('patronym')->label('Отчество')->disabled()->dehydrated(false),
                    DatePicker::make('birth_at')->label('Дата рождения')->disabled()->dehydrated(false),
                    TextInput::make('profession')->label('Должность')->disabled()->dehydrated(false),
                    TextInput::make('status')->label('Специальность')->disabled()->dehydrated(false),
                    TextInput::make('clinic_id')->label('ID клиники (legacy)')->disabled()->dehydrated(false),
                    TextInput::make('user_id')->label('ID пользователя')->disabled()->dehydrated(false),
                    TextInput::make('city')->label('Город')->disabled()->dehydrated(false),
                    Textarea::make('address_job')->label('Рабочий адрес')->disabled()->dehydrated(false)->columnSpanFull(),
                    Toggle::make('ready_for_telemedicine')->label('Готов к телемедицине')->disabled()->dehydrated(false),
                    TextInput::make('accreditation_status')->label('Статус аккредитации')->disabled()->dehydrated(false),
                    DatePicker::make('accreditation_valid_until')->label('Аккредитация до')->disabled()->dehydrated(false),
                ]),
            Section::make('Публичное описание')
                ->schema([
                    Textarea::make('about')->label('О враче')->rows(5)->maxLength(5000)->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('photo_url')
                    ->label('')
                    ->square()
                    ->height(44)
                    ->width(44),

                TextColumn::make('surname')
                    ->label('Фамилия')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('name')
                    ->label('Имя')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('patronym')
                    ->label('Отчество')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('profession')
                    ->label('Должность')
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('status')
                    ->label('Специальность')
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('clinic.name')
                    ->label('Клиника')
                    ->searchable()
                    ->sortable()
                    ->placeholder('Частная практика')
                    ->wrap(),

                TextColumn::make('city')
                    ->label('Город')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('phone')
                    ->label('Телефон')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('email')
                    ->label('E-mail')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('ready_for_telemedicine')
                    ->label('Телемедицина')
                    ->boolean()
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Добавлен')
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('city')
                    ->label('Город')
                    ->options(
                        fn (): array => Doctor::query()
                            ->whereNotNull('city')
                            ->where('city', '<>', '')
                            ->select('city')
                            ->distinct()
                            ->orderBy('city')
                            ->pluck('city', 'city')
                            ->all()
                    ),

                SelectFilter::make('profession')
                    ->label('Должность')
                    ->options(
                        fn (): array => Doctor::query()
                            ->whereNotNull('profession')
                            ->where('profession', '<>', '')
                            ->select('profession')
                            ->distinct()
                            ->orderBy('profession')
                            ->pluck('profession', 'profession')
                            ->all()
                    ),

                SelectFilter::make('status')
                    ->label('Специальность')
                    ->options(
                        fn (): array => Doctor::query()
                            ->whereNotNull('status')
                            ->where('status', '<>', '')
                            ->select('status')
                            ->distinct()
                            ->orderBy('status')
                            ->pluck('status', 'status')
                            ->all()
                    ),

                SelectFilter::make('clinic_id')
                    ->label('Клиника')
                    ->relationship(
                        name: 'clinic',
                        titleAttribute: 'name',
                    ),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->label('Изменить описание'),
            ])
            ->bulkActions([])
            ->defaultSort('surname')
            ->striped()
            ->persistFiltersInSession()
            ->persistSearchInSession();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with([
                'clinic',
                'user',
                'media',
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDoctors::route('/'),
            'create' => Pages\CreateDoctor::route('/create'),
            'edit' => Pages\EditDoctor::route('/{record}/edit'),
        ];
    }
}
