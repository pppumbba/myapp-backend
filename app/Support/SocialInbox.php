<?php

namespace App\Support;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Integration;
use App\Models\Role;
use App\Models\User;
use App\Support\Integrations\InboxProvider;
use App\Support\Integrations\MetaMessaging;
use App\Support\Integrations\WebhookChat;
use App\Support\Integrations\WhatsApp;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The shared inbox: people writing to the company on Facebook, Instagram or Viber become
 * messenger chats (type social), one per person, whose members are everyone with the
 * connection's role. The service's webhook brings their messages (InboxProvider::events);
 * replies written in the chat go back through it, within what the service allows (window).
 * Messages the company sends from the service's own inbox come in as echoes and show too.
 */
class SocialInbox
{
    /** The switched-on inbox connection whose webhook key this is. */
    public static function integrationFor(string $token): ?Integration
    {
        return Integration::whereIn('provider', ['meta_messaging', 'viber', 'whatsapp'])->where('is_active', true)->get()
            ->first(fn (Integration $i) => $i->provider() instanceof InboxProvider && hash_equals((string) $i->setting('verify_token'), $token));
    }

    /** Takes one webhook call's messages. Returns how many were added. */
    public static function receive(Integration $integration, array $payload): int
    {
        /** @var InboxProvider $provider */
        $provider = $integration->provider();
        $added = 0;
        foreach ($provider->events($integration, $payload) as $event) {
            if ($event['person'] === '' || $event['mid'] === '') {
                continue;
            }
            // Our own replies come back as echoes; services also repeat calls they think failed.
            if (ChatMessage::where('data->social->mid', $event['mid'])->exists()) {
                continue;
            }
            $contact = self::contact($integration, $event);
            $chat = self::chatOf($integration, $contact);
            $body = $event['text'] !== '' ? $event['text'] : collect($event['attachments'])->map(fn ($a) => '['.__(ucfirst($a['type'])).']')->join(' ');
            $chat->post(null, $body !== '' ? mb_substr($body, 0, 5000) : '…', 'text', [
                'social' => ['platform' => $event['platform'], 'mid' => $event['mid'], 'side' => $event['echo'] ? 'page' : 'person', 'attachments' => $event['attachments']],
                'from' => $event['echo'] ? __('Page') : ($contact->name ?? self::nameless($event['platform'])),
            ]);
            if (! $event['echo']) {
                DB::table('social_contacts')->where('id', $contact->id)->update(['last_incoming_at' => $event['at'], 'updated_at' => now()]);
            }
            $added++;
        }

        return $added;
    }

    /**
     * Sends a reply someone wrote in the conversation through the service and adds it to the chat.
     *
     * @throws RuntimeException when the service's window is closed or it refuses
     */
    public static function reply(Chat $chat, User $user, string $text): ChatMessage
    {
        $contact = DB::table('social_contacts')->find($chat->social_contact_id) ?? throw new RuntimeException(__('This conversation has no one to answer.'));
        $integration = Integration::whereKey($contact->integration_id)->where('is_active', true)->first();
        $provider = $integration?->provider();
        throw_unless($provider instanceof InboxProvider, RuntimeException::class, __('The connection this conversation came through is switched off.'));
        [$open, $tagged] = $provider->window($integration, $contact);
        throw_unless($open, RuntimeException::class, __('It has been more than 24 hours since :name last wrote. Meta lets you answer when they write again.', ['name' => $contact->name ?? __('they')]));

        $ids = [];
        foreach (WebhookChat::parts($text, $provider->partLength($contact->platform)) as $part) {
            $ids[] = $integration->track(fn () => $provider->send($integration, $contact->sender_id, $part, $tagged));
        }

        return $chat->post($user, $text, 'text', ['social' => ['platform' => $contact->platform, 'mid' => (string) ($ids[0] ?? ''), 'mids' => array_values(array_filter($ids)), 'side' => 'page']]);
    }

