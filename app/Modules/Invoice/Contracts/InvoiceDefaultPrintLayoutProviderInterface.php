<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Invoice\Contracts;

use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceLayout;

interface InvoiceDefaultPrintLayoutProviderInterface
{
    public const TAG = 'invoice.default_print_layout_providers';

    public function layoutFor(Invoice $invoice): ?InvoiceLayout;
}
