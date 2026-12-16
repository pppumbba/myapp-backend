<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\Meta;
use App\Support\Access;
use App\Support\BankMatcher;
use App\Support\Banks;
use App\Support\BankStatementImport;
use App\Support\Integrations\BankProvider;
use App\Support\Integrations\Integrations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The Bank page (admins only): the accounts the bank integrations read, their statement lines,
 * reading now, and matching incoming money to records (rules, matching by hand, undoing).
 */
class BankController extends Controller
{
    /** GET /bank — the bank integrations, their accounts, and the matching rules. */
    public function index(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $keys = collect(Integrations::providers())->filter(fn ($p) => $p instanceof BankProvider)->keys()->all();

        return response()->json([
            'integrations' => Integration::whereIn('provider', $keys)->orderBy('id')->get()
                ->map(fn (Integration $i) => ['id' => $i->id, 'name' => $i->name, 'provider' => $i->provider, 'is_active' => $i->is_active, 'last_error' => $i->last_error])->values(),
            'accounts' => DB::table('bank_accounts')->orderBy('integration_id')->orderBy('id')->get(),
            'rules' => DB::table('bank_match_rules')->orderBy('id')->get(),
        ]);
    }

    /** GET /bank/transactions?account=&direction=in|out&matched=yes|no&search=&from=&to=&page= */
    public function transactions(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $q = DB::table('bank_transactions as t')->join('bank_accounts as a', 'a.id', '=', 't.bank_account_id')
            ->select('t.id', 't.bank_account_id', 'a.account_number', 't.posted_at', 't.direction', 't.amount', 't.currency', 't.balance', 't.description',
                't.counterparty_name', 't.counterparty_account', 't.matched_rule_id', 't.matched_meta_id', 't.matched_record_id', 't.matched_at', 't.matched_by')
            ->when($request->integer('account'), fn ($q, $id) => $q->where('t.bank_account_id', $id))
            ->when(in_array($request->query('direction'), ['in', 'out'], true), fn ($q) => $q->where('t.direction', $request->query('direction')))
            ->when($request->query('matched') === 'yes', fn ($q) => $q->whereNotNull('t.matched_record_id'))
            ->when($request->query('matched') === 'no', fn ($q) => $q->whereNull('t.matched_record_id'))
            ->when(trim((string) $request->query('search')) !== '', function ($q) use ($request) {
                $s = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], trim((string) $request->query('search'))).'%';
                $q->where(fn ($w) => $w->where('t.description', 'like', $s)->orWhere('t.counterparty_name', 'like', $s)->orWhere('t.counterparty_account', 'like', $s)->orWhere('t.amount', 'like', $s));
            })
            ->when($request->date('from'), fn ($q, $d) => $q->where('t.posted_at', '>=', $d->startOfDay()))
            ->when($request->date('to'), fn ($q, $d) => $q->where('t.posted_at', '<=', $d->endOfDay()))
            ->orderByDesc('t.posted_at')->orderByDesc('t.id');

        return response()->json($q->paginate(50));
    }

    /** POST /bank/read {integration_id?} — reads the statements now, then matches. */
    public function read(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());

        return response()->json(Banks::readAll($request->integer('integration_id') ?: null));
    }

    /** POST /bank/integrations/{integration}/accounts — the bank's account list, afresh. */
    public function refreshAccounts(Request $request, Integration $integration): JsonResponse
    {
        Access::requireAdmin($request->user());
        try {
            $count = Banks::refreshAccounts($integration);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['count' => $count, 'accounts' => DB::table('bank_accounts')->where('integration_id', $integration->id)->orderBy('id')->get()]);
    }

    /**
     * POST /bank/import/preview (file, account_id?, map?) — the file's first rows, the header row,
     * its columns and the lines the map reads: the given map, the account's last one, or a guess.
     */
    public function importPreview(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $data = $request->validate(['file' => self::FILE_RULE, 'account_id' => ['nullable', 'integer'], 'map' => ['nullable', 'json']]);
        $account = isset($data['account_id']) ? $this->fileAccount($data['account_id']) : null;
        try {
            return response()->json(BankStatementImport::preview($request->file('file')->getRealPath(), $this->extension($request), isset($data['map']) ? $this->map($data['map']) : null, $account));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * POST /bank/import (file, map, account_id | bank_name + account_number + currency? + name?) —
     * imports the lines into the account (made first when new), then matches them.
     */
    public function import(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $data = $request->validate([
            'file' => self::FILE_RULE,
            'map' => ['required', 'json'],
            'account_id' => ['nullable', 'integer'],
            'bank_name' => ['required_without:account_id', 'nullable', 'string', 'max:255'],
            'account_number' => ['required_without:account_id', 'nullable', 'string', 'max:64'],
            'currency' => ['nullable', 'string', 'size:3'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        $account = isset($data['account_id']) ? $this->fileAccount($data['account_id']) : null;
        if (! $account) {
            $number = trim($data['account_number']);
            $account = DB::table('bank_accounts')->whereNull('integration_id')->where('account_number', $number)->first();
            if (! $account) {
                $id = DB::table('bank_accounts')->insertGetId([
                    'integration_id' => null, 'bank_name' => trim($data['bank_name']), 'account_number' => $number,
                    'currency' => strtoupper($data['currency'] ?? 'MNT'), 'name' => $data['name'] ?? null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $account = DB::table('bank_accounts')->find($id);
            }
        }
        try {
            $result = BankStatementImport::import($account, $request->file('file')->getRealPath(), $this->extension($request), $this->map($data['map']));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        return response()->json([...$result, 'account' => DB::table('bank_accounts')->find($account->id)]);
    }

    /** DELETE /bank/accounts/{id} — an account read from files, with its lines. Matched records stay paid. */
    public function destroyAccount(Request $request, int $id): Response
    {
        Access::requireAdmin($request->user());
        $account = $this->fileAccount($id);
        DB::transaction(function () use ($account) {
            DB::table('bank_transactions')->where('bank_account_id', $account->id)->delete();
            DB::table('bank_accounts')->where('id', $account->id)->delete();
        });

        return response()->noContent();
    }

    private const FILE_RULE = ['required', 'file', 'max:10240', 'mimes:xlsx,csv,txt'];

    /** An account without a bank connection: only those take statement files. */
    private function fileAccount(int $id): object
    {
        $account = DB::table('bank_accounts')->find($id) ?? abort(404);
        abort_if($account->integration_id !== null, 422, __('This account is read from the bank; statement files are for accounts without a bank connection.'));

        return $account;
    }

    private function extension(Request $request): string
    {
        $extension = strtolower($request->file('file')->getClientOriginalExtension());

        return $extension === 'txt' ? 'csv' : $extension;
    }

    /** @return array<string, mixed> */
    private function map(string $json): array
    {
        $map = json_decode($json, true);
        abort_unless(is_array($map), 422, __('The column choice could not be read.'));
        $clean = ['header_row' => max(0, (int) ($map['header_row'] ?? 0))];
        foreach (BankStatementImport::FIELDS as $field) {
            if (is_string($map[$field] ?? null) && trim($map[$field]) !== '') {
                $clean[$field] = mb_substr($map[$field], 0, 255);
            }
        }

        return $clean;
    }

    /** PUT /bank/accounts/{id} {is_active} — whether it is read. */
    public function updateAccount(Request $request, int $id): JsonResponse
    {
        Access::requireAdmin($request->user());
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        abort_unless(DB::table('bank_accounts')->where('id', $id)->update([...$data, 'updated_at' => now()]) || DB::table('bank_accounts')->where('id', $id)->exists(), 404);

        return response()->json(DB::table('bank_accounts')->find($id));
    }

    /** GET /bank/columns?meta_id= — the columns of the screen's table, for a rule's fields. */
    public function columns(Request $request): JsonResponse
    {
        $meta = Meta::find($request->integer('meta_id')) ?? abort(404);
        // Also a form's payment settings: whoever may design the screen.
        Access::requireDesign($request->user(), $meta);
        try {
            $target = BankMatcher::target((object) ['meta_id' => $meta->id, 'reference_field' => 'id', 'amount_field' => 'id', 'set_field' => 'id']);
        } catch (RuntimeException) {
            $target = null;
        }

        return response()->json($target ? Schema::getColumnListing($target['table']) : []);
    }

    /** POST /bank/rules {name, meta_id, reference_field, amount_field, set_field, set_value, is_active?} */
    public function storeRule(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $id = DB::table('bank_match_rules')->insertGetId([...$this->rule($request), 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(DB::table('bank_match_rules')->find($id), 201);
    }

    /** PUT /bank/rules/{id} */
    public function updateRule(Request $request, int $id): JsonResponse
    {
        Access::requireAdmin($request->user());
        abort_unless(DB::table('bank_match_rules')->where('id', $id)->exists(), 404);
        DB::table('bank_match_rules')->where('id', $id)->update([...$this->rule($request), 'updated_at' => now()]);

        return response()->json(DB::table('bank_match_rules')->find($id));
    }

    /** DELETE /bank/rules/{id} — lines it matched stay matched. */
    public function destroyRule(Request $request, int $id): Response
    {
        Access::requireAdmin($request->user());
        DB::table('bank_match_rules')->where('id', $id)->delete();

        return response()->noContent();
    }

    /**
     * GET /bank/transactions/{id}/candidates?rule_id=&search= — open records of the rule to match
     * the line to by hand: the ones the rule finds first, then by search (reference or amount).
     */
    public function candidates(Request $request, int $id): JsonResponse
    {
        Access::requireAdmin($request->user());
        $line = DB::table('bank_transactions')->find($id) ?? abort(404);
        $rule = DB::table('bank_match_rules')->find($request->integer('rule_id')) ?? abort(422, __('Pick a matching rule.'));
        try {
            $target = BankMatcher::target($rule);
            $suggested = BankMatcher::candidates($rule, $line);
            $search = trim((string) $request->query('search'));
            $rows = BankMatcher::open($rule, $target)
                ->where(function ($q) use ($suggested, $search, $rule, $target, $line) {
                    $q->whereIn($target['key'], $suggested ?: [null]);
                    if ($search !== '') {
                        $q->orWhere($rule->reference_field, 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search).'%');
                    } else {
                        $q->orWhere($rule->amount_field, $line->amount);
                    }
                })
                ->limit(30)->get([$target['key'].' as id', $rule->reference_field.' as reference', $rule->amount_field.' as amount']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($rows->map(fn ($r) => [...(array) $r, 'suggested' => in_array($r->id, $suggested, false)])->values());
    }

    /** POST /bank/transactions/{id}/match {rule_id, record_id} */
    public function match(Request $request, int $id): JsonResponse
    {
        Access::requireAdmin($request->user());
        $data = $request->validate(['rule_id' => ['required', 'integer'], 'record_id' => ['required']]);
        try {
            BankMatcher::apply($id, $data['rule_id'], $data['record_id'], $request->user());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['record_id' => $e->getMessage()]);
        }

        return response()->json(DB::table('bank_transactions')->find($id));
    }

    /** POST /bank/transactions/{id}/unmatch */
    public function unmatch(Request $request, int $id): JsonResponse
    {
        Access::requireAdmin($request->user());
        try {
            BankMatcher::undo($id, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(DB::table('bank_transactions')->find($id));
    }

    /** @return array<string, mixed> */
    private function rule(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'meta_id' => ['required', 'integer'],
            'reference_field' => ['required', 'string', 'max:64'],
            'amount_field' => ['required', 'string', 'max:64'],
            'set_field' => ['required', 'string', 'max:64'],
            'set_value' => ['required', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        abort_unless(Meta::whereKey($data['meta_id'])->exists(), 422, __('That screen does not exist.'));
        try {
            BankMatcher::target((object) $data);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['meta_id' => $e->getMessage()]);
        }

        return $data + ['is_active' => true];
    }
}
