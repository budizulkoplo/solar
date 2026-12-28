<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinancialReportState extends Model
{
    protected $table = 'financial_report_states';

    protected $fillable = [
        'report_type',
        'module',
        'scope_id',
        'start_date',
        'end_date',
        'status',
        'payload',
        'row_values',
        'finalized_by',
        'finalized_at',
        'reopened_by',
        'reopened_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'row_values' => 'array',
        'start_date' => 'date',
        'end_date' => 'date',
        'finalized_at' => 'datetime',
        'reopened_at' => 'datetime',
    ];
}
