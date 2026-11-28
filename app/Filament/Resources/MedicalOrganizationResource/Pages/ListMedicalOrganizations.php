<?php

declare(strict_types=1);

namespace App\Filament\Resources\MedicalOrganizationResource\Pages;

use App\Filament\Resources\MedicalOrganizationResource;
use Filament\Resources\Pages\ListRecords;

class ListMedicalOrganizations extends ListRecords
{
    protected static string $resource = MedicalOrganizationResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getTitle(): string
    {
        return 'Медицинские организации';
    }
}
