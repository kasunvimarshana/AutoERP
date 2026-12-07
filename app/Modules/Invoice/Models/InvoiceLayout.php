<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Invoice\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use LogicException;
use Modules\Core\Models\Concerns\HasTenantScope;
use Modules\Invoice\Enums\InvoiceLayoutType;
use Modules\Invoice\Enums\InvoiceOrientation;
use Modules\Invoice\Enums\InvoicePaperSize;
use Modules\Invoice\Enums\InvoicePrintLayout;
use Modules\Tenant\Models\Tenant;
use Modules\User\Models\UserModel;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $paper_size
 * @property string $orientation
 * @property string $template_type
 * @property string|null $view_template
 * @property string|null $blade_content
 * @property bool $is_system
 * @property bool $is_active
 * @property string|null $custom_css
 * @property string|null $header_content
 * @property string|null $footer_content
 * @property array<string, mixed>|null $settings
 * @property int $row_version
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
final class InvoiceLayout extends Model
{
    use HasFactory;
    use HasTenantScope;
    use SoftDeletes;

    protected $table = 'invoice_layouts';

    protected static function booted(): void
    {
        self::deleting(static function (InvoiceLayout $layout): void {
            if ($layout->is_system) {
                throw new LogicException('System default invoice layouts are protected and cannot be deleted.');
            }
            if ($layout->invoices()->exists()) {
                throw new LogicException('This layout cannot be deleted because it is assigned to existing invoices.');
            }
        });
    }

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'description',
        'paper_size',
        'orientation',
        'template_type',
        'view_template',
        'blade_content',
        'is_system',
        'is_active',
        'custom_css',
        'header_content',
        'footer_content',
        'settings',
        'row_version',
        'created_by',
        'updated_by',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'settings' => 'array',
            'row_version' => 'integer',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'invoice_layout_id');
    }

    /** @return BelongsTo<UserModel, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'created_by');
    }

    /** @return BelongsTo<UserModel, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'updated_by');
    }

    /** @param Builder<$this> $query @return Builder<$this> */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function cssClass(): string
    {
        $paperSize = $this->paper_size instanceof InvoicePaperSize ? $this->paper_size->value : (string) $this->paper_size;

        return match ($paperSize) {
            InvoicePaperSize::A5->value => 'layout-a5',
            InvoicePaperSize::Continuous85By55->value => 'layout-continuous',
            InvoicePaperSize::Thermal80mm->value => 'layout-thermal',
            default => 'layout-a4',
        };
    }

    public function cssPageSize(): string
    {
        $orientationValue = $this->orientation instanceof InvoiceOrientation ? $this->orientation->value : (string) $this->orientation;
        $orientation = $orientationValue === InvoiceOrientation::Landscape->value ? 'landscape' : 'portrait';
        $paperSize = $this->paper_size instanceof InvoicePaperSize ? $this->paper_size->value : (string) $this->paper_size;

        return match ($paperSize) {
            InvoicePaperSize::A4->value => 'A4 '.$orientation,
            InvoicePaperSize::A5->value => 'A5 '.$orientation,
            InvoicePaperSize::Thermal80mm->value => '80mm 297mm',
            InvoicePaperSize::Continuous85By55->value => '215.9mm 139.7mm',
            InvoicePaperSize::Letter->value => 'Letter '.$orientation,
            default => 'A4 portrait',
        };
    }

    public function cssPageMargin(): string
    {
        $paperSize = $this->paper_size instanceof InvoicePaperSize ? $this->paper_size->value : (string) $this->paper_size;

        return match ($paperSize) {
            InvoicePaperSize::A5->value => '6mm',
            InvoicePaperSize::Thermal80mm->value => '3mm 2mm',
            InvoicePaperSize::Continuous85By55->value => '4.2mm 13mm 4.2mm 12mm',
            default => '10mm',
        };
    }

    /** @return string|array{0: float, 1: float, 2: float, 3: float} */
    public function pdfPaper(): string|array
    {
        $paperSize = $this->paper_size instanceof InvoicePaperSize ? $this->paper_size->value : (string) $this->paper_size;

        if ($paperSize === InvoicePaperSize::Continuous85By55->value) {
            return [
                0.0,
                0.0,
                139.7 * 72 / 25.4,
                215.9 * 72 / 25.4,
            ];
        }

        if ($paperSize === InvoicePaperSize::Thermal80mm->value) {
            return [
                0.0,
                0.0,
                80.0 * 72 / 25.4,
                297.0 * 72 / 25.4,
            ];
        }

        return match ($paperSize) {
            InvoicePaperSize::A5->value => 'A5',
            InvoicePaperSize::Letter->value => 'letter',
            default => 'A4',
        };
    }

    public function isCompact(): bool
    {
        $paperSize = $this->paper_size instanceof InvoicePaperSize ? $this->paper_size->value : (string) $this->paper_size;

        return in_array($paperSize, [
            InvoicePaperSize::A5->value,
            InvoicePaperSize::Thermal80mm->value,
            InvoicePaperSize::Continuous85By55->value,
        ], true);
    }

    public function isBlade(): bool
    {
        return ($this->template_type instanceof InvoiceLayoutType ? $this->template_type->value : (string) $this->template_type) === InvoiceLayoutType::Blade->value;
    }

    public function isPreset(): bool
    {
        return ! $this->isBlade();
    }

    public function toLegacyPrintLayout(): InvoicePrintLayout
    {
        $paperSize = $this->paper_size instanceof InvoicePaperSize ? $this->paper_size->value : (string) $this->paper_size;

        return match ($paperSize) {
            InvoicePaperSize::A5->value => InvoicePrintLayout::CompactA5,
            InvoicePaperSize::Continuous85By55->value => InvoicePrintLayout::Continuous85By55,
            default => InvoicePrintLayout::StandardA4,
        };
    }
}
