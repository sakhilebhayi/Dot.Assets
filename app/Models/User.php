<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;

    /** What an account that was closed (anonymised) is called wherever its records are shown. */
    public const FORMER_NAME = 'Former user';

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasTeams;
    use Notifiable;
    use TwoFactorAuthenticatable;

    /** @var list<string> */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /** @var list<string> */
    protected $appends = [
        'profile_photo_url',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'infodot_signed_in_at' => 'datetime',
        ];
    }

    /** The account with this address, whatever the capitals. Letter for letter otherwise: the database may treat e and é as one. */
    public static function whoHasTheAddress(string $email): ?self
    {
        $email = mb_strtolower(trim($email));

        return self::query()->whereRaw('lower(email) = ?', [$email])->get()->first(fn (self $user): bool => mb_strtolower($user->email) === $email);
    }
}
