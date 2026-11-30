<?php

declare(strict_types=1);

namespace App\Modules\Expense\Requests;

use App\Modules\Expense\Enums\ExpenseClaimType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExpenseClaimRequest extends FormRequest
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
            'claim_type' => ['required', 'string', Rule::in(ExpenseClaimType::values())],
            'related_advance_id' => ['nullable', 'integer', 'exists:expense_claims,id'],
            'category' => ['required', 'string', 'max:60'],
            'expense_account' => ['nullable', 'string', 'max:60'],
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:2000'],
            'claim_date' => ['required', 'date'],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date', 'after_or_equal:period_start'],
            'destination' => ['nullable', 'string', 'max:150'],
            'cash_advance_amount' => ['nullable', 'numeric', 'min:0'],
            'actual_amount' => ['nullable', 'numeric', 'min:0'],
            'items' => ['nullable', 'array'],
            'items.*.item_date' => ['nullable', 'date'],
            'items.*.category' => ['nullable', 'string', 'max:60'],
            'items.*.expense_account' => ['nullable', 'string', 'max:60'],
            'items.*.description' => ['required_with:items', 'string', 'max:200'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'receipts' => ['nullable', 'array'],
            'receipts.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ];
    }
}
