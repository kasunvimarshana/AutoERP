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
        Schema::create('hr_comp_off_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('comp_off_claim_id');
            $table->foreignId('leave_request_id')->nullable();
            $table->date('allocation_date');
            $table->decimal('days', 3, 2);
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'hr_comp_off_alloc_id_tenant_uk');
            $table->unique(['comp_off_claim_id', 'tenant_id', 'leave_request_id', 'allocation_date'], 'hr_comp_off_alloc_claim_req_day_uk');
            $table->index(['leave_request_id', 'tenant_id'], 'hr_comp_off_alloc_req_tenant_ix');
            $table->foreign(['comp_off_claim_id', 'tenant_id'], 'hr_comp_off_alloc_claim_tenant_fk')
                ->references(['id', 'tenant_id'])->on('hr_comp_off_claims')->restrictOnDelete();
            $table->foreign(['leave_request_id', 'tenant_id'], 'hr_comp_off_alloc_req_tenant_fk')
                ->references(['id', 'tenant_id'])->on('hr_leave_requests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_comp_off_allocations');
    }
};
