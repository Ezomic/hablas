<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\Auth\RevokeLocalSignIns;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Date;

class UserObserver
{
    /**
     * A user provisioned by id-client arrives with an address ID already proved.
     */
    public function creating(User $user): void
    {
        if ($user->idp_id !== null) {
            $user->forceFill(['email_verified_at' => Date::now()]);
        }
    }

    /**
     * A user id-client provisions is as new as one who registered, but id-client
     * saves the row itself and fires nothing, so the new-user listeners (Spanish
     * unlocked and selected, among them) would never run and the account would
     * open on a dashboard with no course. Linking an existing row is an update,
     * so it never lands here.
     */
    public function created(User $user): void
    {
        if ($user->idp_id !== null) {
            event(new Registered($user));
        }
    }

    /**
     * id-client links a first ID sign-in to the row that holds the same email.
     * If nobody ever proved that address here, or the row belonged to another
     * ID user, whoever set the row up may not be the person ID just vouched
     * for, so every local way in goes before the ID user takes it over.
     */
    public function updating(User $user): void
    {
        if (! $user->isDirty('idp_id') || $user->idp_id === null) {
            return;
        }

        if ($user->email_verified_at !== null && $user->getOriginal('idp_id') === null) {
            return;
        }

        // Deleting the sessions cannot end the callback's own sign-in: this runs
        // while id-client saves the user, before Auth::login, and login moves
        // the session to a fresh id that is only written when the request ends.
        app(RevokeLocalSignIns::class)->handle($user);

        $user->forceFill(['email_verified_at' => Date::now()]);
    }
}
