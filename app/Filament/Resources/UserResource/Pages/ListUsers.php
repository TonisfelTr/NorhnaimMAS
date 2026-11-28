<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Resources\Pages\ListRecords;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    public function mount(): void
    {
        abort_unless(UserResource::canViewAny(), 403);
        parent::mount();
    }

    public function hydrate(): void
    {
        abort_unless(UserResource::canViewAny(), 403);
    }

    protected function getHeaderActions(): array { return []; }
}
