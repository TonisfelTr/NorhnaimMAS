<?php

declare(strict_types=1);

namespace App\Filament\Resources\AccessPlanResource\Pages;

use App\Filament\Resources\AccessPlanResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListAccessPlans extends ListRecords
{
    protected static string $resource = AccessPlanResource::class;

    public function hydrate(): void
    {
        abort_unless(AccessPlanResource::canViewAny(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
