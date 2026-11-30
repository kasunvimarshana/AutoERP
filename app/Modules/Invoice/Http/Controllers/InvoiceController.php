<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Invoice\Http\Controllers;

use DateTimeImmutable;
use Dompdf\Dompdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\Invoice\Data\InvoicePrintContext;
use Modules\Invoice\Enums\InvoiceCopyType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Http\Requests\InvoiceActionRequest;
use Modules\Invoice\Http\Requests\ListInvoiceRequest;
use Modules\Invoice\Http\Requests\StoreInvoiceRequest;
use Modules\Invoice\Http\Resources\InvoiceAdjustmentResource;
use Modules\Invoice\Http\Resources\InvoiceLayoutResource;
use Modules\Invoice\Http\Resources\InvoiceResource;
use Modules\Invoice\Http\Resources\InvoiceSourceLineResource;
use Modules\Invoice\Http\Resources\InvoiceSourceResource;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceLayout;
use Modules\Invoice\Services\InvoiceBalanceService;
use Modules\Invoice\Services\InvoicePrintIssuanceService;
use Modules\Invoice\Services\InvoicePrintService;
use Modules\Invoice\Services\InvoiceReversalService;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Invoice\Services\InvoiceWhatsAppShareService;
use Modules\Invoice\Services\ManualInvoiceService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class InvoiceController
{
    public function __construct(
        private readonly InvoicePrintService $prints,
        private readonly InvoicePrintIssuanceService $printIssuance,
    ) {}

    public function index(
        ListInvoiceRequest $request,
        InvoiceStatusService $statuses,
    ): AnonymousResourceCollection {
        $query = $this->scope(Invoice::query(), $request);
        if ($request->filled('search')) {
            $query->where('invoice_number', 'like', '%'.trim((string) $request->input('search')).'%');
        }
        foreach (['invoice_type', 'direction', 'status', 'party_type', 'party_id', 'currency_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }
        if ($request->filled('balance_status')) {
            $query->whereHas('balance', fn (Builder $scope): Builder => $scope->where('status', $request->input('balance_status')));
        }
        if ($request->boolean('settlement_eligible')) {
            $query
                ->where('invoice_type', '!=', InvoiceType::Credit)
                ->whereIn('status', $statuses->settlementStatuses())
                ->whereHas(
                    'balance',
                    fn (Builder $scope): Builder => $scope->where('remaining_amount', '>', 0),
                );
        }
        if ($request->filled('date_from')) {
            $query->whereDate('invoice_date', '>=', $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('invoice_date', '<=', $request->input('date_to'));
        }

        return InvoiceResource::collection($query->latest('invoice_date')->orderByDesc('id')->paginate($request->perPage()));
    }

    public function show(ListInvoiceRequest $request, int $invoice): InvoiceResource
    {
        $model = $this->scope(Invoice::query(), $request)
            ->with(['lines', 'sources', 'postingPlan'])
            ->findOrFail($invoice);
        $model->loadMissing(['layout', 'balance']);

        return new InvoiceResource($model);
    }

    public function preview(StoreInvoiceRequest $request, ManualInvoiceService $service): JsonResponse
    {
        return response()->json(['data' => get_object_vars($service->preview($request->toData()))]);
    }

    public function store(StoreInvoiceRequest $request, ManualInvoiceService $service): InvoiceResource
    {
        return new InvoiceResource(
            $service->create($request->toData(), $request->idempotencyKey()),
        );
    }

    public function approve(InvoiceActionRequest $request, int $invoice, InvoiceStatusService $service): InvoiceResource
    {
        return new InvoiceResource($service->transitionIfVersion(
            $this->find($request, $invoice),
            InvoiceStatus::Approved,
            $request->expectedVersion(),
            $request->currentUserId(),
        ));
    }

    public function post(InvoiceActionRequest $request, int $invoice, InvoiceStatusService $service): InvoiceResource
    {
        return new InvoiceResource($service->transitionIfVersion(
            $this->find($request, $invoice),
            InvoiceStatus::Posted,
            $request->expectedVersion(),
            $request->currentUserId(),
        ));
    }

    public function reverse(
        InvoiceActionRequest $request,
        int $invoice,
        InvoiceReversalService $service,
    ): InvoiceResource {
        return new InvoiceResource($service->reverse(
            $this->find($request, $invoice),
            $request->expectedVersion(),
            $request->reversalDate(),
            $request->reason() ?? '',
            $request->currentUserId(),
        ));
    }

    public function cancel(
        InvoiceActionRequest $request,
        int $invoice,
        InvoiceStatusService $statuses,
        InvoiceBalanceService $balances,
    ): InvoiceResource {
        $model = DB::transaction(function () use (
            $request,
            $invoice,
            $statuses,
            $balances,
        ): Invoice {
            $model = $statuses->transitionIfVersion(
                $this->find($request, $invoice),
                InvoiceStatus::Cancelled,
                $request->expectedVersion(),
                $request->currentUserId(),
                $request->reason(),
            );
            $balances->cancel($model);

            return $model;
        });

        return new InvoiceResource($model->refresh()->load('balance'));
    }

    public function balance(InvoiceActionRequest $request, int $invoice, InvoiceBalanceService $service): JsonResponse
    {
        $balance = $this->find($request, $invoice)->balance()->firstOrFail();

        return response()->json(['data' => get_object_vars($service->result($balance))]);
    }

    public function sources(InvoiceActionRequest $request, int $invoice): JsonResponse
    {
        $model = $this->find($request, $invoice);

        return response()->json([
            'data' => [
                'sources' => InvoiceSourceResource::collection($model->sources()->get())
                    ->resolve($request),
                'source_lines' => InvoiceSourceLineResource::collection(
                    $model->sourceLines()->get(),
                )->resolve($request),
            ],
        ]);
    }

    public function adjustments(InvoiceActionRequest $request, int $invoice): JsonResponse
    {
        $adjustments = $this->find($request, $invoice)
            ->adjustments()
            ->with('allocations')
            ->get();

        return response()->json([
            'data' => InvoiceAdjustmentResource::collection($adjustments)->resolve($request),
        ]);
    }

    private function find(InvoiceActionRequest $request, int $invoice): Invoice
    {
        return $this->scope(Invoice::query(), $request)->findOrFail($invoice);
    }

    private function scope(Builder $query, ListInvoiceRequest|InvoiceActionRequest $request): Builder
    {
        $query->where('tenant_id', $request->tenantId());

        return $request->organizationUnitId() === null
            ? $query->whereNull('organization_unit_id')
            : $query->where('organization_unit_id', $request->organizationUnitId());
    }

    public function printView(Request $request, int $invoice): View|Response
    {
        $model = $this->prints->findScoped(
            $invoice,
            $this->currentTenantId($request),
            $this->currentOrganizationUnitId($request),
        );

        if ($model === null) {
            return $this->notFound($invoice);
        }

        $context = $this->printIssuance->issue($model);
        $layoutParam = $request->query('layout');
        $printerParam = $request->query('printer')
            ?? $request->header('X-Printer-Identifier')
            ?? $request->header('X-Printer-Name');
        $printer = is_string($printerParam) && trim($printerParam) !== '' ? trim($printerParam) : null;
        $requestedLayout = is_string($layoutParam) && trim($layoutParam) !== ''
            ? $this->prints->resolveLayout($model, trim($layoutParam))
            : ($printer !== null ? $this->prints->resolveLayout($model, printer: $printer) : null);

        return view('invoice.print', $this->prints->viewData(
            $model,
            $this->signedPdfUrl($model, $context, $layoutParam, $printer),
            printContext: $context,
            requestedLayout: $requestedLayout,
            printer: $printer,
        ));
    }

    public function pdf(Request $request, int $invoice): Response
    {
        $model = $this->prints->findScoped(
            $invoice,
            $this->currentTenantId($request),
            $this->currentOrganizationUnitId($request),
        );

        if ($model === null) {
            return $this->notFound($invoice);
        }

        $layoutParam = $request->query('layout');
        $printerParam = $request->query('printer')
            ?? $request->header('X-Printer-Identifier')
            ?? $request->header('X-Printer-Name');
        $printer = is_string($printerParam) && trim($printerParam) !== '' ? trim($printerParam) : null;
        $requestedLayout = is_string($layoutParam) && trim($layoutParam) !== ''
            ? $this->prints->resolveLayout($model, trim($layoutParam))
            : ($printer !== null ? $this->prints->resolveLayout($model, printer: $printer) : null);

        return $this->pdfResponse($model, $this->printIssuance->issue($model), $requestedLayout);
    }

    public function signedPrintLink(Request $request, int $invoice): JsonResponse
    {
        $tenantId = $this->currentTenantId($request);
        $organizationUnitId = $this->currentOrganizationUnitId($request);
        $model = $this->prints->findScoped($invoice, $tenantId, $organizationUnitId);

        if ($model === null) {
            abort(404);
        }

        $context = $this->printIssuance->issue($model);
        $routeParameters = $this->publicRouteParameters($model, $context);
        $layoutParam = $request->input('layout') ?? $request->query('layout');
        if (is_string($layoutParam) && trim($layoutParam) !== '') {
            $routeParameters['layout'] = trim($layoutParam);
        }
        $printerParam = $request->input('printer')
            ?? $request->query('printer')
            ?? $request->header('X-Printer-Identifier')
            ?? $request->header('X-Printer-Name');
        if (is_string($printerParam) && trim($printerParam) !== '') {
            $routeParameters['printer'] = trim($printerParam);
        }

        $printUrl = URL::temporarySignedRoute(
            'invoices.public.print',
            now()->addMinutes(InvoicePrintService::SIGNED_URL_TTL_MINUTES),
            $routeParameters,
        );
        $pdfUrl = URL::temporarySignedRoute(
            'invoices.public.pdf',
            now()->addMinutes(InvoicePrintService::SIGNED_URL_TTL_MINUTES),
            $routeParameters,
        );

        return response()->json(['data' => ['print_url' => $printUrl, 'pdf_url' => $pdfUrl]]);
    }

    public function whatsappShare(
        Request $request,
        int $invoice,
        InvoiceWhatsAppShareService $shares,
    ): JsonResponse {
        $model = $this->prints->findScoped(
            $invoice,
            $this->currentTenantId($request),
            $this->currentOrganizationUnitId($request),
        );
        if ($model === null) {
            abort(404);
        }

        try {
            return response()->json(['data' => $shares->create($model)]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'whatsapp' => [$exception->getMessage()],
            ]);
        }
    }

    public function publicPrint(Request $request, int $invoice, int $tenant, TenantExecutionContextInterface $executionContext): View|Response
    {
        $organizationUnitId = $this->signedOrganizationUnitId($request);
        $model = $executionContext->runForTenant(
            $tenant,
            fn (): ?Invoice => $this->prints->findScoped($invoice, $tenant, $organizationUnitId),
        );
        if ($model === null) {
            return $this->notFound($invoice);
        }

        $context = $this->signedPrintContext($request);
        $layoutParam = $request->query('layout');
        $printerParam = $request->query('printer')
            ?? $request->header('X-Printer-Identifier')
            ?? $request->header('X-Printer-Name');
        $printer = is_string($printerParam) && trim($printerParam) !== '' ? trim($printerParam) : null;
        $requestedLayout = is_string($layoutParam) && trim($layoutParam) !== ''
            ? $this->prints->resolveLayout($model, trim($layoutParam))
            : ($printer !== null ? $this->prints->resolveLayout($model, printer: $printer) : null);

        return view('invoice.print', $this->prints->viewData(
            $model,
            $this->signedPdfUrl($model, $context, $layoutParam, $printer),
            printContext: $context,
            requestedLayout: $requestedLayout,
            printer: $printer,
        ));
    }

    public function publicPdf(Request $request, int $invoice, int $tenant, TenantExecutionContextInterface $executionContext): Response
    {
        $organizationUnitId = $this->signedOrganizationUnitId($request);
        $model = $executionContext->runForTenant(
            $tenant,
            fn (): ?Invoice => $this->prints->findScoped($invoice, $tenant, $organizationUnitId),
        );
        if ($model === null) {
            return $this->notFound($invoice);
        }

        $layoutParam = $request->query('layout');
        $printerParam = $request->query('printer')
            ?? $request->header('X-Printer-Identifier')
            ?? $request->header('X-Printer-Name');
        $printer = is_string($printerParam) && trim($printerParam) !== '' ? trim($printerParam) : null;
        $requestedLayout = is_string($layoutParam) && trim($layoutParam) !== ''
            ? $this->prints->resolveLayout($model, trim($layoutParam))
            : ($printer !== null ? $this->prints->resolveLayout($model, printer: $printer) : null);

        return $this->pdfResponse($model, $this->signedPrintContext($request), $requestedLayout);
    }

    public function publicSharedPdf(
        Request $request,
        int $invoice,
        int $tenant,
        TenantExecutionContextInterface $executionContext,
        InvoiceWhatsAppShareService $shares,
    ): Response {
        $organizationUnitId = $this->signedOrganizationUnitId($request);
        $model = $executionContext->runForTenant(
            $tenant,
            fn (): ?Invoice => $this->prints->findScoped($invoice, $tenant, $organizationUnitId),
        );
        if ($model === null || ! $shares->isShareable($model)) {
            return $this->notFound($invoice);
        }

        return $this->pdfResponse($model);
    }

    private function pdfResponse(
        Invoice $invoice,
        ?InvoicePrintContext $context = null,
        ?InvoiceLayout $requestedLayout = null,
    ): Response {
        $layoutModel = $requestedLayout ?? $this->prints->resolveLayout($invoice);
        $html = view('invoice.print', $this->prints->viewData(
            $invoice,
            mode: 'pdf',
            printContext: $context,
            requestedLayout: $layoutModel,
        ))->render();
        $dompdf = new Dompdf;
        $dompdf->loadHtml($html);
        $dompdf->setPaper($layoutModel->pdfPaper(), $layoutModel->orientation);
        $dompdf->render();

        return response($dompdf->output(), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="'.$this->prints->filename($invoice).'"');
    }

    private function signedPdfUrl(
        Invoice $invoice,
        ?InvoicePrintContext $context,
        ?string $layoutCode = null,
        ?string $printer = null,
    ): string {
        $parameters = $this->publicRouteParameters($invoice, $context);
        if (is_string($layoutCode) && trim($layoutCode) !== '') {
            $parameters['layout'] = trim($layoutCode);
        }
        if (is_string($printer) && trim($printer) !== '') {
            $parameters['printer'] = trim($printer);
        }

        return URL::temporarySignedRoute(
            'invoices.public.pdf',
            now()->addMinutes(InvoicePrintService::SIGNED_URL_TTL_MINUTES),
            $parameters,
        );
    }

    /** @return array<string, int|string> */
    private function publicRouteParameters(
        Invoice $invoice,
        ?InvoicePrintContext $context = null,
    ): array {
        $parameters = [
            'invoice' => (int) $invoice->getKey(),
            'tenant' => (int) $invoice->tenant_id,
            ...$this->printContextParameters($context),
        ];

        if ($invoice->organization_unit_id !== null) {
            $parameters['organization_unit'] = (int) $invoice->organization_unit_id;
        }

        return $parameters;
    }

    /** @return array<string, string> */
    private function printContextParameters(?InvoicePrintContext $context): array
    {
        if ($context === null) {
            return [];
        }

        $parameters = [
            'printed_at' => $context->printedAt->format(DATE_ATOM),
            'printed_by' => $context->printedBy,
        ];

        if ($context->copyType !== null) {
            $parameters['copy_type'] = $context->copyType->value;
        }

        return $parameters;
    }

    public function assignLayout(Request $request, int $invoice): JsonResponse
    {
        $tenantId = $this->currentTenantId($request);
        $organizationUnitId = $this->currentOrganizationUnitId($request);

        return DB::transaction(function () use ($request, $invoice, $tenantId, $organizationUnitId): JsonResponse {
            $query = Invoice::query()
                ->where('tenant_id', $tenantId)
                ->where('id', $invoice);

            if ($organizationUnitId === null) {
                $query->whereNull('organization_unit_id');
            } else {
                $query->where('organization_unit_id', $organizationUnitId);
            }

            $model = $query->lockForUpdate()->first();
            if ($model === null) {
                abort(404, 'Invoice not found.');
            }

            $type = $model->invoice_type instanceof InvoiceType
                ? $model->invoice_type
                : InvoiceType::from((string) $model->invoice_type);

            if ($type->belongsToRetiredSourceModule()) {
                throw ValidationException::withMessages([
                    'invoice' => [sprintf('Historical %s invoices are read-only except for settlement updates.', $type->retiredSourceLabel())],
                ]);
            }

            $status = $model->status instanceof InvoiceStatus
                ? $model->status
                : InvoiceStatus::from((string) $model->status);

            if (in_array($status, [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed], true)) {
                throw ValidationException::withMessages([
                    'invoice' => [sprintf('Cannot change layout for an invoice in %s status.', $status->value)],
                ]);
            }

            if ($request->filled('expected_version')) {
                $expectedVersion = (int) $request->input('expected_version');
                if ($expectedVersion !== (int) $model->row_version) {
                    throw new ConflictHttpException(sprintf(
                        'Invoice has been modified by another transaction. Expected version %d, actual version %d.',
                        $expectedVersion,
                        (int) $model->row_version,
                    ));
                }
            }

            $layoutId = $request->input('invoice_layout_id');
            $layoutCode = $request->input('layout_code');

            if ($layoutId === null && $layoutCode === null) {
                $model->invoice_layout_id = null;
                $model->save();

                return response()->json([
                    'data' => [
                        'success' => true,
                        'invoice_id' => (int) $model->id,
                        'invoice_layout_id' => null,
                        'row_version' => (int) $model->row_version,
                        'layout' => null,
                    ],
                ]);
            }

            $layout = null;
            if ($layoutId !== null && is_numeric($layoutId)) {
                $layout = InvoiceLayout::query()
                    ->where('tenant_id', $tenantId)
                    ->where('id', (int) $layoutId)
                    ->active()
                    ->first();
            } elseif (is_string($layoutCode) && trim($layoutCode) !== '') {
                $layout = InvoiceLayout::query()
                    ->where('tenant_id', $tenantId)
                    ->where('code', trim($layoutCode))
                    ->active()
                    ->first();
            }

            if ($layout === null) {
                throw ValidationException::withMessages([
                    'layout' => ['The specified invoice layout was not found or is inactive.'],
                ]);
            }

            $model->invoice_layout_id = (int) $layout->id;
            $model->save();

            return response()->json([
                'data' => [
                    'success' => true,
                    'invoice_id' => (int) $model->id,
                    'invoice_layout_id' => (int) $layout->id,
                    'row_version' => (int) $model->row_version,
                    'layout' => new InvoiceLayoutResource($layout),
                ],
            ]);
        }, 3);
    }

    private function signedPrintContext(Request $request): ?InvoicePrintContext
    {
        if (! $request->hasValidSignature()) {
            return null;
        }

        $printedAt = trim((string) $request->query('printed_at', ''));
        $printedBy = trim((string) $request->query('printed_by', ''));
        $copyTypeValue = trim((string) $request->query('copy_type', ''));
        $copyType = $copyTypeValue === '' ? null : InvoiceCopyType::tryFrom($copyTypeValue);
        if ($printedAt === '' || $printedBy === '' || ($copyTypeValue !== '' && $copyType === null)) {
            return null;
        }

        try {
            return new InvoicePrintContext(new DateTimeImmutable($printedAt), $printedBy, $copyType);
        } catch (\Exception) {
            return null;
        }
    }

    private function currentTenantId(Request $request): int
    {
        $value = $request->attributes->get((string) config('core.current_tenant.id_attribute', 'current_tenant_id'));
        if (! is_numeric($value) || (int) $value < 1) {
            abort(404);
        }

        return (int) $value;
    }

    private function currentOrganizationUnitId(Request $request): ?int
    {
        $value = $request->attributes->get((string) config('core.current_organization_unit.id_attribute', 'current_organization_unit_id'));

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function signedOrganizationUnitId(Request $request): ?int
    {
        $value = $request->query('organization_unit');

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function notFound(int $invoice): Response
    {
        return response(view('invoice.notfound', ['id' => $invoice]), 404);
    }
}
