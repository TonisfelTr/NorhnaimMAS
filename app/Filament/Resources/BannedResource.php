<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BannedResource\Pages;
use App\Models\Banned;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use App\Filament\Support\RegistrationDirectoryAccess;
use Illuminate\Database\Eloquent\Model;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

class BannedResource extends Resource
{
    protected static ?string $model = Banned::class;
    protected static ?string $navigationIcon = 'heroicon-o-lock-closed';
    protected static ?string $navigationLabel = 'Блокировки';
    protected static ?string $navigationGroup = 'Общие настройки';
    protected static ?string $pluralLabel = 'Блокировки';
    protected static ?string $modelLabel = 'блокировку';

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin() && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin() && parent::canView($record);
    }

    public static function canCreate(): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin() && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin() && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin() && parent::canDelete($record);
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
            Forms\Components\Select::make('user_id')
                ->label('Пользователь')
                ->searchable()
                ->options(fn (): array => static::userOptions(''))
                ->getSearchResultsUsing(fn (string $search): array => static::userOptions($search))
                ->getOptionLabelUsing(fn ($value): ?string => static::userOptionLabel($value))
                ->preload()
                ->disabledOn('edit')
                ->dehydrated(fn (string $operation): bool => $operation === 'create')
                ->required(fn (string $operation): bool => $operation === 'create'),

            Forms\Components\Select::make('rule_id')
                ->label('Причина блокировки')
                ->relationship('rule', 'text')
                ->searchable()
                ->preload()
                ->helperText('Если список пуст, сначала заполните справочник причин блокировки.')
                ->required(),

            Forms\Components\DatePicker::make('from')
                ->label('Дата начала блокировки')
                ->default(Carbon::today())
                ->required(),

            Forms\Components\DatePicker::make('to')
                ->label('Дата окончания блокировки')
                ->afterOrEqual('from')
                ->helperText('Включительно до конца дня. Пустая дата — бессрочно.'),
        ]);
    }

    /** Read raw account labels without invoking the cached User login accessor. */
    private static function userOptions(string $search): array
    {
        abort_unless(static::canViewAny(), 403);

        $query = User::query()->toBase()
            ->select('users.id', 'users.login', 'users.email');
        $search = trim($search);

        if ($search !== '') {
            $query->where(function ($query) use ($search): void {
                $pattern = '%' . $search . '%';
                $query->where('users.login', 'ilike', $pattern)
                    ->orWhere('users.email', 'ilike', $pattern);

                $id = ltrim($search, '#');
                if (ctype_digit($id) && strlen($id) <= 18) {
                    $query->orWhere('users.id', $id);
                }
            });
        }

        return $query->orderBy('users.login')->orderBy('users.id')->limit(50)->get()
            ->mapWithKeys(fn ($user): array => [$user->id => static::formatUserOption($user)])
            ->all();
    }

    private static function userOptionLabel(mixed $value): ?string
    {
        abort_unless(static::canViewAny(), 403);

        if ((!is_int($value) && !is_string($value))
            || !ctype_digit((string) $value) || strlen((string) $value) > 18) {
            return null;
        }

        $user = User::query()->toBase()
            ->select('users.id', 'users.login', 'users.email')
            ->where('users.id', $value)->first();

        return $user ? static::formatUserOption($user) : null;
    }

    private static function formatUserOption(object $user): string
    {
        $login = trim((string) $user->login);
        $email = trim((string) $user->email);
        $label = $login !== '' ? $login : 'Пользователь';

        if ($email !== '') {
            $label .= ' — ' . $email;
        }

        return $label . ' (#' . $user->id . ')';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('user.login')
                    ->label('Пользователь')
                    ->sortable()->searchable(),

                Tables\Columns\TextColumn::make('rule.text')
                    ->label('Причина')
                    ->sortable()->searchable(),

                Tables\Columns\TextColumn::make('admin.login')
                    ->label('Заблокировал')
                    ->sortable(),

                Tables\Columns\TextColumn::make('from')
                    ->label('С')
                    ->dateTime('d.m.Y H:i:s')
                    ->sortable(),

                Tables\Columns\TextColumn::make('to')
                    ->label('До')
                    ->placeholder('Бессрочно')
                    ->dateTime('d.m.Y H:i:s')
                    ->sortable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Создано')
                    ->dateTime('d.m.Y')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('rule_id')
                    ->relationship('rule', 'text')
                    ->label('Причина'),

                Tables\Filters\SelectFilter::make('admin_id')
                    ->relationship('admin', 'login')
                    ->label('Администратор'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBanneds::route('/'),
            'create' => Pages\CreateBanned::route('/create'),
            'edit' => Pages\EditBanned::route('/{record}/edit'),
        ];
    }
}
