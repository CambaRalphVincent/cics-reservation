<?php

namespace App\Services;

use App\Models\User;

class EligibilityAccess
{
    public function allows(User $actor, bool $lock = false): bool
    {
        return app(CurrentAdministrativeAccess::class)->allows($actor, 'eligibility.manage', $lock);
    }
}
