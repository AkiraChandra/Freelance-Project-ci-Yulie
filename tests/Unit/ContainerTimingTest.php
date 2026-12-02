<?php

namespace Tests\Unit;

use App\Models\OrderContainer;
use Carbon\Carbon;
use Tests\TestCase;

class ContainerTimingTest extends TestCase
{
    public function test_usage_and_lateness_are_independent_and_based_on_calendar_dates(): void
    {
        $container = new OrderContainer(['release_date' => '2026-12-06', 'return_date' => '2026-12-07']);
        $deadline = Carbon::parse('2026-12-05');

        $this->assertSame(1, $container->usage_days);
        $this->assertTrue($container->isLateAgainst($deadline));
        $this->assertFalse($container->isLateAgainst(Carbon::parse('2026-12-07')));
        $container->return_date = null;
        $this->assertNull($container->usage_days);
        $this->assertTrue($container->isLateAgainst($deadline));
    }

    public function test_summary_counts_each_late_container_once_and_excludes_lcl(): void
    {
        $lateBox = new OrderContainer([
            'container_number' => 'BOX-01', 'release_date' => '2026-12-06', 'return_date' => '2026-12-07',
        ]);
        $onTimeBox = new OrderContainer([
            'container_number' => 'BOX-02', 'release_date' => '2026-12-05', 'return_date' => '2026-12-05',
        ]);
        $lcl = new OrderContainer(['container_size' => 'LCL']);

        $this->assertSame([
            'late' => 1,
            'containers' => [
                ['number' => 'BOX-01', 'days' => 1, 'late' => true],
                ['number' => 'BOX-02', 'days' => 0, 'late' => false],
            ],
        ], OrderContainer::timingSummary([$lateBox, $onTimeBox, $lcl], Carbon::parse('2026-12-05')));
    }
}
