<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClienteSaldoCursor extends Model
{
    protected $table = 'clientes_saldos_cursores';

    protected $fillable = [
        'branch_code',
        'ultimo_cambio_id',
        'ultimo_check_at',
        'ultimo_error',
    ];

    protected $casts = [
        'ultimo_cambio_id' => 'integer',
        'ultimo_check_at'  => 'datetime',
    ];
}
