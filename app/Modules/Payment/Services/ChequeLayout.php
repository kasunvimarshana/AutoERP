<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Services;

use Dompdf\Dompdf;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Payment\Models\ChequeTemplate;

final class ChequeLayout
{
    public const CALIBRATION_KEY = 'calibration_fingerprint';

    public const DATE_FORMATS = ['d/m/Y', 'm/d/Y', 'Y-m-d', 'd-m-Y', 'd.m.Y', 'dmY', 'mdY', 'Ymd', 'd M Y'];

    private const MM_PER_POINT = 25.4 / 72;

    private const COORDINATES = ['date', 'payee', 'amount', 'amount_words', 'cheque_number'];

    private const OPTIONAL_COORDINATES = ['crossing', 'bearer', 'amount_words_line_2', 'memo', 'signatory'];

    private ?Dompdf $pdf = null;

    public function __construct(
        private readonly DecimalMath $math,
        private readonly AmountInWordsService $amountInWords,
    ) {}

    public static function fingerprint(ChequeTemplate $template): string
    {
        $layout = $template->only([
            'bank_name', 'page_width_mm', 'page_height_mm', 'font_size', 'font_family',
            'date_x_mm', 'date_y_mm', 'payee_x_mm', 'payee_y_mm', 'amount_x_mm', 'amount_y_mm',
            'amount_words_x_mm', 'amount_words_y_mm', 'cheque_number_x_mm', 'cheque_number_y_mm',
        ]);
        $metadata = $template->metadata ?? [];
        unset($metadata[self::CALIBRATION_KEY]);
        ksort($metadata);

        return hash('sha256', json_encode([1, $layout, $metadata], JSON_THROW_ON_ERROR));
    }

    public static function calibrated(ChequeTemplate $template): bool
    {
        return ($template->metadata[self::CALIBRATION_KEY] ?? null) === self::fingerprint($template);
    }

    public function calibrationSample(ChequeTemplate $template): array
    {
        $meta = $template->metadata ?? [];
        $dateFormat = $meta['date_format'] ?? 'd/m/Y';
        $date = (new \DateTimeImmutable('2030-11-28'))->format($dateFormat);
        $currency = $meta['currency_code'] ?? 'LKR';
        $amount = '123456.78';
        $precision = $this->amountInWords->decimalPlaces($currency);
        $words = $this->amountInWords->convert($amount, $currency, $precision);

        return $this->compose($template, [
            'date_digits' => str_split(preg_replace('/[^0-9]/', '', $date)),
            'formatted_cheque_date' => $date,
            'payee_name' => 'Calibration Payee',
            'formatted_amount' => ($meta['amount_prefix'] ?? '**').$this->math->format($amount, $precision).($meta['amount_suffix'] ?? '**'),
            'amount_in_words' => ($meta['amount_words_case'] ?? 'title') === 'upper' ? strtoupper($words) : $words,
            'memo_text' => 'CALIBRATION',
            'signatory_text' => $meta['signatory_text'] ?? null,
            'crossing_text' => match ($meta['crossing_type'] ?? 'none') {
                'ac_payee' => 'A/C PAYEE ONLY',
                'not_negotiable' => 'NOT NEGOTIABLE',
                default => null,
            },
            'show_bearer_strike' => (bool) ($meta['bearer_strike_through'] ?? false),
            'printer_offset_x_mm' => (float) ($meta['printer_offset_x_mm'] ?? 0),
            'printer_offset_y_mm' => (float) ($meta['printer_offset_y_mm'] ?? 0),
        ]);
    }

