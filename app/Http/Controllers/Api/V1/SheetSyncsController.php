<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\Meta;
use App\Models\SheetSync;
use App\Support\Access;
use App\Support\Integrations\GoogleSheets;
use App\Support\SheetSyncs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A grid's Google Sheets syncs (App\Support\SheetSyncs). Whoever may change the grid and read its
 * records sets them up; a sync reads the grid as they do. The page also gets the switched-on
 * Google Sheets integrations, with the email to share sheets with.
 */
class SheetSyncsController extends Controller
{
    /** GET /metas/{meta}/sheet-syncs */
    public function index(Request $request, Meta $meta): JsonResponse
    {
        $this->allow($request, $meta);

        return response()->json([
            'integrations' => Integration::where('provider', 'google_sheets')->where('is_active', true)->orderBy('id')->get()
                ->map(fn (Integration $i) => ['id' => $i->id, 'name' => $i->name, 'email' => $i->setting('client_email')])->values(),
            'syncs' => SheetSync::where('meta_id', $meta->id)->orderBy('id')->get()->map->toApi()->values(),
        ]);
    }

    /** POST /metas/{meta}/sheet-syncs {integration_id, spreadsheet, sheet_name, mode, schedule} */
    public function store(Request $request, Meta $meta): JsonResponse
    {
        $this->allow($request, $meta);
        $sync = SheetSync::create([...$this->validated($request), 'meta_id' => $meta->id, 'created_by' => $request->user()->id]);

        return response()->json($sync->toApi(), 201);
    }

    /** PUT /metas/{meta}/sheet-syncs/{sync} — whoever changes it becomes whom it reads as. */
    public function update(Request $request, Meta $meta, SheetSync $sync): JsonResponse
    {
        $this->allow($request, $meta, $sync);
        $sync->update([...$this->validated($request), 'created_by' => $request->user()->id]);

        return response()->json($sync->toApi());
    }

    /** DELETE /metas/{meta}/sheet-syncs/{sync} */
    public function destroy(Request $request, Meta $meta, SheetSync $sync): Response
    {
        $this->allow($request, $meta, $sync);
        $sync->delete();

        return response()->noContent();
    }

    /** POST /metas/{meta}/sheet-syncs/{sync}/run — sends it now; a failure is Google's or the grid's own message. */
    public function run(Request $request, Meta $meta, SheetSync $sync): JsonResponse
    {
        $this->allow($request, $meta, $sync);
        try {
            $rows = SheetSyncs::run($sync);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'sync' => $sync->fresh()->toApi()], 422);
        }

        return response()->json(['message' => trans_choice('{0} Sent: no rows.|{1} Sent 1 row.|[2,*] Sent :count rows.', $rows), 'sync' => $sync->fresh()->toApi()]);
    }

    private function allow(Request $request, Meta $meta, ?SheetSync $sync = null): void
    {
        Access::requireDesign($request->user(), $meta);
        Access::requireRecords($request->user(), $meta);
        abort_unless(in_array($meta->type?->code, ['datagrid', 'statement'], true), 422, __('Only grids can be sent to Google Sheets.'));
        abort_if($sync && $sync->meta_id !== $meta->id, 404);
    }

    /** @return array{integration_id: int, spreadsheet_id: string, sheet_name: string, mode: string, schedule: ?string} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'integration_id' => ['required', 'integer', Rule::exists('integrations', 'id')->where('provider', 'google_sheets')],
            'spreadsheet' => ['required', 'string', 'max:500'],
            'sheet_name' => ['required', 'string', 'max:100', 'not_regex:/[\[\]\*\?\/\\\\:]/'],
            'mode' => ['required', Rule::in(SheetSync::MODES)],
            'schedule' => ['nullable', Rule::in(SheetSync::SCHEDULES)],
        ], ['sheet_name.not_regex' => __('A tab name can’t have [ ] * ? / : or a backslash.')]);
        $spreadsheetId = GoogleSheets::spreadsheetId($data['spreadsheet']);
        if (! $spreadsheetId) {
            throw ValidationException::withMessages(['spreadsheet' => __('Paste the link of a Google spreadsheet.')]);
        }

        return [
            'integration_id' => (int) $data['integration_id'], 'spreadsheet_id' => $spreadsheetId, 'sheet_name' => trim($data['sheet_name']),
            'mode' => $data['mode'], 'schedule' => $data['schedule'] ?? null,
        ];
    }
}
