<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Auth\AuthenticateWithEmailCode;
use App\Actions\Auth\VerifyEmailCode;
use App\Actions\Fortify\CreateNewUser;
use App\Enums\EmailCodePurpose;
use App\Http\Requests\Auth\LoginCodeRequest;
use App\Models\User;
use App\Services\OutboundMailLimit;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Fortify's own LoginRequest requires a `password` field; ours requires
        // a `code`. AuthenticatedSessionController type-hints the vendor class,
        // so rebind it to the subclass.
        $this->app->bind(LoginRequest::class, LoginCodeRequest::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);

        // There are no passwords: POST /login proves control of the inbox with a
        // one-time code instead. Reusing Fortify's callback (rather than our own
        // login route) keeps its throttling, session regeneration and 2FA
        // challenge redirect working unchanged.
        Fortify::authenticateUsing(fn (Request $request) => app(AuthenticateWithEmailCode::class)($request));

        // Likewise, the password.confirm middleware still guards sensitive
        // actions; it just confirms with an emailed code. Fortify's
        // ConfirmablePasswordController hands the callback
        // $request->input('password'), so the confirm form posts the code under
        // that field name — hence the odd-looking parameter here.
        Fortify::confirmPasswordsUsing(function (User $user, ?string $code) {
            return $code !== null
                && app(VerifyEmailCode::class)->handle($user, $code, EmailCodePurpose::Confirm);
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/Register'));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn (Request $request) => Inertia::render('auth/ConfirmPassword', [
            'status' => $request->session()->get('status'),
        ]));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $username = Str::lower($request->string(Fortify::username())->value());
            $throttleKey = Str::transliterate($username.'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        // Sending mail is expensive and the code is a secret being pushed to an
        // inbox, so requesting one is throttled harder than verifying it. Keyed
        // by user id alone when signed in (re-confirming and the verification
        // link have no email field, and a new IP must not buy more mail) and by
        // the submitted address plus IP when signing in. On top of that, the
        // whole app shares one budget under the provider cap; see OutboundMailLimit.
        RateLimiter::for('login-code', function (Request $request) {
            $authId = $request->user()?->getAuthIdentifier();
            $throttleKey = is_scalar($authId)
                ? 'user:'.$authId
                : Str::transliterate(Str::lower($request->string('email')->value()).'|'.$request->ip());

            return [
                Limit::perMinute(3)->by($throttleKey),
                Limit::perHour(10)->by($throttleKey),
                Limit::perMinutes(OutboundMailLimit::WINDOW_MINUTES, OutboundMailLimit::INTERACTIVE_RESERVE)->by('code-mail'),
            ];
        });

        // Signing up is free and needs no proof of the address, and every
        // account is another key for the per-user code limits.
        RateLimiter::for('register', fn (Request $request) => Limit::perHour(5)->by((string) $request->ip()));

        // The confirm route checks a six-digit code, not a password, so it gets
        // the same budget as signing in. Keyed by user alone, since the route
        // needs a session and a new IP should not buy more guesses.
        RateLimiter::for('confirm-password', function (Request $request) {
            $authId = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(5)->by(is_scalar($authId) ? (string) $authId : $request->ip());
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $identifier = $request->string('credential.id')->value() ?: $request->session()->getId();

            return Limit::perMinute(10)->by($identifier.'|'.$request->ip());
        });
    }
}
