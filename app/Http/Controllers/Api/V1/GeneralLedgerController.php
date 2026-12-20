<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Meta;
use App\Models\MetaParam;
use App\Support\Access;
use App\Support\GeneralLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A form's gl field (GeneralLedger): which forms show its lines, and the lines its get meta gives. */
class GeneralLedgerController extends Controller
{
    /** GET /metas/{meta}/gl/{param} — {journal_form_id, line_form_id, get_meta_id}. */
    public function show(Request $request, Meta $meta, MetaParam $param): JsonResponse
    {
        $this->field($request, $meta, $param);

        return response()->json(GeneralLedger::forms() + ['get_meta_id' => $param->ref_meta_id]);
    }

    /** GET /gl/forms — {journal_form_id, line_form_id}: the journal page opens the journal form. */
    public function forms(Request $request): JsonResponse
    {
        $forms = GeneralLedger::forms();
        Access::require($request->user(), $forms['journal_form_id'], 'view');

        return response()->json($forms);
    }

    /** POST /metas/{meta}/gl/{param}/lines {values} — the journal lines for the form's current values. Nothing is saved. */
    public function lines(Request $request, Meta $meta, MetaParam $param): JsonResponse
    {
        $this->field($request, $meta, $param);
        $request->validate(['values' => ['present', 'array']]);

        return response()->json(['lines' => GeneralLedger::generate($param, $request->input('values', []), $request->user())]);
    }

    /** The param is this form's gl field, and the user may fill the form. */
    private function field(Request $request, Meta $meta, MetaParam $param): void
    {
        abort_unless($param->main_meta_id === $meta->id && $param->data_type === 'gl', 404);
        abort_unless(Access::can($request->user(), $meta, 'create') || Access::can($request->user(), $meta, 'edit'), 403, __('You may not fill this form.'));
    }
}
