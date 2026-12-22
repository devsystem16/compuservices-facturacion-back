<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateFacturaModificacionesTable extends Migration
{
    public function up()
    {
        Schema::create('factura_modificaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('factura_origen_id')->index();
            $table->unsignedInteger('factura_nueva_id')->index();
            $table->string('usuario')->nullable();
            $table->string('motivo', 500);
            $table->json('datos_antes');
            $table->json('datos_despues');
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('factura_modificaciones');
    }
}
