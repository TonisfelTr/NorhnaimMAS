<?php

namespace App\Filament\Resources\PatientLinkRequestResource\Pages;

use App\Filament\Resources\PatientLinkRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListPatientLinkRequests extends ListRecords
{
    protected static string $resource = PatientLinkRequestResource::class;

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
