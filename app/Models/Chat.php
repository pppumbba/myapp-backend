<?php

namespace App\Models;

use App\Support\Realtime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A messenger chat: direct (two users, one chat per pair through direct_key) or a named group.
 * Members carry how far they have read (last_read_message_id) and when they last typed.
 */
class Chat extends Model
{
    public const DIRECT = 'direct';

    public const GROUP = 'group';

    /** A person writing to the company's Facebook Page or Instagram (App\Support\SocialInbox). */
    public const SOCIAL = 'social';

    /** Someone counts as typing for this long after their last keystroke ping. */
    public const TYPING_SECONDS = 5;

    protected $fillable = ['type', 'name', 'direct_key', 'created_by', 'last_message_at', 'social_contact_id'];

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    public static function directKey(int $a, int $b): string
    {
        return min($a, $b).':'.max($a, $b);
    }

    /**
     * The chat's people. User lives on the main schema, but chat_members is in the customer's, so
     * the relation is read on the chat's own connection, through that schema's users view.
     */
    public function members(): BelongsToMany
    {
        $users = (new User)->setConnection($this->getConnectionName());

        return (new BelongsToMany($users->newQuery(), $this, 'chat_members', 'chat_id', 'user_id', 'id', 'id', 'members'))
            ->withPivot(['last_read_message_id', 'typing_at'])->withTimestamps();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    public function hasMember(User $user): bool
    {
        return $this->members()->whereKey($user->id)->exists();
    }

    /** Adds a message (system ones say who joined, left or renamed) and moves the chat to the top. */
    public function post(?User $user, string $body, string $kind = 'text', ?array $data = null): ChatMessage
    {
        $message = $this->messages()->create(['user_id' => $user?->id, 'body' => $body, 'kind' => $kind, 'data' => $data]);
        $this->forceFill(['last_message_at' => $message->created_at])->save();
        if ($user) {
            // Writing a message means having read the chat up to it, and no longer typing.
            $this->members()->updateExistingPivot($user->id, ['last_read_message_id' => $message->id, 'typing_at' => null]);
        }
        $this->nudge();

        return $message;
    }

    /**
     * Tells the members' browsers the chat changed, so they fetch it now rather than on their next
     * poll (Realtime). $except: someone who needn't hear, e.g. the one typing.
     */
    public function nudge(?int $except = null): void
    {
        $ids = $this->members()->pluck('users.id')->map(fn ($id) => (int) $id)->reject(fn (int $id) => $id === $except)->all();
        Realtime::toUsers($ids, ['chat' => $this->id]);
    }
}
