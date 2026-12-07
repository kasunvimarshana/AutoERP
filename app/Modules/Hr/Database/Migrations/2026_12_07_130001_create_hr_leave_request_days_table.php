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
        Schema::create('hr_leave_request_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('leave_request_id');
            $table->date('leave_date');
            $table->decimal('days', 3, 2);
            $table->decimal('carried_forward_days', 3, 2)->default(0);
            $table->boolean('is_paid');
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'hr_leave_req_days_id_tenant_uk');
            $table->unique(['leave_request_id', 'tenant_id', 'leave_date'], 'hr_leave_req_days_req_tenant_date_uk');
            $table->foreign(['leave_request_id', 'tenant_id'], 'hr_leave_req_days_req_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('hr_leave_requests')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_leave_request_days');
    }
};
