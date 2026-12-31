<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Remembers that a user logged in on this device.
 *
 * The login has a limit for each account, so that many addresses cannot try
 * passwords for one account. A stranger could use that limit to lock the owner
 * out. So a known device has its own count, and the limit of the account does
 * not apply to it. A password reset with the link of the email and a one-time
 * login link also make the device known, so an owner with a new device can come
 * in during an attack.
 *
 * The cookie is encrypted. It holds a hash of the password hash, so a new
 * password makes the cookies of the other devices invalid. The cookie does not
 * log anybody in.
 */
class KnownDevice
{
    public const COOKIE = 'known_device';

    private const DAYS = 365;

    public static function remember(User $user): void
    {
        $value = implode('|', [$user->id, Str::random(40), self::fingerprint($user)]);

        Cookie::queue(Cookie::make(self::COOKIE, $value, self::DAYS * 24 * 60));
    }

    /**
     * The id of this device, or null when the user of the email did not log
     * in here. The random part gives each device its own count.
     */
    public static function idFor(Request $request, string $email): ?string
    {
        $parts = explode('|', (string) $request->cookie(self::COOKIE));

        if (count($parts) !== 3) {
            return null;
        }

        [$userId, $device, $fingerprint] = $parts;
        $user = User::query()->where('email', $email)->first();

        return $user && (string) $user->id === $userId && hash_equals(self::fingerprint($user), $fingerprint)
            ? $device
            : null;
    }

    private static function fingerprint(User $user): string
    {
        return hash_hmac('sha256', $user->getAuthPassword(), (string) config('app.key'));
    }
}
