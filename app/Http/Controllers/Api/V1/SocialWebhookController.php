<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Support\CustomerSchema;
use App\Support\Integrations\InboxProvider;
use App\Support\SocialInbox;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The shared inbox's webhook (Facebook, Instagram, Viber): the company by its code, the
 * connection by its key. GET is Meta checking the address; POST carries messages, taken only
 * when the service signed them (Meta with the app secret, Viber with the bot token).
 */
class SocialWebhookController extends Controller
{
    /** GET /social/webhook/{customer}/{token}?hub.mode=subscribe&hub.verify_token=&hub.challenge= */
    public function verify(Request $request, string $customer, string $token): Response
    {
        $ok = $request->query('hub_mode') === 'subscribe' && hash_equals($token, (string) $request->query('hub_verify_token'))
            && $this->within($customer, fn () => SocialInbox::integrationFor($token) !== null);

        return $ok ? response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain') : response('', 403);
    }

    /** POST /social/webhook/{customer}/{token} — messages; always answered quickly, as Meta wants. */
    public function receive(Request $request, string $customer, string $token): Response
    {
        $accepted = $this->within($customer, function () use ($request, $token) {
            $integration = SocialInbox::integrationFor($token);
            $provider = $integration?->provider();
            if (! $provider instanceof InboxProvider || ! $provider->verified($integration, $request)) {
                return false;
            }
            SocialInbox::receive($integration, (array) $request->json()->all());

            return true;
        });

        return $accepted ? response('EVENT_RECEIVED', 200) : response('', 403);
    }

    private function within(string $code, callable $run): bool
    {
        $customer = Customer::where('code', $code)->first();

        return $customer ? (bool) CustomerSchema::run($customer, $run) : false;
    }
}
