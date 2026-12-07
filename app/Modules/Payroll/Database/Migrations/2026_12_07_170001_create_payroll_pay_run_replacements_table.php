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
        Schema::create('payroll_pay_run_replacements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_run_replacement_tenant_fk')->restrictOnDelete();
            $table->foreignId('original_pay_run_id');
            $table->foreignId('replacement_pay_run_id');

            $table->unique(['id', 'tenant_id'], 'payroll_run_replacement_id_tenant_uk');
            $table->index(['original_pay_run_id', 'tenant_id'], 'payroll_run_replacement_original_ix');
            $table->unique(['replacement_pay_run_id', 'tenant_id'], 'payroll_run_replacement_run_uk');
            $table->foreign(['original_pay_run_id', 'tenant_id'], 'payroll_run_replacement_original_fk')
                ->references(['id', 'tenant_id'])->on('payroll_pay_runs')->restrictOnDelete();
            $table->foreign(['replacement_pay_run_id', 'tenant_id'], 'payroll_run_replacement_run_fk')
                ->references(['id', 'tenant_id'])->on('payroll_pay_runs')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_pay_run_replacements');
    }
};
