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
        $isLicensed   = in_array($this->input('category'), AdvertiserProfile::LICENSED_CATEGORIES, true);

        return [
            'name'      => ['required', 'string', 'max:255'],
            'email'     => ['required', 'email', Rule::unique('users', 'email')->whereNotNull('email_verified_at')],
            'phone'     => ['required', 'string', 'max:20', Rule::unique('users', 'phone')->whereNotNull('email_verified_at')],
            'password'  => ['required', 'string', 'min:8'],
            'role'      => ['sometimes', 'string', 'in:broadcaster,advertiser'],
            'game_type' => ['required', 'string', 'in:football'],

            // Advertiser onboarding: what will you advertise, and do you accept the consequences of straying.
            'business_name'       => [Rule::requiredIf($isAdvertiser), 'nullable', 'string', 'max:150'],
            'category'            => [Rule::requiredIf($isAdvertiser), 'nullable', 'string', Rule::in(array_keys(AdvertiserProfile::CATEGORIES))],
            'advertising_summary' => [Rule::requiredIf($isAdvertiser), 'nullable', 'string', 'min:20', 'max:1000'],
            'website'             => ['nullable', 'url', 'max:255'],
            'license_number'      => [Rule::requiredIf($isAdvertiser && $isLicensed), 'nullable', 'string', 'max:100'],
            'accepted_terms'      => ['accepted'],                       // Terms of Service + Privacy Policy
            'terms_version'       => ['nullable', 'string', 'max:20'],
            'marketing_consent'   => ['nullable', 'boolean'],
            'license_file'        => [Rule::requiredIf($isAdvertiser && $isLicensed), 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'accept_ad_policy'    => [Rule::requiredIf($isAdvertiser), 'nullable', 'accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'license_file.required'     => 'A copy of your betting or gambling licence is required.',
            'license_number.required'   => 'Your betting or gambling licence number is required.',
            'accept_ad_policy.accepted' => 'You must accept the advertising policy to register as an advertiser.',
            'game_type.in'              => 'Football is the only supported game right now.',
        ];
    }
}
