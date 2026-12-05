<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Modules\VehicleRental\Http\Requests\RunningChartReportRequest;
use Modules\VehicleRental\Services\RunningChartReportService;
use Spatie\LaravelPdf\Facades\Pdf;

final class RunningChartReportController
{
    public function __construct(
        private readonly RunningChartReportService $reports,
    ) {}

    public function show(RunningChartReportRequest $request): JsonResponse
    {
        $data = $this->reports->generate(
            $request->context(),
            $request->validated(),
        );

        return response()->json($data);
    }

    public function export(RunningChartReportRequest $request, string $format): Response
    {
        $data = $this->reports->generate(
            $request->context(),
            $request->validated(),
        );

        if ($format === 'pdf') {
            $reference = Str::slug($data['header']['agreement_number']) ?: 'sheet';
            $filename = "running-chart-{$reference}-{$data['header']['start_date']}-to-{$data['header']['end_date']}.pdf";

            return Pdf::view('reports.vehicle-rental.running-chart-sheet', array_merge($data, ['mode' => 'pdf']))
                ->format('A4')
                ->orientation('landscape')
                ->margins(8, 10, 8, 10)
                ->name($filename)
                ->download()
                ->toResponse($request);
        }

        if ($format === 'print') {
            return response()->view(
                'reports.vehicle-rental.running-chart-sheet',
                array_merge($data, ['mode' => 'print']),
                200,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            );
        }

        if ($format === 'html') {
            return response()->view(
                'reports.vehicle-rental.running-chart-sheet',
                array_merge($data, ['mode' => 'preview']),
                200,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            );
        }

        abort(404, 'Unsupported format.');
    }
}
