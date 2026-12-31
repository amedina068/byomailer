<?php

namespace App\Http\Requests\Api;

use App\Models\WebhookEndpoint;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

class UpdateWebhookEndpointRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    protected function failedAuthorization(): void
    {
        throw new AuthorizationException(WebhookEndpoint::ADMIN_ONLY_MESSAGE);
    }

    /**
     * The URL and the events cannot change. A client can send the values that
     * the endpoint has now, for example when it sends the full record again.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'url' => ['sometimes', 'string', $this->sameAsNow('url')],
            'events' => ['sometimes', 'array', $this->sameAsNow('events')],
            'events.*' => ['string'],
            'active' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    private function sameAsNow(string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field): void {
            $current = WebhookEndpoint::query()->find($this->route('webhookEndpointId'))?->getAttribute($field);
            $normalize = fn (mixed $value): array => collect((array) $value)->sort()->values()->all();

            if ($current !== null && $normalize($value) !== $normalize($current)) {
                $fail("The {$field} of a webhook endpoint cannot change. Make a new endpoint, then delete this one.");
            }
        };
    }

    /**
     * The validated fields for `UpdateWebhookEndpoint`, with `active` as a bool.
     *
     * @return array{description?: string|null, active?: bool}
     */
    public function attributesToUpdate(): array
    {
        $attributes = $this->safe()->only(['description']);

        if ($this->safe()->has('active')) {
            $attributes['active'] = $this->safe()->boolean('active');
        }

        return $attributes;
    }
}
