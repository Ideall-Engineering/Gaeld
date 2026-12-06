<?php

namespace App\Domains\Api\Resources;

use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InstallmentPlanService;
use App\Domains\Projects\Support\InvoiceProjectInput;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Invoice */
class InvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'external_source' => $this->external_source,
            'external_id' => $this->external_id,
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status->value,
            'type' => $this->type->value,
            'tax_treatment' => $this->tax_treatment->value,
            'related_invoice_id' => $this->related_invoice_id,
            'customer' => new ContactResource($this->whenLoaded('customer')),
            'issue_date' => $this->issue_date->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'subtotal' => $this->subtotal,
            'vat_amount' => $this->vat_amount,
            'total' => $this->total,
            'currency' => $this->currency,
            'notes' => $this->notes,
            'payment_terms' => $this->payment_terms,
            'contact_person_id' => $this->contact_person_id,
            'project_id' => InvoiceProjectInput::currentFor($this->resource),
            'has_justificatif' => filled($this->justificatif_path),
            'delivery_note' => $this->delivery_note,
            'intro_text' => $this->intro_text,
            'customer_reference' => $this->customer_reference,
            'purchase_order_reference' => $this->purchase_order_reference,
            'delivery_reference' => $this->delivery_reference,
            'amount_paid' => $this->amountPaid(),
            'amount_due' => $this->amountDue(),
            'lines' => InvoiceLineResource::collection($this->whenLoaded('lines')),
            'payments' => InvoicePaymentResource::collection($this->whenLoaded('payments')),
            // Spec 013: the rates of the payment plan, payments filling them in order.
            'installments' => array_map(fn (array $state) => [
                'position' => $state['installment']->position,
                'due_date' => $state['installment']->due_date->toDateString(),
                'amount' => Money::of((string) $state['installment']->amount),
                'amount_paid' => $state['paid'],
                'amount_open' => $state['open'],
                'qr_reference' => $state['installment']->qr_reference,
            ], app(InstallmentPlanService::class)->states($this->resource)),
            'journal_entry' => new JournalEntryResource($this->whenLoaded('journalEntry')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
