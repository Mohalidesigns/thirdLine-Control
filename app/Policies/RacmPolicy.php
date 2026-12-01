<?php

namespace App\Policies;

use App\Models\User;

/** CR-05. Registered as named gates: the matrix spans Risk and Control. */
class RacmPolicy
{
    public function before(User $user): ?bool
    {
        return $user->hasRole('System Administrator') ? true : null;
    }

    public function view(User $user): bool
    {
        return $user->can('view racm');
    }

    public function manage(User $user): bool
    {
        return $user->can('manage racm');
    }

    /** A new row maps a control to a risk, which is its own permission. */
    public function add(User $user): bool
    {
        return $user->can('manage racm') && $user->can('map risks');
    }

    public function import(User $user): bool
    {
        return $user->can('import racm');
    }
}
