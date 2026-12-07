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
        Schema::create('hr_attendance_period_closures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'hr_att_close_tenant_fk')->restrictOnDelete();
            $table->foreignId('organization_unit_id')->nullable();
            $table->unsignedBigInteger('organization_scope_key');
            $table->date('start_date');
            $table->date('end_date');
            $table->foreignId('closed_by')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'hr_att_close_id_tenant_uk');
            $table->unique(['tenant_id', 'organization_scope_key', 'start_date', 'end_date'], 'hr_att_close_range_uk');
            $table->foreign(['closed_by', 'tenant_id'], 'hr_att_close_user_tenant_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['organization_unit_id', 'tenant_id'], 'hr_att_close_org_tenant_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_attendance_period_closures');
    }
};
