<?php

namespace App\Http\Requests;

use App\Services\ImageStorageService;
use Illuminate\Foundation\Http\FormRequest;

class StoreClubRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'         => ['required', 'string', 'max:100'],
            'display_name' => ['required', 'string', 'max:10'],
            'city'         => ['nullable', 'string'],
            'founded_year' => ['nullable', 'integer'],
            'stadium'      => ['nullable', 'string'],
            'manager'      => ['nullable', 'string'],
            'jersey_color' => ['nullable', 'integer'],
            'gk_jersey_color' => ['nullable', 'integer'],        // goalkeeper shirt
            'logo'         => ImageStorageService::RULE,        // uploaded image (no URL fields)
        ];
    }
}
