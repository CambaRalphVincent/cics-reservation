<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Services\EligibilityAccess;
use App\Services\IdentityService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class EligibilityDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User
            && app(EligibilityAccess::class)->allows($this->user());
    }

    public function rules(): array
    {
        return IdentityService::eligibilityDecisionRules();
    }

    protected function failedValidation(Validator $validator): void
    {
        // Old form input belongs to this target, never to another account or profile form.
        $this->session()->flash('eligibility_input_target', (string) $this->route('user'));

        parent::failedValidation($validator);
    }

    protected function getRedirectUrl(): string
    {
        return route('eligibility.show', [
            'user' => $this->route('user'), ...Arr::only($this->query(), ['state', 'q', 'cursor']),
        ]);
    }
}
