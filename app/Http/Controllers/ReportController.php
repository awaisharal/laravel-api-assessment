<?php

namespace App\Http\Controllers;

use App\Services\ReportService;
use Illuminate\Http\Request;
use App\Models\Report;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\BinaryFileResponse;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReportController extends Controller
{
    protected ReportService $reportService;

    public function __construct(ReportService $reportService)
    {
        $this->reportService = $reportService;
    }

    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'columns'   => 'required|array',
            'filters'   => 'array',
            'group_by'  => 'array',
            'sort'      => 'array',
            'format'    => 'in:json,csv'
        ]);

        $reportId = (string) Str::orderedUuid();

        $report = Report::create([
            'id'              => $reportId,
            'request_payload' => $validated,
            'status'          => 'processing',
        ]);

        try {
            // Generate report data
            $data = $this->reportService->generate($validated);

            $summary = [
                'total_records' => count($data),
            ];

            $report->update([
                'result_summary' => $summary,
                'status'         => 'ready',
            ]);

            return response()->json([
                'report_id' => $reportId,
                'data'      => $data,
                'summary'   => $summary,
            ]);
        } catch (Throwable $e) {
            Log::error("Report generation failed: " . $e->getMessage(), [
                'payload' => $validated,
                'trace'   => $e->getTraceAsString(),
            ]);

            $report->update(['status' => 'failed']);

            return response()->json([
                'message' => 'Failed to generate report',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function show(string $id): JsonResponse
    {
        $report = Report::find($id);

        if (!$report) {
            return response()->json([
                'message' => 'Report not found',
            ], 404);
        }

        return response()->json([
            'report_id'       => $report->id,
            'request_payload' => $report->request_payload,
            'result_summary'  => $report->result_summary,
            'status'          => $report->status,
            'output_path'     => $report->output_path,
        ]);
    }

    public function download(string $id): StreamedResponse|BinaryFileResponse|JsonResponse
    {
        $report = Report::findOrFail($id);

        if ($report->status !== 'ready') {
            return response()->json([
                'message' => 'Report is not ready for download yet.',
            ], 400);
        }

        try {
            $format   = $report->request_payload['format'] ?? 'json';
            $filename = "report-{$report->id}." . $format;

            return $format === 'csv'
            ? $this->streamCsv($report, $filename)
            : $this->streamJson($report, $filename);
        } catch (Throwable $e) {
            Log::error("Report download failed: " . $e->getMessage(), [
                'report_id' => $id,
                'trace'     => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Failed to download report',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function getColumns(): JsonResponse
    {
        try {
            $columns = $this->reportService->getAvailableColumns();

            return response()->json([
                'columns' => $columns
            ]);
        } catch (Throwable $e) {
            Log::error("Fetching columns failed: " . $e->getMessage());

            return response()->json([
                'message' => 'Failed to fetch available columns',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    private function streamCsv(Report $report, string $filename): StreamedResponse
    {
        return new StreamedResponse(function () use ($report) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF"); // Add BOM for Excel

            $isHeaderWritten = false;

            $this->reportService->stream(
                $report->request_payload,
                function ($row) use (&$isHeaderWritten, $handle) {
                    if (!$isHeaderWritten) {
                        fputcsv($handle, array_keys((array)$row));
                        $isHeaderWritten = true;
                    }
                    fputcsv($handle, (array)$row);
                }
            );

            fclose($handle);
        }, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ]);
    }

    private function streamJson(Report $report, string $filename): StreamedResponse
    {
        return new StreamedResponse(function () use ($report) {
            echo "[";
            $isFirst = true;

            $this->reportService->stream(
                $report->request_payload,
                function ($row) use (&$isFirst) {
                    if (!$isFirst) {
                        echo ",";
                    }
                    echo json_encode($row, JSON_UNESCAPED_UNICODE);
                    $isFirst = false;
                    flush();
                }
            );

            echo "]";
        }, 200, [
            'Content-Type'        => 'application/json; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ]);
    }
}
