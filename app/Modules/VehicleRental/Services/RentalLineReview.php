<?php

declare(strict_types=1);

namespace Modules\VehicleRental\Services;

use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class RentalLineReview
{
    private array $remaining;

    private array $formulas = [];

    public array $lines = [];

    public array $decisions = [];

    public function __construct(
        private readonly DecimalMath $math,
        private readonly string $scope,
        array $choices,
    ) {
        $this->remaining = array_column($choices, null, 'key');
    }

    public function amount(
        string $identity,
        string $label,
        string $amount,
        ?string $formula = null,
        bool $canExclude = true,
        bool $canOverride = true,
        bool $deduction = false,
    ): ?string {
        $amount = $this->math->normalize($amount);
        if (! $this->math->isPositive($amount)) {
            return $amount;
        }

        $this->formulas[$identity] = $formula;
        $key = hash('sha256', json_encode([$this->scope, $identity, $label, $amount, $formula], JSON_THROW_ON_ERROR));
        $choice = $this->remaining[$key] ?? null;
        unset($this->remaining[$key]);
        $result = $amount;
        if ($choice !== null) {
            $result = $choice['amount'] === null ? null : $this->math->normalize((string) $choice['amount']);
            if (($result === null && ! $canExclude) || ($result !== null && ! $canOverride)) {
                throw ValidationException::withMessages(['line_choices' => ["{$label} cannot be changed this way."]]);
            }
            if ($result !== null && ! $this->math->isPositive($result)) {
                throw ValidationException::withMessages(['line_choices' => ['Enter a positive amount or uncheck Include to omit the line.']]);
            }
            $this->decisions[$identity] = [
                'label' => $label,
                'original' => $amount,
                'amount' => $result,
                'reason' => $choice['reason'],
            ];
        }

        $this->lines[] = [
            'key' => $key,
            'label' => $label,
            'formula' => $formula,
            'generated_amount' => $amount,
            'amount' => $result,
            'reason' => $choice['reason'] ?? null,
            'can_exclude' => $canExclude,
            'can_override' => $canOverride,
            'deduction' => $deduction,
        ];

        return $result;
    }

    public function assertCurrent(): void
    {
        if ($this->remaining !== []) {
            throw new ConflictHttpException('A reviewed billing line changed or is outside this agreement. Refresh the breakdown.');
        }
    }

    public function metadata(string $identity, ?string $formula = null): array
    {
        $decision = $this->decisions[$identity] ?? null;
        $formula ??= $this->formulas[$identity] ?? null;
        $metadata = $formula === null ? [] : ['rental_formula' => $formula];
        if ($decision !== null && $decision['amount'] !== null) {
            $metadata['rental_original_amount'] = $decision['original'];
            $metadata['rental_override_reason'] = $decision['reason'];
        }

        return $metadata;
    }

    public function auditNotes(): string
    {
        $notes = [];
        foreach ($this->decisions as $decision) {
            $change = $decision['amount'] === null ? 'excluded' : 'changed to '.$decision['amount'];
            $notes[] = $decision['label'].' ('.$decision['original'].') '.$change.' by billing review: '.$decision['reason'];
        }

        return implode("\n", $notes);
    }
}
