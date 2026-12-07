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
        Schema::create('hr_leave_carryovers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('row_version')->default(1);
            $table->foreignId('tenant_id');
            $table->foreignId('target_balance_id');
            $table->foreignId('source_balance_id');
            $table->decimal('days', 5, 2);
            $table->decimal('expired_days', 5, 2)->default(0);
            $table->date('expires_on');
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'hr_leave_carryover_id_tenant_uk');
            $table->unique(['target_balance_id', 'tenant_id'], 'hr_leave_carryover_target_uk');
            $table->unique(['source_balance_id', 'tenant_id'], 'hr_leave_carryover_source_uk');
            $table->foreign(['source_balance_id', 'tenant_id'], 'hr_leave_carryover_source_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('hr_leave_balances')
                ->restrictOnDelete();
            $table->foreign(['target_balance_id', 'tenant_id'], 'hr_leave_carryover_target_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('hr_leave_balances')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_leave_carryovers');
    }
};
