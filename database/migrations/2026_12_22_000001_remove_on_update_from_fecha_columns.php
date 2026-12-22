<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * En producción (MariaDB) las columnas `facturas.fecha` y `periodos.fecha_apertura`
 * quedaron como `timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()`.
 * Eso hace que CUALQUIER update a la fila (anular, editar observación, convertir a crédito,
 * cerrar período...) sobrescriba la fecha con la fecha actual.
 *
 * Se redefine la columna sin ON UPDATE. MODIFY no altera los valores existentes.
 */
class RemoveOnUpdateFromFechaColumns extends Migration
{
    public function up()
    {
        DB::statement('ALTER TABLE `facturas` MODIFY `fecha` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        DB::statement('ALTER TABLE `periodos` MODIFY `fecha_apertura` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
    }

    public function down()
    {
        // Intencionalmente vacío: volver a poner ON UPDATE reintroduce el bug.
    }
}
