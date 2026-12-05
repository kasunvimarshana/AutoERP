<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Constants;

final class PaymentPostingMetadata
{
    public const PROFILE_CODE = 'posting_profile_code';

    public const COUNTERPARTY_ROLE = 'counterparty_profile_key';

    public const ISSUER_SNAPSHOT = 'issuer_snapshot';

    private function __construct() {}
}
