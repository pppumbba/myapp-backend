<?php

namespace App\Support\Integrations;

use App\Models\Integration;

/**
 * A kind of integration a company can switch on: what it is (kind: chat, sms, email or sheets),
 * what an admin fills in (fields), and how to try it (test). Settings are shown back to admins;
 * fields of type secret are kept encrypted and never shown again.
 */
abstract class Provider
{
    /** The integrations.provider value, e.g. telegram. */
    abstract public function key(): string;

    /** chat, sms, email or sheets: what the company uses it for. */
    abstract public function kind(): string;

    abstract public function label(): string;

    abstract public function description(): string;

    /**
     * What an admin fills in.
     *
     * @return list<array{key: string, label: string, type: 'text'|'secret'|'textarea'|'number'|'select', required?: bool, options?: list<string>, default?: string, help?: string, placeholder?: string}>
     */
    abstract public function fields(): array;

    /**
     * Tries the integration with what was filled in, sending to $to when the kind needs someone
     * to send to (a phone number, an email address, a chat). Returns what to tell the admin;
     * a failure throws, with the service's own message.
     */
    abstract public function test(Integration $integration, ?string $to): string;

    /**
     * A last look at what was filled in, once each field is valid: errors keyed like the request
     * (secrets.key, settings.key), and settings it can work out from the rest, shown to admins.
     *
     * @param  array<string, string|null>  $settings
     * @param  array<string, string|null>  $secrets
     * @return array{0: array<string, string|null>, 1: array<string, string>}
     */
    public function check(array $settings, array $secrets): array
    {
        return [$settings, []];
    }

    /** What the test sends to, for the page's test box (null: nothing to ask). */
    public function testTo(): ?array
    {
        return null;
    }

    /**
     * Secrets the provider stores itself, never typed in (a sign-in's refresh token): kept when
     * an admin edits the fields.
     *
     * @return list<string>
     */
    public function keptSecrets(): array
    {
        return [];
    }

    /** @return list<string> */
    public function secretKeys(): array
    {
        return collect($this->fields())->where('type', 'secret')->pluck('key')->values()->all();
    }

    /**
     * Integrations of one group take turns: the first switched on is the one used. Most share
     * their kind's; a Mongolian operator is its own, used beside the others for its numbers.
     */
    public function group(): string
    {
        return $this->kind();
    }

    /** As the API lists it. */
    public function toApi(): array
    {
        return [
            'key' => $this->key(),
            'kind' => $this->kind(),
            'group' => $this->group(),
            'label' => $this->label(),
            'description' => $this->description(),
            'fields' => $this->fields(),
            'test_to' => $this->testTo(),
        ];
    }
}
