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
        Schema::create('payroll_retroactive_pay_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_retro_src_tenant_fk')->restrictOnDelete();
            $table->foreignId('adjustment_id');
            $table->foreignId('historical_payslip_id');
            $table->date('covered_from');
            $table->decimal('amount', 20, 6);

            $table->unique(['id', 'tenant_id'], 'payroll_retro_src_id_tenant_uk');
            $table->unique(['adjustment_id', 'tenant_id', 'historical_payslip_id'], 'payroll_retro_src_adjustment_slip_uk');
            $table->index(['historical_payslip_id', 'tenant_id'], 'payroll_retro_src_historical_slip_ix');
            $table->foreign(['adjustment_id', 'tenant_id'], 'payroll_retro_src_adjustment_fk')
                ->references(['id', 'tenant_id'])->on('payroll_adjustments')->restrictOnDelete();
            $table->foreign(['historical_payslip_id', 'tenant_id'], 'payroll_retro_src_payslip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_retroactive_pay_sources');
    }
};
