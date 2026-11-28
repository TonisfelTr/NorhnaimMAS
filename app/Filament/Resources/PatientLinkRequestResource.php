<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PatientLinkRequestResource\Pages;
use App\Models\PatientLinkRequest;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Former global identity review endpoint. Retained as deny-only for old URLs and Livewire snapshots. */
class PatientLinkRequestResource extends Resource
{
    protected static ?string $model = PatientLinkRequest::class;
    protected static bool $isGloballySearchable = false;
    protected static ?string $navigationLabel = 'Заявки на привязку карт';

    public static function canViewAny(): bool { return false; }
    public static function canView(Model $record): bool { return false; }
    public static function canCreate(): bool { return false; }
    public static function canEdit(Model $record): bool { return false; }
    public static function canDelete(Model $record): bool { return false; }
    public static function canDeleteAny(): bool { return false; }
    public static function canForceDelete(Model $record): bool { return false; }
    public static function canForceDeleteAny(): bool { return false; }
    public static function canRestore(Model $record): bool { return false; }
    public static function canRestoreAny(): bool { return false; }
    public static function canReplicate(Model $record): bool { return false; }
    public static function canReorder(): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereRaw('1 = 0');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([])->filters([])->actions([])->bulkActions([])->recordUrl(null);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListPatientLinkRequests::route('/')];
    }
}
