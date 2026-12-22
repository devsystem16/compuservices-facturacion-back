<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FacturaModificacion extends Model
{
    protected $table = 'factura_modificaciones';

    protected $fillable = [
        'factura_origen_id',
        'factura_nueva_id',
        'usuario',
        'motivo',
        'datos_antes',
        'datos_despues',
    ];

    protected $casts = [
        'datos_antes' => 'array',
        'datos_despues' => 'array',
    ];
}
