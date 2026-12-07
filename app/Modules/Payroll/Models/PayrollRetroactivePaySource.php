<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;

final class PayrollRetroactivePaySource extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'payroll_retroactive_pay_sources';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (): never {
            throw new LogicException('A recorded retroactive pay source cannot be edited.');
        });
        self::deleting(static function (): never {
            throw new LogicException('A recorded retroactive pay source cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['covered_from' => 'date', 'amount' => 'decimal:6']);
    }

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(PayrollAdjustment::class, 'adjustment_id');
    }

    public function historicalPayslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'historical_payslip_id');
    }
}
