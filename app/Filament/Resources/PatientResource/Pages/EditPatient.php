<?php

namespace App\Filament\Resources\PatientResource\Pages;

use App\Filament\Resources\PatientResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditPatient extends EditRecord
{
    protected static string $resource = PatientResource::class;

    public function mount(int | string $record): void
    {
        abort(403);
    }

    // Re-check authorization on every subsequent Livewire request.
    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        abort(403);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort(403);
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
