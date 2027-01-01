<?php

namespace App\Http\Requests;

use App\Models\Contact;
use App\Rules\UniqueContactEmail;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                'max:255',
                new UniqueContactEmail(Contact::query()->find($this->route('contact'))),
            ],
        ];
    }
}
