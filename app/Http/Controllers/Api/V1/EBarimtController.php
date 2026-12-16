<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\Meta;
use App\Support\Access;
use App\Support\EBarimtReceipts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * E-barimt receipts on record forms (App\Support\EBarimtReceipts): what a receipt would hold and
 * the record's receipts, issuing and returning one, a customer looked up by register number,
 * and the e-barimt connections a form designer may pick.
 */
class EBarimtController extends Controller
{
    /** GET /metas/{meta}/records/{id}/ebarimt — the receipt to issue (or why not), and the record's receipts. */
    public function show(Request $request, Meta $meta, string $id): JsonResponse
    {
        Access::requireRecords($request->user(), $meta);
        try {
            $draft = EBarimtReceipts::draft($meta, $id, $request->user());
            $problem = null;
        } catch (RuntimeException $e) {
            [$draft, $problem] = [null, $e->getMessage()];
        }

        return response()->json([
            'draft' => $draft, 'problem' => $problem,
            'receipts' => DB::table('ebarimt_receipts')->where('meta_id', $meta->id)->where('record_id', $id)->orderByDesc('id')->get()->map(fn ($r) => EBarimtReceipts::toApi($r)),
        ]);
    }

    /** POST /metas/{meta}/records/{id}/ebarimt {customer?, consumer_no?, payment_code?} */
    public function issue(Request $request, Meta $meta, string $id): JsonResponse
    {
        Access::requireRecords($request->user(), $meta);
        $data = $request->validate([
            'customer' => ['nullable', 'string', 'max:20'], 'consumer_no' => ['nullable', 'string', 'max:16'],
            'payment_code' => ['nullable', 'in:'.implode(',', EBarimtReceipts::PAYMENT_CODES)],
        ]);
        try {
            return response()->json(EBarimtReceipts::toApi(EBarimtReceipts::issue($meta, $id, $request->user(), $data)), 201);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** GET /metas/{meta}/ebarimt/customer?number= — a company's TIN and name by register number. */
    public function customer(Request $request, Meta $meta): JsonResponse
    {
        Access::requireRecords($request->user(), $meta);
        $number = (string) $request->validate(['number' => ['required', 'string', 'max:20']])['number'];
        try {
            $integration = EBarimtReceipts::integration(EBarimtReceipts::settings($meta)['integration_id'] ?? null);
            $found = $integration->provider()->customer($integration, $number);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $found ? response()->json($found) : response()->json(['message' => __('No company has the number :number.', ['number' => $number])], 404);
    }

    /** POST /ebarimt-receipts/{id}/return */
    public function returnReceipt(Request $request, int $id): JsonResponse
    {
        $row = DB::table('ebarimt_receipts')->find($id) ?? abort(404);
        Access::requireRecords($request->user(), Meta::find($row->meta_id) ?? abort(404));
        try {
            return response()->json(EBarimtReceipts::toApi(EBarimtReceipts::returnReceipt($row, $request->user())));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** GET /integrations/receipts — the e-barimt connections switched on, for a form's settings (builders). */
    public function connections(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());

        return response()->json(Integration::where('provider', 'ebarimt')->where('is_active', true)->orderBy('id')->get(['id', 'name', 'provider']));
    }
}
