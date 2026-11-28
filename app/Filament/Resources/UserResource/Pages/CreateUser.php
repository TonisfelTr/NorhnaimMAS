<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    public function mount(): void { abort(403); }

    public function hydrate(): void { $this->authorizeAccess(); }

    protected function authorizeAccess(): void { abort(403); }

    protected function handleRecordCreation(array $data): Model { abort(403); }

    protected function getHeaderActions(): array { return []; }
}
