<?php

declare(strict_types=1);

namespace App\Filament\Resources\AccessPlanResource\Pages;

use App\Filament\Resources\AccessPlanResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class EditAccessPlan extends EditRecord
{
    protected static string $resource = AccessPlanResource::class;

    public function hydrate(): void
    {
        abort_unless(AccessPlanResource::canViewAny(), 403);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(AccessPlanResource::canEdit($record), 403);

        // Never allow an existing catalogue code or account type to be changed via Livewire.
        $allowed = array_diff($record->getFillable(), ['code', 'account_type']);

        return parent::handleRecordUpdate($record, Arr::only($data, $allowed));
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
