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

final class HrCompOffAllocation extends TenantOwnedModel
{
    protected $table = 'hr_comp_off_allocations';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        $retain = static function (): never {
            throw new LogicException('Compensatory off allocations are historical records.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['allocation_date' => 'date', 'days' => 'decimal:2']);
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(HrCompOffClaim::class, 'comp_off_claim_id');
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(HrLeaveRequest::class, 'leave_request_id');
    }
}
