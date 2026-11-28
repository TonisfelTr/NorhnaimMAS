<?php

namespace App\Filament\Resources\RuleResource\Pages;

use App\Filament\Resources\RuleResource;
use App\Filament\Support\RuleDirectory;
use App\Models\Rule;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditRule extends EditRecord
{
    protected static string $resource = RuleResource::class;

    public function mount(int | string $record): void
    {
        abort_unless(RuleResource::canViewAny(), 403);
        parent::mount($record);
    }

    public function hydrate(): void
    {
        abort_unless(RuleResource::canViewAny(), 403);
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        abort_unless(RuleResource::canEdit($this->getRecord()), 403);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof Rule && RuleResource::canEdit($record), 403);
        return RuleDirectory::update($record, $data);
    }

    protected function getRedirectUrl(): string
    {
        return RuleResource::getUrl('index');
    }
}
