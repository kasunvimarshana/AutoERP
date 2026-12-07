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
        Schema::create('hr_leave_accrual_installments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('leave_balance_id');
            $table->date('period_start');
            $table->date('available_on');
            $table->decimal('earned_days', 5, 2);
            $table->decimal('credited_days', 5, 2);
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'hr_leave_accrual_id_tenant_uk');
            $table->unique(['leave_balance_id', 'tenant_id', 'period_start'], 'hr_leave_accrual_balance_period_uk');
            $table->foreign(['leave_balance_id', 'tenant_id'], 'hr_leave_accrual_balance_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('hr_leave_balances')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_leave_accrual_installments');
    }
};
