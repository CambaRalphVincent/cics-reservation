<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class EligibilityAccess
{
    public function readyForReview(User $actor): Builder
    {
        return User::query()->where('eligibility_state', 'pending')
            ->whereNotNull('email_verified_at')->where('id', '<>', $actor->getKey());
    }

    public function allows(User $actor, bool $lock = false): bool
    {
        return app(CurrentAdministrativeAccess::class)->allows($actor, 'eligibility.manage', $lock);
    }
}
