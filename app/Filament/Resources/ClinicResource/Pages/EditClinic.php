<?php

namespace App\Filament\Resources\ClinicResource\Pages;

use App\Filament\Resources\ClinicResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class EditClinic extends EditRecord
{
    protected static string $resource = ClinicResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return Arr::only($data, ['name', 'clinic_type', 'city', 'address', 'status', 'parent_clinic_id', 'headmaster_id', 'okato', 'inpatient_mode', 'description']);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return Arr::only($data, ['description']);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(ClinicResource::canEdit($record), 403);

        // Do not trust form state or disabled controls; enforce at the actual write.
        $data = Arr::only($data, ['description']);

        return $data === [] ? $record : parent::handleRecordUpdate($record, $data);
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
