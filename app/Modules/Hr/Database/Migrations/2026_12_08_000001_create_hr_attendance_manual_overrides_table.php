<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_attendance_manual_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'hr_att_override_tenant_fk')->restrictOnDelete();
            $table->foreignId('attendance_record_id');
            $table->foreignId('attendance_adjustment_id');
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'hr_att_override_id_tenant_uk');
            $table->unique(['attendance_record_id', 'tenant_id'], 'hr_att_override_record_uk');
            $table->index(['attendance_adjustment_id', 'tenant_id'], 'hr_att_override_adjustment_ix');

            $table->foreign(['attendance_record_id', 'tenant_id'], 'hr_att_override_record_fk')
                ->references(['id', 'tenant_id'])->on('hr_attendance_records')->restrictOnDelete();
            $table->foreign(['attendance_adjustment_id', 'tenant_id'], 'hr_att_override_adjustment_fk')
                ->references(['id', 'tenant_id'])->on('hr_attendance_adjustments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_attendance_manual_overrides');
    }
};
