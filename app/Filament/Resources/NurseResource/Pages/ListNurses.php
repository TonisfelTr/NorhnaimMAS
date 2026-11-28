<?php

namespace App\Filament\Resources\NurseResource\Pages;

use App\Filament\Resources\NurseResource;
use Filament\Resources\Pages\ListRecords;

class ListNurses extends ListRecords
{
    protected static string $resource = NurseResource::class;

    public function mount(): void
    {
        abort_unless(NurseResource::canViewAny(), 403);
        parent::mount();
    }

    public function hydrate(): void
    {
        abort_unless(NurseResource::canViewAny(), 403);
    }

    protected function getHeaderActions(): array { return []; }
}
