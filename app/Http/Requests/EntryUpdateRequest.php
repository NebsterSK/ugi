<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EntryUpdateRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'comment' => [
                'nullable',
                'sometimes',
                'string',
                'max:255',
            ],
        ];
    }
}
