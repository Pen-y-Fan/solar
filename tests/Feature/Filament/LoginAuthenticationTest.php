<?php

namespace Tests\Feature\Filament;

use App\Domain\User\Models\User;
use App\Filament\Pages\Auth\Login;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class LoginAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function testPasswordLoginDisplaysTheMultiFactorChallenge(): void
    {
        $user = User::factory()->withAppAuthentication()->create();

        Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertSet(
                'userUndertakingMultiFactorAuthentication',
                fn ($value) => decrypt($value)['identifier'] === $user->getAuthIdentifier(),
            );

        $this->assertGuest();
    }

    public function testLoginRouteUsesTheCustomLoginPage(): void
    {
        $this->get('/login')->assertSuccessful();
        $this->assertSame(Login::class, Filament::getCurrentOrDefaultPanel()->getLoginRouteAction());
    }

    public function testValidAuthenticatorCodeCompletesLogin(): void
    {
        $user = User::factory()->withAppAuthentication()->create();
        $code = app(AppAuthentication::class)->getCurrentCode($user);

        Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->set('data.multiFactor.app.code', $code)
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function testUnreadableAuthenticationSecretDoesNotCrashLoginOrModifyTheSecret(): void
    {
        $user = User::factory()->withAppAuthentication()->create();
        $otherEncrypter = new Encrypter(random_bytes(32), config('app.cipher'));
        $secret = $otherEncrypter->encryptString('ABCDEFGHIJKLMNOP');
        DB::table('users')->where('id', $user->getKey())->update([
            'app_authentication_secret' => $secret,
        ]);

        Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasErrors(['data.email'])
            ->assertSee('Unable to decrypt two-factor authentication data.');

        $this->assertGuest();
        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'app_authentication_secret' => $secret,
        ]);
    }

    public function testInvalidPasswordDoesNotDisplayTheMultiFactorChallenge(): void
    {
        $user = User::factory()->withAppAuthentication()->create();
        DB::table('users')->where('id', $user->getKey())->update([
            'app_authentication_secret' => 'unreadable-ciphertext',
        ]);

        Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'incorrect-password')
            ->call('authenticate')
            ->assertHasErrors(['data.email'])
            ->assertSet('userUndertakingMultiFactorAuthentication', null)
            ->assertDontSee('Unable to decrypt two-factor authentication data.');

        $this->assertGuest();
    }

    public function testPreviousEncryptionKeyCanDecryptTheAuthenticationSecret(): void
    {
        $user = User::factory()->create();
        $previousKey = random_bytes(32);
        $previousEncrypter = new Encrypter($previousKey, config('app.cipher'));

        DB::table('users')->where('id', $user->getKey())->update([
            'app_authentication_secret' => $previousEncrypter->encryptString('ABCDEFGHIJKLMNOP'),
        ]);

        config([
            'app.previous_keys' => [sprintf('base64:%s', base64_encode($previousKey))],
        ]);
        $this->app->forgetInstance('encrypter');

        Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertSet(
                'userUndertakingMultiFactorAuthentication',
                fn ($value) => decrypt($value)['identifier'] === $user->getAuthIdentifier(),
            );

        $this->assertGuest();
    }
}
