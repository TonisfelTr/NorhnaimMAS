<?php

namespace App\Filament\Resources\BannedResource\Pages;

use App\Filament\Resources\BannedResource;
use App\Filament\Support\ModerationFormData;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditBanned extends EditRecord
{
    protected static string $resource = BannedResource::class;

    public function mount(int | string $record): void
    {
        abort_unless(BannedResource::canViewAny(), 403);
        parent::mount($record);
    }

    public function hydrate(): void
    {
        abort_unless(BannedResource::canViewAny(), 403);
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        abort_unless(BannedResource::canEdit($this->getRecord()), 403);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(BannedResource::canEdit($record), 403);
        return parent::handleRecordUpdate($record, ModerationFormData::forUpdate($data));
    }

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
