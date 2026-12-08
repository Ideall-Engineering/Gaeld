<?php

namespace Tests\Feature\Projects;

use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Projects\Models\Acquisition;
use App\Domains\Projects\Models\AcquisitionSkip;
use App\Domains\Projects\Models\PurchaseSuggestion;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsPostedJournalEntries;
use Tests\Traits\BuildsProjects;
use Tests\Traits\BuildsPurchases;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Spec 015: an article, a «confirmed general» and a suggestion can hang on
 * one line of a receipt; without a line they keep meaning the whole receipt.
 */
class PurchaseLineLinkSchemaTest extends TestCase
{
    use BuildsPostedJournalEntries, BuildsProjects, BuildsPurchases, RefreshDatabase, WithAuthenticatedOrganization;

    private string $entryId;

    private int $lineA;

    private int $lineB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        $this->setUpPurchases();
        $entry = $this->book('TWO', 'Two things', [
            $this->line($this->software, '30.00', '0'),
            $this->line($this->otherExpense, '20.00', '0'),
            $this->line($this->bank, '0', '50.00'),
        ]);
        $this->entryId = $entry->id;
        $lines = TransactionLine::query()->where('journal_entry_id', $entry->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        [$this->lineA, $this->lineB] = $lines;
    }

    public function test_skips_can_hang_on_a_line(): void
    {
        $this->assertDecisionsHangOnLines(fn (?int $line) => AcquisitionSkip::create([
            'organization_id' => $this->organization->id, 'journal_entry_id' => $this->entryId, 'transaction_line_id' => $line,
        ]));
    }

    public function test_suggestions_can_hang_on_a_line(): void
    {
        $this->assertDecisionsHangOnLines(fn (?int $line) => PurchaseSuggestion::create([
            'organization_id' => $this->organization->id, 'journal_entry_id' => $this->entryId, 'transaction_line_id' => $line, 'is_general' => true, 'reason' => 'x',
        ]));
    }

    public function test_an_article_can_hang_on_a_line_and_loses_it_with_the_line(): void
    {
        $article = Acquisition::create([
            'organization_id' => $this->organization->id, 'item' => 'Article', 'purchased_on' => '2026-10-01', 'quantity' => 1,
            'unit_price' => '30.00', 'gross_amount' => '30.00', 'net_amount' => '30.00', 'journal_entry_id' => $this->entryId, 'transaction_line_id' => $this->lineA,
        ]);
        AcquisitionSkip::create(['organization_id' => $this->organization->id, 'journal_entry_id' => $this->entryId, 'transaction_line_id' => $this->lineA]);
        $this->assertSame($this->lineA, $article->fresh()->transaction_line_id);

        DB::table('transaction_lines')->where('id', $this->lineA)->delete();

        $this->assertNull($article->fresh()->transaction_line_id);
        $this->assertSame(0, AcquisitionSkip::query()->where('transaction_line_id', $this->lineA)->count());
    }

    /** @param  \Closure(?int): mixed  $create */
    private function assertDecisionsHangOnLines(\Closure $create): void
    {
        $create($this->lineA);
        $create($this->lineB);
        $create(null);

        foreach ([$this->lineA, null] as $line) {
            try {
                DB::transaction(fn () => $create($line));
                $this->fail('A second decision for the same line or the same whole receipt saved.');
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
