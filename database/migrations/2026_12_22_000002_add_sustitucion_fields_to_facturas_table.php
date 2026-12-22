<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddSustitucionFieldsToFacturasTable extends Migration
{
    public function up()
    {
        Schema::table('facturas', function (Blueprint $table) {
            $table->unsignedInteger('factura_origen_id')->nullable()->after('periodo_id')->index();
            $table->unsignedInteger('factura_sustituta_id')->nullable()->after('factura_origen_id')->index();
            $table->string('motivo_anulacion', 500)->nullable()->after('factura_sustituta_id');
            $table->timestamp('fecha_anulacion')->nullable()->after('motivo_anulacion');
        });
    }

    public function down()
    {
        Schema::table('facturas', function (Blueprint $table) {
            $table->dropIndex(['factura_origen_id']);
            $table->dropIndex(['factura_sustituta_id']);
            $table->dropColumn(['factura_origen_id', 'factura_sustituta_id', 'motivo_anulacion', 'fecha_anulacion']);
        });
    }
}
