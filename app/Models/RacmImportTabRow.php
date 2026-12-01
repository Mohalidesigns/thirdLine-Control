<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** CR-05 phase 4: a row of an auditor tab, until its import is committed or discarded. */
class RacmImportTabRow extends Model
{
    protected $fillable = [
        'racm_import_id', 'sheet', 'sequence', 'row_no', 'process_ref', 'process_key', 'fields',
    ];

    protected $casts = [
        'fields' => 'array',
        'sequence' => 'integer',
        'row_no' => 'integer',
    ];
}
