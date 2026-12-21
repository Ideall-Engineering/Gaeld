<?php

namespace Tests\Unit;

use App\Support\ChartCategory;
use PHPUnit\Framework\TestCase;

class ChartCategoryTest extends TestCase
{
    public function test_revenue_is_split_by_account_number(): void
    {
        $this->assertSame('jobs', ChartCategory::revenue('3100'));
        $this->assertSame('jobs', ChartCategory::revenue('3199'));
        $this->assertSame('jobs', ChartCategory::revenue('3000'), 'Invoices are booked to 3000.');
        $this->assertSame('other', ChartCategory::revenue('3200'), 'Financial income is not a job.');
        $this->assertSame('other', ChartCategory::revenue('3400'));
        $this->assertSame('other', ChartCategory::revenue('3600'));
        $this->assertSame('other', ChartCategory::revenue('6950'));
        $this->assertSame('other', ChartCategory::revenue(null));
    }

    public function test_expenses_are_split_by_account_number_or_source(): void
    {
        $this->assertSame('wages', ChartCategory::expense('5000'));
        $this->assertSame('wages', ChartCategory::expense('5700'));
        $this->assertSame('rent', ChartCategory::expense('6000'));
        $this->assertSame('rent', ChartCategory::expense('6010'));
        $this->assertSame('it', ChartCategory::expense('6033'), 'Software on 60xx is not rent.');
        $this->assertSame('it', ChartCategory::expense('6030'));
        $this->assertSame('office', ChartCategory::expense('6040'));
        $this->assertSame('office', ChartCategory::expense('6500'));
        $this->assertSame('other', ChartCategory::expense('6020'));
        $this->assertSame('other', ChartCategory::expense('6570'));
        $this->assertSame('other', ChartCategory::expense('4000'));
        $this->assertSame('wages', ChartCategory::expense(null, 'salary'));
        $this->assertSame('wages', ChartCategory::expense('2270', 'social'));
        $this->assertSame('other', ChartCategory::expense(null, 'recurring'));
    }

    public function test_zero_has_every_category(): void
    {
        $this->assertSame(['wages' => '0.00', 'rent' => '0.00', 'it' => '0.00', 'office' => '0.00', 'other' => '0.00'], ChartCategory::zero(ChartCategory::EXPENSES));
    }
}
