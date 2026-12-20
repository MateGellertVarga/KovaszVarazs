<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AnnouncementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->message)) {
            $this->merge(['message' => trim($this->message)]);
        }
    }

    public function rules(): array
    {
        return [
            'message' => 'required|string|max:2000',
            'starts_on' => 'required|date_format:Y-m-d',
            'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
        ];
    }

    public function messages(): array
    {
        return [
            'message.required' => 'A közlemény szövege kötelező',
            'message.max' => 'A közlemény legfeljebb 2000 karakter lehet',
            'starts_on.required' => 'A kezdő dátum kötelező',
            'starts_on.date_format' => 'A kezdő dátum formátuma nem megfelelő',
            'ends_on.required' => 'A záró dátum kötelező',
            'ends_on.date_format' => 'A záró dátum formátuma nem megfelelő',
            'ends_on.after_or_equal' => 'A záró dátum nem lehet a kezdő dátum előtt',
        ];
    }
}
