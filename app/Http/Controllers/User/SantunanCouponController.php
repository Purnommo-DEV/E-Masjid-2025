<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Services\SantunanCouponService;
use App\Services\SantunanCouponExportService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class SantunanCouponController extends Controller
{
    private function year(Request $request): int
    {
        return (int) $request->validate(['tahun_program' => ['required', 'integer', Rule::in(config('santunan.available_years', []))]])['tahun_program'];
    }

    private function configuration(Request $request): array
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['automatic', 'manual'])],
            'start' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'sources' => ['required', 'array', 'max:1000'],
            'sources.*.name' => ['required', 'string', 'max:255', 'distinct:strict'],
            'sources.*.color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sources.*.is_rt' => ['required', 'boolean'],
            'sources.*.start' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ]);
        $data['sources'] = array_map(fn ($source) => [
            'name' => $source['name'], 'color' => $source['color'], 'is_rt' => (bool) $source['is_rt'], 'start' => (int) $source['start'],
        ], $data['sources']);

        return $data;
    }

    public function index(Request $request, SantunanCouponService $coupons)
    {
        return response()->json($this->withResetAccess($request, $coupons->state($this->year($request))));
    }

    public function preview(Request $request, SantunanCouponService $coupons)
    {
        $result = $coupons->preview($this->year($request), $this->configuration($request));
        unset($result['rows'], $result['fingerprint']);

        return response()->json($result);
    }

    public function save(Request $request, SantunanCouponService $coupons)
    {
        $year = $this->year($request);
        $config = $this->configuration($request);
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'], 'finalize' => ['required', 'boolean'],
            'adjust' => ['required', 'boolean'], 'token' => ['nullable', 'string', 'size:64'],
        ]);

        return response()->json($this->withResetAccess($request, $coupons->save($year, $config, (int) $data['revision'], (bool) $data['finalize'], (bool) $data['adjust'], $data['token'] ?? null)));
    }

    public function reset(Request $request, SantunanCouponService $coupons)
    {
        $year = $this->year($request);
        $data = $request->validate([
            'confirmation' => ['required', 'string', Rule::in(["RESET {$year}"])],
            'reset_token' => ['required', 'string', 'size:64'],
        ]);

        $result = $coupons->reset($year, $data['reset_token']);
        $result['state'] = $this->withResetAccess($request, $result['state']);

        return response()->json($result);
    }

    private function withResetAccess(Request $request, array $state): array
    {
        $state['can_reset'] = (bool) $request->user()?->hasAnyRole(['SuperAdmin', 'Admin Masjid']);

        return $state;
    }

    public function export(Request $request, SantunanCouponExportService $exporter)
    {
        $year = $this->year($request);
        $book = \Illuminate\Support\Facades\DB::transaction(fn () => $exporter->create($year));

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
            $book->disconnectWorksheets();
        }, "Daftar-Nomor-Kupon-Santunan-{$year}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
