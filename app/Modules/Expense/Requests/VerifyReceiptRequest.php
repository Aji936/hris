<?php

declare(strict_types=1);

namespace App\Modules\Expense\Requests;

use App\Modules\Expense\Enums\ReceiptVerificationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VerifyReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'verification_status' => [
                'required',
                'string',
                Rule::in([
                    ReceiptVerificationStatus::COMPLETE->value,
                    ReceiptVerificationStatus::BLURRY_DAMAGED->value,
                    ReceiptVerificationStatus::RESUBMIT_REQUIRED->value,
                ]),
            ],
            'verification_note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
