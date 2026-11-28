<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BatchStorePlayerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [];
        foreach (StorePlayerRequest::fieldRules(true) as $field => $rule) {
            $rules["*.{$field}"] = $rule;
        }

        return $rules;
    }
}
