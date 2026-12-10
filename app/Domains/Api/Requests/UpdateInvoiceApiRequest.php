<?php

namespace App\Domains\Api\Requests;

use App\Domains\Api\Requests\Concerns\NamesLineVatRates;
use App\Domains\Api\Support\ExternalReference;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Support\DocumentFieldRules;
use App\Domains\Invoicing\Support\InstallmentRules;
use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateInvoiceApiRequest extends FormRequest
{
    use NamesLineVatRates;

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('invoice')) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $org = app(CurrentOrganization::class);
        $orgId = $org->isBound() ? $org->id() : 0;

        return [
            ...ExternalReference::rules($this),
            'customer_id' => [
                'sometimes',
                'uuid',
                Rule::exists('contacts', 'uuid')
                    ->where('organization_id', $orgId)
                    ->whereNull('deleted_at'),
            ],
            'number' => 'nullable|string|max:50',
            'issue_date' => 'sometimes|date',
            'due_date' => 'nullable|date|after_or_equal:issue_date',
            'currency' => 'sometimes|string|size:3',
            'tax_treatment' => [
                'sometimes',
                Rule::enum(InvoiceTaxTreatment::class),
                function (string $attribute, mixed $value, \Closure $fail) use ($orgId): void {
                    if ($value !== InvoiceTaxTreatment::ReverseCharge->value) {
                        return;
                    }

                    $customerId = $this->input('customer_id');
                    $invoice = $this->route('invoice');
                    $existingCustomerId = $invoice instanceof Invoice ? $invoice->customer_id : null;
                    $customer = Contact::query()
                        ->where('organization_id', $orgId)
                        ->when($customerId !== null, fn ($query) => $query->where('uuid', $customerId))
                        ->when($customerId === null, fn ($query) => $query->whereKey($existingCustomerId))
                        ->first();

                    if ($customer === null || ! InvoiceTaxTreatment::isEuCountry($customer->country)) {
                        $fail(__('app.invoice_reverse_charge_eu_customer_required'));
                    } elseif (! InvoiceTaxTreatment::hasValidEuVatNumber($customer->country, $customer->vat_number)) {
                        $fail(__('app.invoice_reverse_charge_vat_number_required'));
                    }
                },
            ],
            'notes' => 'nullable|string',
            'payment_terms' => 'nullable|string',
            'customer_reference' => ['nullable', 'string', 'max:120'],
            'purchase_order_reference' => ['nullable', 'string', 'max:120'],
            'delivery_reference' => ['nullable', 'string', 'max:120'],
            'lines' => 'sometimes|array|min:1',
            // Spec 011: discount and text lines as in the web form.
            'lines.*.type' => ['nullable', Rule::enum(InvoiceLineType::class)],
            'lines.*.discount_type' => ['nullable', 'in:flat,percentage'],
            'lines.*.description' => 'required|string',
            'lines.*.quantity' => 'required_unless:lines.*.type,text|nullable|numeric|min:0',
            'lines.*.unit_price' => 'required_unless:lines.*.type,text|nullable|numeric',
            'project_id' => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->where('organization_id', $orgId)],
            'lines.*.vat_rate_id' => [
                'nullable',
                'uuid',
                Rule::exists('vat_rates', 'uuid')->where('organization_id', $orgId),
            ],
            ...$this->lineVatRules(),
            ...InstallmentRules::rules(),
            ...DocumentFieldRules::for(fn () => $this->filled('customer_id')
                ? Contact::query()->where('uuid', $this->input('customer_id'))->first()
                : ($this->route('invoice') instanceof Invoice ? $this->route('invoice')->customer : null)),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->resolveLineVatCodes();
    }

    /** @return array<int, \Closure> */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkLineVatRates($validator)];
    }

    protected function currentTaxTreatment(): ?string
    {
        $document = $this->route('invoice');

        return $document instanceof Invoice ? $document->tax_treatment->value : null;
    }
}
