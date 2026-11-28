<?php

namespace App\Http\Requests;

use App\Models\AdvertiserProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Football is the only supported game for now.
        $this->merge(['game_type' => $this->input('game_type', 'football')]);
    }

    public function rules(): array
    {
        $isAdvertiser = $this->input('role') === 'advertiser';
        $isBetting    = $this->input('category') === 'betting';

        return [
            'name'      => ['required', 'string', 'max:255'],
            'email'     => ['required', 'email', 'unique:users,email'],
            'phone'     => ['required', 'string', 'max:20', 'unique:users,phone'],
            'password'  => ['required', 'string', 'min:8'],
            'role'      => ['sometimes', 'string', 'in:broadcaster,advertiser'],
            'game_type' => ['required', 'string', 'in:football'],

            // Advertiser onboarding: what will you advertise, and do you accept the consequences of straying.
            'business_name'       => [Rule::requiredIf($isAdvertiser), 'nullable', 'string', 'max:150'],
            'category'            => [Rule::requiredIf($isAdvertiser), 'nullable', 'string', Rule::in(array_keys(AdvertiserProfile::CATEGORIES))],
            'advertising_summary' => [Rule::requiredIf($isAdvertiser), 'nullable', 'string', 'min:20', 'max:1000'],
            'website'             => ['nullable', 'url', 'max:255'],
            'license_number'      => [Rule::requiredIf($isAdvertiser && $isBetting), 'nullable', 'string', 'max:100'],
            'license_file'        => [Rule::requiredIf($isAdvertiser && $isBetting), 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'accept_ad_policy'    => [Rule::requiredIf($isAdvertiser), 'nullable', 'accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'license_file.required'     => 'A copy of your betting licence is required.',
            'license_number.required'   => 'Your betting licence number is required.',
            'accept_ad_policy.accepted' => 'You must accept the advertising policy to register as an advertiser.',
            'game_type.in'              => 'Football is the only supported game right now.',
        ];
    }
}
