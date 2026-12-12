<?php

namespace Tests\Feature\Console\Commands;

use App\Domain\User\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResetAppAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function testConfirmedResetClearsOnlyTheTargetUsersAuthenticationData(): void
    {
        $user = User::factory()->withAppAuthentication()->create();
        $otherUser = User::factory()->withAppAuthentication()->create();
        DB::table('users')->where('id', $user->getKey())->update([
            'app_authentication_secret' => 'unreadable-secret',
            'app_authentication_recovery_codes' => 'unreadable-recovery-codes',
        ]);
        $otherAuthenticationData = DB::table('users')->where('id', $otherUser->getKey())->first([
            'app_authentication_secret',
            'app_authentication_recovery_codes',
        ]);

        $this->artisan('app:reset-authentication', ['email' => $user->email])
            ->expectsConfirmation("Reset app-based two-factor authentication for {$user->email}?", 'yes')
            ->expectsOutputToContain('Two-factor authentication reset for')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $otherUser->getKey(),
            'app_authentication_secret' => $otherAuthenticationData->app_authentication_secret,
            'app_authentication_recovery_codes' => $otherAuthenticationData->app_authentication_recovery_codes,
        ]);

        $this->actingAs($user->fresh())
            ->get('/forecasts')
            ->assertRedirect(Filament::getCurrentOrDefaultPanel()->getSetUpRequiredMultiFactorAuthenticationUrl());
    }

    public function testCancelledResetLeavesAuthenticationDataUnchanged(): void
    {
        $user = User::factory()->withAppAuthentication()->create();
        DB::table('users')->where('id', $user->getKey())->update([
            'app_authentication_secret' => 'unreadable-secret',
            'app_authentication_recovery_codes' => 'unreadable-recovery-codes',
        ]);

        $this->artisan('app:reset-authentication', ['email' => $user->email])
            ->expectsConfirmation("Reset app-based two-factor authentication for {$user->email}?", 'no')
            ->expectsOutputToContain('Reset cancelled.')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'app_authentication_secret' => 'unreadable-secret',
            'app_authentication_recovery_codes' => 'unreadable-recovery-codes',
        ]);
    }

    public function testResetFailsWhenTheUserDoesNotExist(): void
    {
        $this->artisan('app:reset-authentication', ['email' => 'missing@example.com'])
            ->expectsOutputToContain('No user found with email missing@example.com.')
            ->assertFailed();
    }
}
