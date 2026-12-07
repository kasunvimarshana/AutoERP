<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollTaxTable;
use Modules\Tenant\Models\TenantModel;

final class PayrollTaxTableController
{
    public function __construct(private readonly DecimalMath $math) {}

    public function index(PayrollRequest $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        $tables = PayrollTaxTable::query()
            ->with(['brackets'])
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->orderByDesc('effective_year')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($tables);
    }

    public function store(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:100'],
            'effective_year' => ['required', 'integer', 'between:1,9999'],
            'standard_personal_relief' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
            'is_active' => ['boolean'],
            ...$this->bracketRules('required'),
        ]);
        $this->validateBracketRanges($validated['brackets']);

        $table = DB::transaction(function () use ($validated, $request): PayrollTaxTable {
            TenantModel::query()->whereKey($request->tenantId())->lockForUpdate()->firstOrFail(['id']);
            $taxTable = PayrollTaxTable::create([
                'tenant_id' => $request->tenantId(),
                'organization_unit_id' => $request->organizationUnitId(),
                'code' => strtoupper($validated['code']),
                'name' => $validated['name'],
                'effective_year' => $validated['effective_year'],
                'standard_personal_relief' => $validated['standard_personal_relief'] ?? 0,
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $this->ensureSingleSchedule($taxTable);
            $this->createBrackets($taxTable, $validated['brackets']);

            return $taxTable->fresh(['brackets']);
        });

        return response()->json(['data' => $table], 201);
    }

    public function show(PayrollRequest $request, int $id): JsonResponse
    {
        $taxTable = PayrollTaxTable::query()
            ->with(['brackets'])
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->findOrFail($id);

        return response()->json(['data' => $taxTable]);
    }

    public function update(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'string', 'max:100'],
            'effective_year' => ['sometimes', 'integer', 'between:1,9999'],
            'standard_personal_relief' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            ...$this->bracketRules('sometimes'),
        ]);
        if (isset($validated['brackets'])) {
            $this->validateBracketRanges($validated['brackets']);
        }

        $expectedVersion = (int) $validated['expected_version'];

        $taxTable = DB::transaction(function () use ($id, $validated, $request, $expectedVersion): ?PayrollTaxTable {
            TenantModel::query()->whereKey($request->tenantId())->lockForUpdate()->firstOrFail(['id']);
            $taxTable = PayrollTaxTable::query()
                ->forTenant($request->tenantId(), $request->organizationUnitId())
                ->lockForUpdate()
                ->findOrFail($id);

            if ($taxTable->row_version !== $expectedVersion) {
                return null;
            }

            $taxTable->update([
                'row_version' => ((int) $taxTable->row_version) + 1,
                'name' => $validated['name'] ?? $taxTable->name,
                'effective_year' => $validated['effective_year'] ?? $taxTable->effective_year,
                'standard_personal_relief' => array_key_exists('standard_personal_relief', $validated)
                    ? ($validated['standard_personal_relief'] ?? 0)
                    : $taxTable->standard_personal_relief,
                'is_active' => $validated['is_active'] ?? $taxTable->is_active,
            ]);

            $this->ensureSingleSchedule($taxTable);
            if (isset($validated['brackets'])) {
                $taxTable->brackets()->delete();
                $this->createBrackets($taxTable, $validated['brackets']);
            }

            return $taxTable->fresh(['brackets']);
        });

        if ($taxTable === null) {
            return response()->json(['message' => 'Tax table was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $taxTable]);
    }

    /** @return array<string, list<string>> */
    private function bracketRules(string $presence): array
    {
        return [
            'brackets' => [$presence, 'array', 'list', 'min:1'],
            'brackets.*.bracket_order' => ['required', 'integer', 'between:1,65535', 'distinct'],
            'brackets.*.threshold_from' => ['required', 'numeric', 'decimal:0,6', 'min:0'],
            'brackets.*.threshold_to' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
            'brackets.*.rate_percentage' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
        ];
    }

    private function validateBracketRanges(array $brackets): void
    {
        uasort($brackets, static fn (array $left, array $right): int => $left['bracket_order'] <=> $right['bracket_order']);
        $previousTo = '0';
        foreach ($brackets as $index => $bracket) {
            $from = (string) $bracket['threshold_from'];
            $to = isset($bracket['threshold_to']) ? (string) $bracket['threshold_to'] : null;
            if ($previousTo === null || $this->math->compare($from, $previousTo, 6) < 0) {
                throw ValidationException::withMessages(["brackets.{$index}.threshold_from" => 'Tax brackets must be ordered and cannot overlap. An open-ended bracket must be last.']);
            }
            if ($to !== null && $this->math->compare($to, $from, 6) <= 0) {
                throw ValidationException::withMessages(["brackets.{$index}.threshold_to" => 'The upper threshold must be greater than the lower threshold.']);
            }
            $previousTo = $to;
        }
    }

    private function createBrackets(PayrollTaxTable $table, array $brackets): void
    {
        foreach ($brackets as $bracket) {
            $table->brackets()->create($bracket + [
                'tenant_id' => $table->tenant_id,
                'organization_unit_id' => $table->organization_unit_id,
            ]);
        }
    }

    private function ensureSingleSchedule(PayrollTaxTable $table): void
    {
        if ($table->is_active && PayrollTaxTable::query()->where('organization_unit_id', $table->organization_unit_id)
            ->where('effective_year', $table->effective_year)->where('is_active', true)->whereKeyNot($table->id)->exists()) {
            throw ValidationException::withMessages(['effective_year' => 'Deactivate the existing tax table for this year and workspace before activating another.']);
        }
    }
}