    public function validateTemplate(ChequeTemplate $template, bool $validateLegacyLeafNumber = true): void
    {
        $metadata = $template->metadata ?? [];
        $errors = [];
        foreach ([...self::COORDINATES, ...self::OPTIONAL_COORDINATES] as $name) {
            if ($name === 'cheque_number' && ! $validateLegacyLeafNumber) {
                continue;
            }
            $optional = in_array($name, self::OPTIONAL_COORDINATES, true);
            foreach (['x' => 'page_width_mm', 'y' => 'page_height_mm'] as $axis => $dimension) {
                $key = $name.'_'.$axis.'_mm';
                $pairedKey = $name.'_'.($axis === 'x' ? 'y' : 'x').'_mm';
                $value = $optional ? ($metadata[$key] ?? null) : $template->{$key};
                $errorKey = ($optional ? 'metadata.' : '').$key;
                $other = $optional ? ($metadata[$pairedKey] ?? null) : $template->{$pairedKey};
                if ($value === null && $other !== null) {
                    $errors[$errorKey] = 'Enter both coordinates for this field.';
                } elseif ($value !== null && ((float) $value < 0 || (float) $value >= (float) $template->{$dimension})) {
                    $errors[$errorKey] = 'The field must start inside the cheque page.';
                }
            }
        }
        if ((float) ($metadata['date_letter_spacing'] ?? 0) > 0
            && ! in_array($metadata['date_format'] ?? 'd/m/Y', array_diff(self::DATE_FORMATS, ['d M Y']), true)) {
            $errors['metadata.date_format'] = 'Boxed dates require an eight-digit numeric format.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Coordinates describe the top-left of each field in the final page, after printer offsets.
     * The same fields drive the on-screen preview, printable HTML and PDF.
     */
    public function compose(ChequeTemplate $template, array $line): array
    {
        $meta = $template->metadata ?? [];
        $width = (float) $template->page_width_mm;
        $height = (float) $template->page_height_mm;
        $size = (float) $template->font_size;
        $pitch = (float) ($meta['date_letter_spacing'] ?? 0);
        $reserved = (float) ($meta['clearing_band_mm'] ?? 16);
        $fields = [];
        $errors = [];
        $regularHeight = $size * 1.2 * self::MM_PER_POINT;
        $font = self::fontFamily($template->font_family);

        $place = function (
            string $key, string $label, string $text, float $x, float $y, float $fieldWidth, float $fieldHeight,
            float $fontSize, bool $bold = false, string $kind = 'text',
        ) use (&$fields, &$errors, $width, $height, $reserved, $line): void {
            $x += $line['printer_offset_x_mm'];
            $y += $line['printer_offset_y_mm'];
            if ($x < 0 || $y < 0 || $x + $fieldWidth > $width || $y + $fieldHeight > $height - $reserved) {
                $errors[] = "$label does not fit above the reserved clearing band and within the page.";
            }
            foreach ($fields as $field) {
                if ($x < $field['x'] + $field['width'] && $field['x'] < $x + $fieldWidth
                    && $y < $field['y'] + $field['height'] && $field['y'] < $y + $fieldHeight) {
                    $errors[] = "$label overlaps ".$field['label'].'.';
                }
            }
            $fields[] = [
                'key' => $key, 'label' => $label, 'text' => $text, 'x' => $x, 'y' => $y,
                'width' => $fieldWidth, 'height' => $fieldHeight, 'size' => $fontSize, 'bold' => $bold, 'kind' => $kind,
            ];
        };

        if ($pitch > 0 && count($line['date_digits']) === 8) {
            $digitWidth = $this->textWidth('0', $font, $size);
            if ($digitWidth > $pitch) {
                $errors[] = 'The date digits are wider than the configured box pitch.';
            }
            foreach ($line['date_digits'] as $index => $digit) {
                $place('date-'.$index, 'Date', $digit, (float) $template->date_x_mm + ($index * $pitch),
                    (float) $template->date_y_mm, $digitWidth, $regularHeight, $size);
            }
        } else {
            if ($pitch > 0) {
                $errors[] = 'The boxed date must contain eight digits.';
            }
            $place('date', 'Date', $line['formatted_cheque_date'], (float) $template->date_x_mm, (float) $template->date_y_mm,
                $this->textWidth($line['formatted_cheque_date'], $font, $size), $regularHeight, $size);
        }

        foreach ([
            ['payee', 'Payee', $line['payee_name'], $meta['payee_width_mm'] ?? null],
            ['amount', 'Amount in figures', $line['formatted_amount'], $meta['amount_width_mm'] ?? null],
        ] as [$key, $label, $text, $limit]) {
            $textWidth = $this->textWidth($text, $font, $size, true);
            if ($limit !== null && $textWidth > (float) $limit) {
                $errors[] = "$label exceeds its configured print width.";
            }
            $place($key, $label, $text, (float) $template->{$key.'_x_mm'}, (float) $template->{$key.'_y_mm'},
                $textWidth, $regularHeight, $size, true);
        }

        $wordsX = (float) $template->amount_words_x_mm;
        $wordsY = (float) $template->amount_words_y_mm;
        $secondX = (float) ($meta['amount_words_line_2_x_mm'] ?? $wordsX);
        $secondY = (float) ($meta['amount_words_line_2_y_mm'] ?? $wordsY + max(7, $regularHeight));
        $firstLimit = (float) ($meta['amount_words_width_mm'] ?? $width - $wordsX - $line['printer_offset_x_mm']);
        $secondLimit = (float) ($meta['amount_words_line_2_width_mm'] ?? $width - $secondX - $line['printer_offset_x_mm']);
        $first = '';
        $second = '';
        foreach (explode(' ', $line['amount_in_words']) as $word) {
            $candidate = ltrim($first.' '.$word);
            if ($second === '' && $this->textWidth($candidate, $font, $size) <= $firstLimit) {
                $first = $candidate;
            } else {
                $second = ltrim($second.' '.$word);
            }
        }
        if ($first === '' || $this->textWidth($second, $font, $size) > $secondLimit) {
            $errors[] = 'The amount in words does not fit in the configured lines.';
        }
        foreach ([[$first, $wordsX, $wordsY], [$second, $secondX, $secondY]] as $index => [$text, $x, $y]) {
            if ($text !== '') {
                $place('words-'.$index, 'Amount in words', $text, $x, $y,
                    $this->textWidth($text, $font, $size), $regularHeight, $size);
            }
        }

        foreach ([
            ['memo', 'Memo', $line['memo_text'], false],
            ['signatory', 'Signatory label', $line['signatory_text'], true],
        ] as [$key, $label, $text, $bold]) {
            if ($text !== null && isset($meta[$key.'_x_mm'], $meta[$key.'_y_mm'])) {
                $small = max(7, $size - 3);
                $place($key, $label, $text, (float) $meta[$key.'_x_mm'], (float) $meta[$key.'_y_mm'],
                    $this->textWidth($text, $font, $small, $bold), $small * 1.2 * self::MM_PER_POINT, $small, $bold);
            }
        }
        if ($line['crossing_text'] !== null) {
            $place('crossing', 'Crossing', $line['crossing_text'], (float) ($meta['crossing_x_mm'] ?? 15),
                (float) ($meta['crossing_y_mm'] ?? 10), 34, 17, 8, true, 'crossing');
        }
        if ($line['show_bearer_strike']) {
            $place('bearer', 'Bearer strike', '', (float) ($meta['bearer_x_mm'] ?? (float) $template->payee_x_mm + 130),
                (float) ($meta['bearer_y_mm'] ?? (float) $template->payee_y_mm + 2), 25, 0.5, 8, false, 'strike');
        }
        foreach ($fields as $field) {
            if (! $this->supportsText($field['text'], $font, $field['bold'])) {
                $errors[] = $field['label'].' contains characters the selected print font cannot render.';
            }
        }

        return [
            'fields' => $fields, 'errors' => array_values(array_unique($errors)), 'font' => $font,
            'width' => $width, 'height' => $height, 'clearing_band' => $reserved,
        ];
    }

    public static function fontFamily(?string $family): string
    {
        return match (strtolower(trim(explode(',', $family ?? '')[0], " \t'\""))) {
            'courier', 'courier new' => 'Courier',
            'times', 'times new roman' => 'Times',
            'dejavu serif' => 'DejaVu Serif',
            'dejavu sans mono' => 'DejaVu Sans Mono',
            default => 'DejaVu Sans',
        };
    }

    private function textWidth(string $text, string $font, float $size, bool $bold = false): float
    {
        $pdf = $this->pdf ??= new Dompdf;
        $metrics = $pdf->getFontMetrics();

        return $metrics->getTextWidth($text, $metrics->getFont($font, $bold ? 'bold' : 'normal'), $size) * self::MM_PER_POINT;
    }

    private function supportsText(string $text, string $font, bool $bold): bool
    {
        $pdf = $this->pdf ??= new Dompdf;
        $file = $pdf->getFontMetrics()->getFont($font, $bold ? 'bold' : 'normal');
        foreach (mb_str_split($text) as $character) {
            if (! $pdf->getCanvas()->font_supports_char($file, $character)) {
                return false;
            }
        }

        return true;
    }
}
