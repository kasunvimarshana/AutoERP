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

final class PayrollPayRunReplacement extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'payroll_pay_run_replacements';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (): never {
            throw new LogicException('A payroll replacement link cannot be edited.');
        });
        self::deleting(static function (): never {
            throw new LogicException('A payroll replacement link cannot be deleted.');
        });
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(PayrollPayRun::class, 'original_pay_run_id');
    }

    public function replacement(): BelongsTo
    {
        return $this->belongsTo(PayrollPayRun::class, 'replacement_pay_run_id');
    }
}
