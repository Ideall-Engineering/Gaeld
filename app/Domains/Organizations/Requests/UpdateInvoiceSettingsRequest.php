<?php

namespace App\Domains\Organizations\Requests;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInvoiceSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', app(CurrentOrganization::class)->get()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'invoice_header_text' => 'nullable|string|max:1000',
            'invoice_footer_text' => 'nullable|string|max:1000',
            'default_invoice_notes' => 'nullable|string|max:1000',
            'invoice_revenue_account_code' => [
                'nullable',
                'string',
                Rule::exists('accounts', 'code')
                    ->where('organization_id', app(CurrentOrganization::class)->id())
                    ->where('type', AccountType::Revenue->value)
                    ->where('is_active', true),
            ],
        ];
    }
}
