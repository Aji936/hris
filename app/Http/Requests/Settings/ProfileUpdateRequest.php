<?php

namespace App\Http\Requests\Settings;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            'notification_preferences' => ['nullable', 'array'],
            'notification_preferences.approval_results' => ['nullable', 'boolean'],
            'notification_preferences.returned_revisions' => ['nullable', 'boolean'],
            'notification_preferences.attendance_anomalies' => ['nullable', 'boolean'],
            'notification_preferences.settlement_updates' => ['nullable', 'boolean'],
            'notification_preferences.policy_announcements' => ['nullable', 'boolean'],
        ];
    }
}
