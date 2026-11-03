<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AffiliationAccess
{
    public function allows(User $actor, bool $lock = false): bool
    {
        return app(CurrentAdministrativeAccess::class)->allows($actor, 'affiliation.manage', $lock);
    }

    public function hasConfirmedMembership(User $actor, string $affiliationId, bool $lock = false): bool
    {
        $query = DB::table('user_affiliations')->where('user_id', $actor->getKey())
            ->where('affiliation_id', $affiliationId)->whereNull('withdrawn_at')
            ->whereNotNull('confirmed_by')->whereNotNull('confirmed_at')->orderBy('id');

        // The actor and affiliation locks also protect the absence of a membership.
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get(['id'])->isNotEmpty();
    }
}
