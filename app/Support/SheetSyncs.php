<?php

namespace App\Support;

use App\Http\Controllers\Api\V1\MetaDataController;
use App\Models\SheetSync;
use App\Models\User;
use App\Support\Integrations\GoogleSheets;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Sends a grid to its Google Sheet: the rows Excel export would give, read as the person who set
 * the sync up (their access and session values count, so a sync never shows more than they see).
 */
class SheetSyncs
{
    /** Runs one sync; returns the rows written, or throws with what went wrong (also kept on it). */
    public static function run(SheetSync $sync): int
    {
        try {
            $rows = self::write($sync);
        } catch (Throwable $e) {
            $message = $e instanceof HttpExceptionInterface && $e->getMessage() === '' ? __('Not allowed.') : $e->getMessage();
            $sync->forceFill(['last_error' => mb_substr($message, 0, 1000)])->saveQuietly();
            throw new RuntimeException($message, 0, $e);
        }
        $sync->forceFill(['last_synced_at' => now(), 'last_rows' => $rows, 'last_error' => null])->saveQuietly();

        return $rows;
    }

    /**
     * Runs every sync whose schedule is due; one failing doesn't stop the rest.
     *
     * @return array{synced: int, failed: int}
     */
    public static function runDue(): array
    {
        $counts = ['synced' => 0, 'failed' => 0];
        foreach (SheetSync::whereNotNull('schedule')->orderBy('id')->get() as $sync) {
            if (! $sync->isDue()) {
                continue;
            }
            try {
                self::run($sync);
                $counts['synced']++;
            } catch (Throwable) {
                $counts['failed']++;
            }
        }

        return $counts;
    }

    private static function write(SheetSync $sync): int
    {
        $integration = $sync->integration;
        $provider = $integration?->provider();
        throw_unless($integration && $provider instanceof GoogleSheets, RuntimeException::class, __('Its Google Sheets integration was removed.'));
        throw_unless($integration->is_active, RuntimeException::class, __(':name is switched off.', ['name' => $integration->name]));
        $meta = $sync->meta;
        throw_unless($meta, RuntimeException::class, __('Its grid was deleted.'));
        $user = $sync->created_by ? User::find($sync->created_by) : null;
        throw_unless($user, RuntimeException::class, __('Whoever set it up is no longer here; set it up again.'));

        Access::requireRecords($user, $meta);
        $request = Request::create('/', 'GET');
        $request->setUserResolver(fn () => $user);
        ['headers' => $headers, 'types' => $types, 'rows' => $rows] = app(MetaDataController::class)->exportTable($request, $meta);

        $typed = $rows->map(fn (array $row) => array_map(fn ($value, $type) => self::cell($value, $type), $row, $types));
        $integration->track(fn () => $provider->write($integration, $sync->spreadsheet_id, $sync->sheet_name, $headers, $typed, $sync->mode === 'append'));

        return $rows->count();
    }

    /** A value as the sheet should hold it: numbers as numbers, yes/no as TRUE/FALSE, the rest as text. */
    private static function cell(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'integer' => is_numeric($value) ? (int) $value : $value,
            'decimal', 'money' => is_numeric($value) ? (float) $value : $value,
            'boolean' => (bool) $value,
            default => (string) $value,
        };
    }
}
