<?php

namespace App\Policies;

use App\Models\ControlException;
use App\Models\User;

/** CR-05. Registered as named gates: the matrix spans Risk and Control. */
class RacmPolicy
{
    /**
     * Not for the two acts below that are second-line judgements: holding
     * the platform keys puts nobody inside that chain (R2).
     */
    public function before(User $user, ?string $ability = null): ?bool
    {
        if (in_array($ability, ['racm.raise', 'racm.scope'], true)) {
            return null;
        }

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

    /** Raising an exception from a matrix row is raising an exception. */
    public function raise(User $user): bool
    {
        return $user->can('view racm') && $user->can('create', ControlException::class);
    }

    /** Planning a test amends the control, which ControlPolicy also checks. */
    public function plan(User $user): bool
    {
        return $user->can('manage racm');
    }

    /** Which accounts are significant is management's judgement. */
    public function scope(User $user): bool
    {
        return $user->can('view racm') && $user->can('scope icfr');
    }
}
