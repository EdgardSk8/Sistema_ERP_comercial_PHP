<?php

namespace App\Http\Controllers;

use App\Models\Caja;
use App\Models\Compra;
use App\Models\Cuenta;
use App\Models\DetalleCompra;
use App\Models\GastoCompra;
use App\Models\LoteInventario;
use App\Models\Medida;
use App\Models\MetodoPago;
use App\Models\MovimientoCaja;
use App\Models\MovimientoCuenta;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\ProductoVariacion;
use App\Models\Proveedor;
use App\Models\Talla;
use App\Models\TipoFactura;
use App\Models\TipoGasto;
use App\Models\TipoTalla;
use App\Models\VariacionTalla;
use App\Services\CosteoInventarioService;
use App\Support\Busqueda;
use App\Support\CacheVariaciones;
use App\Support\DataTableServidor;
use App\Support\SkuVariacion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class CompraController extends Controller
{
    private const TALLAS_CALZADO_COMPRA = ['36', '37', '38', '39', '40', '41', '42', '43', '44'];

    /*  ╔═══════════ Registrar Compra ════════════╗
        ╚═════════════════════════════════════════╝ */
    public function RegistrarCompra(Request $request)
    {
        DB::beginTransaction();

        try {
            // =====================
            // 1️⃣ VALIDACIÓN
            // =====================
            $validator = Validator::make($request->all(), [
                'proveedor' => 'required|exists:proveedores,id_proveedor',
                'metodo_pago' => 'nullable|exists:metodos_pago,id_metodo_pago',
                'tipo_factura' => 'nullable|exists:tipos_factura,id_tipo_factura',
                'caja' => 'nullable|exists:cajas,id_caja',
                'cuenta' => 'nullable|exists:cuentas,id_cuenta',
                'carrito' => 'required|array|min:1',
                'carrito.*.id' => 'required|exists:productos,id_producto',
                'carrito.*.id_variacion_talla' => 'nullable|exists:variacion_tallas,id_variacion_talla',
                'carrito.*.id_variacion' => 'nullable|integer|exists:producto_variaciones,id_variacion',
                'carrito.*.id_talla' => 'nullable|integer|exists:tallas,id_talla',
                'carrito.*.cantidad' => 'required|numeric|min:1',
                'carrito.*.precio' => 'required|numeric|min:0',
                'gastos' => 'nullable|array',
                'gastos.*.id_tipo_gasto' => 'required|exists:tipo_gasto,id_tipo_gasto',
                'gastos.*.monto' => 'required|numeric|min:0.01',
                'gastos.*.descripcion' => 'nullable|string|max:200',
            ]);

            if ($validator->fails()) {
                // Para toast, devolvemos solo el primer error o un mensaje general
                $mensaje = $validator->errors()->first() ?? 'Datos inválidos';
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'mensaje' => $mensaje,
                ], 422);
            }

            foreach ($request->input('carrito', []) as $item) {
                $idVariacion = $item['id_variacion'] ?? null;
                $idTalla = $item['id_talla'] ?? null;
                $tieneVariacion = $idVariacion !== null && $idVariacion !== '';
                $tieneTalla = $idTalla !== null && $idTalla !== '';

                if ($tieneVariacion !== $tieneTalla) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'mensaje' => 'La talla nueva debe incluir su variación y su talla.',
                    ], 422);
                }
            }

            // =====================
            // 2️⃣ VALIDAR FUENTE DE PAGO
            // =====================
            $usaCaja = $request->filled('caja');
            $usaCuenta = $request->filled('cuenta');

            if (! $usaCaja && ! $usaCuenta) {
                return response()->json(['success' => false, 'mensaje' => 'Debe seleccionar caja o cuenta'], 422);
            }

            if ($usaCaja && $usaCuenta) {
                return response()->json(['success' => false, 'mensaje' => 'No puede pagar con caja y cuenta al mismo tiempo'], 422);
            }

            // =====================
            // 3️⃣ CALCULAR SUBTOTAL Y TOTAL
            // =====================
            $subtotalGeneral = 0;
            foreach ($request->carrito as $item) {
                $producto = Producto::find($item['id']);
                if (! $producto) {
                    return response()->json(['success' => false, 'mensaje' => 'Producto no encontrado: '.$item['id']], 422);
                }
                $subtotalGeneral += $item['precio'] * $item['cantidad'];
            }

            $descuento = (float) ($request->descuento ?? 0);
            $impuesto = (float) ($request->impuesto ?? 0);

            // 🚚 Gastos adicionales de la compra (transporte, comida, etc.).
            // Se suman al total pagado y luego se prorratean al costo real.
            $gastosCompra = collect($request->input('gastos', []))
                ->map(fn ($gasto) => [
                    'id_tipo_gasto' => (int) $gasto['id_tipo_gasto'],
                    'descripcion_gasto_compra' => $gasto['descripcion'] ?? null,
                    'monto_gasto_compra' => round((float) $gasto['monto'], 2),
                ]);

            $totalGastos = round((float) $gastosCompra->sum('monto_gasto_compra'), 2);

            $totalCalculado = round($subtotalGeneral - $descuento + $impuesto + $totalGastos, 2);

            if ($totalCalculado < 0) {
                return response()->json(['success' => false, 'mensaje' => 'Total inválido'], 422);
            }

            // =====================
            // 4️⃣ CREAR COMPRA
            // =====================
            $compra = Compra::create([
                'numero_factura_compra' => $request->numero_factura,
                'id_proveedor' => $request->proveedor,
                'id_usuario' => session('usuario.id'),
                'id_caja' => $usaCaja ? $request->caja : null,
                'id_cuenta' => $usaCuenta ? $request->cuenta : null,
                'id_metodo_pago' => $request->metodo_pago,
                'id_tipo_factura' => $request->tipo_factura,
                'subtotal_compra' => $subtotalGeneral,
                'descuento_compra' => $descuento,
                'impuesto_compra' => $impuesto,
                'gastos_compra' => $totalGastos,
                'total_compra' => $totalCalculado,
            ]);

            // =====================
            // 4️⃣.b GASTOS ADICIONALES DE LA COMPRA
            // =====================
            foreach ($gastosCompra as $gasto) {
                GastoCompra::create([
                    'id_compra' => $compra->id_compra,
                    ...$gasto,
                ]);
            }

            // =====================
            // 5️⃣ DETALLES, STOCK Y KARDEX
            // =====================
            $seActualizoInventarioVariacion = false;
            $tipoTallaCalzadoId = null;

            foreach ($request->carrito as $item) {
                $producto = Producto::where('id_producto', $item['id'])->lockForUpdate()->first();
                $cantidad = $item['cantidad'];
                $precio = $item['precio'];

                // 🚚 El gasto adicional se reparte proporcional al valor de cada
                // línea y se suma al costo unitario que entra al lote FIFO.
                $subtotalItem = (float) $precio * (float) $cantidad;
                $proporcion = $subtotalGeneral > 0 ? $subtotalItem / $subtotalGeneral : 0;
                $gastoProrrateado = round($totalGastos * $proporcion, 2);
                $costoUnitarioReal = (float) $precio + ($cantidad > 0 ? $gastoProrrateado / $cantidad : 0);

                $variacionTalla = null;
                $idVariacionTalla = $item['id_variacion_talla'] ?? null;
                $idVariacion = $item['id_variacion'] ?? null;
                $idTalla = $item['id_talla'] ?? null;

                if (! empty($idVariacionTalla)) {
                    $variacionTalla = VariacionTalla::with(['variacion', 'talla'])
                        ->where('id_variacion_talla', $idVariacionTalla)
                        ->whereHas('variacion', function ($query) use ($producto) {
                            $query->where('id_producto', $producto->id_producto)
                                ->where('estado_variacion', 1);
                        })->lockForUpdate()->first();
                    if (! $variacionTalla) {
                        throw new \DomainException('La variante seleccionada ya no está disponible.');
                    }
                } elseif ($idVariacion !== null && $idTalla !== null) {
                    $tipoTallaCalzadoId ??= $this->idTipoTallaCalzado();
                    $producto->loadMissing('categoria');

                    if (
                        $producto->sin_tallas
                        || (int) ($producto->categoria?->id_tipo_talla ?? 0) !== $tipoTallaCalzadoId
                    ) {
                        throw new \DomainException('Solo se pueden crear tallas nuevas para productos de calzado.');
                    }

                    $variacion = ProductoVariacion::where('id_variacion', $idVariacion)
                        ->where('id_producto', $producto->id_producto)
                        ->where('estado_variacion', 1)
                        ->lockForUpdate()
                        ->first();

                    if (! $variacion) {
                        throw new \DomainException('La variación seleccionada ya no está disponible.');
                    }

                    $talla = Talla::where('id_talla', $idTalla)
                        ->where('id_tipo_talla', $tipoTallaCalzadoId)
                        ->where('estado_talla', 1)
                        ->whereIn('talla', self::TALLAS_CALZADO_COMPRA)
                        ->first();

                    if (! $talla) {
                        throw new \DomainException('La talla seleccionada no está disponible para calzado.');
                    }

                    $variacionTalla = VariacionTalla::with(['variacion', 'talla'])
                        ->where('id_variacion', $variacion->id_variacion)
                        ->where('id_talla', $talla->id_talla)
                        ->lockForUpdate()
                        ->first();

                    if (! $variacionTalla) {
                        $variacionTalla = VariacionTalla::create([
                            'id_variacion' => $variacion->id_variacion,
                            'id_talla' => $talla->id_talla,
                            'stock' => 0,
                            'sku' => SkuVariacion::generar(
                                $producto->nombre_producto,
                                $variacion->color,
                                $talla->talla
                            ),
                            'precio_compra' => $producto->precio_compra,
                            'precio_venta' => $producto->precio_venta,
                        ]);
                        $variacionTalla->load(['variacion', 'talla']);
                    }
                }

                $detalleCompra = DetalleCompra::create([
                    'id_compra' => $compra->id_compra,
                    'id_producto' => $producto->id_producto,
                    'id_variacion_talla' => $variacionTalla?->id_variacion_talla,
                    'descripcion_variacion' => $variacionTalla
                        ? trim(($variacionTalla->variacion->color ?? '').' · '.($variacionTalla->talla->talla ?? 'Única'))
                        : null,
                    'sku_variacion' => $variacionTalla?->sku,
                    'cantidad_compra' => $cantidad,
                    'precio_unitario_compra' => $precio,
                    'subtotal_detalle_compra' => $precio * $cantidad,
                    'gastos_detalle_compra' => $gastoProrrateado,
                    'stock_general_actualizado' => $variacionTalla !== null,
                ]);

                // 📦 Stock: solo se mueve la existencia. El precio de compra del
                // catálogo NO se modifica (queda como referencia del usuario).
                if ($variacionTalla) {
                    $variacionTalla->increment('stock', $cantidad);
                    $producto->increment('stock_actual', $cantidad);
                    $stockResultante = $variacionTalla->fresh()->stock;
                    $seActualizoInventarioVariacion = true;
                } else {
                    $producto->increment('stock_actual', $cantidad);
                    $stockResultante = $producto->fresh()->stock_actual;
                }

                // 🧾 LOTE FIFO: la compra entra como un lote con su costo real, para
                // que al vender la ganancia use el costo verdadero de cada unidad.
                app(CosteoInventarioService::class)->registrarLote(
                    $producto->id_producto,
                    $variacionTalla?->id_variacion_talla,
                    (int) $cantidad,
                    (float) $costoUnitarioReal,
                    $detalleCompra->id_detalle_compra,
                    session('usuario.id')
                );

                // Registrar KARDEX
                MovimientoInventario::create([
                    'id_producto' => $producto->id_producto,
                    'id_variacion_talla' => $variacionTalla?->id_variacion_talla,
                    'tipo_movimiento' => 'ENTRADA',
                    'cantidad_movimiento' => $cantidad,
                    'stock_resultante' => $stockResultante,
                    'motivo_movimiento' => $variacionTalla
                        ? 'Reabastecimiento - '.trim(($variacionTalla->variacion->color ?? '').' '.($variacionTalla->talla->talla ?? 'Única'))
                        : 'Reabastecimiento de productos',
                    'id_referencia' => $compra->id_compra,
                    'tipo_referencia' => 'COMPRA',
                    'precio_unitario' => $precio,
                    'id_usuario' => session('usuario.id'),
                ]);
            }

            // VALIDACION DE MOVIMIENTO DE CAJA
            if ($usaCaja) {

                $caja = Caja::find($request->caja);

                if (! $caja) {
                    DB::rollBack();

                    return response()->json(['success' => false, 'mensaje' => 'Caja no encontrada'], 422);
                }

                // 🧮 El saldo de la caja se calcula con sus movimientos (la tabla no
                // guarda saldo): monto inicial + ingresos − salidas.
                $saldoCaja = $caja->saldo_actual;

                if ($saldoCaja < $totalCalculado) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'mensaje' => 'Saldo insuficiente en caja (disponible: C$ '.number_format($saldoCaja, 2).')',
                    ], 422);
                }

                MovimientoCaja::create([
                    'id_caja' => $caja->id_caja,
                    'tipo_movimiento_caja' => 'SALIDA',
                    'concepto_movimiento_caja' => 'Reabastecimiento de productos',
                    'monto_movimiento_caja' => $totalCalculado,
                    'id_usuario' => session('usuario.id'),
                    'id_referencia' => $compra->id_compra,
                ]);

            }

            // VALIDACION DE MOVIMIENTO DE CUENTA
            if ($usaCuenta) {

                $cuenta = Cuenta::find($request->cuenta);

                if (! $cuenta) {
                    DB::rollBack();

                    return response()->json(['success' => false, 'mensaje' => 'Cuenta no encontrada'], 422);
                }

                if ($cuenta->saldo_actual < $totalCalculado) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'mensaje' => 'Saldo insuficiente en cuenta (disponible: C$ '.number_format((float) $cuenta->saldo_actual, 2).')',
                    ], 422);
                }

                MovimientoCuenta::create([
                    'id_cuenta' => $cuenta->id_cuenta,
                    'tipo_movimiento' => 'SALIDA',
                    'monto' => $totalCalculado,
                    'descripcion' => 'Compra de productos',
                    'id_usuario' => session('usuario.id'),
                ]);

                $cuenta->decrement('saldo_actual', $totalCalculado);
            }

            /* ----------------------------------------------------------------------------------------------------- */

            DB::commit();

            if ($seActualizoInventarioVariacion) {
                CacheVariaciones::olvidarDetalle();
            }

            // =====================
            // 7️⃣ MENSAJE EXITOSO
            // =====================
            return response()->json([
                'success' => true,
                'mensaje' => 'Compra registrada correctamente',
            ]);

        } catch (\DomainException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'mensaje' => $e->getMessage(),
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error al registrar compra: '.$e->getMessage(), [
                'request' => $request->all(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'mensaje' => 'Ocurrió un error al registrar la compra: '.$e->getMessage(),
            ], 500);
        }
    }

    /*  ╔══════════ Mostrar Proveedores ══════════╗
        ╚═════════════════════════════════════════╝ */

    public function MostrarProveedoresCompras(Request $request)
    {
        try {

            // 🔍 VALIDACIÓN
            $validator = Validator::make($request->all(), [
                'q' => 'nullable|string|max:100',
                'estado' => 'nullable|boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'error' => true,
                    'mensajes' => $validator->errors(),
                ], 400);
            }

            // 🔎 CONSULTA BASE
            $query = Proveedor::query();

            // 🟢 FILTRO POR ESTADO
            if ($request->has('estado')) {
                $query->where('estado_proveedor', $request->estado);
            } else {
                // por defecto solo activos
                $query->where('estado_proveedor', 1);
            }

            // 🔍 BÚSQUEDA (Select2 usa "q")
            if ($request->filled('q')) {
                $busqueda = $request->q;

                $query->where(function ($q) use ($busqueda) {
                    Busqueda::aplicarLike($q, 'nombre_proveedor', $busqueda);
                    Busqueda::aplicarLike($q, 'ruc_proveedor', $busqueda, 'or');
                });
            }

            $proveedores = $query
                ->orderBy('nombre_proveedor', 'asc')
                ->limit(20)
                ->get();

            // 🎯 FORMATO SELECT2
            $data = $proveedores->map(function ($p) {
                return [
                    'id' => $p->id_proveedor,
                    'text' => $p->nombre_proveedor,
                ];
            });

            return response()->json([
                'success' => true,
                'total' => $data->count(),
                'data' => $data,
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'error' => true,
                'mensaje' => 'Error al obtener proveedores',
                'detalle' => $e->getMessage(),
            ], 500);
        }
    }

    /*  ╔════════ Mostrar Tipo de Factura ════════╗
        ╚═════════════════════════════════════════╝ */

    public function MostrarTiposFacturaCompras()
    {
        try {

            $tipos = TipoFactura::where('estado', 1)
                ->orderBy('nombre_tipo_factura', 'asc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $tipos,
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'error' => true,
                'mensaje' => 'Error al obtener tipos de factura',
                'detalle' => $e->getMessage(),
            ], 500);
        }
    }

    /*  ╔═════════ Mostrar Tipo de Pago ══════════╗
        ╚═════════════════════════════════════════╝ */

    public function MostrarMetodosPagoCompras()
    {
        try {

            $metodos = MetodoPago::where('estado_metodo_pago', 1)
                ->orderBy('nombre_metodo_pago', 'asc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $metodos,
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'error' => true,
                'mensaje' => 'Error al obtener métodos de pago',
                'detalle' => $e->getMessage(),
            ], 500);
        }
    }

    /*  ╔════════════ Mostrar Cuentas ════════════╗
        ╚═════════════════════════════════════════╝ */

    public function MostrarCuentasCompras()
    {
        try {
            // Trae solo las cuentas activas
            $cuentas = Cuenta::where('estado', 1)
                ->orderBy('nombre_cuenta', 'asc')
                ->get();

            // Formatea los datos para el <select>
            $data = $cuentas->map(function ($cuenta) {
                return [
                    'id' => $cuenta->id_cuenta, // valor real que se envía al backend
                    'nombre' => $cuenta->nombre_cuenta,
                    'saldo_actual' => number_format($cuenta->saldo_actual, 2),
                    'display' => "{$cuenta->nombre_cuenta} (Saldo: C$ ".number_format($cuenta->saldo_actual, 2).')',
                ];
            });

            return response()->json([
                'success' => true,
                'cuentas' => $data,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'mensaje' => 'Error al obtener cuentas',
            ], 500);
        }
    }

    /*  ╔════════════ Mostrar Medidas ════════════╗
        ╚═════════════════════════════════════════╝ */

    public function MostrarMedidasCompras()
    {
        try {

            $medidas = Medida::with('tipomedida')
                ->where('estado_medida', 1)
                ->orderBy('orden_medida', 'asc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $medidas,
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'error' => true,
                'mensaje' => 'Error al obtener medidas',
                'detalle' => $e->getMessage(),
            ], 500);
        }
    }

    /*  ╔══════════ Mostrar Tipos de Gasto ══════════╗
        ╚══════════════════════════════════════════════╝ */

    public function MostrarTiposGastoCompras()
    {
        try {

            $tipos = TipoGasto::where('estado_tipo_gasto', 1)
                ->orderBy('nombre_tipo_gasto', 'asc')
                ->get(['id_tipo_gasto', 'nombre_tipo_gasto']);

            return response()->json([
                'success' => true,
                'data' => $tipos->map(fn ($tipo) => [
                    'id' => $tipo->id_tipo_gasto,
                    'text' => $tipo->nombre_tipo_gasto,
                ]),
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'mensaje' => 'Error al obtener los tipos de gasto',
            ], 500);
        }
    }

    /*  ╔════════════ Proceso de cajas ═══════════╗
        ╚═════════════════════════════════════════╝ */

    public function procesarPagoCaja(float|int $totalCompra, int|string|null $idCompra = null)
    {
        $idUsuario = session('usuario.id');
        if (! $idUsuario) {
            throw new \Exception('Sesión no válida');
        }

        $caja = Caja::where('estado_caja', 1)
            ->where('id_usuario', $idUsuario)
            ->orderBy('fecha_apertura', 'desc')
            ->first();

        if (! $caja) {
            throw new \Exception('No tienes una caja abierta');
        }

        $ingresos = MovimientoCaja::where('id_caja', $caja->id_caja)
            ->where('tipo_movimiento_caja', 'ENTRADA')
            ->sum('monto_movimiento_caja');

        $egresos = MovimientoCaja::where('id_caja', $caja->id_caja)
            ->where('tipo_movimiento_caja', 'SALIDA')
            ->sum('monto_movimiento_caja');

        $saldoActual = $caja->monto_inicial + $ingresos - $egresos;

        if ($saldoActual < $totalCompra) {
            throw new \Exception('Saldo insuficiente en caja');
        }

        MovimientoCaja::create([
            'id_caja' => $caja->id_caja,
            'tipo_movimiento_caja' => 'SALIDA',
            'concepto_movimiento_caja' => 'Compra de productos',
            'monto_movimiento_caja' => $totalCompra,
            'id_usuario' => $idUsuario,
            'id_referencia' => $idCompra ?? null,
        ]);

        return $caja;
    }

    /*  ╔════════ Mostrar Cajas Abiertas ═════════╗
        ╚═════════════════════════════════════════╝ */

    public function MostrarCajasAbiertas(Request $request)
    {
        $idUsuario = session('usuario.id');
        $totalCompra = $request->total ?? 0; // opcional para validar si hay suficiente saldo

        $cajas = Caja::with('usuario')
            ->where('estado_caja', 1)
            ->get(); // podemos filtrar por usuario si quieres

        // Una sola consulta con los totales de todas las cajas (antes: 2 por caja).
        $totales = MovimientoCaja::whereIn('id_caja', $cajas->pluck('id_caja'))
            ->selectRaw("id_caja,
                SUM(CASE WHEN tipo_movimiento_caja = 'INGRESO' THEN monto_movimiento_caja ELSE 0 END) AS ingresos,
                SUM(CASE WHEN tipo_movimiento_caja = 'SALIDA' THEN monto_movimiento_caja ELSE 0 END) AS salidas")
            ->groupBy('id_caja')
            ->get()
            ->keyBy('id_caja');

        $data = $cajas->map(function ($caja) use ($totales): array {

            $total = $totales->get($caja->id_caja);

            $ingresos = (float) ($total->ingresos ?? 0);
            $salidas = (float) ($total->salidas ?? 0);

            $saldoActual = $caja->monto_inicial + $ingresos - $salidas;

            return [
                'id' => $caja->id_caja,
                'text' => "{$caja->usuario->nombre_completo_usuario} (Saldo: C$ ".number_format($saldoActual, 2).')',
                'saldo_actual' => $saldoActual,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /*  ╔═══════════ Mostrar Productos ═══════════╗
        ╚═════════════════════════════════════════╝ */

    public function MostrarProductosCompras(Request $request)
    {
        try {
            // 🔍 VALIDACIÓN
            $validator = Validator::make($request->all(), [
                'q' => 'nullable|string|max:150',
                'estado' => 'nullable|boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'error' => true,
                    'mensajes' => $validator->errors(),
                ], 400);
            }

            $tipoTallaCalzadoId = $this->idTipoTallaCalzado();
            $tallasCalzado = Talla::where('id_tipo_talla', $tipoTallaCalzadoId)
                ->where('estado_talla', 1)
                ->whereIn('talla', self::TALLAS_CALZADO_COMPRA)
                ->orderBy('orden_talla')
                ->get(['id_talla', 'talla']);

            // 🔎 CONSULTA BASE
            $query = Producto::with([
                'impuestoProducto',
                'categoria',
                'variaciones' => function ($variaciones) {
                    $variaciones->where('estado_variacion', 1)->with(['tallas.talla' => function ($tallas) {
                        $tallas->where('estado_talla', 1);
                    }]);
                },
            ]);

            // FILTRO POR ESTADO

            if ($request->has('estado')) {
                $query->where('estado_producto', $request->estado);
            } else {
                // por defecto solo activos
                $query->where('estado_producto', 1);
            }

            // BÚSQUEDA (Select2 usa "q")
            if ($request->filled('q') && trim((string) $request->q) !== '') {
                $busqueda = trim((string) $request->q);
                $esBusquedaTallaCalzado = in_array($busqueda, self::TALLAS_CALZADO_COMPRA, true);

                $query->where(function ($q) use ($busqueda, $esBusquedaTallaCalzado, $tipoTallaCalzadoId) {
                    Busqueda::aplicarLike($q, 'nombre_producto', $busqueda);
                    Busqueda::aplicarLike($q, 'descripcion_producto', $busqueda, 'or');

                    $q->orWhereHas('variaciones.tallas', function ($variantes) use ($busqueda) {
                        Busqueda::aplicarLike($variantes, 'sku', $busqueda);

                        $variantes->orWhereHas(
                            'variacion',
                            fn ($variacion) => Busqueda::aplicarLike($variacion, 'color', $busqueda)
                        );

                        $variantes->orWhereHas(
                            'talla',
                            fn ($talla) => Busqueda::aplicarLike($talla, 'talla', $busqueda)
                        );
                    });

                    if ($esBusquedaTallaCalzado) {
                        $q->orWhere(function ($calzado) use ($tipoTallaCalzadoId) {
                            $calzado->where('sin_tallas', false)
                                ->whereHas('categoria', fn ($categoria) => $categoria->where('id_tipo_talla', $tipoTallaCalzadoId))
                                ->whereHas('variaciones', fn ($variaciones) => $variaciones->where('estado_variacion', 1));
                        });
                    }
                });
            }

            $productos = $query
                ->orderBy('nombre_producto', 'asc')
                // Select2 solo necesita una página de resultados: antes se
                // enviaba el catálogo completo en cada búsqueda.
                ->limit(30)
                ->get();

            // FORMATO SELECT2
            $data = $productos->flatMap(function ($p) use ($tallasCalzado, $tipoTallaCalzadoId) {
                $impuesto = $p->impuestoProducto->porcentaje_impuesto ?? 0;
                $esCalzado = ! $p->sin_tallas
                    && (int) ($p->categoria?->id_tipo_talla ?? 0) === $tipoTallaCalzadoId;

                if ($esCalzado && $p->variaciones->isNotEmpty()) {
                    return $p->variaciones->flatMap(function ($variacion) use ($p, $impuesto, $tallasCalzado) {
                        $tallasExistentes = $variacion->tallas->keyBy('id_talla');

                        return $tallasCalzado->map(function ($talla) use ($p, $variacion, $impuesto, $tallasExistentes) {
                            $variacionTalla = $tallasExistentes->get($talla->id_talla);
                            $stock = (int) ($variacionTalla?->stock ?? 0);
                            $sku = $variacionTalla?->sku;

                            return [
                                'id' => $p->id_producto,
                                'id_variacion_talla' => $variacionTalla?->id_variacion_talla,
                                'id_variacion' => $variacion->id_variacion,
                                'id_talla' => $talla->id_talla,
                                'sku' => $sku,
                                'text' => $p->nombre_producto.' · '.$variacion->color.' · '.$talla->talla.($sku ? ' ['.$sku.']' : ''),
                                'precio' => $variacionTalla?->precio_compra ?? $p->precio_compra ?? 0,
                                'impuesto' => $impuesto,
                                'stock' => $stock,
                                'es_talla_nueva' => $variacionTalla === null,
                            ];
                        });
                    })->values()->all();
                }

                $variantes = $p->variaciones->flatMap(function ($variacion) use ($p, $impuesto) {
                    return $variacion->tallas->map(function ($talla) use ($p, $variacion, $impuesto) {
                        return [
                            'id' => $p->id_producto,
                            'id_variacion_talla' => $talla->id_variacion_talla,
                            'id_variacion' => $variacion->id_variacion,
                            'id_talla' => $talla->id_talla,
                            'sku' => $talla->sku,
                            'text' => $p->nombre_producto.' · '.$variacion->color.' · '.($talla->talla->talla ?? 'Única').' ['.$talla->sku.']',
                            'precio' => $talla->precio_compra ?? $p->precio_compra ?? 0,
                            'impuesto' => $impuesto,
                            'stock' => (int) $talla->stock,
                            'es_talla_nueva' => false,
                        ];
                    })->all();
                });

                return $variantes->isNotEmpty() ? $variantes->values()->all() : [[
                    'id' => $p->id_producto,
                    'id_variacion_talla' => null,
                    'id_variacion' => null,
                    'id_talla' => null,
                    'sku' => null,
                    'text' => $p->nombre_producto,
                    'precio' => $p->precio_compra ?? 0,
                    'impuesto' => $impuesto,
                    'stock' => (int) $p->stock_actual,
                    'es_talla_nueva' => false,
                ]];
            })->take(60);

            return response()->json([
                'success' => true,
                'total' => $data->count(),
                'data' => $data,
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'error' => true,
                'mensaje' => 'Error al obtener productos',
                'detalle' => $e->getMessage(),
            ], 500);
        }
    }

    public function AnularCompra(int|string $id)
    {
        DB::beginTransaction();

        try {

            $compra = Compra::with('detalles')->find($id);

            if (! $compra) {
                return response()->json([
                    'success' => false,
                    'mensaje' => 'Compra no encontrada',
                ], 404);
            }

            // ✔ estado consistente con tu sistema (0 = anulada)
            if ($compra->estado_compra == 0) {
                return response()->json([
                    'success' => false,
                    'mensaje' => 'La compra ya está anulada',
                ], 422);
            }

            $seActualizoInventarioVariacion = false;

            // =====================
            // 1️⃣ REVERTIR INVENTARIO
            // =====================
            foreach ($compra->detalles as $detalle) {

                $producto = Producto::where('id_producto', $detalle->id_producto)
                    ->lockForUpdate()
                    ->first();

                if (! $producto) {
                    throw new \Exception('Producto no encontrado: '.$detalle->id_producto);
                }

                $esDetalleDeVariacion = ! empty($detalle->descripcion_variacion);
                $variacionTalla = $detalle->id_variacion_talla
                    ? VariacionTalla::with(['variacion', 'talla'])->find($detalle->id_variacion_talla)
                    : null;
                if ($esDetalleDeVariacion && ! $variacionTalla) {
                    throw new \Exception('No se puede revertir la compra: la variante ingresada ya fue eliminada');
                }

                // 🧾 Revertir el lote FIFO de esta compra. Solo se permite si aún no
                // se vendió nada del lote; si ya se vendió, no se puede anular.
                $lotes = LoteInventario::where('id_detalle_compra', $detalle->id_detalle_compra)
                    ->lockForUpdate()
                    ->get();

                foreach ($lotes as $lote) {
                    if ((int) $lote->cantidad_disponible < (int) $lote->cantidad_inicial) {
                        throw new \Exception('No se puede anular la compra: ya se vendieron unidades de este producto');
                    }
                }

                foreach ($lotes as $lote) {
                    $lote->delete();
                }

                if ($variacionTalla) {
                    if ($variacionTalla->stock < $detalle->cantidad_compra) {
                        throw new \Exception('Stock insuficiente para revertir compra');
                    }
                    $variacionTalla->decrement('stock', $detalle->cantidad_compra);
                    if ($detalle->stock_general_actualizado) {
                        if ($producto->stock_actual < $detalle->cantidad_compra) {
                            throw new \Exception('Stock general insuficiente para revertir compra');
                        }
                        $producto->decrement('stock_actual', $detalle->cantidad_compra);
                    }
                    $stockResultante = $variacionTalla->fresh()->stock;
                    $motivo = 'Anulación de compra - '.trim(($variacionTalla->variacion->color ?? '').' '.($variacionTalla->talla->talla ?? 'Única'));
                    $seActualizoInventarioVariacion = true;
                } else {
                    if ($producto->stock_actual < $detalle->cantidad_compra) {
                        throw new \Exception('Stock insuficiente para revertir compra');
                    }
                    $producto->decrement('stock_actual', $detalle->cantidad_compra);
                    $stockResultante = $producto->fresh()->stock_actual;
                    $motivo = 'Anulación de compra';
                }

                MovimientoInventario::create([
                    'id_producto' => $producto->id_producto,
                    'id_variacion_talla' => $variacionTalla?->id_variacion_talla,
                    'tipo_movimiento' => 'SALIDA',
                    'cantidad_movimiento' => $detalle->cantidad_compra,
                    'stock_resultante' => $stockResultante,
                    'motivo_movimiento' => $motivo,
                    'id_referencia' => $compra->id_compra,
                    'tipo_referencia' => 'DEVOLUCION',
                    'precio_unitario' => $detalle->precio_unitario_compra,
                    'id_usuario' => session('usuario.id'),
                ]);
            }

            // =====================
            // 2️⃣ DEVOLVER DINERO
            // =====================
            $total = $compra->total_compra;

            if ($compra->id_caja) {

                MovimientoCaja::create([
                    'id_caja' => $compra->id_caja,
                    'tipo_movimiento_caja' => 'INGRESO',
                    'concepto_movimiento_caja' => 'Anulación de compra',
                    'monto_movimiento_caja' => $total,
                    'id_usuario' => session('usuario.id'),
                    'id_referencia' => $compra->id_compra,
                ]);
            }

            if ($compra->id_cuenta) {

                $cuenta = Cuenta::find($compra->id_cuenta);

                if (! $cuenta) {
                    throw new \Exception('Cuenta no encontrada');
                }

                MovimientoCuenta::create([
                    'id_cuenta' => $cuenta->id_cuenta,
                    'tipo_movimiento' => 'INGRESO',
                    'monto' => $total,
                    'descripcion' => 'Anulación de compra',
                    'id_usuario' => session('usuario.id'),
                ]);

                $cuenta->increment('saldo_actual', $total);
            }

            // =====================
            // 3️⃣ MARCAR COMO ANULADA
            // =====================
            $compra->estado_compra = 0;
            $compra->save();

            DB::commit();

            if ($seActualizoInventarioVariacion) {
                CacheVariaciones::olvidarDetalle();
            }

            return response()->json([
                'success' => true,
                'mensaje' => 'Compra anulada correctamente',
            ]);

        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'success' => false,
                'mensaje' => $e->getMessage(),
            ], 500);
        }
    }

    public function MostrarCompras(Request $request)
    {
        try {

            $consulta = Compra::query()->with([
                'proveedor:id_proveedor,nombre_proveedor',
                'usuario:id_usuario,nombre_usuario',
                'metodoPago:id_metodo_pago,nombre_metodo_pago',
            ]);

            // Modo compatible: sin parametros de DataTables devuelve todo (como antes).
            if (! $request->filled('draw')) {

                return response()->json([
                    'success' => true,
                    'compras' => $consulta->orderByDesc('id_compra')->get(),
                ], 200);

            }

            // Modo servidor: la base solo devuelve la pagina visible.
            return DataTableServidor::responder($request, $consulta, [
                'columnas' => [
                    0 => ['col' => 'id_compra'],
                    1 => ['col' => 'numero_factura_compra', 'buscar' => true],
                    2 => ['rel' => 'proveedor', 'col' => 'nombre_proveedor', 'buscar' => true],
                    3 => ['rel' => 'usuario', 'col' => 'nombre_usuario', 'buscar' => true],
                    4 => ['fecha' => 'fecha_compra'],
                    5 => ['col' => 'subtotal_compra'],
                    6 => ['col' => 'descuento_compra'],
                    7 => ['col' => 'impuesto_compra'],
                    8 => ['col' => 'gastos_compra'],
                    9 => ['col' => 'total_compra'],
                    10 => ['rel' => 'metodoPago', 'col' => 'nombre_metodo_pago'],
                    11 => ['col' => 'estado_compra'],
                ],
                'orden' => [
                    2 => '(select nombre_proveedor from proveedores where proveedores.id_proveedor = compras.id_proveedor)',
                    3 => '(select nombre_usuario from usuarios where usuarios.id_usuario = compras.id_usuario)',
                    10 => '(select nombre_metodo_pago from metodos_pago where metodos_pago.id_metodo_pago = compras.id_metodo_pago)',
                ],
                'ordenDefault' => ['columna' => 'id_compra', 'dir' => 'desc'],
                'extras' => ['opciones' => $this->opcionesFiltrosCompras()],
            ]);

        } catch (\Exception $e) {

            return response()->json([
                'error' => true,
                'mensaje' => 'Error al obtener compras',
                'detalle' => $e->getMessage(),
            ], 500);

        }
    }

    /**
     * Valores para los filtros de columna (proveedor, usuario, metodo de pago),
     * indexados por la posicion de la columna. Se cachean.
     *
     * @return array<int, array<int, string>>
     */
    private function opcionesFiltrosCompras(): array
    {
        return Cache::remember('compras_opciones_filtros', now()->addMinutes(10), function () {

            return [
                2 => DB::table('compras')
                    ->join('proveedores', 'compras.id_proveedor', '=', 'proveedores.id_proveedor')
                    ->distinct()
                    ->orderBy('proveedores.nombre_proveedor')
                    ->pluck('proveedores.nombre_proveedor')
                    ->all(),

                3 => DB::table('compras')
                    ->join('usuarios', 'compras.id_usuario', '=', 'usuarios.id_usuario')
                    ->distinct()
                    ->orderBy('usuarios.nombre_usuario')
                    ->pluck('usuarios.nombre_usuario')
                    ->all(),

                10 => DB::table('compras')
                    ->join('metodos_pago', 'compras.id_metodo_pago', '=', 'metodos_pago.id_metodo_pago')
                    ->distinct()
                    ->orderBy('metodos_pago.nombre_metodo_pago')
                    ->pluck('metodos_pago.nombre_metodo_pago')
                    ->all(),
            ];

        });
    }

    public function MostrarDetalleCompra(int|string $id)
    {
        $compra = Compra::with([
            'proveedor',
            'usuario',
            'metodoPago',
            'detalles.producto',
            'gastosAdicionales.tipoGasto',
        ])->findOrFail($id);

        return response()->json([
            'compra' => $compra,
        ]);
    }

    private function idTipoTallaCalzado(): int
    {
        $id = TipoTalla::where('nombre_tipo_talla', 'Calzado')->value('id_tipo_talla');

        if ($id === null) {
            throw new \RuntimeException('El tipo de talla Calzado no está configurado.');
        }

        return (int) $id;
    }
} // Fin de controlador
