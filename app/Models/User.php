<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    public function hasConfirmedRequesterEligibility(): bool
    {
        return $this->eligibility_state === 'confirmed'
            && $this->eligibility_confirmed_by !== null
            && $this->eligibility_confirmed_at !== null
            && (string) $this->eligibility_confirmed_by !== (string) $this->getRawOriginal('id');
    }

    public function canStartReservation(): bool
    {
        return $this->hasVerifiedEmail() && $this->hasConfirmedRequesterEligibility()
            && $this->bookingMemberships()->exists();
    }

    public function bookingMemberships(): Builder
    {
        return DB::table('user_affiliations as memberships')
            ->join('affiliations', 'affiliations.id', '=', 'memberships.affiliation_id')
            ->where('memberships.user_id', $this->getRawOriginal('id'))
            ->whereNull('memberships.withdrawn_at')->whereNotNull('memberships.confirmed_at')
            ->whereColumn('memberships.confirmed_by', '<>', 'memberships.user_id')
            ->where('affiliations.active', true)->whereIn('affiliations.kind', ['organization', 'department']);
    }

    public function ownedReservationGroups(): Builder
    {
        return DB::table('reservation_groups')->where('requester_id', $this->getRawOriginal('id'));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
