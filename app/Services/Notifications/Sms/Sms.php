<?php

namespace App\Services\Notifications\Sms;

use App\Models\SmsNumber;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Optional SMS (spec section 32). Off until the owner chooses a provider (driver "none"). A person adds one mobile number and proves it is theirs with a six-digit
 * code sent to it (15 minutes, five tries, one code a minute), then ticks SMS for a category; only a short list of urgent kinds of notice (NoticeCatalogue::SMS_TYPES)
 * is ever sent by SMS, and the text is the title only (no names, values or links).
 */
class Sms
{
    public function provider(): SmsProvider
    {
        return match (config('assets.sms.driver')) {
            'fake' => new FakeSms,
            default => new NoSms,
        };
    }

    public function available(): bool
    {
        return config('assets.sms.driver', 'none') !== 'none';
    }

    /** The confirmed number, or null (also null when SMS is off). */
    public function numberFor(User $user): ?string
    {
        if (! $this->available()) {
            return null;
        }

        return SmsNumber::query()->where('user_id', $user->getKey())->whereNotNull('confirmed_at')->value('number');
    }

    /** Turn what someone typed into +<country><number>, or null. A South African local number (0821234567) is read as +27. */
    public static function normalise(string $input): ?string
    {
        $digits = preg_replace('/[^\d+]/', '', trim($input)) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = '+'.substr($digits, 2);
        } elseif (str_starts_with($digits, '0') && ! str_starts_with($digits, '00')) {
            $digits = '+27'.substr($digits, 1);
        }

        return preg_match('/^\+[1-9]\d{7,14}$/', $digits) === 1 ? $digits : null;
    }

    /** @throws ValidationException */
    public function start(User $user, string $input): void
    {
        $number = self::normalise($input);

        if (! $this->available() || $number === null) {
            throw ValidationException::withMessages(['number' => $this->available() ? 'Enter a mobile number with its country code, such as +27 82 123 4567, or 082 123 4567.' : 'SMS is not switched on for this platform.']);
        }

        $existing = SmsNumber::query()->where('user_id', $user->getKey())->first();

        if ($existing?->updated_at !== null && $existing->updated_at->gt(now()->subSeconds(60)) && $existing->confirmed_at === null) {
            throw ValidationException::withMessages(['number' => 'A code was just sent. Wait a minute before asking for another.']);
        }

        $code = (string) random_int(100000, 999999);

        try {
            $this->provider()->send($number, "Your Dot.Assets code is {$code}. It works for 15 minutes.");
        } catch (SmsFailed) {
            throw ValidationException::withMessages(['number' => 'The code could not be sent. Check the number and try again later.']);
        }

        SmsNumber::query()->updateOrCreate(['user_id' => $user->getKey()], ['number' => $number, 'code_hash' => $this->hash($user, $code), 'code_expires_at' => now()->addMinutes(15), 'code_attempts' => 0, 'confirmed_at' => null]);
    }

    /** @throws ValidationException */
    public function confirm(User $user, string $code): void
    {
        $row = SmsNumber::query()->where('user_id', $user->getKey())->first();

        if ($row === null || $row->code_hash === null || $row->code_expires_at === null || $row->code_expires_at->isPast() || $row->code_attempts >= 5) {
            throw ValidationException::withMessages(['code' => 'That code has expired or was tried too often. Ask for a new one.']);
        }

        if (! hash_equals($row->code_hash, $this->hash($user, trim($code)))) {
            $row->increment('code_attempts');

            throw ValidationException::withMessages(['code' => 'That is not the code. Check the message and try again.']);
        }

        $row->forceFill(['confirmed_at' => now(), 'code_hash' => null, 'code_expires_at' => null, 'code_attempts' => 0])->save();
    }

    public function remove(User $user): void
    {
        SmsNumber::query()->where('user_id', $user->getKey())->delete();
    }

    private function hash(User $user, string $code): string
    {
        return hash_hmac('sha256', $user->getKey().'|'.$code, (string) config('app.key'));
    }
}
