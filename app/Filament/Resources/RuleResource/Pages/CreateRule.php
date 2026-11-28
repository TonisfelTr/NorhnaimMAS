<?php

namespace App\Filament\Resources\RuleResource\Pages;

use App\Filament\Resources\RuleResource;
use App\Filament\Support\RuleDirectory;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateRule extends CreateRecord
{
    protected static string $resource = RuleResource::class;

    public function hydrate(): void { $this->authorizeAccess(); }

    protected function authorizeAccess(): void
    {
        abort_unless(RuleResource::canCreate(), 403);
    }

    protected function handleRecordCreation(array $data): Model
    {
        $this->authorizeAccess();
        return RuleDirectory::create($data);
    }

    protected function getRedirectUrl(): string
    {
        return RuleResource::getUrl('index');
    }
}
