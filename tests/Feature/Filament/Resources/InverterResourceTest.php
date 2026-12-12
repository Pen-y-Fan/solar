<?php

namespace Tests\Feature\Filament\Resources;

use App\Application\Commands\Bus\CommandBus;
use App\Application\Commands\Strategy\GetInverterDayDataCommand;
use App\Domain\Energy\Models\Inverter;
use App\Domain\User\Models\User;
use App\Filament\Resources\Energy\Inverters\Pages\ManageInverters;
use App\Support\Actions\ActionResult;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class InverterResourceTest extends TestCase
{
    use DatabaseMigrations;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2025-03-14 12:00:00'));

        $this->user = User::factory()->create([
            'email' => 'test@example.com',
        ]);

        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testCanRenderInverterResourceListPage(): void
    {
        Livewire::test(ManageInverters::class)
            ->assertSuccessful();
    }

    public function testCanFetchInverterData(): void
    {
        $bus = $this->mock(CommandBus::class);
        $bus->shouldReceive('dispatch')
            ->once()
            ->withArgs(
                fn ($command) => $command instanceof GetInverterDayDataCommand && $command->date === '2025-03-13'
            )
            ->andReturn(ActionResult::success());

        Livewire::test(ManageInverters::class)
            ->callAction('fetchInverterData', [
                'date' => '2025-03-13',
            ])
            ->assertHasNoActionErrors();
    }

    public function testFetchNotificationShowsTheDateInUkFormatWhileTheCommandKeepsTheIsoDate(): void
    {
        $bus = $this->mock(CommandBus::class);
        $bus->shouldReceive('dispatch')
            ->once()
            ->withArgs(
                fn ($command) => $command instanceof GetInverterDayDataCommand && $command->date === '2025-03-13'
            )
            ->andReturn(ActionResult::success());

        Livewire::test(ManageInverters::class)
            ->callAction('fetchInverterData', [
                'date' => '2025-03-13',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified(
                Notification::make()
                    ->title('Fetching Inverter Data')
                    ->body('Data for 13-03-2025 has been requested.')
                    ->success()
            );
    }

    public function testFetchDateDefaultsToYesterdayWhenYesterdayHasNotBeenFetched(): void
    {
        Livewire::test(ManageInverters::class)
            ->mountAction('fetchInverterData')
            ->assertActionDataSet(['date' => '2025-03-13']);
    }

    public function testFetchDateStaysOnYesterdayWhenYesterdayWasOnlyPartlyFetched(): void
    {
        Inverter::factory()->create(['period' => '2025-03-13 10:00:00']);
        Inverter::factory()->create(['period' => '2025-03-13 15:00:00']);

        Livewire::test(ManageInverters::class)
            ->mountAction('fetchInverterData')
            ->assertActionDataSet(['date' => '2025-03-13']);
    }

    public function testFetchDateDefaultsToTodayOnceYesterdayHasBeenFetched(): void
    {
        Inverter::factory()->create(['period' => '2025-03-13 10:00:00']);
        Inverter::factory()->create(['period' => '2025-03-13 23:30:00']);

        Livewire::test(ManageInverters::class)
            ->mountAction('fetchInverterData')
            ->assertActionDataSet(['date' => '2025-03-14']);
    }

    public function testFetchDateUsesTheLondonDayDuringSummerTime(): void
    {
        // 00:30 on 1 July in London; the UTC date is still 30 June.
        Carbon::setTestNow(Carbon::parse('2025-06-30 23:30:00', 'UTC'));

        // 00:00 on 1 July in London belongs to today, so yesterday is still not fetched.
        Inverter::factory()->create(['period' => '2025-06-30 23:00:00']);

        Livewire::test(ManageInverters::class)
            ->mountAction('fetchInverterData')
            ->assertActionDataSet(['date' => '2025-06-30']);

        // 23:30 on 30 June in London is the last reading of yesterday.
        Inverter::factory()->create(['period' => '2025-06-30 22:30:00']);

        Livewire::test(ManageInverters::class)
            ->mountAction('fetchInverterData')
            ->assertActionDataSet(['date' => '2025-07-01']);
    }

    public function testCanListInverterDataGroupedByDay(): void
    {
        Inverter::factory()->create([
            'period' => '2025-03-14 10:00:00',
        ]);
        Inverter::factory()->create([
            'period' => '2025-03-14 11:00:00',
        ]);
        Inverter::factory()->create([
            'period' => '2025-03-13 10:00:00',
        ]);

        Livewire::test(ManageInverters::class)
            ->assertCanSeeTableRecords(Inverter::query()
                ->select([
                    DB::raw('MIN(id) as id'),
                    DB::raw('DATE(period) as date'),
                    DB::raw('COUNT(*) as count'),
                ])
                ->groupBy('date')
                ->get());
    }
}
