<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * A messaging service whose people write to the company and are answered from the messenger
 * (App\Support\SocialInbox): it reads its webhook calls into messages and sends replies.
 */
interface InboxProvider
{
    /** Whether a webhook call really comes from the service (its signature). */
    public function verified(Integration $integration, Request $request): bool;

    /**
     * The messages in a webhook call, in one shape: who (person id, name, picture, username),
     * the message (id, text, attachments) and whether the company's side wrote it elsewhere.
     *
     * @return list<array{platform: string, person: string, name: ?string, picture: ?string, username: ?string, mid: string, text: string, attachments: list<array{type: string, url: ?string}>, echo: bool, at: Carbon}>
     */
    public function events(Integration $integration, array $payload): array;

    /** Sends a text to a person; returns the service's message id. $tagged: Meta's Human Agent tag. */
    public function send(Integration $integration, string $recipient, string $text, bool $tagged): ?string;

    /**
     * Whether the company may write to the person now, whether only tagged, and until when it
     * may (null: no limit known or not now).
     *
     * @return array{0: bool, 1: bool, 2: ?string}
     */
    public function window(Integration $integration, object $contact): array;

    /** The longest message part the service takes, in characters. */
    public function partLength(string $platform): int;
}
