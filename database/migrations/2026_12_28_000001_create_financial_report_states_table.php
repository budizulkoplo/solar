<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_report_states', function (Blueprint $table) {
            $table->id();
            $table->string('report_type', 30);
            $table->string('module', 30);
            $table->unsignedBigInteger('scope_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('draft');
            $table->longText('payload');
            $table->longText('row_values')->nullable();
            $table->unsignedBigInteger('finalized_by')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->unsignedBigInteger('reopened_by')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['report_type', 'module', 'scope_id', 'start_date', 'end_date'],
                'financial_report_states_period_unique'
            );
            $table->index(['report_type', 'module', 'scope_id', 'status', 'end_date'], 'financial_report_states_carry_forward_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_report_states');
    }
};
