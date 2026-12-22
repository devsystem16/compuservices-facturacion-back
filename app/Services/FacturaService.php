<?php

namespace App\Services;

use App\Models\AsientoContable;
use App\Models\Creditos;
use App\Models\DetalleCreditos;
use App\Models\Detalles;
use App\Models\FacturaModificacion;
use App\Models\Facturas;
use App\Models\FormaPago;
use App\Models\FormaPagoFactura;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lógica de anulación y sustitución (modificación) de facturas.
 * Ver Requerimientos/SPEC_Modificar_Factura.md (repo frontend).
 */
class FacturaService
{
    protected $asientos;

    public function __construct(AsientoContableService $asientos)
    {
        $this->asientos = $asientos;
    }

    /**
     * Anula una factura dentro de una transacción.
     *
     * - Devuelve stock vía Kardex.
     * - Si es crédito: elimina (soft) el crédito y, salvo $conservarAbonos, sus abonos.
     * - Si tiene asiento contable contabilizado, genera el asiento de anulación
     *   con la fecha de la factura.
     * - Nunca modifica `facturas.fecha`.
     *
     * @throws FacturaException
     */
    public function anular(Facturas $factura, ?string $motivo = null, array $opciones = []): Facturas
    {
        $conservarAbonos = $opciones['conservarAbonos'] ?? false;
        $refKardex = $opciones['refKardex'] ?? "ANUL-FAC-{$factura->id}";
        $detalleKardex = $opciones['detalleKardex'] ?? "Anulación Factura #{$factura->id}";

        return DB::transaction(function () use ($factura, $motivo, $conservarAbonos, $refKardex, $detalleKardex) {
            $factura = Facturas::lockForUpdate()->findOrFail($factura->id);

            if ($factura->estado === 'Anulada') {
                throw new FacturaException('Factura ya se encuentra anulada');
            }

            $fechaFactura = Carbon::parse($factura->getRawOriginal('fecha'));

            if ($factura->es_credito && $factura->credito_id > 0) {
                if (!$conservarAbonos) {
                    DetalleCreditos::where('credito_id', $factura->credito_id)->delete();
                }
                Creditos::where('id', $factura->credito_id)->delete();
            }

            $this->actualizarSinTocarFecha($factura->id, [
                'estado' => 'Anulada',
                'motivo_anulacion' => $motivo,
                'fecha_anulacion' => now(),
            ]);

            foreach (Detalles::where('factura_id', $factura->id)->get() as $detalle) {
                KardexService::registrarEntrada(
                    $detalle->producto_id,
                    $detalle->cantidad,
                    'Ventas',
                    $detalleKardex,
                    $refKardex
                );
            }

            $this->anularAsiento($factura, $fechaFactura->toDateString());

            $this->limpiarCache();

            return $factura->fresh();
        });
    }

