<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Facturas extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'facturas';
    protected $dates = ['deleted_at'];
    protected $fillable = ['cliente_id', 'fecha', 'subtotal', 'iva', 'total', 'observacion', 'estado', 'es_credito', 'credito_id', 'periodo_id', 'factura_origen_id', 'factura_sustituta_id', 'motivo_anulacion', 'fecha_anulacion'];

    /** Días hacia atrás en los que una factura todavía se puede modificar (sustituir). */
    public const DIAS_MAX_MODIFICACION = 30;

    public function detalles()
    {
        return $this->hasMany(Detalles::class, 'factura_id', 'id');
    }

    public function formaPagoFactura()
    {
        return $this->hasMany(FormaPagoFactura::class, 'factura_id', 'id');
    }

     public function credito()
        {
            return $this->belongsTo(Creditos::class, 'credito_id', 'id');
        }

 
public function cliente()
{
    return $this->belongsTo(Clientes::class, 'cliente_id', 'id');
}

}
