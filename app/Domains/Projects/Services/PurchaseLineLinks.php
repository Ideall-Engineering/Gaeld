<?php

namespace App\Domains\Projects\Services;

use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Projects\DTOs\LineAllocationData;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\AcquisitionSkip;
use App\Domains\Projects\Models\PurchaseSuggestion;
use Illuminate\Validation\ValidationException;

/**
 * Spec 015: what hangs on one purchase line (an article, a «confirmed
 * general», a suggestion) follows that line when an entry is amended and its
 * lines are rebuilt, the same way allocations do. An article whose line has
 * no clear successor stops the amendment: better refused than counted on the
 * wrong line in the steering. A skip or a suggestion without a successor is
 * dropped; its line is open again.
 */
class PurchaseLineLinks
{
    public function __construct(
        private LineAllocationService $allocations,
    ) {}

    /**
     * The links of each line, by the line's position (id order), before the
     * lines are deleted.
     *
     * @return array<int, array{articles: list<array{id: int, item: string}>, skip: bool, suggestion: array<string, mixed>|null}>
     */
    public function capture(JournalEntry $entry): array
    {
        $lineIds = TransactionLine::query()->where('journal_entry_id', $entry->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $articles = Acquisition::withoutGlobalScopes()->whereIn('transaction_line_id', $lineIds)->orderBy('id')->get(['id', 'item', 'transaction_line_id'])->groupBy('transaction_line_id');
        $skips = AcquisitionSkip::withoutGlobalScopes()->whereIn('transaction_line_id', $lineIds)->pluck('transaction_line_id')->map(fn ($id) => (int) $id)->flip();
        $suggestions = PurchaseSuggestion::withoutGlobalScopes()->whereIn('transaction_line_id', $lineIds)->get()->keyBy('transaction_line_id');

        $captured = [];
        foreach ($lineIds as $index => $lineId) {
            $own = $articles->get($lineId, collect());
            $suggestion = $suggestions->get($lineId);
            if ($own->isEmpty() && ! isset($skips[$lineId]) && $suggestion === null) {
                continue;
            }
            /** @var list<array{id: int, item: string}> $listed */
            $listed = $own->map(fn (Acquisition $a) => ['id' => (int) $a->id, 'item' => (string) $a->item])->values()->all();
            /** @var array<string, mixed>|null $stored */
            $stored = $suggestion?->only(['organization_id', 'journal_entry_id', 'cost_center_id', 'employee_id', 'is_general', 'reason', 'author']);
            $captured[$index] = [
                'articles' => $listed,
                'skip' => isset($skips[$lineId]),
                'suggestion' => $stored,
            ];
        }

        return $captured;
    }

    /**
     * Hang the captured links on the successor of their line.
     *
     * @param  array<int, array{articles: list<array{id: int, item: string}>, skip: bool, suggestion: array<string, mixed>|null}>  $captured
     * @param  array<int, array{account_id: string, debit: string, credit: string, allocations: array<int, LineAllocationData>}>  $before  the lines as captureLines() gave them
     * @param  list<array{0: TransactionLine, 1: JournalLineData}>  $rebuilt
     *
     * @throws ValidationException when an article's line has no clear successor
     */
    public function relink(JournalEntry $entry, array $captured, array $before, array $rebuilt): void
    {
        if ($captured === []) {
            return;
        }
        $lines = array_map(fn (array $pair) => $pair[1], $rebuilt);

        foreach ($captured as $oldIndex => $links) {
            $next = $this->allocations->successorOf($before, $oldIndex, $lines);
            $line = $next !== null ? $rebuilt[$next][0] : null;

            if ($links['articles'] !== []) {
                if ($line === null) {
                    throw ValidationException::withMessages(['lines' => __('app.purchase_line_link_lost', ['article' => $links['articles'][0]['item']])]);
                }
                Acquisition::withoutGlobalScopes()->whereIn('id', array_column($links['articles'], 'id'))->update(['transaction_line_id' => $line->id]);
            }
            if ($line === null) {
                continue;
            }
            if ($links['skip']) {
                AcquisitionSkip::withoutGlobalScopes()->firstOrCreate(['organization_id' => $entry->organization_id, 'journal_entry_id' => $entry->id, 'transaction_line_id' => $line->id]);
            }
            if ($links['suggestion'] !== null) {
                PurchaseSuggestion::withoutGlobalScopes()->create([...$links['suggestion'], 'transaction_line_id' => $line->id]);
            }
        }
    }
}
