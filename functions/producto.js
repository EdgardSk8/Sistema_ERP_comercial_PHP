/**
 * Cloudflare Pages Function · /producto
 *
 * WhatsApp, Facebook y Telegram no ejecutan JavaScript: leen el HTML tal cual.
 * Esta Function entrega `pages/producto.html` con los meta del producto pedido
 * (`?p=`) y elige la imagen para el preview:
 *
 *   1. Si el producto tiene una promoción activa → imagen de la promoción.
 *   2. Si no → la foto del producto en un lienzo 1:1 con fondo blanco.
 *
 * Las imágenes y el manifiesto los genera `scripts/generar-og-productos.py`.
 */

const SUPABASE_URL = 'https://tnzuicefxwowpbjtjdnx.supabase.co';
const SUPABASE_KEY = 'sb_publishable_JzRHC4by1DK9QzUKiFWbwQ_CIqS8z7q';
const SITIO = 'https://tellezstorenic.pages.dev';
const IMAGEN_GENERICA = `${SITIO}/og/producto.png?v=1`;

const CACHE_MS = 5 * 60 * 1000;
let memoria = { hasta: 0, productos: [], promociones: [], manifiesto: null };

const escapar = (valor) =>
  String(valor ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

const normalizar = (valor) =>
  String(valor ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .trim()
    .toLowerCase();

const dinero = (valor) => {
  const numero = Number(valor) || 0;
  const texto = numero.toLocaleString('es-NI', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  return `C$ ${texto}`;
};

async function rpc(nombre) {
  const respuesta = await fetch(`${SUPABASE_URL}/rest/v1/rpc/${nombre}`, {
    method: 'POST',
    headers: {
      apikey: SUPABASE_KEY,
      Authorization: `Bearer ${SUPABASE_KEY}`,
      'Content-Type': 'application/json',
      Accept: 'application/json',
    },
    body: '{}',
  });

  if (!respuesta.ok) throw new Error(`RPC ${nombre}: ${respuesta.status}`);
  return respuesta.json();
}

async function cargarDatos(env, origen) {
  if (memoria.hasta > Date.now()) return memoria;

  const [productos, promociones, manifiesto] = await Promise.all([
    rpc('web_productos'),
    rpc('web_promociones').catch(() => []),
    leerManifiesto(env, origen),
  ]);

  memoria = { hasta: Date.now() + CACHE_MS, productos, promociones, manifiesto };
  return memoria;
}

async function leerManifiesto(env, origen) {
  try {
    const respuesta = await env.ASSETS.fetch(new URL('/assets/data/og-productos.json', origen).toString());
    if (!respuesta.ok) return null;
    return await respuesta.json();
  } catch {
    return null;
  }
}

function promocionActiva(promocion, hoy) {
  if (!promocion) return null;

  const inicio = promocion.fecha_inicio ? new Date(`${String(promocion.fecha_inicio).slice(0, 10)}T00:00:00`) : null;
  const fin = promocion.fecha_fin ? new Date(`${String(promocion.fecha_fin).slice(0, 10)}T23:59:59`) : null;

  if (inicio && !Number.isNaN(inicio.valueOf()) && hoy < inicio) return null;
  if (fin && !Number.isNaN(fin.valueOf()) && hoy > fin) return null;

  return promocion;
}

function precioConPromocion(base, promocion) {
  const valor = Number(promocion?.valor_descuento) || 0;
  if (valor <= 0) return base;

  if (promocion.tipo_descuento === 'porcentaje') return Math.max(0, base - (base * valor) / 100);
  if (promocion.tipo_descuento === 'monto') return Math.max(0, base - valor);
  if (promocion.tipo_descuento === 'precio') return valor;

  return base;
}

function textoPromocion(promocion, precioBase, precioFinal) {
  const valor = Number(promocion?.valor_descuento) || 0;
  if (valor <= 0 || precioFinal >= precioBase) return '';

  if (promocion.tipo_descuento === 'porcentaje') return `${Math.round(valor)}% de descuento`;
  if (promocion.tipo_descuento === 'monto') return `C$ ${valor.toFixed(2)} de descuento`;
  return `precio especial ${dinero(precioFinal)}`;
}

function elegirColor(producto, colorBuscado) {
  const colores = producto?.colores || [];
  if (!colorBuscado) return null;

  const buscado = normalizar(colorBuscado);
  return colores.find((color) => normalizar(color.nombre) === buscado) || null;
}

function imagenOg(producto, color, promocion, manifiesto) {
  const version = manifiesto?.generado ? `?v=${encodeURIComponent(manifiesto.generado.slice(0, 10))}` : '';

  if (promocion && manifiesto?.promos?.[String(producto.id)]) {
    return { url: `${SITIO}${manifiesto.promos[String(producto.id)]}${version}`, tipo: 'image/jpeg', lado: 1200 };
  }

  const ruta = color?.imagen || producto.imagen || '';
  const clave = String(ruta).split('/').pop().replace(/\.[^.]+$/, '');

  if (clave && manifiesto?.imagenes?.[clave]) {
    return { url: `${SITIO}${manifiesto.imagenes[clave]}${version}`, tipo: 'image/jpeg', lado: 1200 };
  }

  if (ruta) {
    return { url: `${SITIO}${ruta.startsWith('/') ? ruta : `/${ruta}`}`, tipo: 'image/webp', lado: 1000 };
  }

  return { url: IMAGEN_GENERICA, tipo: 'image/png', lado: 630 };
}

function escribirMeta(html, meta) {
  const titulo = escapar(meta.titulo);
  const descripcion = escapar(meta.descripcion);
  const url = escapar(meta.url);
  const imagen = escapar(meta.imagen);
  const alt = escapar(meta.alt);

  let salida = html;

  salida = salida.replace(/<title>[\s\S]*?<\/title>/, `<title>${titulo}</title>`);
  salida = salida.replace(/<meta name="description" content="[^"]*">/, `<meta name="description" content="${descripcion}">`);
  salida = salida.replace(/<link rel="canonical" href="[^"]*">/, `<link rel="canonical" href="${url}">`);

  salida = salida.replace(/<meta property="og:title" content="[^"]*">/, `<meta property="og:title" content="${titulo}">`);
  salida = salida.replace(/<meta property="og:description" content="[^"]*">/, `<meta property="og:description" content="${descripcion}">`);
  salida = salida.replace(/<meta property="og:url" content="[^"]*">/, `<meta property="og:url" content="${url}">`);
  salida = salida.replace(/<meta property="og:image" content="[^"]*">/, `<meta property="og:image" content="${imagen}">`);
  salida = salida.replace(/<meta property="og:image:type" content="[^"]*">/, `<meta property="og:image:type" content="${escapar(meta.tipo)}">`);
  salida = salida.replace(/<meta property="og:image:width" content="[^"]*">/, `<meta property="og:image:width" content="${meta.lado}">`);
  salida = salida.replace(/<meta property="og:image:height" content="[^"]*">/, `<meta property="og:image:height" content="${meta.lado}">`);
  salida = salida.replace(/<meta property="og:image:alt" content="[^"]*">/, `<meta property="og:image:alt" content="${alt}">`);

  salida = salida.replace(/<meta name="twitter:card" content="[^"]*">/, '<meta name="twitter:card" content="summary">');
  salida = salida.replace(/<meta name="twitter:image" content="[^"]*">/, `<meta name="twitter:image" content="${imagen}">`);
  salida = salida.replace(/<meta name="twitter:image:alt" content="[^"]*">/, `<meta name="twitter:image:alt" content="${alt}">`);

  return salida;
}

async function responder(contexto) {
  const { request, env } = contexto;
  const url = new URL(request.url);

  const respuestaHtml = await env.ASSETS.fetch(new URL('/pages/producto.html', url.origin).toString());
  if (!respuestaHtml.ok) return respuestaHtml;

  const html = await respuestaHtml.text();
  const cabeceras = { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'public, max-age=300' };

  const id = Number(url.searchParams.get('p'));
  if (!Number.isFinite(id) || id <= 0) return new Response(html, { headers: cabeceras });

  try {
    const { productos, promociones, manifiesto } = await cargarDatos(env, url.origin);

    const producto = productos.find((fila) => Number(fila.id) === id);
    if (!producto) return new Response(html, { headers: cabeceras });

    const color = elegirColor(producto, url.searchParams.get('color'));
    const promocion = promocionActiva(
      (promociones || []).find((fila) => Number(fila.id_producto) === id),
      new Date()
    );

    const precioBase = Number(producto.precio) || 0;
    const precioFinal = promocion ? precioConPromocion(precioBase, promocion) : precioBase;

    const nombre = String(producto.nombre || 'Producto').trim();
    const variante = color?.nombre ? ` · ${color.nombre}` : '';
    const titulo = `${nombre}${variante} · Tellez Nic Store`;

    const partes = [
      producto.marca,
      producto.categoria,
      dinero(precioFinal),
      textoPromocion(promocion, precioBase, precioFinal),
    ].filter(Boolean);

    const descripcion = `${partes.join(' · ')}. Envíos a todo el país, pedidos por WhatsApp.`.slice(0, 200);
    const imagen = imagenOg(producto, color, promocion, manifiesto);

    const meta = {
      titulo,
      descripcion,
      url: `${SITIO}/producto?p=${id}${color ? `&color=${encodeURIComponent(color.nombre)}` : ''}`,
      imagen: imagen.url,
      tipo: imagen.tipo,
      lado: imagen.lado,
      alt: `${nombre}${variante}`,
    };

    return new Response(escribirMeta(html, meta), {
      headers: { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'public, max-age=300, s-maxage=600' },
    });
  } catch (error) {
    return new Response(html, { headers: { ...cabeceras, 'cache-control': 'public, max-age=60' } });
  }
}

export const onRequestGet = responder;
export const onRequestHead = responder;
