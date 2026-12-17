<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService as Api;
use App\Services\Reports\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Reports for every signed-in role; what you can run and see is decided in ReportService.
 *
 *   GET /v1/reports                   → reports you can run
 *   GET /v1/reports/{type}            → the report (?from=&to=&interval=day|week|month&league_id=)
 *   GET /v1/reports/{type}/export     → the same report as a PDF or CSV download (?format=pdf|csv, default csv)
 */
class ReportController extends Controller
{
    public function __construct(private ReportService $reports) {}

    public function index(Request $request): JsonResponse
    {
        return Api::success($this->reports->catalogue($request->user()), 'Reports fetched successfully');
    }

    public function show(Request $request, string $type): JsonResponse
    {
        return Api::success($this->reports->generate($request->user(), $type, $this->params($request)), 'Report generated successfully');
    }

    public function export(Request $request, string $type): Response
    {
        $format = $request->validate(['format' => ['nullable', 'in:pdf,csv']])['format'] ?? 'csv';
        $report = $this->reports->generate($request->user(), $type, $this->params($request));
        $base   = sprintf('%s-report-%s_to_%s', $type, $report['period']['from'], $report['period']['to']);

        if ($format === 'pdf') {
            return response($this->reports->pdf($report), 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $base . '.pdf"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response($this->reports->csv($report), 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $base . '.csv"',
        ]);
    }

    /** @return array{from:?string,to:?string,interval:?string,league_id:?string} */
    private function params(Request $request): array
    {
        $data = $request->validate([
            'from'      => ['nullable', 'date_format:Y-m-d'],
            'to'        => ['nullable', 'date_format:Y-m-d'],
            'interval'  => ['nullable', 'in:day,week,month'],
            'league_id' => ['nullable', 'string', 'max:64'],
        ]);

        return [
            'from'      => $data['from'] ?? null,
            'to'        => $data['to'] ?? null,
            'interval'  => $data['interval'] ?? null,
            'league_id' => $data['league_id'] ?? null,
        ];
    }
}
