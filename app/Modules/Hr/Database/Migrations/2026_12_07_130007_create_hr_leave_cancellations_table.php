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
        Schema::create('hr_leave_cancellations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'hr_leave_cancel_tenant_fk')->restrictOnDelete();
            $table->foreignId('leave_request_id');
            $table->foreignId('cancelled_by');
            $table->string('previous_status', 32);
            $table->text('reason');
            $table->timestamp('cancelled_at');

            $table->unique(['id', 'tenant_id'], 'hr_leave_cancel_id_tenant_uk');
            $table->unique(['leave_request_id', 'tenant_id'], 'hr_leave_cancel_request_uk');
            $table->foreign(['leave_request_id', 'tenant_id'], 'hr_leave_cancel_request_fk')
                ->references(['id', 'tenant_id'])->on('hr_leave_requests')->restrictOnDelete();
            $table->foreign(['cancelled_by', 'tenant_id'], 'hr_leave_cancel_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_leave_cancellations');
    }
};
