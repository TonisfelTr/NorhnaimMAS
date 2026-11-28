<?php

namespace App\Filament\Resources\RuleResource\Pages;

use App\Filament\Resources\RuleResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListRules extends ListRecords
{
    protected static string $resource = RuleResource::class;

    public function mount(): void
    {
        abort_unless(RuleResource::canViewAny(), 403);
        parent::mount();
    }

    public function hydrate(): void
    {
        abort_unless(RuleResource::canViewAny(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()->label('Создать причину')];
    }
}
