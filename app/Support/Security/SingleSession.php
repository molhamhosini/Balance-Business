<?php

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One open session per user: a second sign-in is refused while the account is open on another device.
 * An open page keeps its session fresh (the chat bell polls every 15 seconds, also in a background tab),
 * so a session counts as open while it was active within WINDOW seconds. A browser closed without
 * signing out frees the account after that window; an administrator can also end the user's sessions.
 */
class SingleSession
{
    public const WINDOW = 120;

    private static function sessions()
    {
        return DB::table(config('session.table', 'sessions'));
    }

    public static function enabled(): bool
    {
        return config('session.driver') === 'database';
    }

    /** Is the account open in a session other than $currentId? */
    public static function activeElsewhere(User $user, ?string $currentId = null): bool
    {
        return self::enabled() && self::sessions()->where('user_id', $user->id)
            ->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))
            ->where('last_activity', '>=', time() - self::WINDOW)->exists();
    }

    public static function hasSessions(User $user): bool
    {
        return self::enabled() && self::sessions()->where('user_id', $user->id)->exists();
    }

    /** "Remember me" cookies on other devices stop working, so they cannot reopen the account unseen. */
    public static function forgetRememberedDevices(User $user): void
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
    }

    /** Sign the user out everywhere (administrator action). */
    public static function endAll(User $user): int
    {
        self::forgetRememberedDevices($user);

        return self::enabled() ? self::sessions()->where('user_id', $user->id)->delete() : 0;
    }
}
