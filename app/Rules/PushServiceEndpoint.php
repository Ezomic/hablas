<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * The scheduler POSTs to every stored endpoint from the production box, which
 * other apps share, so an endpoint may only point at a browser vendor's push
 * service. Anything else (localhost, an IP, an internal host) would let a user
 * aim those requests wherever they like.
 */
final class PushServiceEndpoint implements ValidationRule
{
    /**
     * Hosts the major browsers hand out in a PushSubscription: Chrome and its
     * derivatives (FCM), Firefox (Mozilla autopush), Edge (WNS) and Safari (APNs).
     */
    private const array ALLOWED_HOSTS = [
        'fcm.googleapis.com',
        'android.googleapis.com',
        '*.push.services.mozilla.com',
        '*.notify.windows.com',
        'web.push.apple.com',
        '*.push.apple.com',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->isPushService($value)) {
            $fail(__('This is not a browser push service address.'));
        }
    }

    private function isPushService(string $endpoint): bool
    {
        $parts = parse_url($endpoint);

        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || isset($parts['port']) || isset($parts['user'])) {
            return false;
        }

        $host = Str::lower($parts['host'] ?? '');

        return Str::is(self::ALLOWED_HOSTS, $host);
    }
}
