<?php

declare(strict_types=1);

use App\Actions\Auth\VerifyEmailCode;
use App\Enums\EmailCodePurpose;
use App\Models\LoginCode;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Laravel\Passkeys\Passkey;
use Tests\Support\EmailCode;

/**
 * Registering needs no proof of the address, so a squatter can create the row
 * for someone else's email and keep a session, a remember cookie, a passkey or
 * two-factor in it. The owner's first sign-in with an emailed code must end
 * all of those.
 */
function squatterSession(User $user): string
{
    $id = Str::random(40);

    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $user->id,
        'ip_address' => '203.0.113.9',
        'user_agent' => 'Squatter browser',
        'payload' => base64_encode(json_encode(['_token' => Str::random(40)], JSON_THROW_ON_ERROR)),
        'last_activity' => time(),
    ]);

    return $id;
}

function squatterPasskey(User $user): void
{
    Passkey::query()->forceCreate([
        'user_id' => $user->id,
        'name' => 'Squatter key',
        'credential_id' => Str::random(32),
        'credential' => [],
    ]);
}

it('ends the squatter\'s sign-ins when the owner first signs in with a code', function () {
    $this->post(route('register.store'), ['name' => 'Squatter', 'email' => 'victim@example.com', 'remember' => 'on'])
        ->assertRedirect(route('continue', absolute: false));

    $user = User::query()->where('email', 'victim@example.com')->sole();
    $user->forceFill([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
    squatterPasskey($user);
    squatterSession($user);
    $squatterRememberToken = (string) $user->fresh()?->remember_token;

    $this->flushSession();
    Auth::forgetGuards();

    $code = EmailCode::issue($user);
    $this->post(route('login.store'), ['email' => 'victim@example.com', 'code' => $code]);

    $this->assertAuthenticatedAs($user);
    $user->refresh();
    expect($user->email_verified_at)->not->toBeNull()
        ->and($user->remember_token)->not->toBe($squatterRememberToken)
        ->and($user->passkeys()->count())->toBe(0)
        ->and($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0);
});

it('keeps the sign-ins of an account whose address was already proven', function () {
    $user = User::factory()->withTwoFactor()->create();
    squatterPasskey($user);
    $session = squatterSession($user);
    $rememberToken = $user->remember_token;

    $code = EmailCode::issue($user);
    $this->post(route('login.store'), ['email' => $user->email, 'code' => $code]);

    $user->refresh();
    expect($user->passkeys()->count())->toBe(1)
        ->and($user->two_factor_secret)->not->toBeNull()
        ->and($user->remember_token)->toBe($rememberToken)
        ->and(DB::table('sessions')->where('id', $session)->exists())->toBeTrue();
});

it('keeps the confirming session but ends the others when a confirm code first proves the address', function () {
    $user = User::factory()->unverified()->create();
    $other = squatterSession($user);
    $code = EmailCode::issue($user, EmailCodePurpose::Confirm);

    $current = squatterSession($user);
    Session::setId($current);

    expect(app(VerifyEmailCode::class)->handle($user, $code, EmailCodePurpose::Confirm))->toBeTrue()
        ->and($user->fresh()?->email_verified_at)->not->toBeNull()
        ->and(DB::table('sessions')->where('id', $other)->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', $current)->exists())->toBeTrue()
        ->and(LoginCode::query()->where('user_id', $user->id)->whereNull('consumed_at')->count())->toBe(0);
});