    /**
     * Sustituye (modifica) una factura: anula la original y crea una nueva con
     * la MISMA fecha y el MISMO período de la original. Todo en una transacción.
     *
     * $data = [
     *   'cabecera'    => [cliente_id, subtotal, iva, total, observacion, es_credito, fecha_limite?],
     *   'detalle'     => [[producto_id, cantidad, subtotal, precio_tipo], ...],
     *   'formasPago'  => [[id, valor], ...]   // contado: pagos; crédito: abonos inmediatos
     *   'motivo'      => string,
     *   'usuario'     => string|null,
     *   'bodega_id'   => int|null,
     * ]
     *
     * @throws FacturaException
     */
    public function sustituir(int $idOriginal, array $data): Facturas
    {
        $cabecera = $data['cabecera'] ?? [];
        $detalle = $data['detalle'] ?? [];
        $formasPago = is_array($data['formasPago'] ?? null) ? $data['formasPago'] : [];
        $motivo = trim((string) ($data['motivo'] ?? ''));
        $usuario = $data['usuario'] ?? null;
        $bodegaId = $data['bodega_id'] ?? null;

        if ($motivo === '') {
            throw new FacturaException('Debe indicar el motivo de la modificación.');
        }
        if (empty($detalle)) {
            throw new FacturaException('La factura debe tener al menos un producto.');
        }
        if (empty($cabecera['cliente_id'])) {
            throw new FacturaException('Seleccione un cliente.');
        }

        // Contado con formas de pago declaradas: deben cuadrar con el total
        // (si no se declara ninguna, se usa la forma de pago por defecto por el total).
        if (empty($cabecera['es_credito'])) {
            $sumaPagos = round(collect($formasPago)->sum(function ($fp) {
                return (float) ($fp['valor'] ?? 0);
            }), 2);
            $total = round((float) ($cabecera['total'] ?? 0), 2);
            if ($sumaPagos > 0 && $sumaPagos != $total) {
                throw new FacturaException(
                    'La suma de las formas de pago ($' . number_format($sumaPagos, 2) .
                    ') no coincide con el total de la factura ($' . number_format($total, 2) . '). Ajuste las formas de pago.'
                );
            }
        }

        return DB::transaction(function () use ($idOriginal, $cabecera, $detalle, $formasPago, $motivo, $usuario, $bodegaId) {
            $original = Facturas::lockForUpdate()->find($idOriginal);

            if (!$original) {
                throw new FacturaException('Factura no encontrada.', 404);
            }
            if ($original->estado === 'Anulada') {
                throw new FacturaException('No se puede modificar una factura anulada.');
            }

            $fechaOriginal = $original->getRawOriginal('fecha');
            $limite = now()->subDays(Facturas::DIAS_MAX_MODIFICACION)->startOfDay();
            if (Carbon::parse($fechaOriginal)->lt($limite)) {
                throw new FacturaException('Solo se pueden modificar facturas de los últimos ' . Facturas::DIAS_MAX_MODIFICACION . ' días.');
            }

            $antes = $this->snapshot($original);
            $esCreditoNuevo = !empty($cabecera['es_credito']);
            $creditoOriginalId = ($original->es_credito && $original->credito_id > 0) ? $original->credito_id : null;

            // 1. Anular la original. Si la nueva es crédito, los abonos se conservan para trasladarlos.
            $this->anular($original, $motivo, [
                'conservarAbonos' => $esCreditoNuevo,
                'refKardex' => "SUST-FAC-{$original->id}",
                'detalleKardex' => "Sustitución (modificación) Factura #{$original->id}",
            ]);

            // 2. Crear la nueva con la fecha y el período de la original.
            $total = round((float) $cabecera['total'], 2);
            $nueva = Facturas::create([
                'cliente_id' => $cabecera['cliente_id'],
                'fecha' => $fechaOriginal,
                'subtotal' => $cabecera['subtotal'],
                'iva' => $cabecera['iva'],
                'total' => $total,
                'observacion' => $cabecera['observacion'] ?? '',
                'es_credito' => $esCreditoNuevo ? 1 : 0,
                'credito_id' => -1,
                'estado' => $esCreditoNuevo ? 'credito' : 'cerrada',
                'periodo_id' => $original->periodo_id,
                'factura_origen_id' => $original->id,
            ]);

            $this->registrarDetalles($nueva, $detalle, $usuario, $bodegaId, $original->id);

            if ($esCreditoNuevo) {
                $this->crearCreditoSustituto($nueva, $cabecera, $formasPago, $creditoOriginalId, $original);
            } else {
                $this->registrarFormasPago($nueva, $formasPago);
            }

            // 3. Enlazar original -> nueva.
            $this->actualizarSinTocarFecha($original->id, ['factura_sustituta_id' => $nueva->id]);

            // 4. Historial.
            $nueva = $nueva->fresh();
            FacturaModificacion::create([
                'factura_origen_id' => $original->id,
                'factura_nueva_id' => $nueva->id,
                'usuario' => $usuario,
                'motivo' => $motivo,
                'datos_antes' => $antes,
                'datos_despues' => $this->snapshot($nueva),
            ]);

            $this->limpiarCache();

            return $nueva;
        });
    }

    // ------------------------------------------------------------------

