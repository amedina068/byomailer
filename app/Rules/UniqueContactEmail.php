<?php

namespace App\Rules;

use App\Models\Contact;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * No other contact of the client has this email in any letter case.
 *
 * An old database can have two contacts for one email. Such a contact can keep
 * its email, so a user can still change its name.
 */
class UniqueContactEmail implements ValidationRule
{
    public function __construct(
        private ?Contact $contact = null,
        private string $message = 'A contact with this email already exists.',
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === $this->contact?->email) {
            return;
        }

        $taken = Contact::query()
            ->whereEmail($value)
            ->when($this->contact !== null, fn ($query) => $query->whereKeyNot($this->contact->getKey()))
            ->pluck('email');

        $sameAddress = $this->contact !== null && Str::lower($value) === Str::lower($this->contact->email);

        if ($sameAddress ? $taken->contains($value) : $taken->isNotEmpty()) {
            $fail($this->message);
        }
    }
}
