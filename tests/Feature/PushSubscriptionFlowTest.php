<?php

declare(strict_types=1);

use App\Models\User;
use NotificationChannels\WebPush\PushSubscription;

it('exposes pushEnabled as false and the vapid public key on the learning settings page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('learning.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('pushEnabled', false)
            ->where('vapidPublicKey', config('webpush.vapid.public_key')),
        );
});

it('stores a push subscription for the authenticated user', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('push-subscriptions.store'), [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
            'keys' => ['p256dh' => 'p256dh-key', 'auth' => 'auth-token'],
        ])
        ->assertOk()
        ->assertJson(['subscribed' => true]);

    $subscription = PushSubscription::query()->where('endpoint', 'https://fcm.googleapis.com/fcm/send/abc123')->sole();

    expect($subscription->subscribable_id)->toBe($user->id)
        ->and($subscription->subscribable_type)->toBe($user->getMorphClass())
        ->and($subscription->public_key)->toBe('p256dh-key')
        ->and($subscription->auth_token)->toBe('auth-token');
});

it('exposes pushEnabled as true once a subscription exists', function () {
    $user = User::factory()->create();
    $user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/abc123', 'p256dh-key', 'auth-token');

    $this->actingAs($user)
        ->get(route('learning.edit'))
        ->assertInertia(fn ($page) => $page->where('pushEnabled', true));
});

it('accepts the push services browsers hand out', function (string $endpoint) {
    $this->actingAs(User::factory()->create())
        ->postJson(route('push-subscriptions.store'), [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => 'p256dh-key', 'auth' => 'auth-token'],
        ])
        ->assertOk();
})->with([
    'chrome' => 'https://fcm.googleapis.com/fcm/send/abc123',
    'firefox' => 'https://updates.push.services.mozilla.com/wpush/v2/abc123',
    'edge' => 'https://wns2-db5p.notify.windows.com/w/?token=abc123',
    'safari' => 'https://web.push.apple.com/abc123',
]);

it('rejects an endpoint that is not a browser push service', function (string $endpoint) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('push-subscriptions.store'), [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => 'p256dh-key', 'auth' => 'auth-token'],
        ])
        ->assertInvalid(['endpoint']);

    expect(PushSubscription::query()->count())->toBe(0);
})->with([
    'loopback' => 'http://127.0.0.1:8080/hook',
    'loopback over https' => 'https://127.0.0.1/hook',
    'localhost' => 'https://localhost/hook',
    'plain http push service' => 'http://fcm.googleapis.com/fcm/send/abc123',
    'push service on another port' => 'https://fcm.googleapis.com:8443/fcm/send/abc123',
    'credentials before the host' => 'https://fcm.googleapis.com@127.0.0.1/hook',
    'lookalike suffix' => 'https://fcm.googleapis.com.evil.example/abc123',
    'internal host' => 'https://metadata.internal/latest',
    'not a url' => 'not-a-url',
]);

it('rejects a subscription request missing keys', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('push-subscriptions.store'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123'])
        ->assertInvalid(['keys.p256dh', 'keys.auth']);
});

it('deletes a push subscription for the authenticated user', function () {
    $user = User::factory()->create();
    $user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/abc123', 'p256dh-key', 'auth-token');

    $this->actingAs($user)
        ->deleteJson(route('push-subscriptions.destroy'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123'])
        ->assertOk()
        ->assertJson(['subscribed' => false]);

    expect(PushSubscription::query()->where('endpoint', 'https://fcm.googleapis.com/fcm/send/abc123')->exists())->toBeFalse();
});

it('does not delete another users push subscription', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $otherUser->updatePushSubscription('https://fcm.googleapis.com/fcm/send/other', 'p256dh-key', 'auth-token');

    $this->actingAs($user)
        ->deleteJson(route('push-subscriptions.destroy'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/other'])
        ->assertOk();

    expect(PushSubscription::query()->where('endpoint', 'https://fcm.googleapis.com/fcm/send/other')->exists())->toBeTrue();
});

it('rejects a delete request missing an endpoint', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->deleteJson(route('push-subscriptions.destroy'), [])
        ->assertInvalid(['endpoint']);
});
