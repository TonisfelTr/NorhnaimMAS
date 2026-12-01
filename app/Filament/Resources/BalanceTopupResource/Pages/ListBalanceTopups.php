<?php

declare(strict_types=1);

namespace App\Filament\Resources\BalanceTopupResource\Pages;

use App\Filament\Resources\BalanceTopupResource;
use Filament\Resources\Pages\ListRecords;

class ListBalanceTopups extends ListRecords
{
    protected static string $resource = BalanceTopupResource::class;
    public function hydrate(): void { abort_unless(BalanceTopupResource::canViewAny(), 403); }
    protected function getHeaderActions(): array { return []; }
}
