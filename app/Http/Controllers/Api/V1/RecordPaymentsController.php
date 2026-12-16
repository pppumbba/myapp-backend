<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Integration;
use App\Models\Meta;
use App\Support\Access;
use App\Support\CustomerSchema;
use App\Support\Integrations\Integrations;
use App\Support\Integrations\PaymentProvider;
use App\Support\RecordPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Payments on record forms (App\Support\RecordPayments): open one for a record, watch it until
 * paid, cancel it; the provider's callback; and the payment gateways a form designer may pick.
 */
class RecordPaymentsController extends Controller
{
    /** POST /metas/{meta}/records/{id}/payment — an invoice to pay the record (a pending one shown again). */
    public function open(Request $request, Meta $meta, string $id): JsonResponse
    {
        Access::requireRecords($request->user(), $meta);
        try {
            return response()->json(RecordPayments::toApi(RecordPayments::open($meta, $id, $request->user())));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** GET /payment-requests/{id} — its status, asked of the provider while it is pending. */
    public function show(Request $request, int $id): JsonResponse
    {
        $row = $this->row($request, $id);
        // Asked at most every few seconds, however often the form looks.
        if ($row->status === 'pending' && (! $row->checked_at || now()->diffInSeconds($row->checked_at, true) >= 3)) {
            $row = RecordPayments::refresh($row);
        }

        return response()->json(RecordPayments::toApi($row));
    }

    /** POST /payment-requests/{id}/cancel */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $row = $this->row($request, $id);
        RecordPayments::cancel($row);

        return response()->json(RecordPayments::toApi(DB::table('payment_requests')->find($id)));
    }

    /** GET /integrations/payments — the payment gateways switched on, for a form's settings (builders). */
    public function gateways(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());
        $keys = collect(Integrations::providers())->filter(fn ($p) => $p instanceof PaymentProvider)->keys()->all();

        return response()->json(Integration::whereIn('provider', $keys)->where('is_active', true)->orderBy('id')->get(['id', 'name', 'provider']));
    }

    /**
     * GET|POST /payments/callback/{customer}/{token} — the provider says something was paid. Its
     * word is not taken: the provider is asked. Always answers the same, so it tells nothing.
     */
    public function callback(string $customer, string $token): Response
    {
        $found = Customer::where('code', $customer)->first();
        $check = function () use ($token) {
            $row = DB::table('payment_requests')->where('callback_token', $token)->first();
            if ($row) {
                RecordPayments::refresh($row);
            }
        };
        if ($found) {
            CustomerSchema::run($found, $check);
        }

        return response('SUCCESS', 200)->header('Content-Type', 'text/plain');
    }

    private function row(Request $request, int $id): object
    {
        $row = DB::table('payment_requests')->find($id) ?? abort(404);
        $meta = Meta::find($row->meta_id) ?? abort(404);
        Access::requireRecords($request->user(), $meta);

        return $row;
    }
}
