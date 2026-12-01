# Funciones de la tienda web

> Referencia de `website-supabase/`: qué hace la tienda, qué está activo hoy y dónde vive cada pieza.
> Última revisión: 2026-11-28 · Se actualiza a mano cuando cambia el alcance.

Documentos que la complementan:

- [README.md](./README.md) — despliegue, Supabase Auth y caché de scripts.
- [NOTAS-PENDIENTES.md](./NOTAS-PENDIENTES.md) — decisiones abiertas y hallazgos.
- [PROTOCOLO-INAUGURACION.md](./PROTOCOLO-INAUGURACION.md) — día de apertura.
- [TEMA-NAVIDAD.md](./TEMA-NAVIDAD.md) — capa estacional.
- [../arquitectura.md](../arquitectura.md) y [../tamanios.md](../tamanios.md) — medidas y componentes.

---

## 1. Alcance

Tienda estática (HTML + CSS + JS sin bundler) que habla **directo con Supabase**: Auth, PostgREST y funciones RPC. No depende del backend Laravel; el ERP solo alimenta las tablas y reutiliza las mismas RPC para facturar.

- La clave pública (`publishable`) vive en `shared/js/core/supabase-config.js`. **La seguridad depende de RLS**; la `service_role` nunca va en el navegador.
- Las rutas usan el prefijo `/tienda/...` en local y la raíz en Cloudflare Pages. Lo resuelve `urlTienda()` en `shared/js/core/carrito-store.js`.
- El carrito se guarda en `localStorage` mediante `shared/js/core/carrito-store.js`.
- Los precios, el stock y el envío **se recalculan en el servidor** al crear el pedido (`web_crear_pedido`); el carrito solo muestra el cálculo.

---

## 2. Mapa de páginas

| Ruta | Archivo | Acceso | Función |
|---|---|---|---|
| `/` | `index.html` | Público | Portada: aviso de apertura, promociones, sorteo, categorías y catálogo |
| `/producto` | `pages/producto.html` | Público | Ficha con tallas, colores, reseñas, relacionados y compra por WhatsApp |
| `/carrito` | `pages/carrito.html` | Cliente con sesión para enviar | Entrega, pago, cupón y resumen del pedido |
| `/login` | — | — | Retirado del sitio simplificado; redirige al inicio |
| `/perfil` | — | — | Retirado del sitio simplificado; redirige al inicio |
| `/ayuda` | `pages/ayuda.html` | Público | Centro de ayuda con salida a WhatsApp y correo |
| `/quienes-somos` | `pages/quienes-somos.html` | Público | Información de la tienda y cómo comprar |
| `/terminos` | `pages/terminos.html` | Público | Términos y condiciones (17 apartados) |
| `/trabaja-con-nosotros` | `pages/trabaja-con-nosotros.html` | Público | Solicitud para ser repartidor |
| `/trabajador` | `pages/trabajador.html` | Repartidor aprobado | Pedidos disponibles, mis entregas y arqueo |
| `/trabajador/perfil` | `pages/trabajador/perfil.html` | Repartidor aprobado | Datos, vehículo, documentos y solicitudes de cambio |
| `/admin-login` | — | — | Retirado del sitio simplificado; redirige al inicio |
| `/admin` | — | — | Retirado del sitio simplificado; redirige al inicio |
| — | `404.html` | Público | Página no encontrada con regreso al inicio |

Las rutas están replicadas en `_redirects`, `vercel.json` y `dev-server.php`.

---

## 3. Funciones principales

Sostienen la venta: si una falla, la tienda no vende.

### 3.1 Catálogo y portada (P1)

- Aviso de bienvenida o de gran apertura, según `TIENDA_APERTURA` en `shared/js/core/supabase-config.js`.
- Categorías con icono propio (`shared/js/core/categorias.js`); la categoría «Descuentos» solo aparece si hay promociones activas.
- Búsqueda por nombre, color o categoría, y filtros de talla, color y marca.
- Productos agotados al final del listado y marcados como «Agotado».
- Enlace directo `?categoria=Nombre#catalogo` para abrir el catálogo ya filtrado.
- Imágenes con variantes WebP, `loading="lazy"` y respaldo si falta el archivo.

