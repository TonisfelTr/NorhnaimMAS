<?php

declare(strict_types=1);

namespace App\Http\Requests\Organizations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMedicalOrganizationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->hasVerifiedEmail();
    }

    protected function prepareForValidation(): void
    {
        $textFields = [
            'name',
            'short_name',
            'inn',
            'ogrn',
            'kpp',
            'legal_address',
            'contact_phone',
            'contact_email',
            'license_number',
            'license_registry_number',
            'license_issuer',
            'activity_address',
            'activity_types',
            'clinic_name',
            'clinic_city',
            'clinic_address',
            'clinic_phone',
            'clinic_description',
        ];

        $normalized = [];

        foreach ($textFields as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $normalized[$field] = trim($this->input($field));
            }
        }

        if (isset($normalized['inn'])) {
            $normalized['inn'] = preg_replace('/\D+/', '', $normalized['inn']);
        }

        if (isset($normalized['ogrn'])) {
            $normalized['ogrn'] = preg_replace('/\D+/', '', $normalized['ogrn']);
        }

        if (isset($normalized['kpp'])) {
            $normalized['kpp'] = preg_replace('/\D+/', '', $normalized['kpp']);
        }

        $this->merge($normalized);
    }

    public function rules(): array
    {
        $type = (string) $this->input('organization_type');
        $innDigits = $type === 'individual_entrepreneur' ? 12 : 10;
        $ogrnDigits = $type === 'individual_entrepreneur' ? 15 : 13;

        $activeUnique = static fn (string $column) => Rule::unique(
            'medical_organizations',
            $column
        )->where(
            static fn ($query) => $query
                ->where('status', '<>', 'rejected')
                ->whereNull('deleted_at')
        );

        return [
            'organization_type' => [
                'required',
                Rule::in(['legal_entity', 'individual_entrepreneur']),
            ],
            'name' => ['required', 'string', 'max:500'],
            'short_name' => ['nullable', 'string', 'max:255'],
            'inn' => ['required', 'digits:' . $innDigits, $activeUnique('inn')],
            'ogrn' => ['required', 'digits:' . $ogrnDigits, $activeUnique('ogrn')],
            'kpp' => ['nullable', 'digits:9'],
            'legal_address' => ['required', 'string', 'max:2000'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'contact_email' => ['nullable', 'email', 'max:255'],

            'license_number' => ['required', 'string', 'max:100'],
            'license_registry_number' => ['nullable', 'string', 'max:100'],
            'license_issuer' => ['required', 'string', 'max:1000'],
            'license_issued_at' => ['required', 'date'],
            'license_valid_until' => ['nullable', 'date', 'after_or_equal:license_issued_at'],
            'activity_address' => ['nullable', 'string', 'max:2000'],
            'activity_types' => ['required', 'string', 'max:5000'],
            'license_document' => [
                'required',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:10240',
            ],

            'clinic_name' => ['required', 'string', 'max:255'],
            'clinic_city' => ['nullable', 'string', 'max:255'],
            'clinic_address' => ['required', 'string', 'max:2000'],
            'clinic_phone' => ['nullable', 'string', 'max:50'],
            'clinic_description' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $inn = $this->input('inn');
            $ogrn = $this->input('ogrn');
            if (is_string($inn) && !$validator->errors()->has('inn')
                && !\App\Services\PublicRegistrationService::validInn($inn)) {
                $validator->errors()->add('inn', 'Неверное контрольное число ИНН.');
            }
            if (is_string($ogrn) && !$validator->errors()->has('ogrn')
                && !\App\Services\PublicRegistrationService::validOgrn($ogrn)) {
                $validator->errors()->add('ogrn', 'Неверное контрольное число ОГРН/ОГРНИП.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'organization_type.required' => 'Выберите организационно-правовую форму.',
            'organization_type.in' => 'Выбрана неподдерживаемая форма организации.',
            'name.required' => 'Укажите полное наименование организации.',
            'inn.required' => 'Укажите ИНН.',
            'inn.digits' => 'ИНН должен содержать :digits цифр для выбранной формы организации.',
            'inn.unique' => 'Организация с таким ИНН уже зарегистрирована или ожидает проверки.',
            'ogrn.required' => 'Укажите ОГРН или ОГРНИП.',
            'ogrn.digits' => 'ОГРН/ОГРНИП должен содержать :digits цифр.',
            'ogrn.unique' => 'Организация с таким ОГРН/ОГРНИП уже зарегистрирована или ожидает проверки.',
            'legal_address.required' => 'Укажите юридический адрес.',
            'contact_email.email' => 'Укажите корректный контактный e-mail.',
            'license_number.required' => 'Укажите номер медицинской лицензии.',
            'license_issuer.required' => 'Укажите орган, выдавший лицензию.',
            'license_issued_at.required' => 'Укажите дату выдачи лицензии.',
            'activity_types.required' => 'Укажите виды медицинской деятельности по лицензии.',
            'license_document.required' => 'Загрузите скан или электронный документ лицензии.',
            'license_document.mimes' => 'Документ лицензии должен быть в формате PDF, JPG или PNG.',
            'license_document.max' => 'Размер документа лицензии не должен превышать 10 МБ.',
            'clinic_name.required' => 'Укажите название первой клиники.',
            'clinic_address.required' => 'Укажите адрес первой клиники.',
        ];
    }

    public function attributes(): array
    {
        return [
            'organization_type' => 'форма организации',
            'name' => 'наименование',
            'inn' => 'ИНН',
            'ogrn' => 'ОГРН/ОГРНИП',
            'kpp' => 'КПП',
            'legal_address' => 'юридический адрес',
            'license_number' => 'номер лицензии',
            'license_document' => 'документ лицензии',
            'clinic_name' => 'название клиники',
            'clinic_address' => 'адрес клиники',
        ];
    }
}
