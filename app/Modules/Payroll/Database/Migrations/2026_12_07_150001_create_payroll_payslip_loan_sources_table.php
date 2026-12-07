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
        Schema::create('payroll_payslip_loan_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_ps_loan_src_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_item_id');
            $table->foreignId('loan_id');
            $table->unsignedBigInteger('loan_version');

            $table->unique(['id', 'tenant_id'], 'payroll_ps_loan_src_id_tenant_uk');
            $table->unique(['payslip_item_id', 'tenant_id'], 'payroll_ps_loan_src_item_uk');
            $table->index(['loan_id', 'tenant_id'], 'payroll_ps_loan_src_loan_ix');
            $table->foreign(['payslip_item_id', 'tenant_id'], 'payroll_ps_loan_src_item_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslip_items')->restrictOnDelete();
            $table->foreign(['loan_id', 'tenant_id'], 'payroll_ps_loan_src_loan_fk')
                ->references(['id', 'tenant_id'])->on('payroll_employee_loans')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_loan_sources');
    }
};
