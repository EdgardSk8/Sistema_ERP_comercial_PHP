<?php

namespace Tests\Feature;

use App\Http\Controllers\CompraController;
use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Cuenta;
use App\Models\DetalleCompra;
use App\Models\LoteInventario;
use App\Models\Producto;
use App\Models\ProductoVariacion;
use App\Models\Talla;
use App\Models\TipoTalla;
use App\Models\VariacionTalla;
use App\Services\CosteoInventarioService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Mockery;
use Tests\TestCase;

class CompraTallasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquema();
    }

    public function test_selector_muestra_tallas_36_a_44_y_ubica_tallas_sin_stock(): void
    {
        [$producto, $variacion, $tallas] = $this->crearProductoCalzado('New Balance 530', 1);

        VariacionTalla::create([
            'id_variacion' => $variacion->id_variacion,
            'id_talla' => $tallas['36']->id_talla,
            'stock' => 2,
            'sku' => 'NB530-BLANCO-36',
            'precio_compra' => 10,
        ]);

        $controller = app(CompraController::class);
        $porProducto = $controller->MostrarProductosCompras(new Request([
            'q' => $producto->nombre_producto,
        ]));
        $opciones = $porProducto->getData(true)['data'];

        $this->assertSame(200, $porProducto->getStatusCode());
        $this->assertCount(9, $opciones);
        $this->assertSame($tallas['36']->id_talla, $opciones[0]['id_talla']);
        $this->assertSame(2, $opciones[0]['stock']);
        $this->assertFalse($opciones[0]['es_talla_nueva']);
        $this->assertSame($tallas['41']->id_talla, $opciones[5]['id_talla']);
        $this->assertSame(0, $opciones[5]['stock']);
        $this->assertTrue($opciones[5]['es_talla_nueva']);
        $this->assertNull($opciones[5]['id_variacion_talla']);

        $porTallaFaltante = $controller->MostrarProductosCompras(new Request(['q' => '41']));

        $this->assertCount(9, $porTallaFaltante->getData(true)['data']);
    }

    public function test_compra_crea_la_talla_faltante_y_anulacion_revierte_ambos_stocks(): void
    {
        [$producto, $variacion, $tallas] = $this->crearProductoCalzado('New Balance 530', 0);
        $proveedorId = DB::table('proveedores')->insertGetId(['nombre_proveedor' => 'Proveedor de prueba']);
        $cuenta = Cuenta::create([
            'nombre_cuenta' => 'Cuenta de prueba',
            'saldo_actual' => 1000,
        ]);

        Session::put('usuario.id', 1);

        $costeo = Mockery::mock(CosteoInventarioService::class);
        $costeo->shouldReceive('registrarLote')
            ->once()
            ->andReturn(new LoteInventario());
        $this->app->instance(CosteoInventarioService::class, $costeo);

        $controller = app(CompraController::class);
        $respuestaCompra = $controller->RegistrarCompra(new Request([
            'proveedor' => $proveedorId,
            'cuenta' => $cuenta->id_cuenta,
            'descuento' => 0,
            'impuesto' => 0,
            'gastos' => [],
            'carrito' => [[
                'id' => $producto->id_producto,
                'id_variacion_talla' => null,
                'id_variacion' => $variacion->id_variacion,
                'id_talla' => $tallas['41']->id_talla,
                'cantidad' => 2,
                'precio' => 12,
            ]],
        ]));

        $this->assertSame(200, $respuestaCompra->getStatusCode());
        $this->assertTrue($respuestaCompra->getData(true)['success']);

        $variacionTalla = VariacionTalla::where('id_variacion', $variacion->id_variacion)
            ->where('id_talla', $tallas['41']->id_talla)
            ->firstOrFail();
        $detalle = DetalleCompra::firstOrFail();
        $movimiento = DB::table('movimientos_inventario')->where('tipo_movimiento', 'ENTRADA')->first();

        $this->assertSame(2, (int) $variacionTalla->stock);
        $this->assertSame(2, (int) $producto->fresh()->stock_actual);
        $this->assertNotEmpty($variacionTalla->sku);
        $this->assertTrue($detalle->stock_general_actualizado);
        $this->assertSame($variacionTalla->id_variacion_talla, (int) $detalle->id_variacion_talla);
        $this->assertSame($variacionTalla->id_variacion_talla, (int) $movimiento->id_variacion_talla);

        $respuestaAnulacion = $controller->AnularCompra($detalle->id_compra);

        $this->assertSame(200, $respuestaAnulacion->getStatusCode());
        $this->assertSame(0, (int) $variacionTalla->fresh()->stock);
        $this->assertSame(0, (int) $producto->fresh()->stock_actual);
        $this->assertSame(1000.0, (float) $cuenta->fresh()->saldo_actual);
    }

    public function test_anulacion_de_compra_antigua_no_reduce_el_stock_general_de_una_variante(): void
    {
        [$producto, $variacion, $tallas] = $this->crearProductoCalzado('Zapato existente', 0);
        $proveedorId = DB::table('proveedores')->insertGetId(['nombre_proveedor' => 'Proveedor de prueba']);
        $cuenta = Cuenta::create([
            'nombre_cuenta' => 'Cuenta de prueba',
            'saldo_actual' => 0,
        ]);
        $variacionTalla = VariacionTalla::create([
            'id_variacion' => $variacion->id_variacion,
            'id_talla' => $tallas['36']->id_talla,
            'stock' => 2,
            'sku' => 'ZAPATO-36',
        ]);
        $compra = Compra::create([
            'id_proveedor' => $proveedorId,
            'id_usuario' => 1,
            'id_cuenta' => $cuenta->id_cuenta,
            'subtotal_compra' => 20,
            'descuento_compra' => 0,
            'impuesto_compra' => 0,
            'gastos_compra' => 0,
            'total_compra' => 20,
        ]);
        DetalleCompra::create([
            'id_compra' => $compra->id_compra,
            'id_producto' => $producto->id_producto,
            'id_variacion_talla' => $variacionTalla->id_variacion_talla,
            'descripcion_variacion' => 'Blanco · 36',
            'sku_variacion' => $variacionTalla->sku,
            'cantidad_compra' => 2,
            'precio_unitario_compra' => 10,
            'subtotal_detalle_compra' => 20,
        ]);

        $respuesta = app(CompraController::class)->AnularCompra($compra->id_compra);

        $this->assertSame(200, $respuesta->getStatusCode());
        $this->assertSame(0, (int) $variacionTalla->fresh()->stock);
        $this->assertSame(0, (int) $producto->fresh()->stock_actual);
    }

    private function crearEsquema(): void
    {
        foreach ([
            'lotes_inventario',
            'movimientos_inventario',
            'movimientos_cuentas',
            'detalle_compras',
            'compras',
            'variacion_tallas',
            'producto_variaciones',
            'tallas',
            'tipos_talla',
            'productos',
            'categoria',
            'impuestos',
            'proveedores',
            'cuentas',
            'cajas',
            'metodos_pago',
            'tipos_factura',
        ] as $tabla) {
            Schema::dropIfExists($tabla);
        }

        Schema::create('tipos_talla', function (Blueprint $table) {
            $table->increments('id_tipo_talla');
            $table->string('nombre_tipo_talla');
        });

        Schema::create('categoria', function (Blueprint $table) {
            $table->increments('id_categoria');
            $table->string('nombre_categoria');
            $table->unsignedInteger('id_tipo_talla')->nullable();
        });

        Schema::create('impuestos', function (Blueprint $table) {
            $table->increments('id_impuesto');
            $table->string('nombre_impuesto');
            $table->decimal('porcentaje_impuesto', 5, 2)->default(0);
        });

        Schema::create('productos', function (Blueprint $table) {
            $table->increments('id_producto');
            $table->string('nombre_producto');
            $table->text('descripcion_producto')->nullable();
            $table->unsignedInteger('id_categoria')->nullable();
            $table->unsignedInteger('id_impuesto')->nullable();
            $table->unsignedInteger('id_ubicacion')->nullable();
            $table->unsignedBigInteger('id_medida')->nullable();
            $table->string('imagen_producto')->nullable();
            $table->decimal('precio_compra', 10, 2)->default(0);
            $table->decimal('precio_venta', 10, 2)->default(0);
            $table->unsignedInteger('stock_actual')->default(0);
            $table->boolean('estado_producto')->default(true);
            $table->boolean('sin_tallas')->default(false);
            $table->dateTime('fecha_creacion_producto')->nullable();
        });

        Schema::create('producto_variaciones', function (Blueprint $table) {
            $table->increments('id_variacion');
            $table->unsignedInteger('id_producto');
            $table->string('color');
            $table->boolean('estado_variacion')->default(true);
        });

        Schema::create('tallas', function (Blueprint $table) {
            $table->increments('id_talla');
            $table->string('talla');
            $table->boolean('estado_talla')->default(true);
            $table->unsignedInteger('id_tipo_talla')->nullable();
            $table->integer('orden_talla')->nullable();
        });

        Schema::create('variacion_tallas', function (Blueprint $table) {
            $table->increments('id_variacion_talla');
            $table->unsignedInteger('id_variacion');
            $table->unsignedInteger('id_talla')->nullable();
            $table->unsignedInteger('stock')->default(0);
            $table->string('sku')->nullable()->unique();
            $table->decimal('precio_compra', 10, 2)->nullable();
            $table->decimal('precio_venta', 10, 2)->nullable();
            $table->unique(['id_variacion', 'id_talla']);
        });

        Schema::create('proveedores', function (Blueprint $table) {
            $table->increments('id_proveedor');
            $table->string('nombre_proveedor');
        });

        Schema::create('cuentas', function (Blueprint $table) {
            $table->increments('id_cuenta');
            $table->string('nombre_cuenta');
            $table->decimal('saldo_actual', 10, 2)->default(0);
        });

        Schema::create('cajas', fn (Blueprint $table) => $table->increments('id_caja'));
        Schema::create('metodos_pago', fn (Blueprint $table) => $table->increments('id_metodo_pago'));
        Schema::create('tipos_factura', fn (Blueprint $table) => $table->increments('id_tipo_factura'));

        Schema::create('compras', function (Blueprint $table) {
            $table->increments('id_compra');
            $table->string('numero_factura_compra')->nullable();
            $table->unsignedInteger('id_proveedor')->nullable();
            $table->unsignedInteger('id_usuario')->nullable();
            $table->dateTime('fecha_compra')->nullable();
            $table->decimal('subtotal_compra', 10, 2);
            $table->decimal('descuento_compra', 10, 2)->nullable();
            $table->decimal('impuesto_compra', 10, 2)->nullable();
            $table->decimal('gastos_compra', 10, 2)->default(0);
            $table->decimal('total_compra', 10, 2);
            $table->boolean('estado_compra')->default(true);
            $table->unsignedInteger('id_caja')->nullable();
            $table->unsignedInteger('id_cuenta')->nullable();
            $table->unsignedInteger('id_metodo_pago')->nullable();
            $table->unsignedInteger('id_tipo_factura')->nullable();
        });

        Schema::create('detalle_compras', function (Blueprint $table) {
            $table->increments('id_detalle_compra');
            $table->unsignedInteger('id_compra');
            $table->unsignedInteger('id_producto');
            $table->unsignedInteger('id_variacion_talla')->nullable();
            $table->string('descripcion_variacion')->nullable();
            $table->string('sku_variacion')->nullable();
            $table->integer('cantidad_compra');
            $table->decimal('precio_unitario_compra', 10, 2);
            $table->decimal('subtotal_detalle_compra', 10, 2);
            $table->decimal('gastos_detalle_compra', 10, 2)->default(0);
            $table->boolean('stock_general_actualizado')->default(false);
        });

        Schema::create('movimientos_cuentas', function (Blueprint $table) {
            $table->increments('id_movimiento_cuenta');
            $table->unsignedInteger('id_cuenta');
            $table->string('tipo_movimiento');
            $table->string('descripcion')->nullable();
            $table->decimal('monto', 10, 2);
            $table->dateTime('fecha')->nullable();
            $table->unsignedInteger('id_usuario')->nullable();
        });

        Schema::create('movimientos_inventario', function (Blueprint $table) {
            $table->increments('id_movimiento_inventario');
            $table->unsignedInteger('id_producto');
            $table->unsignedInteger('id_variacion_talla')->nullable();
            $table->string('tipo_movimiento');
            $table->integer('cantidad_movimiento');
            $table->integer('stock_resultante');
            $table->string('motivo_movimiento')->nullable();
            $table->unsignedInteger('id_referencia')->nullable();
            $table->string('tipo_referencia')->nullable();
            $table->decimal('precio_unitario', 10, 2)->nullable();
            $table->dateTime('fecha_movimiento')->nullable();
            $table->unsignedInteger('id_usuario')->nullable();
        });

        Schema::create('lotes_inventario', function (Blueprint $table) {
            $table->increments('id_lote');
            $table->unsignedInteger('id_detalle_compra');
            $table->unsignedInteger('cantidad_inicial')->default(0);
            $table->unsignedInteger('cantidad_disponible')->default(0);
        });
    }

    private function crearProductoCalzado(string $nombre, int $stock): array
    {
        $tipoTalla = TipoTalla::create(['nombre_tipo_talla' => 'Calzado']);
        $categoria = Categoria::create(['nombre_categoria' => 'Zapatos']);
        DB::table('categoria')
            ->where('id_categoria', $categoria->id_categoria)
            ->update(['id_tipo_talla' => $tipoTalla->id_tipo_talla]);

        $idImpuesto = DB::table('impuestos')->insertGetId([
            'nombre_impuesto' => 'Exento',
            'porcentaje_impuesto' => 0,
        ]);

        $producto = Producto::create([
            'nombre_producto' => $nombre,
            'descripcion_producto' => 'Calzado para prueba',
            'id_categoria' => $categoria->id_categoria,
            'id_impuesto' => $idImpuesto,
            'precio_compra' => 10,
            'precio_venta' => 20,
            'stock_actual' => $stock,
            'estado_producto' => true,
            'sin_tallas' => false,
        ]);

        $variacion = ProductoVariacion::create([
            'id_producto' => $producto->id_producto,
            'color' => 'Blanco',
            'estado_variacion' => true,
        ]);

        $tallas = [];
        foreach (range(36, 44) as $numero) {
            $tallas[(string) $numero] = Talla::create([
                'talla' => (string) $numero,
                'estado_talla' => true,
                'id_tipo_talla' => $tipoTalla->id_tipo_talla,
                'orden_talla' => $numero,
            ]);
        }

        return [$producto, $variacion, $tallas];
    }
}
