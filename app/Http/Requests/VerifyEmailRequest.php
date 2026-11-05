<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        $revision = $this->query('email_revision');

        return hash_equals((string) $this->user()->getKey(), (string) $this->route('id'))
            && is_string($revision)
            && preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/', $revision) === 1;
    }

    public function rules(): array
    {
        // The service checks hash and revision again against the locked current user.
        return [];
    }
}
