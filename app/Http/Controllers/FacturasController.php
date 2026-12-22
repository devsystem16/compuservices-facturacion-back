<?php

namespace App\Http\Controllers;

use App\Models\Clientes;
use App\Models\Facturas;
use App\Models\Detalles;
use App\Models\Creditos;
use App\Models\FormaPago;
use App\Models\FormaPagoFactura;
use App\Models\Periodo;
use App\Models\Productos;
use Illuminate\Http\Request;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Exception;
use App\Services\Sri\SriService;
use App\Services\KardexService;
use App\Services\FacturaService;
use App\Services\FacturaException;
use Illuminate\Support\Facades\Cache;

class FacturasController extends Controller
{
    protected $sriService;

    public function __construct(SriService $sriService)
    {
        $this->sriService = $sriService;
    }
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        return Facturas::all();
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {




        // $suma = 0;
        // foreach ($request->formasPago as $formasPago) {
        //     $suma +=   $formasPago["valor"];
        // }
        // if ($suma != 0)
        //     if ($request->cabecera["total"]  != $suma)
        //         return response()->json(["estado" => 400, "Message" => "El valor total de la factura $(" . $request->cabecera["total"] . ")  NO cuadra con las formas de pago $ (" . $suma . ") "], 200);


        try {
            DB::beginTransaction();
            $facturas = Facturas::create($request->cabecera);

            // Cargar todos los productos en 1 query
            $productoIds = collect($request->detalle)->pluck('producto_id')->unique();
            $productos = Productos::whereIn('id', $productoIds)->get()->keyBy('id');

            // Actualizar stock, registrar Kardex y preparar detalles para batch insert
            $detallesInsert = [];
            $now = now();
            foreach ($request->detalle as $detalle) {
                // Registrar salida en Kardex (actualiza stock automáticamente)
                KardexService::registrarSalida(
                    $detalle["producto_id"],
                    $detalle["cantidad"],
                    'Ventas',
                    "Factura #{$facturas->id}",
                    "FAC-{$facturas->id}",
                    $request->usuario ?? null,
                    $request->bodega_id ?? null
                );

                $detallesInsert[] = [
                    'factura_id' => $facturas->id,
                    'producto_id' => $detalle["producto_id"],
                    'cantidad' => $detalle["cantidad"],
                    'subtotal' => $detalle["subtotal"],
                    'precio_tipo' => $detalle["precio_tipo"],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            Detalles::insert($detallesInsert);

            // Si se envia un array de formas de pago, Guardarlas en batch
            if (!empty($request->formasPago) && is_array($request->formasPago)) {
                $formasPagoInsert = [];
                foreach ($request->formasPago as $formasPago) {
                    if ($formasPago["valor"] > 0) {
                        $formasPagoInsert[] = [
                            'factura_id' => $facturas->id,
                            'forma_pago_id' => $formasPago["id"],
                            'valor' => $formasPago["valor"],
                            'observacion' => "",
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }
                if (!empty($formasPagoInsert)) {
                    FormaPagoFactura::insert($formasPagoInsert);
                }
            } else {
                // SI no se envia un array o ninguna forma de pago. Guardarla por Defecto.
                $formaPagoDefault = FormaPago::where('default', 1)->first();
                if ($formaPagoDefault) {
                    FormaPagoFactura::create(
                        [
                            'factura_id' => $facturas->id,
                            'forma_pago_id' => $formaPagoDefault->id,
                            'valor' => $facturas->total,
                            'observacion' => ""
                        ]
                    );
                }
            }

            DB::commit();

            // SRI Process
            // $facturas->load('cliente', 'detalles.producto');

            //  $sriResponse = $this->sriService->procesarFactura($facturas);

            Cache::forget('dashboard_resumen');
            Cache::forget('dashboard_stock_bajo_5');
            return ["estado" => 200, "factura" => $facturas, "Message" => "Factura Guardada", "sri" => null];
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(["estado" => 400, "Message" => "Ocurrió un error en el servidor.", "factura" => []], 200);
        }
    }
    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        return Facturas::find($id);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        // Solo se permite editar la observación. Cambios de productos, cliente, montos o
        // formas de pago se hacen con POST api/facturas/{id}/sustituir.
        $request->validate(['observacion' => 'nullable|string|max:255']);

        $factura = Facturas::findOrFail($id);
        return DB::table('facturas')->where('id', $factura->id)->update([
            'observacion' => $request->input('observacion') ?? '',
            'fecha' => DB::raw('`fecha`'), // evita ON UPDATE current_timestamp()
            'updated_at' => now(),
        ]) >= 0;

    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        Facturas::findOrFail($id)->delete();
    }

    public function historiofacturas(Request $request, $limite)
    {
        $facturas = Facturas::with([
            'cliente:id,nombres,cedula,telefono',
            'detalles.producto:id,nombre,codigo_barra',
            'formaPagoFactura.FormaPago:id,label',
            'credito.detallesCreditos.FormaPago:id,label'
        ])
            ->orderBy('created_at', 'desc')
            ->take($limite)
            ->get();

        $reporte = $facturas->map(function ($factura) {
            return [
                'factura' => [
                    'id' => $factura->id,
                    'cliente' => $factura->cliente->nombres ?? null,
                    'fecha' => $factura->fecha,
                    'subtotal' => $factura->subtotal,
                    'iva' => $factura->iva,
                    'total' => $factura->total,
                    'observacion' => $factura->observacion,
                    'estado' => $factura->estado,
                    'es_credito' => (bool) $factura->es_credito,
                    'cliente_id' => $factura->cliente_id,
                    'cedula' => $factura->cliente->cedula ?? null,
                    'telefono' => $factura->cliente->telefono ?? null,
                    'periodo_id' => $factura->periodo_id,
                    'fecha_limite_credito' => $factura->credito->fecha_limite ?? null,
                    'factura_origen_id' => $factura->factura_origen_id,
                    'factura_sustituta_id' => $factura->factura_sustituta_id,
                    'motivo_anulacion' => $factura->motivo_anulacion,
                    'detalles' => $factura->detalles->map(function ($detalle) {
                        return [
                            'id' => $detalle->id,
                            'producto' => $detalle->producto->nombre ?? null,
                            'idProducto' => $detalle->producto_id,
                            'codigo_barra' => $detalle->producto->codigo_barra ?? null,
                            'cantidad' => $detalle->cantidad,
                            'subtotal' => $detalle->subtotal,
                            'precio_tipo' => $detalle->precio_tipo,
                        ];
                    }),
                    'formasPago' => $factura->es_credito && $factura->credito
                        ? $factura->credito->detallesCreditos->map(function ($dc) {
                            return [
                                'id' => $dc->id,
                                'forma_pago_id' => $dc->forma_pago_id,
                                'valor' => $dc->abono,
                                'fecha' => $dc->fecha,
                                'comentario' => $dc->comentario,
                                'descripcionFormaPago' => $dc->FormaPago->label ?? null,
                            ];
                        })
                        : $factura->formaPagoFactura->map(function ($fp) {
                            return [
                                'id' => $fp->id,
                                'factura_id' => $fp->factura_id,
                                'forma_pago_id' => $fp->forma_pago_id,
                                'valor' => $fp->valor,
                                'fecha' => null,
                                'comentario' => $fp->observacion,
                                'descripcionFormaPago' => $fp->FormaPago->label ?? null,
                            ];
                        }),
                ]
            ];
        });

        return $reporte->values();
    }


    public function reimpresion($id)
    {
        $reporte = [];

        $facturas = Facturas::select(
            'facturas.id',
            'facturas.cliente_id',
            'facturas.fecha',
            'facturas.subtotal',
            'facturas.iva',
            'facturas.total',
            'facturas.observacion',
            'facturas.es_credito',
            'facturas.fecha',
            'facturas.estado',
            'facturas.impuesto',
        )
            ->where('facturas.id', '=', $id)
            ->orderBy('facturas.created_at', 'desc')
            ->first();

        $cliente = Clientes::select('cedula', 'nombres', 'telefono', 'direccion')
            ->where('id', $facturas->cliente_id)->first();


        $totales = ["subtotal" => $facturas->subtotal, "iva" => $facturas->iva, "total" => $facturas->total, "observaciones" => $facturas->observacion];

        $detalle = Detalles::select(
            'detalles.id',
            'productos.nombre as producto',
            'detalles.cantidad',
            'detalles.subtotal as total',
            'detalles.precio_tipo',
            'productos.id as idProducto',
            'productos.precio_publico',
            'productos.precio_tecnico',
            'productos.precio_distribuidor'
        )
            ->join('productos', 'productos.id', 'detalles.producto_id')
            ->where('factura_id', $facturas->id)->get();

        $facturas->detalles = $detalle;
        $facturas->cliente = $cliente;
        $facturas->totales = $totales;
        array_push($reporte, [
            'factura' => $facturas
        ]);



        return $reporte[0];
    }


    public function anularFactura(Request $request)
    {
        $factura = Facturas::findOrFail($request->idFactura);

        try {
            app(FacturaService::class)->anular($factura, $request->motivo ?: null);
        } catch (FacturaException $e) {
            return ["codigo" => 203, "mensaje" => $e->getMessage()];
        } catch (Exception $e) {
            \Log::error("Error anulando factura #{$factura->id}: " . $e->getMessage());
            return ["codigo" => 500, "mensaje" => "Error al anular la factura."];
        }

        return ["codigo" => 200, "mensaje" => "Factura Anulada correctamente."];
    }

    /**
     * POST api/facturas/{id}/sustituir
     * Modifica una factura: anula la original y crea una nueva con la misma fecha y período.
     * Body: igual a POST api/facturas (cabecera, detalle, formasPago) + motivo (+ usuario, bodega_id).
     */
    public function sustituir($id, Request $request)
    {
        try {
            $nueva = app(FacturaService::class)->sustituir((int) $id, $request->only([
                'cabecera', 'detalle', 'formasPago', 'motivo', 'usuario', 'bodega_id',
            ]));

            return response()->json([
                "estado" => 200,
                "Message" => "Factura #{$id} modificada. Nueva factura #{$nueva->id}.",
                "factura" => $nueva,
            ], 200);
        } catch (FacturaException $e) {
            return response()->json(["estado" => $e->getCode() ?: 400, "Message" => $e->getMessage(), "factura" => []], 200);
        } catch (Exception $e) {
            \Log::error("Error sustituyendo factura #{$id}: " . $e->getMessage());
            return response()->json(["estado" => 500, "Message" => "Ocurrió un error en el servidor.", "factura" => []], 200);
        }
    }

    public function historiofacturasFilter(Request $request)
    {
        $facturas = Facturas::with([
            'cliente:id,nombres,cedula,telefono',
            'detalles.producto:id,nombre,codigo_barra',
            'formaPagoFactura.FormaPago:id,label',
            'credito.detallesCreditos.FormaPago:id,label'
        ])
            ->whereHas('cliente', function ($query) use ($request) {
                $searchTerms = explode(' ', $request->filter);
                foreach ($searchTerms as $term) {
                    $query->where(function ($q) use ($term) {
                        $q->where('nombres', 'LIKE', '%' . $term . '%')
                            ->orWhere('cedula', 'LIKE', '%' . $term . '%');
                    });
                }
            })
            ->orWhere(function ($query) use ($request) {
                $query->where('facturas.id', 'LIKE', '%' . $request->filter . '%');
            })
            ->orderBy('created_at', 'desc')
            ->take($request->limite)
            ->get();

        $reporte = $facturas->map(function ($factura) {
            return [
                'factura' => [
                    'id' => $factura->id,
                    'cliente' => $factura->cliente->nombres ?? null,
                    'fecha' => $factura->fecha,
                    'subtotal' => $factura->subtotal,
                    'iva' => $factura->iva,
                    'total' => $factura->total,
                    'observacion' => $factura->observacion,
                    'estado' => $factura->estado,
                    'es_credito' => (bool) $factura->es_credito,
                    'cliente_id' => $factura->cliente_id,
                    'cedula' => $factura->cliente->cedula ?? null,
                    'telefono' => $factura->cliente->telefono ?? null,
                    'periodo_id' => $factura->periodo_id,
                    'fecha_limite_credito' => $factura->credito->fecha_limite ?? null,
                    'factura_origen_id' => $factura->factura_origen_id,
                    'factura_sustituta_id' => $factura->factura_sustituta_id,
                    'motivo_anulacion' => $factura->motivo_anulacion,
                    'detalles' => $factura->detalles->map(function ($detalle) {
                        return [
                            'id' => $detalle->id,
                            'producto' => $detalle->producto->nombre ?? null,
                            'idProducto' => $detalle->producto_id,
                            'codigo_barra' => $detalle->producto->codigo_barra ?? null,
                            'cantidad' => $detalle->cantidad,
                            'subtotal' => $detalle->subtotal,
                            'precio_tipo' => $detalle->precio_tipo,
                        ];
                    }),
                    'formasPago' => $factura->es_credito && $factura->credito
                        ? $factura->credito->detallesCreditos->map(function ($dc) {
                            return [
                                'id' => $dc->id,
                                'forma_pago_id' => $dc->forma_pago_id,
                                'valor' => $dc->abono,
                                'fecha' => $dc->fecha,
                                'comentario' => $dc->comentario,
                                'descripcionFormaPago' => $dc->FormaPago->label ?? null,
                            ];
                        })
                        : $factura->formaPagoFactura->map(function ($fp) {
                            return [
                                'id' => $fp->id,
                                'factura_id' => $fp->factura_id,
                                'forma_pago_id' => $fp->forma_pago_id,
                                'valor' => $fp->valor,
                                'fecha' => null,
                                'comentario' => $fp->observacion,
                                'descripcionFormaPago' => $fp->FormaPago->label ?? null,
                            ];
                        }),
                ]
            ];
        });

        return $reporte->values();
    }


    public function actualizarFormasPago($id, Request $request)
    {
        try {
            $factura = Facturas::find($id);

            if (!$factura) {
                return response()->json(["estado" => 404, "mensaje" => "Factura no encontrada."], 200);
            }

            if ($factura->estado === 'Anulada') {
                return response()->json(["estado" => 400, "mensaje" => "No se puede modificar una factura anulada."], 200);
            }

            $formasPago = $request->formasPago;

            if (!is_array($formasPago) || empty($formasPago)) {
                return response()->json(["estado" => 400, "mensaje" => "Debe enviar al menos una forma de pago."], 200);
            }

            $sumaFormasPago = collect($formasPago)->sum('valor');

            if (round($sumaFormasPago, 2) != round($factura->total, 2)) {
                return response()->json([
                    "estado" => 400,
                    "mensaje" => "La suma de las formas de pago ($" . number_format($sumaFormasPago, 2) . ") no coincide con el total de la factura ($" . number_format($factura->total, 2) . ")."
                ], 200);
            }

            DB::beginTransaction();

            // Soft delete las formas de pago existentes
            FormaPagoFactura::where('factura_id', $factura->id)->delete();

            // Insertar las nuevas formas de pago
            $now = now();
            $formasPagoInsert = [];
            foreach ($formasPago as $fp) {
                if ($fp['valor'] > 0) {
                    $formasPagoInsert[] = [
                        'factura_id' => $factura->id,
                        'forma_pago_id' => $fp['forma_pago_id'],
                        'valor' => $fp['valor'],
                        'observacion' => '',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if (!empty($formasPagoInsert)) {
                FormaPagoFactura::insert($formasPagoInsert);
            }

            DB::commit();

            // Recargar las formas de pago actualizadas
            $formasPagoActualizadas = FormaPagoFactura::where('factura_id', $factura->id)
                ->with('FormaPago:id,label')
                ->get()
                ->map(function ($fp) {
                    return [
                        'id' => $fp->id,
                        'factura_id' => $fp->factura_id,
                        'forma_pago_id' => $fp->forma_pago_id,
                        'valor' => $fp->valor,
                        'observacion' => $fp->observacion,
                        'descripcionFormaPago' => $fp->FormaPago->label ?? null,
                    ];
                });

            return response()->json([
                "estado" => 200,
                "mensaje" => "Formas de pago actualizadas correctamente.",
                "formasPago" => $formasPagoActualizadas
            ], 200);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(["estado" => 500, "mensaje" => "Error al actualizar las formas de pago."], 200);
        }
    }

    /**
     * Convierte una factura de contado (cerrada) en una factura a crédito.
     * - Crea el registro en `creditos` por el total de la factura (saldo = total).
     * - Elimina (soft delete) las formas de pago de contado de la factura.
     * - Marca la factura como es_credito = 1, credito_id, estado = 'credito'.
     *
     * Body: { fecha_limite?: 'Y-m-d' }  (por defecto: hoy + 30 días)
     */
    public function convertirACredito($id, Request $request)
    {
        $factura = Facturas::find($id);

        if (!$factura) {
            return response()->json(["estado" => 404, "mensaje" => "Factura no encontrada."], 200);
        }
        if (strtolower($factura->estado) === 'anulada') {
            return response()->json(["estado" => 400, "mensaje" => "No se puede convertir una factura anulada."], 200);
        }
        if ($factura->es_credito || $factura->credito_id > 0) {
            return response()->json(["estado" => 400, "mensaje" => "La factura ya es un crédito."], 200);
        }

        $total = round((float) $factura->total, 2);
        $fechaLimite = $request->fecha_limite ?: now()->addDays(30)->format('Y-m-d');

        $periodoActivo = Periodo::where('estado', 'Abierto')->first();
        $idPeriodo = $periodoActivo ? $periodoActivo->id : -1;

        try {
            DB::beginTransaction();

            $credito = Creditos::create([
                'cliente_id' => $factura->cliente_id,
                'fecha' => now()->format('Y-m-d H:i:s'),
                'fecha_limite' => $fechaLimite,
                'detalle' => $factura->observacion ?: "CREDITO - Factura #{$factura->id}",
                'total' => $total,
                'saldo' => $total,
                'periodo_id' => $idPeriodo,
            ]);

            // Las formas de pago de contado ya no aplican: el cobro se controla por abonos.
            FormaPagoFactura::where('factura_id', $factura->id)->delete();

            $factura->es_credito = 1;
            $factura->credito_id = $credito->id;
            $factura->estado = 'credito';
            $factura->save();

            DB::commit();

            Cache::forget('dashboard_resumen');
            Cache::forget('dashboard_creditos_pendientes');

            return response()->json([
                "estado" => 200,
                "mensaje" => "Factura #{$factura->id} convertida a crédito.",
                "credito" => $credito
            ], 200);
        } catch (Exception $e) {
            DB::rollBack();
            \Log::error("Error convirtiendo factura #{$id} a crédito: " . $e->getMessage());
            return response()->json(["estado" => 500, "mensaje" => "Error al convertir la factura a crédito: " . $e->getMessage()], 200);
        }
    }

    public function reporteDiario()
    {
        $reporteDiario = DB::select(' call reporteDiario();');




        // $facturas = Facturas::select('facturas.id', 'facturas.observacion', 'detalles.cantidad', 'detalles.subtotal',  'productos.nombre as producto', 'detalles.precio_tipo',)
        //     ->join('detalles', 'detalles.factura_id', '=', 'facturas.id')
        //     ->join('productos', 'productos.id', '=', 'detalles.producto_id')
        //     ->get();


        $productosStock = Productos::select(
            'id',
            'nombre',
            'descripcion',
            'precio_publico',
            'precio_tecnico',
            'precio_compra',
            'precio_distribuidor',
            'codigo_barra',
            'stock'
        )
            ->orderBy('updated_at', 'desc')
            ->where('stock', '<=', 2)
            ->get();


        $clientes = DB::table('clientes as c')
            ->selectRaw('count(*) as cantidadclientes')
            ->where('deleted_at', '=', null)
            ->first();


        $date = Carbon::now();
        $fecha_hoy = Carbon::parse($date->toDateTimeString())->format('Y-m-d');


        $creditos = Creditos::where('creditos.saldo', '>', 0)
            ->select(DB::raw('count(*) as totalCreditos'))
            ->first();


        // $periodoActivo = Periodo::where('estado', 'Abierto')->first();
        $idPeriodo = -1;
        try {
            $periodoActivo = Periodo::where('estado', 'Abierto')->firstOrFail();
            $idPeriodo = $periodoActivo->id;
        } catch (Exception $e) {
            $idPeriodo = -1;
        }

        // $facturas = Facturas::where('fecha', '>=', $fecha_hoy)
        $facturas = Facturas::where('periodo_id', '=', $idPeriodo)
            ->select(DB::raw('count(*) as NumeroFacturas'))
            ->where('estado', '=', 'cerrada')
            ->first();


        $totalVentas = collect($reporteDiario)->sum('valor');


        return ["estado" => 200, "productosStockBajo" => $productosStock, "NumeroCreditos" => $creditos->totalCreditos, "NumeroFacturas" => $facturas->NumeroFacturas, "clientes" => $clientes->cantidadclientes, "totalVendido" => $totalVentas, "desglose" => $reporteDiario];
    }
}
