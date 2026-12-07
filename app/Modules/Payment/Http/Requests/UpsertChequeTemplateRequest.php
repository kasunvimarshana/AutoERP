<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Payment\Services\ChequeLayout;

final class UpsertChequeTemplateRequest extends TenantScopedRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];
        $versionRules = $this->isMethod('post') ? ['nullable', 'integer', 'min:1'] : ['required', 'integer', 'min:1'];

        return [
            'tenant_id' => ['required', 'integer', 'min:1'],
            'organization_unit_id' => ['nullable', 'integer', 'min:1'],
            'expected_version' => $versionRules,
            'confirm_calibration' => ['sometimes', 'boolean'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'template_name' => array_merge($required, ['string', 'max:255']),
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            ...self::layoutRules($required),
        ];
    }

    public static function layoutRules(array $required): array
    {
        return [
            'page_width_mm' => array_merge($required, ['numeric', 'gt:0', 'max:1000']),
            'page_height_mm' => array_merge($required, ['numeric', 'gt:0', 'max:1000']),
            'date_x_mm' => array_merge($required, ['numeric', 'min:0', 'max:1000']),
            'date_y_mm' => array_merge($required, ['numeric', 'min:0', 'max:1000']),
            'payee_x_mm' => array_merge($required, ['numeric', 'min:0', 'max:1000']),
            'payee_y_mm' => array_merge($required, ['numeric', 'min:0', 'max:1000']),
            'amount_x_mm' => array_merge($required, ['numeric', 'min:0', 'max:1000']),
            'amount_y_mm' => array_merge($required, ['numeric', 'min:0', 'max:1000']),
            'amount_words_x_mm' => array_merge($required, ['numeric', 'min:0', 'max:1000']),
            'amount_words_y_mm' => array_merge($required, ['numeric', 'min:0', 'max:1000']),
            'cheque_number_x_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'cheque_number_y_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'font_size' => array_merge($required, ['numeric', 'between:6,72']),
            'font_family' => ['nullable', 'string', 'max:255', 'regex:/^[a-zA-Z0-9\s,\-_\'\"]+$/'],
            'metadata' => ['nullable', 'array'],
            'metadata.date_format' => ['nullable', Rule::in(ChequeLayout::DATE_FORMATS)],
            'metadata.date_letter_spacing' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'metadata.crossing_type' => ['nullable', 'string', 'in:none,ac_payee,not_negotiable'],
            'metadata.crossing_x_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.crossing_y_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.bearer_strike_through' => ['nullable', 'boolean'],
            'metadata.bearer_x_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.bearer_y_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.amount_words_line_2_x_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.amount_words_line_2_y_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.amount_prefix' => ['nullable', 'string', 'max:20'],
            'metadata.amount_suffix' => ['nullable', 'string', 'max:20'],
            'metadata.currency_code' => ['nullable', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'metadata.memo_x_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.memo_y_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.printer_offset_x_mm' => ['nullable', 'numeric', 'between:-100,100'],
            'metadata.printer_offset_y_mm' => ['nullable', 'numeric', 'between:-100,100'],
            'metadata.signatory_text' => ['nullable', 'string', 'max:255'],
            'metadata.signatory_x_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.signatory_y_mm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'metadata.amount_words_case' => ['nullable', 'string', 'in:title,upper'],
            'metadata.payee_width_mm' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'metadata.amount_width_mm' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'metadata.amount_words_width_mm' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'metadata.amount_words_line_2_width_mm' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'metadata.clearing_band_mm' => ['nullable', 'numeric', 'between:16,100'],
        ];
    }
}
