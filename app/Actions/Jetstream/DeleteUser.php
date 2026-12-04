<?php

declare(strict_types=1);

namespace App\Actions\Jetstream;

use App\Models\User;
use App\Services\Access\AnonymiseUser;
use Laravel\Jetstream\Contracts\DeletesUsers;

/**
 * "Delete my account" ANONYMISES the person (App\Services\Access\AnonymiseUser): the register and the audit trail keep pointing at the same user row, which
 * now reads "Former user" with an address that can never receive mail. Foreign keys from register and audit rows to users are RESTRICT, so any other path
 * that tries to delete a user fails loudly instead of orphaning history.
 */
class DeleteUser implements DeletesUsers
{
    public function __construct(private readonly AnonymiseUser $anonymise) {}

    public function delete(User $user): void
    {
        $this->anonymise->handle($user);
    }
}
