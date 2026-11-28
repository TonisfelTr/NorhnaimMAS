<?php

namespace App\Filament\Resources\PermissionResource\Pages;

use App\Filament\Resources\PermissionResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreatePermission extends CreateRecord
{
    protected static string $resource = PermissionResource::class;

    public function mount(): void { abort(403); }

    public function hydrate(): void { $this->authorizeAccess(); }

    protected function authorizeAccess(): void { abort(403); }

    protected function handleRecordCreation(array $data): Model { abort(403); }

    protected function getHeaderActions(): array { return []; }
}
