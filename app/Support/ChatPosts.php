<?php

namespace App\Support;

use App\Models\Integration;
use App\Support\Integrations\ChatProvider;
use App\Support\Integrations\Integrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Posts the queued rows of chat_posts to Telegram or Slack through the company's chat integrations.
 * Like Sms, each row is claimed (status sending) before it goes, so two runs never post one twice;
 * a failure is tried again until config('integrations.chat_tries'), then marked failed.
 */
class ChatPosts
{
    /** Queues a post; it goes out on the next `chat:send` (every minute). */
    public static function queue(string $text, ?int $integrationId = null, ?string $chat = null, ?string $source = null, ?string $recordTable = null, ?int $recordId = null): int
    {
        return DB::table('chat_posts')->insertGetId([
            'integration_id' => $integrationId, 'chat' => $chat !== null && trim($chat) !== '' ? trim($chat) : null, 'text' => $text,
            'status' => 'queued', 'source' => $source, 'record_table' => $recordTable, 'record_id' => $recordId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Posts up to config('integrations.chat_batch') queued rows.
     *
     * @return array{sent: int, failed: int, retry: int}
     */
    public static function sendQueued(): array
    {
        $counts = ['sent' => 0, 'failed' => 0, 'retry' => 0];
        $ids = DB::table('chat_posts')->where('status', 'queued')->orderBy('id')->limit(max(1, (int) config('integrations.chat_batch')))->pluck('id');
        $integrations = [];
        foreach ($ids as $id) {
            if (DB::table('chat_posts')->where('id', $id)->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()]) === 0) {
                continue;
            }
            $post = DB::table('chat_posts')->find($id);
            $key = $post->integration_id ?? 'first';
            $via = $integrations[$key] ??= $post->integration_id ? Integration::find($post->integration_id) : Integrations::active('chat');
            try {
                $provider = $via?->provider();
                if (! $via || ! $provider instanceof ChatProvider) {
                    throw new RuntimeException(__('There is no chat integration to post through.'));
                }
                if (! $via->is_active) {
                    throw new RuntimeException(__(':name is switched off.', ['name' => $via->name]));
                }
                $providerId = $via->track(fn () => $provider->post($via, $post->chat, $post->text));
                DB::table('chat_posts')->where('id', $id)->update([
                    'status' => 'sent', 'provider' => $via->provider.'#'.$via->id, 'provider_id' => $providerId, 'error' => null,
                    'attempts' => $post->attempts + 1, 'sent_at' => DB::raw(DbClock::sql()), 'updated_at' => now(),
                ]);
                $counts['sent']++;
            } catch (Throwable $e) {
                $attempts = $post->attempts + 1;
                // Nothing to post through won't get better by trying again.
                $failed = ! $via || $attempts >= max(1, (int) config('integrations.chat_tries'));
                DB::table('chat_posts')->where('id', $id)->update([
                    'status' => $failed ? 'failed' : 'queued', 'provider' => $via ? $via->provider.'#'.$via->id : null,
                    'error' => mb_substr($e->getMessage(), 0, 1000), 'attempts' => $attempts, 'updated_at' => now(),
                ]);
                $counts[$failed ? 'failed' : 'retry']++;
            }
        }

        return $counts;
    }
}