Archivos: `features/home/js/tienda.js`, `shared/css/base/estilos.css`, `assets/data/tallas.json`.

### 3.2 Ficha de producto (P2)

- Galería, precio con descuento y disponibilidad por talla y color.
- Selector de talla y color con stock real; productos sin tallas ocultan el selector.
- Favoritos con el corazón en el catálogo y en la ficha; se guardan en la cuenta al iniciar sesión.
- Reseñas y calificaciones: lectura pública, escritura solo para clientes registrados.
- Productos relacionados y promociones al final de la ficha.
- **Compra como invitado**: modal de términos que envía el detalle por WhatsApp como solicitud sujeta a confirmación.

Archivos: `features/product/js/producto.js`, `shared/js/components/resenias.js`, `shared/js/components/promos.js`.

### 3.3 Carrito y checkout (P3)

- Carrito persistente con cantidades, variante (talla/color) y vaciado.
- **Cupón**: se canjea en el carrito y el servidor lo valida al crear el pedido.
- **Descuento de bienvenida** del 10 % para la primera compra confirmada.
- **Envío por km**: C$ 15 por km, mínimo C$ 30, redondeo a la baja de 5 y radio máximo de 20 km.
- Fuera del radio, el pedido pasa a **encomienda** (Cargo Trans): el envío se paga en la transportadora.
- Hora preferida de entrega y dirección tomada de las direcciones del cliente (con coordenadas).
- **Métodos de pago**: efectivo contra entrega, billetera móvil (Banpro) y transferencia Lafise.
- Resumen con subtotal, impuesto, descuento y envío antes de confirmar.
- Para enviar el pedido hace falta sesión: sin sesión se avisa y se ofrece iniciar sesión.

Archivos: `features/cart/js/carrito-vista.js`, `shared/js/core/carrito-store.js`, `pages/carrito.html`.

### 3.4 Pedidos del cliente (P4)

- «Mis pedidos» con estado, línea de tiempo, hora preferida, entrega estimada y detalle de pago.
- Numeración legible: `VTA-AAAAMMDD-00001`.
- El cliente solo puede cancelar mientras el pedido siga `solicitado` y sin pago confirmado.
- Una solicitud sin pago se rechaza a las 48 horas (revisión manual por ahora).
- En efectivo, el pago se marca `pagado` automáticamente al pasar a `entregado`.

Archivos: `features/account/js/perfil.js`, RPC `web_pedidos`, `web_pedido`, `web_cancelar_pedido`.

### 3.5 Cuenta del cliente (P5, retirada)

> Retirada del sitio simplificado: no hay login ni perfil de cliente. Se conserva en el
> respaldo y en el historial de git.

Secciones de `pages/perfil.html`, con navegación lateral y scrollspy:

| Sección | Qué resuelve |
|---|---|
| Perfil | Nombre, correo, cédula y datos de contacto |
| Direcciones | Altas y bajas; guardan coordenadas para el envío por km |
| Favoritos | Productos marcados con el corazón |
| Lista de Deseos | Pares deseados con talla y color |
| Pares solicitados | Seguimiento de los deseos enviados: aceptados o cancelados |
| Mis pedidos | Pedidos activos y su estado |
| Historial de compras | Ventas ya facturadas del cliente |
| Descuentos y cupones | Descuento de bienvenida, cupones disponibles y canje |
| Cupón de fidelidad | Progreso «0 de 10 pares»; al completar 10 se reclama un 10 % |
| Notificaciones | Interruptor de avisos push y dispositivos suscritos |
| Contraseñas | Cambio de contraseña |
| Sesión | Cierre de sesión |
| Trabaja con nosotros | Acceso a la solicitud de repartidor |

