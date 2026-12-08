<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Services\MembershipAccess;
use App\Services\MembershipService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class MembershipDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User
            && app(MembershipAccess::class)->allows($this->user());
    }

    public function rules(): array
    {
        return $this->routeIs('memberships.store')
            ? MembershipService::createRules()
            : MembershipService::changeRules();
    }

    public function reviewUrl(): string
    {
        $listContext = Arr::only($this->query(), ['list_state', 'q', 'list_cursor']);
        if (! $this->routeIs('memberships.store')) {
            return route('memberships.show', ['membership' => $this->route('membership'), ...$listContext]);
        }

        return route('memberships.create', [
            ...$listContext,
            'user_id' => is_string($this->input('user_id')) ? $this->input('user_id') : '',
            'affiliation_id' => is_string($this->input('affiliation_id')) ? $this->input('affiliation_id') : '',
        ]);
    }

    public function rememberReview(): void
    {
        $this->session()->flash('membership_input_target', $this->routeIs('memberships.store')
            ? 'create' : (string) $this->route('membership'));
    }

    protected function failedValidation(Validator $validator): void
    {
        $this->rememberReview();

        parent::failedValidation($validator);
    }

    protected function getRedirectUrl(): string
    {
        return $this->reviewUrl();
    }
}
