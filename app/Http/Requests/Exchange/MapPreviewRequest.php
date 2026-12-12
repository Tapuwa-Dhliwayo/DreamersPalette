<?php

namespace App\Http\Requests\Exchange;

use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class MapPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user('api');

        return $user instanceof User && $user->tokenCan('mcp:use');
    }

    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'offset' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /** A connected app has no page to return to, so a bad query is always a JSON answer. */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json(['message' => 'Give the map revision you read.', 'errors' => $validator->errors()], 422));
    }
}