Archivos: `features/account/js/perfil.js`, `features/account/css/perfil.css`.

### 3.6 Panel del repartidor (P6)

- «Modo trabajador» aparece en el menú solo si la solicitud fue aprobada (`shared/js/core/menu-trabajador.js`).
- Pedidos disponibles, aceptación y cambio de estado de sus entregas.
- «Mi arqueo»: pendiente por entregar e historial de cierres.
- Perfil con vehículo, documentos y solicitudes de cambio (vehículo, fotos, baja u otras), aprobadas desde el panel admin.
- Fotos de vehículo y documentos en el bucket público `trabajadores`.

Archivos: `features/worker/js/trabajador.js`, `features/worker/js/trabajador-perfil.js`, `features/jobs/js/perfil-trabajador.js` y `features/account/js/perfil-trabajador-acceso.js`.

### 3.7 Panel administrativo móvil (P7)

> Retirado de la versión simplificada de producción; se conserva en el respaldo
> `_respaldos/website-supabase_2026-11-29_2114_completa` y en el historial de git.

Acceso con usuario y contraseña del ERP, con token propio del panel.

| Vista | Funciones |
|---|---|
| Pedidos web | Consulta, aceptar, rechazar, cambiar estado, marcar pago y ver el detalle |
| Facturación | Datos del cliente, productos, crear factura, facturas del día y ticket de 58 mm |
| Promociones | Alta, edición y activación de promociones |
| Cupones | Alta, edición y estado de cupones |
| Repartidores | Listado, alta y actualización de repartidores |
| Cierre de delivery | Arqueo por periodo y por repartidor |
| Cuentas por cobrar | Consulta de saldos y registro de pagos |
| Sorteo | Participantes y ganador del sorteo de apertura |
| Avisos | Resumen de notificaciones push |

La facturación crea ventas reales con el mismo correlativo, stock FIFO y movimientos de caja/cuenta que el ERP.

Archivos (retirados del sitio simplificado): `js/pages/admin.js`, `admin.html`, `css/pages/admin.css`.

---

## 4. Funciones secundarias

Apoyan, retienen o informan; la tienda puede operar sin ellas, pero pierde alcance.

