<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Strategy\Helpers;

use App\Domain\Strategy\Helpers\DateUtils;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class DateUtilsTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testNormalCycleRunsFromFourPmToFourPmLondonTimeWith48Slots(): void
    {
        [$start, $end] = DateUtils::calculateDateRange1600to1600('2026-12-12');

        $this->assertSame('2026-12-11 16:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-12 16:00:00', $end->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $start->timezoneName);
        $this->assertSame('UTC', $end->timezoneName);
        $this->assertSame(48, $this->slots($start, $end));
    }

    public function testSummerCycleIsConvertedFromLondonTimeToUtc(): void
    {
        [$start, $end] = DateUtils::calculateDateRange1600to1600('2026-07-02');

        $this->assertSame('2026-07-01 15:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-02 15:00:00', $end->format('Y-m-d H:i:s'));
        $this->assertSame(48, $this->slots($start, $end));
    }

    public function testSpringClockChangeCycleHas46Slots(): void
    {
        [$start, $end] = DateUtils::calculateDateRange1600to1600('2026-03-29');

        $this->assertSame('2026-03-28 16:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-29 15:00:00', $end->format('Y-m-d H:i:s'));
        $this->assertSame(46, $this->slots($start, $end));
    }

    public function testAutumnClockChangeCycleHas50Slots(): void
    {
        [$start, $end] = DateUtils::calculateDateRange1600to1600('2026-10-25');

        $this->assertSame('2026-10-24 15:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-25 16:00:00', $end->format('Y-m-d H:i:s'));
        $this->assertSame(50, $this->slots($start, $end));
    }

    public function testTimeComponentIsIgnoredAndMissingDateUsesTodayInLondon(): void
    {
        [$start, $end] = DateUtils::calculateDateRange1600to1600('2026-01-09 12:00:00');

        $this->assertSame('2026-01-08 16:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-09 16:00:00', $end->format('Y-m-d H:i:s'));

        Carbon::setTestNow(Carbon::parse('2026-07-01 23:30:00', 'UTC'));
        [$start, $end] = DateUtils::calculateDateRange1600to1600(null);

        $this->assertSame('2026-07-01 15:00:00', $start->format('Y-m-d H:i:s'), 'It is already 2 July in London');
        $this->assertSame('2026-07-02 15:00:00', $end->format('Y-m-d H:i:s'));
    }

    private function slots(Carbon $start, Carbon $end): int
    {
        return intdiv($end->getTimestamp() - $start->getTimestamp(), 1800);
    }
}
