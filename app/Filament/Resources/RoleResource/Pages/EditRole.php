<?php

namespace App\Filament\Resources\RoleResource\Pages;

use App\Filament\Resources\RoleResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    public function mount(int | string $record): void { abort(403); }

    public function hydrate(): void { $this->authorizeAccess(); }

    protected function authorizeAccess(): void { abort(403); }

    protected function handleRecordUpdate(Model $record, array $data): Model { abort(403); }

    protected function getHeaderActions(): array { return []; }
}
