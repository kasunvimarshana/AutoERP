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
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\User\Models\UserModel;

final class HrLeaveCancellation extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'hr_leave_cancellations';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        $immutable = static function (): never {
            throw new LogicException('Leave cancellation history cannot be updated or deleted.');
        };
        self::updating($immutable);
        self::deleting($immutable);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'tenant_id' => 'integer',
            'leave_request_id' => 'integer',
            'cancelled_by' => 'integer',
            'previous_status' => LeaveRequestStatus::class,
            'cancelled_at' => 'datetime',
        ]);
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(HrLeaveRequest::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'cancelled_by')->withTrashed();
    }
}
