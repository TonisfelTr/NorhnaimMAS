<?php

namespace App\Filament\Resources\BannedResource\Pages;

use App\Filament\Resources\BannedResource;
use App\Filament\Support\ModerationFormData;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateBanned extends CreateRecord
{
    protected static string $resource = BannedResource::class;

    public function hydrate(): void { $this->authorizeAccess(); }

    protected function authorizeAccess(): void
    {
        abort_unless(BannedResource::canCreate(), 403);
    }

    protected function handleRecordCreation(array $data): Model
    {
        $this->authorizeAccess();
        return parent::handleRecordCreation(ModerationFormData::forCreate($data));
    }
}
