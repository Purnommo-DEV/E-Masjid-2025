<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SantunanProposal extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'tahun_program' => 'integer', 'umur' => 'integer', 'revision' => 'integer',
        'tanggal_lahir' => 'date:Y-m-d', 'approved_at' => 'datetime', 'rejected_at' => 'datetime',
    ];
}
