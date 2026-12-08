<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Services\AffiliationAccess;
use App\Services\AffiliationService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class AffiliationCatalogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User
            && app(AffiliationAccess::class)->allows($this->user());
    }

    public function rules(): array
    {
        return $this->routeIs('affiliations.store')
            ? AffiliationService::createRules()
            : AffiliationService::changeRules();
    }

    protected function failedValidation(Validator $validator): void
    {
        // Retain input only for this creation form or this specific catalog record.
        $this->session()->flash('affiliation_input_target', $this->routeIs('affiliations.store')
            ? 'create' : (string) $this->route('affiliation'));

        parent::failedValidation($validator);
    }

    protected function getRedirectUrl(): string
    {
        $listQuery = Arr::only($this->query(), ['state', 'q', 'cursor']);

        return $this->routeIs('affiliations.store')
            ? route('affiliations.create', $listQuery)
            : route('affiliations.show', ['affiliation' => $this->route('affiliation'), ...$listQuery]);
    }
}
