<?php

declare(strict_types=1);

namespace App\Filament\Resources\AccessPlanResource\Pages;

use App\Filament\Resources\AccessPlanResource;
use App\Models\AccessPlan;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class CreateAccessPlan extends CreateRecord
{
    protected static string $resource = AccessPlanResource::class;

    public function hydrate(): void
    {
        abort_unless(AccessPlanResource::canCreate(), 403);
    }

    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(AccessPlanResource::canCreate(), 403);

        return parent::handleRecordCreation(Arr::only($data, (new AccessPlan())->getFillable()));
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
