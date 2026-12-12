<?php

namespace Tests\Unit\Domain\Energy\Models;

use App\Domain\Energy\Models\OutgoingOctopus;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class OutgoingOctopusTest extends TestCase
{
    public function testItReturnsTwelvePenceOnOrAfterMarchFirst2026(): void
    {
        $date = Carbon::createFromFormat('Y-m-d', '2026-03-01', 'UTC');
        $this->assertEquals(12.0, OutgoingOctopus::getRate($date));

        $date = Carbon::createFromFormat('Y-m-d', '2026-03-08', 'UTC');
        $this->assertEquals(12.0, OutgoingOctopus::getRate($date));
    }

    public function testItReturnsFifteenPenceBetweenJulyEighth2025AndMarchFirst2026(): void
    {
        $date = Carbon::createFromFormat('Y-m-d', '2025-07-08', 'UTC');
        $this->assertEquals(15.0, OutgoingOctopus::getRate($date));

        $date = Carbon::createFromFormat('Y-m-d', '2026-02-28', 'UTC');
        $this->assertEquals(15.0, OutgoingOctopus::getRate($date));
    }

    public function testItReturnsModelValueBeforeJulyEighth2025(): void
    {
        $date = Carbon::createFromFormat('Y-m-d', '2025-07-07', 'UTC');
        $this->assertEquals(5.5, OutgoingOctopus::getRate($date, 5.5));
    }

    public function testItPrefersAnAccountDerivedRateOverTheHistoricalFallback(): void
    {
        $date = Carbon::createFromFormat('Y-m-d', '2026-03-08', 'UTC');

        $this->assertSame(8.25, OutgoingOctopus::getRate($date, 8.25));
    }

    public function testItReturnsZeroIfNoModelValueBeforeJulyEighth2025(): void
    {
        $date = Carbon::createFromFormat('Y-m-d', '2025-07-07', 'UTC');
        $this->assertEquals(0.0, OutgoingOctopus::getRate($date));
        $this->assertNull(OutgoingOctopus::historicalRate($date));
    }

    public function testHistoricalFallbackEndsWhenTheTariffChangedOnNovemberNinth2026(): void
    {
        $lastOutgoingSlot = Carbon::parse('2026-11-08 23:30:00', 'UTC');
        $this->assertSame(12.0, OutgoingOctopus::historicalRate($lastOutgoingSlot));
        $this->assertSame(12.0, OutgoingOctopus::getRate($lastOutgoingSlot));

        $firstFluxSlot = Carbon::parse('2026-11-09 00:00:00', 'UTC');
        $this->assertNull(OutgoingOctopus::historicalRate($firstFluxSlot));
        $this->assertSame(0.0, OutgoingOctopus::getRate($firstFluxSlot));
        $this->assertSame(30.26, OutgoingOctopus::getRate($firstFluxSlot, 30.26));
    }
}
