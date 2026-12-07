<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Customer\Services;

use Modules\Customer\Models\Customer;
use Modules\Sequence\Repositories\SequenceRepositoryInterface;
use Modules\Sequence\Services\Sequences\GenerateSequenceNumberService;
use RuntimeException;

final class CustomerNumberService
{
    private const NUMBER_DOCUMENT_TYPE = 'customer';

    private const CODE_DOCUMENT_TYPE = 'customer_code';

    private const PERIOD_TYPE = 'infinite';

    private const PREFIX = 'CUS-';

    private const PADDING = 6;

    public function __construct(
        private readonly GenerateSequenceNumberService $sequences,
        private readonly SequenceRepositoryInterface $sequenceRepository,
    ) {}

    public function next(int $tenantId): string
    {
        return $this->nextUnique($tenantId, self::NUMBER_DOCUMENT_TYPE, 'customer_number');
    }

    public function nextCode(int $tenantId): string
    {
        return $this->nextUnique($tenantId, self::CODE_DOCUMENT_TYPE, 'code');
    }

    private function nextUnique(int $tenantId, string $documentType, string $column): string
    {
        $candidate = $this->generate($tenantId, $documentType);
        if (! $this->exists($tenantId, $column, $candidate)) {
            return $candidate;
        }

        $this->advanceSequencePastExistingReferences($tenantId, $documentType, $column);

        return $this->generate($tenantId, $documentType, fn (string $number): bool => $this->exists($tenantId, $column, $number));
    }

    private function generate(int $tenantId, string $documentType, ?callable $numberExists = null): string
    {
        $result = $this->sequences->execute([
            'tenant_id' => $tenantId,
            'organization_unit_id' => null,
            'document_type' => $documentType,
            'period_type' => self::PERIOD_TYPE,
            'prefix' => self::PREFIX,
            'padding' => self::PADDING,
        ], numberExists: $numberExists, maxLength: 255);

        if ($result->isFailure()) {
            throw new RuntimeException($result->errorOrFail()->message);
        }

        return (string) $result->valueOrFail()['generated_number'];
    }

    private function exists(int $tenantId, string $column, string $candidate): bool
    {
        return Customer::query()
            ->withTrashed()
            ->where('tenant_id', $tenantId)
            ->where($column, $candidate)
            ->exists();
    }

    private function advanceSequencePastExistingReferences(
        int $tenantId,
        string $documentType,
        string $column,
    ): void {
        $sequence = $this->sequenceRepository->findByScopeForUpdate(
            $tenantId,
            null,
            $documentType,
            null,
        );

        if ($sequence === null || $sequence->get('prefix') !== self::PREFIX || $sequence->get('suffix') !== '') {
            return;
        }

        $currentNextNumber = (int) $sequence->get('next_number', 1);
        $highestExistingNumber = $this->highestExistingNumber($tenantId, $column);
        if ($highestExistingNumber === PHP_INT_MAX) {
            throw new RuntimeException('The customer sequence has exhausted its supported number range.');
        }
        $nextAvailableNumber = max($currentNextNumber, $highestExistingNumber + 1);

        if ($nextAvailableNumber === $currentNextNumber) {
            return;
        }

        $updated = $this->sequenceRepository->updateNextNumberWithVersion(
            (int) $sequence->id(),
            (int) $sequence->get('row_version', 1),
            $nextAvailableNumber,
        );

        if ($updated === null) {
            throw new RuntimeException('Customer sequence was changed while resynchronizing. Try again.');
        }
    }

    private function highestExistingNumber(int $tenantId, string $column): int
    {
        $prefix = self::PREFIX;
        $references = Customer::query()
            ->withTrashed()
            ->where('tenant_id', $tenantId)
            ->where($column, 'like', $prefix.'%')
            ->pluck($column);

        $highest = 0;
        foreach ($references as $reference) {
            $suffix = substr((string) $reference, strlen($prefix));
            if ($suffix === '' || ! ctype_digit($suffix)) {
                continue;
            }

            $highest = max($highest, (int) $suffix);
        }

        return $highest;
    }
}
