<?php

namespace App\Filament\Resources\ClinicResource\Pages;

use App\Filament\Resources\ClinicResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateClinic extends CreateRecord
{
    protected static string $resource = ClinicResource::class;

    // Re-check authorization on every subsequent Livewire request.
    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        abort(403);
    }

    protected function handleRecordCreation(array $data): Model
    {
        abort(403);
    }
}
