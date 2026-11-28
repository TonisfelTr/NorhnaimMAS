<?php

namespace App\Filament\Resources\PermissionResource\Pages;

use App\Filament\Resources\PermissionResource;
use Filament\Resources\Pages\ListRecords;

class ListPermissions extends ListRecords
{
    protected static string $resource = PermissionResource::class;

    public function mount(): void
    {
        abort_unless(PermissionResource::canViewAny(), 403);
        parent::mount();
    }

    public function hydrate(): void
    {
        abort_unless(PermissionResource::canViewAny(), 403);
    }

    protected function getHeaderActions(): array { return []; }
}
