<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;

final class HrLeaveRequestDay extends TenantOwnedModel
{
    protected $table = 'hr_leave_request_days';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        $preventChanges = static function (): never {
            throw new LogicException('Recorded leave days cannot be changed or deleted.');
        };
        self::updating($preventChanges);
        self::deleting($preventChanges);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'leave_request_id' => 'integer',
            'leave_date' => 'date',
            'days' => 'decimal:2',
            'carried_forward_days' => 'decimal:2',
            'is_paid' => 'boolean',
        ]);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(HrLeaveRequest::class, 'leave_request_id');
    }
}
