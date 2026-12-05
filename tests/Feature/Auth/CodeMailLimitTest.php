<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\EmailCodeNotification;
use App\Services\OutboundMailLimit;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/**
 * Every app on the server sends through one provider allowance of ten mails
 * per five minutes. Per-user and per-address limits never stop someone holding
 * several free accounts, so the app as a whole has a budget for code mail.
 */
it('caps code mail for the whole app, across accounts and addresses', function () {
    Notification::fake();
    $users = User::factory()->count(OutboundMailLimit::INTERACTIVE_RESERVE + 1)->create();

    foreach ($users->take(OutboundMailLimit::INTERACTIVE_RESERVE) as $user) {
        $this->post(route('login.code.store'), ['email' => $user->email])->assertSessionHasNoErrors();
    }

    $this->post(route('login.code.store'), ['email' => $users->last()?->email])->assertTooManyRequests();
    $this->actingAs($users->first())->post(route('user.confirm-code.store'))->assertTooManyRequests();

    Notification::assertSentTimes(EmailCodeNotification::class, OutboundMailLimit::INTERACTIVE_RESERVE);
});

it('keeps code mail and bulk mail together under the provider cap', function () {
    expect(OutboundMailLimit::bulkAllowance() + OutboundMailLimit::INTERACTIVE_RESERVE)
        ->toBeLessThanOrEqual(OutboundMailLimit::PROVIDER_CAP);
});

it('counts a signed-in user\'s code requests per user, whatever the IP', function () {
    $user = User::factory()->create();
    $limiter = RateLimiter::limiter('login-code');

    $keysFrom = function (string $ip) use ($user, $limiter): array {
        $request = Request::create('/user/confirm-code', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $request->setUserResolver(fn () => $user);

        /** @var list<Limit> $limits */
        $limits = $limiter($request);

        return array_map(fn (Limit $limit): string => (string) $limit->key, $limits);
    };

    expect($keysFrom('203.0.113.1'))->toBe($keysFrom('198.51.100.7'));
});

it('throttles sign-ups per IP', function () {
    foreach (range(1, 5) as $i) {
        $this->post(route('register.store'), ['name' => 'Learner', 'email' => "learner{$i}@example.com"]);
        $this->post(route('logout'));
    }

    $this->post(route('register.store'), ['name' => 'Learner', 'email' => 'learner6@example.com'])
        ->assertTooManyRequests();

    expect(User::query()->count())->toBe(5);
});

it('puts the resend-verification mail on the code mail budget', function () {
    expect(Route::getRoutes()->getByName('verification.send')?->gatherMiddleware())
        ->toContain('throttle:login-code');
});