    protected function registrarDetalles(Facturas $factura, array $detalle, $usuario, $bodegaId, int $idOriginal): void
    {
        $now = now();
        $insert = [];
        foreach ($detalle as $d) {
            KardexService::registrarSalida(
                $d['producto_id'],
                $d['cantidad'],
                'Ventas',
                "Factura #{$factura->id} (sustituye a #{$idOriginal})",
                "FAC-{$factura->id}",
                $usuario,
                $bodegaId
            );
            $insert[] = [
                'factura_id' => $factura->id,
                'producto_id' => $d['producto_id'],
                'cantidad' => $d['cantidad'],
                'subtotal' => $d['subtotal'],
                'precio_tipo' => $d['precio_tipo'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        Detalles::insert($insert);
    }

    /** Igual que FacturasController::store: si no hay formas de pago, usa la forma de pago por defecto. */
    protected function registrarFormasPago(Facturas $factura, array $formasPago): void
    {
        $now = now();
        $insert = [];
        foreach ($formasPago as $fp) {
            if (($fp['valor'] ?? 0) > 0) {
                $insert[] = [
                    'factura_id' => $factura->id,
                    'forma_pago_id' => $fp['id'],
                    'valor' => $fp['valor'],
                    'observacion' => '',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (!empty($insert)) {
            FormaPagoFactura::insert($insert);
            return;
        }

        $default = FormaPago::where('default', 1)->first();
        if ($default) {
            FormaPagoFactura::create([
                'factura_id' => $factura->id,
                'forma_pago_id' => $default->id,
                'valor' => $factura->total,
                'observacion' => '',
            ]);
        }
    }

    /**
     * Crea el crédito de la factura nueva con fecha/período de la original,
     * traslada los abonos del crédito original y registra abonos inmediatos.
     */
    protected function crearCreditoSustituto(Facturas $nueva, array $cabecera, array $formasPago, ?int $creditoOriginalId, Facturas $original): void
    {
        $fechaOriginal = $original->getRawOriginal('fecha');
        $creditoOriginal = $creditoOriginalId ? Creditos::withTrashed()->find($creditoOriginalId) : null;

        $credito = Creditos::create([
            'cliente_id' => $nueva->cliente_id,
            'fecha' => $fechaOriginal,
            'fecha_limite' => $cabecera['fecha_limite'] ?? ($creditoOriginal->fecha_limite ?? Carbon::parse($fechaOriginal)->addDays(30)->toDateString()),
            'detalle' => ($cabecera['observacion'] ?? '') !== '' ? $cabecera['observacion'] : 'CREDITO',
            'total' => $nueva->total,
            'saldo' => $nueva->total,
            'periodo_id' => $original->periodo_id,
        ]);

        if ($creditoOriginalId) {
            DetalleCreditos::where('credito_id', $creditoOriginalId)->update(['credito_id' => $credito->id]);
        }

        foreach ($formasPago as $fp) {
            if (($fp['valor'] ?? 0) > 0) {
                DetalleCreditos::create([
                    'credito_id' => $credito->id,
                    'abono' => $fp['valor'],
                    'fecha' => Carbon::parse($fechaOriginal)->toDateString(),
                    'forma_pago_id' => $fp['id'],
                    'comentario' => 'Abono-inmediato',
                    'periodo_id' => $original->periodo_id,
                ]);
            }
        }

        $abonado = round((float) DetalleCreditos::where('credito_id', $credito->id)->sum('abono'), 2);
        $saldo = round($nueva->total - $abonado, 2);

        if ($saldo < 0) {
            throw new FacturaException(
                'Los abonos del crédito ($' . number_format($abonado, 2) . ') superan el nuevo total ($' . number_format($nueva->total, 2) . ').'
            );
        }

        $credito->saldo = $saldo;
        $credito->save();

        $this->actualizarSinTocarFecha($nueva->id, [
            'credito_id' => $credito->id,
            'estado' => $saldo == 0 ? 'credito (PAGADO)' : 'credito',
        ]);
    }

    /** Genera el asiento de anulación si la factura tiene un asiento contabilizado y aún no fue revertido. */
    protected function anularAsiento(Facturas $factura, string $fecha): void
    {
        $base = AsientoContable::where('referencia_tipo', 'factura')->where('referencia_id', $factura->id);

        $tieneAsiento = (clone $base)->whereIn('tipo', ['venta', 'credito'])->where('estado', 'contabilizado')->exists();
        $yaAnulado = (clone $base)->where('tipo', 'anulacion')->exists();

        if ($tieneAsiento && !$yaAnulado) {
            $this->asientos->desdeAnulacionFactura($factura, null, $fecha);
        }
    }

    /**
     * UPDATE que reasigna `fecha` a sí misma: aunque la columna aún tenga
     * ON UPDATE current_timestamp(), MySQL/MariaDB no la sobrescribe.
     */
    protected function actualizarSinTocarFecha(int $id, array $valores): void
    {
        $valores['fecha'] = DB::raw('`fecha`');
        $valores['updated_at'] = now();
        DB::table('facturas')->where('id', $id)->update($valores);
    }

    protected function snapshot(Facturas $factura): array
    {
        $data = $factura->only([
            'id', 'cliente_id', 'subtotal', 'iva', 'total', 'observacion',
            'estado', 'es_credito', 'credito_id', 'periodo_id',
        ]);
        $data['fecha'] = $factura->getRawOriginal('fecha');
        $data['detalles'] = Detalles::where('factura_id', $factura->id)
            ->get(['producto_id', 'cantidad', 'subtotal', 'precio_tipo'])->toArray();
        $data['formasPago'] = FormaPagoFactura::where('factura_id', $factura->id)
            ->get(['forma_pago_id', 'valor'])->toArray();
        if ($factura->es_credito && $factura->credito_id > 0) {
            $data['abonos'] = DetalleCreditos::withTrashed()->where('credito_id', $factura->credito_id)
                ->get(['id', 'abono', 'fecha', 'forma_pago_id', 'comentario'])->toArray();
        }
        return $data;
    }

    protected function limpiarCache(): void
    {
        Cache::forget('dashboard_resumen');
        Cache::forget('dashboard_stock_bajo_5');
        Cache::forget('dashboard_creditos_pendientes');
    }
}
