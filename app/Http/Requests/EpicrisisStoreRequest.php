<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EpicrisisStoreRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return auth()->user()->can('create-epicrisis');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string'],
            'diagnose_id' => ['required', 'integer', 'exists:diagnoses,id'],
            'created_at' => ['required', 'date'],
        ];
    }
}