| # | Función | Detalle | Archivos / RPC |
|---|---|---|---|
| S1 | Promociones | Carrusel con descuentos activos del ERP; se oculta si no hay ninguna | `shared/js/components/promos.js`, `web_promociones`, `assets/data/promociones.json` |
| S2 | Cupones | Código canjeable en el carrito; el admin los crea y activa | `web_cupones`, `web_canjear_cupon`, `web_admin_cupones` |
| S3 | Fidelidad | Cada 10 pares comprados genera un cupón del 10 % acumulado | `web_fidelidad`, `web_reclamar_fidelidad` |
| S4 | Descuento de bienvenida | 10 % en la primera compra confirmada; se desactiva al comprar y vuelve si se cancela | `web_aplicar_descuento_primera_compra`, `web_descuentos_disponibles` |
| S5 | Sorteos y ruletas | Ruleta de clientes (compra) y ruleta de Instagram (seguidores), con cuenta atrás y ganadores | `shared/js/components/ruleta.js`, `assets/data/ruleta-instagram.json` |
| S6 | Favoritos | Lista personal de productos | `web_favoritos` |
| S7 | Lista de Deseos y pares solicitados | Retirado del sitio simplificado (requería cuenta) | `web_lista_deseos`, `web_crear_deseo`, `web_eliminar_deseo`, `web_deseos_opciones` |
| S8 | Reseñas | Calificación con estrellas y comentario; solo clientes registrados escriben | `shared/js/components/resenias.js`, `web_resenias` |
| S9 | Asistente Chiky | Asistente virtual con pasos guiados en el acceso y el perfil; se monta con `data-chiky` | `shared/js/components/chiky.js`, `shared/css/components/chiky.css` |
| S10 | Notificaciones push | Service worker `sw.js`, suscripción por dispositivo y envío con Edge Function | `shared/js/components/notificaciones.js`, `web_push_*`, función `enviar-push` |
| S11 | Mapa bajo demanda | Google Maps se carga solo al pulsar, para no frenar la portada | `shared/js/components/mapa.js` |
| S12 | Interruptor de apertura | Oculta la compra en línea y muestra aviso con cuenta atrás mientras `activa: true` | `shared/js/core/supabase-config.js`, `scripts/tienda-apertura.mjs` |
| S13 | Tema navideño | Capa de decoración desactivable sin tocar el HTML ni el CSS base | `shared/css/base/navidad.css`, `window.TEMA_NAVIDAD` |
| S14 | Ayuda | Selectores de necesidad (contraseña, acceso, correo, cuenta, pedido, otro) y envío del caso por WhatsApp o correo | `pages/ayuda.html`, `features/info/js/ayuda.js` |
| S15 | Páginas institucionales y legales | Quiénes somos, términos y condiciones, 404 con regreso | `pages/quienes-somos.html`, `pages/terminos.html`, `404.html` |
| S16 | Navegación y accesos rápidos | Menú de escritorio y menú de cuenta en la cabecera; enlaces profundos al perfil (`#direcciones`, `#favoritos`, `#pedidos`…); acceso a «Modo trabajador» y tour con driver.js | `shared/js/core/menu-trabajador.js`, `shared/js/core/utilidades.js`, `features/account/js/perfil.js` |
| S17 | Metadatos e iconos | Open Graph propio por página en `assets/og`, `assets/site.webmanifest`, favicons y `assets/icons/browserconfig.xml` | `assets/og/*.png`, `assets/site.webmanifest` |
| S18 | Utilidades de formato | Cédula nicaragüense y `TiendaUtil` para escapar texto, normalizar cadenas y formatear moneda | `shared/js/core/cedula-nicaragua.js`, `shared/js/core/utilidades.js` |

---

## 5. Flujos clave

### 5.1 Compra en línea

1. El cliente arma el carrito y entra a `/carrito`.
2. Se calcula el envío por km con las coordenadas de su dirección; fuera de 20 km se ofrece encomienda.
3. Elige método de pago y hora preferida, y aplica cupón si tiene.
4. `web_crear_pedido` valida sesión, stock, precios, descuento y envío, y crea el pedido en `solicitado` con pago `pendiente`.
5. El negocio acepta y factura desde el ERP o el panel; ahí se descuenta el stock.
6. El repartidor acepta, entrega y cierra su arqueo.

### 5.2 Compra por WhatsApp (invitado)

1. En la ficha, «Comprar por WhatsApp» abre el modal «Compra como invitado».
2. El cliente acepta los términos y se comparte el detalle del producto.
3. La conversación y la confirmación de disponibilidad y pago se cierran en WhatsApp (`+505 8914 2260`).

### 5.3 Facturación desde el panel

1. Se elige el pedido aceptado y se abren los datos del cliente.
2. Se agregan productos (valida stock y precio) y se define el pago.
3. `web_admin_factura_crear` genera la venta con correlativo, stock FIFO y movimientos de caja/cuenta.
4. El ticket de 58 mm se imprime desde el navegador.

---

## 6. Estados

### Pedido

`solicitado` → `aceptado` / `rechazado` / `cancelado` → `enviado` o `listo_retiro` → `entregado` → `devuelto`.

`preparando` solo aparece en pedidos antiguos.

### Pago

`pendiente` → `en_revision` → `pagado`, con `parcial` y `reembolsado` como casos aparte.

En efectivo no se pide comprobante al aceptar: el pago se marca al entregar y se cuadra en el cierre del delivery.

---

## 7. RPC por área