    /**
     * Sends an approved WhatsApp template to a number (anyone, whenever: what templates are for)
     * and shows it in that person's conversation, made when they never wrote.
     *
     * @param  list<string>  $values  the template's variables, in order
     */
    public static function sendTemplate(Integration $integration, string $phone, string $name, string $language, array $values, ?User $user): ChatMessage
    {
        $provider = $integration->provider();
        throw_unless($provider instanceof WhatsApp, RuntimeException::class, __('Templates are sent through a WhatsApp connection.'));
        $to = WhatsApp::phone($phone, $integration->setting('country_code')) ?? throw new RuntimeException(__(':phone is not a phone number WhatsApp can use.', ['phone' => $phone]));
        $template = $integration->track(fn () => $provider->template($integration, $name, $language));
        $mid = $integration->track(fn () => $provider->sendTemplate($integration, $to, $template, $values));

        $contact = self::contact($integration, ['platform' => 'whatsapp', 'person' => $to, 'name' => null, 'picture' => null, 'username' => '+'.$to, 'echo' => true]);
        $chat = self::chatOf($integration, $contact);

        return $chat->post($user, WhatsApp::render($template, $values), 'text', [
            'social' => ['platform' => 'whatsapp', 'mid' => (string) $mid, 'side' => 'page', 'template' => $name],
            'from' => $user ? null : __('Notification'),
        ]);
    }

    /**
     * Whether the conversation can be answered now, and until when (null: no limit known).
     *
     * @return array{can_reply: bool, reply_until: ?string}
     */
    public static function replyState(?Integration $integration, object $contact): array
    {
        $provider = $integration?->is_active ? $integration->provider() : null;
        if (! $provider instanceof InboxProvider) {
            return ['can_reply' => false, 'reply_until' => null];
        }
        [$open, , $until] = $provider->window($integration, $contact);

        return ['can_reply' => $open, 'reply_until' => $until];
    }

    private static function nameless(string $platform): string
    {
        return match ($platform) {
            'instagram' => __('Instagram user'),
            'viber' => __('Viber user'),
            'whatsapp' => __('WhatsApp user'),
            default => __('Facebook user'),
        };
    }

    /** The person's contact, made the first time with the name and picture the call or the service gives. */
    private static function contact(Integration $integration, array $event): object
    {
        $key = ['integration_id' => $integration->id, 'platform' => $event['platform'], 'sender_id' => $event['person']];
        $contact = DB::table('social_contacts')->where($key)->first();
        if (! $contact) {
            $profile = ['name' => $event['name'], 'username' => $event['username'], 'picture' => $event['picture']];
            $meta = $integration->provider();
            if (! $profile['name'] && $meta instanceof MetaMessaging) {
                $profile = $meta->profile($integration, $event['platform'], $event['person']);
            }
            DB::table('social_contacts')->insertOrIgnore([...$key, ...$profile, 'name' => $profile['name'] ?? ($event['platform'] === 'whatsapp' ? $event['username'] : null), 'created_at' => now(), 'updated_at' => now()]);
            $contact = DB::table('social_contacts')->where($key)->first();
        } elseif ($event['name'] && $event['name'] !== $contact->name && ! $event['echo']) {
            // Viber sends the person's current name and photo with each message.
            DB::table('social_contacts')->where('id', $contact->id)->update(['name' => $event['name'], 'picture' => $event['picture'] ?? $contact->picture, 'updated_at' => now()]);
            $contact = DB::table('social_contacts')->find($contact->id);
        }

        return $contact;
    }

    /** The person's chat, made the first time; its members kept in step with the connection's role. */
    private static function chatOf(Integration $integration, object $contact): Chat
    {
        $chat = $contact->chat_id ? Chat::find($contact->chat_id) : null;
        if (! $chat) {
            $chat = Chat::create(['type' => Chat::SOCIAL, 'name' => mb_substr($contact->name ?: self::nameless($contact->platform), 0, 80), 'social_contact_id' => $contact->id]);
            DB::table('social_contacts')->where('id', $contact->id)->update(['chat_id' => $chat->id]);
        }
        $want = Role::find((int) $integration->setting('role_id'))?->userIds()->all() ?? [];
        $have = $chat->members()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        if ($new = array_values(array_diff($want, $have))) {
            $mark = (int) $chat->messages()->max('id');
            $chat->members()->attach(collect($new)->mapWithKeys(fn ($id) => [$id => ['last_read_message_id' => $mark]])->all());
        }
        if ($gone = array_values(array_diff($have, $want))) {
            $chat->members()->detach($gone);
        }

        return $chat;
    }
}
