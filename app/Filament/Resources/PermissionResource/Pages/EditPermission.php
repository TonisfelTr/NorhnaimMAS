<?php

namespace App\Filament\Resources\PermissionResource\Pages;

use App\Filament\Resources\PermissionResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditPermission extends EditRecord
{
    protected static string $resource = PermissionResource::class;

    public function mount(int | string $record): void { abort(403); }

    public function hydrate(): void { $this->authorizeAccess(); }

    protected function authorizeAccess(): void { abort(403); }

    protected function handleRecordUpdate(Model $record, array $data): Model { abort(403); }

    protected function getHeaderActions(): array { return []; }
}
