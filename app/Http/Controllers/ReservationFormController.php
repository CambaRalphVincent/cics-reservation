<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;

abstract class ReservationFormController extends Controller
{
    protected function choices(Request $request, string $kind): array
    {
        $selected = $request->input('user_affiliation_id', $request->old('user_affiliation_id', ''));
        $memberships = DB::table('user_affiliations as memberships')
            ->join('affiliations', 'affiliations.id', '=', 'memberships.affiliation_id')
            ->where('memberships.user_id', $request->user()->getKey())->whereNull('memberships.withdrawn_at')
            ->whereNotNull('memberships.confirmed_by')->whereNotNull('memberships.confirmed_at')->where('affiliations.active', true)
            ->select(['memberships.id as id', 'affiliations.name', 'affiliations.kind']);

        return [
            ...$this->resourceChoices($request, $kind),
            'memberships' => (clone $memberships)->orderBy('id')
                ->cursorPaginate(20, ['*'], 'memberships_cursor', $this->cursor($request, 'memberships_cursor'))->withQueryString(),
            'selectedMembership' => $this->validId($selected) ? $memberships->where('memberships.id', $selected)->first() : null,
        ];
    }

    protected function resourceChoices(Request $request, string $kind): array
    {
        $selected = $request->input('resource_id', $request->old('resource_id', ''));
        $resources = DB::table('resources')->where('kind', $kind)->whereNull('retired_at')->select(['id', 'label']);
        $cursor = $kind === 'room' ? 'rooms_cursor' : 'equipment_cursor';

        return [
            'resources' => (clone $resources)->orderBy('id')
                ->cursorPaginate(20, ['*'], $cursor, $this->cursor($request, $cursor))->withQueryString(),
            'selectedResource' => $this->validId($selected) ? $resources->where('id', $selected)->first() : null,
        ];
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[1-9][0-9]{0,19}\z/', $id) === 1;
    }

    protected function cursor(Request $request, string $name = 'cursor'): ?Cursor
    {
        $value = $request->query($name);
        if ($value === null) {
            return null;
        }
        abort_unless(is_string($value) && strlen($value) <= 512, 422);
        $decoded = json_decode(base64_decode(strtr($value, '-_', '+/'), true) ?: '', true);
        abort_unless(is_array($decoded) && count($decoded) === 2 && isset($decoded['id'], $decoded['_pointsToNextItems'])
            && (is_string($decoded['id']) || is_int($decoded['id']))
            && preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $decoded['id']) === 1
            && is_bool($decoded['_pointsToNextItems']), 422);

        return new Cursor(['id' => $decoded['id']], $decoded['_pointsToNextItems']);
    }
}
