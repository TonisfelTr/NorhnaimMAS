<?php

namespace App\Filament\Resources\DoctorResource\Pages;

use App\Filament\Resources\DoctorResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class EditDoctor extends EditRecord
{
    protected static string $resource = DoctorResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return Arr::only($data, ['surname', 'name', 'patronym', 'birth_at', 'profession', 'status', 'clinic_id', 'user_id', 'city', 'address_job', 'ready_for_telemedicine', 'accreditation_status', 'accreditation_valid_until', 'about']);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return Arr::only($data, ['about']);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(DoctorResource::canEdit($record), 403);

        // Do not trust form state or disabled controls; enforce at the actual write.
        $data = Arr::only($data, ['about']);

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
