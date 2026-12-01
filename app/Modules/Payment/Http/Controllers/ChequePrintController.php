<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\Http\Requests\ChequePrintRequest;
use Modules\Payment\Http\Requests\ListChequeTemplateRequest;
use Modules\Payment\Http\Resources\ChequePrintLogResource;
use Modules\Payment\Http\Resources\ChequeTemplateResource;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentLine;
use Modules\Payment\Services\ChequePrintService;
use Modules\Payment\Services\ChequeTemplateService;
use Modules\Payment\Services\PaymentAuthorizationService;
use Spatie\LaravelPdf\Facades\Pdf;
use Symfony\Component\HttpFoundation\Response;

final class ChequePrintController
{
    public function __construct(private readonly PaymentAuthorizationService $authorization) {}

    public function templates(ListChequeTemplateRequest $request, ChequeTemplateService $templates): AnonymousResourceCollection
    {
        $this->authorization->assert($request->currentUserId(), $request->tenantId(), PaymentPermission::CHEQUES_PREVIEW);

        return ChequeTemplateResource::collection($templates->paginate(
            $request->tenantId(), $request->organizationUnitId(), true, $request->validated('search'), $request->perPage(),
        ));
    }

    public function preview(
        ChequePrintRequest $request,
        int $payment,
        int $line,
        ChequeTemplateService $templates,
        ChequePrintService $prints,
    ): JsonResponse {
        $this->authorization->assert($request->currentUserId(), $request->tenantId(), PaymentPermission::CHEQUES_PREVIEW);
        [$row, $paymentLine] = $this->paymentLine($request, $payment, $line);
        $template = $templates->resolveActive(
            $request->tenantId(),
            $request->organizationUnitId(),
            $request->filled('cheque_template_id') ? (int) $request->input('cheque_template_id') : null,
        );

        return response()->json(['data' => $prints->preview($row, $paymentLine, $template)], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function export(
        ChequePrintRequest $request,
        int $payment,
        int $line,
        string $format,
        ChequeTemplateService $templates,
        ChequePrintService $prints,
    ): Response {
        $this->authorization->assert($request->currentUserId(), $request->tenantId(), PaymentPermission::CHEQUES_PREVIEW);
        if ($format !== 'html') {
            $this->authorization->assert($request->currentUserId(), $request->tenantId(), PaymentPermission::CHEQUES_PRINT);
        }
        [$row, $paymentLine] = $this->paymentLine($request, $payment, $line);
        $template = $templates->resolveActive(
            $request->tenantId(),
            $request->organizationUnitId(),
            $request->filled('cheque_template_id') ? (int) $request->input('cheque_template_id') : null,
        );

        $previewData = $prints->preview($row, $paymentLine, $template);
        if ($format !== 'html') {
            $prints->assertOutputAllowed($previewData, $request->validated('print_token'), $request->boolean('reprint_acknowledged'));
        }
        $viewName = 'payment.cheque-print';

        if ($format !== 'html') {
            $number = preg_replace('/[^a-zA-Z0-9_-]/', '-', $row->payment_number);
            $document = Pdf::view($viewName, [...$previewData, 'mode' => 'pdf'])
                ->driver('dompdf')
                ->paperSize(
                    (float) $template->page_width_mm,
                    (float) $template->page_height_mm,
                    'mm'
                )
                ->margins(0, 0, 0, 0)
                ->name("cheque-{$number}-line-{$paymentLine->line_number}.pdf");
            $response = ($format === 'pdf' ? $document->download() : $document->inline())->toResponse($request);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        return response()->view(
            $viewName,
            [...$previewData, 'mode' => 'html'],
            200,
            ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store'],
        );
    }

    public function markPrinted(
        ChequePrintRequest $request,
        int $payment,
        int $line,
        ChequeTemplateService $templates,
        ChequePrintService $prints,
    ): JsonResponse {
        $this->authorization->assert($request->currentUserId(), $request->tenantId(), PaymentPermission::CHEQUES_PREVIEW);
        $this->authorization->assert($request->currentUserId(), $request->tenantId(), PaymentPermission::CHEQUES_PRINT);
        [$row, $paymentLine] = $this->paymentLine($request, $payment, $line);
        $template = $templates->resolveActive(
            $request->tenantId(),
            $request->organizationUnitId(),
            $request->filled('cheque_template_id') ? (int) $request->input('cheque_template_id') : null,
        );
        $log = $prints->markPrinted(
            $row,
            $paymentLine,
            $template,
            $request->validated('print_token'),
            $request->currentUserId(),
            $request->filled('notes') ? (string) $request->input('notes') : null,
        );

        return (new ChequePrintLogResource($log))->response()->setStatusCode(201);
    }

    public function logs(
        ChequePrintRequest $request,
        int $payment,
        int $line,
    ): JsonResponse {
        $this->authorization->assert($request->currentUserId(), $request->tenantId(), PaymentPermission::CHEQUES_PREVIEW);
        [$row, $paymentLine] = $this->paymentLine($request, $payment, $line);

        $logs = $row->chequePrintLogs()
            ->where('payment_line_id', $paymentLine->getKey())
            ->with(['chequeTemplate', 'payment', 'printedBy'])
            ->orderByDesc('printed_at')
            ->orderByDesc('id')
            ->paginate(20);

        return ChequePrintLogResource::collection($logs)->response()->header('Cache-Control', 'private, no-store');
    }

    /** @return array{0: Payment, 1: PaymentLine} */
    private function paymentLine(ChequePrintRequest $request, int $payment, int $line): array
    {
        $query = Payment::query()
            ->where('tenant_id', $request->tenantId());

        $request->organizationUnitId() === null
            ? $query->whereNull('organization_unit_id')
            : $query->where('organization_unit_id', $request->organizationUnitId());

        $row = $query->findOrFail($payment);
        $paymentLine = $row->lines()->where('organization_unit_id', $request->organizationUnitId())->findOrFail($line);

        return [$row, $paymentLine];
    }
}
