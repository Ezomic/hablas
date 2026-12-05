<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\LoginCode;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Whoever set up a row whose address nobody had proved may not be the person
 * who just proved it, so every local way in goes: passkeys, two-factor, other
 * sessions, the remember token and outstanding codes (one may have gone to an
 * inbox the row held before). The user attributes are only filled; the caller
 * saves them.
 */
final class RevokeLocalSignIns
{
    public function handle(User $user, ?string $exceptSessionId = null): void
    {
        $user->passkeys()->delete();

        LoginCode::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => Date::now()]);

        $this->deleteSessions($user, $exceptSessionId);

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'remember_token' => Str::random(60),
        ]);
    }

    private function deleteSessions(User $user, ?string $exceptSessionId): void
    {
        $connection = Config::get('session.connection');

        DB::connection(is_string($connection) ? $connection : null)
            ->table(Config::string('session.table'))
            ->where('user_id', $user->id)
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();
    }
}
