<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClienteSaldoSucursal extends Model
{
    protected $table = 'clientes_saldos_sucursal';

    protected $fillable = [
        'rfc',
        'id_global',
        'branch_code',
        'saldo',
        'existe_en_sucursal',
        'synced_at',
    ];

    protected $casts = [
        'id_global'          => 'integer',
        'saldo'              => 'float',
        'existe_en_sucursal' => 'boolean',
        'synced_at'          => 'datetime',
    ];
}
