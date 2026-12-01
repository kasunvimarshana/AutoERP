<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class OverlappingBaseRentCharge extends ConflictHttpException
{
    public function __construct(public readonly array $charges)
    {
        parent::__construct('The selected dates overlap recorded base rent. Review the matching charges below.');
    }
}
