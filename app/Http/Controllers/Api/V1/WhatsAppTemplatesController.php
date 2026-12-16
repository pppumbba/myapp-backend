<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Chat;
use App\Models\Integration;
use App\Models\Role;
use App\Models\User;
use App\Support\Access;
use App\Support\Integrations\WhatsApp;
use App\Support\SocialInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * WhatsApp templates (approved in WhatsApp Manager, read live from Meta): listed for builders
 * setting up a notification and for the people answering a connection's conversations, and
 * sent from a conversation whose 24 hours have passed.
 */
class WhatsAppTemplatesController extends Controller
{
    /** GET /integrations/whatsapp — the switched-on WhatsApp connections, for builders. Names only. */
    public function connections(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());

        return response()->json(Integration::where('provider', 'whatsapp')->where('is_active', true)->orderBy('id')->get()
            ->map(fn (Integration $i) => ['id' => $i->id, 'name' => $i->name])->values());
    }

    /** GET /integrations/{integration}/templates — builders, or people answering this connection. */
    public function index(Request $request, Integration $integration): JsonResponse
    {
        $provider = $this->whatsapp($request->user(), $integration);
        try {
            return response()->json($provider->templates($integration));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** POST /chats/{chat}/template {name, language, values[]} — into a WhatsApp conversation, by a member. */
    public function send(Request $request, Chat $chat): JsonResponse
    {
        $user = $request->user();
        abort_unless($chat->hasMember($user) && $chat->type === Chat::SOCIAL, 404);
        $contact = DB::table('social_contacts')->find($chat->social_contact_id);
        abort_unless($contact && $contact->platform === 'whatsapp', 422, __('Templates are sent through a WhatsApp connection.'));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:512'],
            'language' => ['required', 'string', 'max:20'],
            'values' => ['nullable', 'array', 'max:50'],
            'values.*' => ['nullable', 'string', 'max:1000'],
        ]);
        $integration = Integration::whereKey($contact->integration_id)->where('is_active', true)->first();
        abort_unless($integration, 422, __('The connection this conversation came through is switched off.'));
        try {
            $message = SocialInbox::sendTemplate($integration, '+'.$contact->sender_id, $data['name'], $data['language'], array_values(array_map('strval', $data['values'] ?? [])), $user);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['id' => $message->id], 201);
    }

    private function whatsapp(?User $user, Integration $integration): WhatsApp
    {
        $provider = $integration->provider();
        abort_unless($provider instanceof WhatsApp && $integration->is_active, 404);
        $answers = in_array($user?->id, Role::find((int) $integration->setting('role_id'))?->userIds()->all() ?? [], true);
        if (! $answers) {
            Access::requireBuilder($user);
        }

        return $provider;
    }
}
