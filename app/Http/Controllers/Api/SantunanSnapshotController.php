<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SantunanSnapshotService;
use App\Services\SantunanSourceIdentityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SantunanSnapshotController extends Controller
{
    private function read(\Closure $callback)
    {
        try { return $this->readSnapshot($callback); }
        catch (\Illuminate\Database\QueryException $error) {
            // Do not leak SQL, participant values, connection details or debug traces in API errors.
            return response()->json(['code' => 'SNAPSHOT_UNAVAILABLE', 'message' => 'Snapshot tidak dapat dibaca.'], 503);
        }
    }

    private function readSnapshot(\Closure $callback)
    {
        if (! app(SantunanSourceIdentityService::class)->available()) {
            return response()->json(['code' => 'SOURCE_IDENTITY_MIGRATION_REQUIRED', 'message' => 'Migration identitas Source belum tersedia.'], 503);
        }
        $connection = DB::connection();
        // The API route owns its transaction. No writer or lazy backfill runs here.
        if ($connection->transactionLevel() !== 0 || $connection->getDriverName() !== 'mysql') {
            abort(503, 'Snapshot memerlukan transaksi baca MySQL tersendiri.');
        }
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $connection->statement('SET TRANSACTION READ ONLY');

        return $connection->transaction(fn () => response()->json($callback()));
    }

    private function year(Request $request): int
    {
        return (int) $request->validate(['tahun_program' => ['required', 'integer', 'between:1901,2155']])['tahun_program'];
    }

    public function snapshot(Request $request, SantunanSnapshotService $snapshots)
    {
        $year = $this->year($request);
        return $this->read(function () use ($year, $snapshots) {
            abort_unless(in_array($year, $snapshots->years(), true), 422, 'Periode tidak tersedia.');
            return $snapshots->snapshot($year);
        });
    }

    public function sources(Request $request, SantunanSnapshotService $snapshots)
    {
        $year = $this->year($request);
        return $this->read(function () use ($year, $snapshots): array {
            abort_unless(in_array($year, $snapshots->years(), true), 422, 'Periode tidak tersedia.');
            $data = $snapshots->snapshot($year);
            return ['schema_version' => 1, 'period' => $data['period'], 'snapshot_revision' => $data['snapshot_revision'],
                'complete' => $data['complete'], 'sources' => array_map(function ($source) { unset($source['participants']); return $source; }, $data['sources']),
                'summary' => $data['summary']];
        });
    }

    public function periods(SantunanSnapshotService $snapshots)
    {
        return $this->read(function () use ($snapshots): array {
            $years = $snapshots->years();
            return ['schema_version' => 1, 'periods' => array_map(function ($year) use ($snapshots) {
                $data = $snapshots->snapshot($year);
                return $data['period'] + ['total_registered' => $data['summary']['total_registered'], 'active_numbered' => $data['summary']['total_active_numbered']];
            }, $years)];
        });
    }
}
