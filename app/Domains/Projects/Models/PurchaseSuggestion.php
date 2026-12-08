<?php

namespace App\Domains\Projects\Models;

use App\Domains\Projects\Support\Carrier;
use App\Support\Traits\Auditable;
use App\Support\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * Who probably bears a purchase, with the reason (spec 014). Written from
 * outside; only offered on the page, never applied by itself.
 *
 * @property int $id
 * @property string $organization_id
 * @property string $journal_entry_id
 * @property int|null $cost_center_id
 * @property string|null $employee_id
 * @property bool $is_general
 * @property string $reason
 * @property string|null $author
 * @property int|null $transaction_line_id one purchase line, or null for the whole receipt
 */
class PurchaseSuggestion extends Model
{
    use Auditable, BelongsToOrganization;

    protected $fillable = ['organization_id', 'journal_entry_id', 'transaction_line_id', 'cost_center_id', 'employee_id', 'is_general', 'reason', 'author'];

    protected function casts(): array
    {
        return ['is_general' => 'boolean', 'cost_center_id' => 'integer', 'transaction_line_id' => 'integer'];
    }

    public function carrier(): Carrier
    {
        return match (true) {
            $this->cost_center_id !== null => Carrier::job($this->cost_center_id),
            $this->employee_id !== null => Carrier::person($this->employee_id),
            default => Carrier::general(),
        };
    }

    /**
     * The columns for a carrier.
     *
     * @return array{cost_center_id: int|null, employee_id: string|null, is_general: bool}
     */
    public static function columnsFor(Carrier $carrier): array
    {
        return [
            'cost_center_id' => $carrier->is(Carrier::JOB) ? (int) $carrier->id : null,
            'employee_id' => $carrier->is(Carrier::PERSON) ? (string) $carrier->id : null,
            'is_general' => $carrier->is(Carrier::GENERAL),
        ];
    }
}