| Área | Funciones |
|---|---|
| Catálogo | `web_productos`, `web_producto`, `web_promociones` |
| Cuenta | `web_favoritos`, `web_historial`, `web_ventas_cliente`, `web_lista_deseos`, `web_crear_deseo`, `web_eliminar_deseo`, `web_deseos_opciones` |
| Pedidos | `web_crear_pedido`, `web_pedidos`, `web_pedido`, `web_cancelar_pedido` |
| Descuentos | `web_cupones`, `web_canjear_cupon`, `web_descuentos_disponibles`, `web_aplicar_descuento_primera_compra`, `web_fidelidad`, `web_reclamar_fidelidad` |
| Reseñas | `web_resenias` |
| Notificaciones | `web_push_guardar`, `web_push_estado`, `web_push_eliminar` |
| Reparto | `web_mi_trabajador`, `web_solicitar_trabajador`, `web_actualizar_disponibilidad`, `web_trabajador_pedidos`, `web_trabajador_aceptar_pedido`, `web_trabajador_estado_pedido`, `web_trabajador_arqueos`, `web_trabajador_cambios`, `web_solicitar_cambio_trabajador` |
| Administración | `web_admin_pedidos`, `web_admin_pedido`, `web_admin_pedido_aceptar`, `web_admin_pedido_estado`, `web_admin_pedido_pagar`, `web_admin_factura_*`, `web_admin_productos`, `web_admin_promociones`, `web_admin_cupones`, `web_admin_trabajadores`, `web_admin_cierre_delivery`, `web_admin_cuentas`, `web_admin_sorteo_*`, `web_admin_push_resumen`, `web_admin_configuracion`, `web_admin_resumen`, `web_admin_logout` |

El SQL vive en `../supabase/` (`website.sql`, `pedidos-web.sql`, `trabajadores.sql`, `facturacion-web.sql`, `cupones-tienda.sql`, `fidelidad-tienda.sql`, `lista-deseos.sql`, `notificaciones-push.sql`, `promociones-web.sql`, `ruleta-*.sql`, `admin-web.sql`).

---

## 8. Estructura de archivos

```
website-supabase/
├── *.html                 Páginas públicas, del cliente, del repartidor y del panel
├── shared/js/core/               Config, API Supabase, carrito, utilidades y menús
├── js/pages/              Lógica de cada página
├── shared/js/components/         Chiky, promociones, reseñas, mapa, notificaciones, ruleta
├── shared/css/base/              Tokens, estilos globales, tema navideño y utilidades
├── css/pages/             Estilos de login, perfil, admin, ayuda y trabajador
├── data/                  JSON estáticos (promociones, tallas, ruleta de Instagram)
├── imagenes/ img/         Fotos de productos y recursos
├── og/                    Imagen Open Graph de cada página pública
├── _redirects, vercel.json, dev-server.php   Rutas y prueba local
└── sw.js                  Service worker para avisos push
```

---

## 9. Cómo probar en local

```bash
cd website-supabase
php -S 127.0.0.1:8090 dev-server.php
```

Abre `http://127.0.0.1:8090/tienda`. `dev-server.php` imita las reescrituras del hosting, por eso las URLs conservan `/tienda/...`.

---

## 10. Fuera de alcance hoy

Siguen abiertos según [NOTAS-PENDIENTES.md](./NOTAS-PENDIENTES.md):

- Slugs y datos estructurados por producto (SEO).
- Analítica y eventos de uso.
- Catálogo geográfico de departamentos y municipios en direcciones.
- Paginación del catálogo; hoy se renderiza completo.

---

## 11. Convenciones al tocar la tienda

- **Sube el `?v=` de los HTML** cada vez que cambies un archivo de `js/`; si no, los navegadores siguen con la copia vieja.
- **Nada de `service_role` en el navegador**: todo pasa por RLS y RPC `security definer`.
- Los textos visibles van en español, con tildes y signos de apertura; los nombres técnicos en kebab-case.
- La `publishable key` es pública por diseño; los datos sensibles se protegen en la base.
