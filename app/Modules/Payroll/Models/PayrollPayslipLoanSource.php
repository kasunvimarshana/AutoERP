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
use Modules\Payroll\Enums\PayslipStatus;

final class PayrollPayslipLoanSource extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'payroll_payslip_loan_sources';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (): never {
            throw new LogicException('A calculated loan source cannot be edited.');
        });
        self::deleting(static function (self $source): void {
            $item = $source->relationLoaded('item') ? $source->item : $source->item()->first();
            $payslip = $item?->relationLoaded('payslip') ? $item->payslip : $item?->payslip()->first(['id', 'status']);
            if ($payslip?->status !== PayslipStatus::Draft) {
                throw new LogicException('A loan source can only be removed from a draft payslip.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['tenant_id' => 'integer', 'payslip_item_id' => 'integer', 'loan_id' => 'integer', 'loan_version' => 'integer']);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslipItem::class, 'payslip_item_id');
    }
}
