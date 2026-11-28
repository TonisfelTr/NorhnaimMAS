<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Resources\Pages\ViewRecord;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    public function mount(int | string $record): void
    {
        abort_unless(UserResource::canViewAny(), 403);
        parent::mount($record);
    }

    public function hydrate(): void
    {
        abort_unless(UserResource::canViewAny(), 403);
        $this->authorizeAccess();
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // Placeholders render server-side. Do not serialize account attributes
        // into the Livewire form snapshot (including tokens/hidden fields).
        return [];
    }

    protected function getHeaderActions(): array { return []; }
}
