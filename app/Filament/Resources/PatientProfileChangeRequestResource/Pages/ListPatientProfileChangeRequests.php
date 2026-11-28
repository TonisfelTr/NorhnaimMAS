<?php

namespace App\Filament\Resources\PatientProfileChangeRequestResource\Pages;

use App\Filament\Resources\PatientProfileChangeRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListPatientProfileChangeRequests extends ListRecords
{
    protected static string $resource = PatientProfileChangeRequestResource::class;

    public function mount(): void
    {
        abort(403);
    }

    public function hydrate(): void
    {
        abort(403);
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
