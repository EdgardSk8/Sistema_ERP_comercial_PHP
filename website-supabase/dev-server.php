<?php

/**
 * Servidor local para probar la tienda estática con las mismas rutas
 * que usa el hosting (_redirects de Netlify/Cloudflare o vercel.json).
 *
 * Uso:
 *   php -S 127.0.0.1:8090 dev-server.php
 */

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

/* Vistas de cuenta retiradas: no se permite el login ni el perfil. */
$redirecciones = [
    '/login' => '/',
    '/tienda/login' => '/',
    '/perfil' => '/',
    '/tienda/perfil' => '/',
    '/pages/login' => '/',
    '/pages/perfil' => '/',
    '/login.html' => '/',
    '/perfil.html' => '/',
    '/pages/login.html' => '/',
    '/pages/perfil.html' => '/',
];

if (isset($redirecciones[$uri])) {
    header('Location: '.$redirecciones[$uri], true, 301);
    exit;
}

function servir(string $archivo): bool
{
    $extensiones = [
        'html' => 'text/html; charset=UTF-8',
        'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'json' => 'application/json; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'webmanifest' => 'application/manifest+json; charset=UTF-8',
        'xml' => 'application/xml; charset=UTF-8',
    ];

    $tipo = $extensiones[strtolower(pathinfo($archivo, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    header('Content-Type: '.$tipo);
    readfile($archivo);

    return true;
}

$rutas = [
    '/' => 'index.html',
    '/tienda' => 'index.html',
    '/tienda/' => 'index.html',
    '/sw.js' => 'sw.js',
    '/site.webmanifest' => 'assets/site.webmanifest',
    '/browserconfig.xml' => 'assets/icons/browserconfig.xml',
    '/favicon.ico' => 'assets/icons/favicon.ico',
    '/favicon.svg' => 'assets/icons/favicon.svg',
    '/favicon-16x16.png' => 'assets/icons/favicon-16x16.png',
    '/favicon-32x32.png' => 'assets/icons/favicon-32x32.png',
    '/apple-touch-icon.png' => 'assets/icons/apple-touch-icon.png',
    '/icon-192.png' => 'assets/icons/icon-192.png',
    '/icon-512.png' => 'assets/icons/icon-512.png',
    '/icon-maskable-512.png' => 'assets/icons/icon-maskable-512.png',
    '/mstile-150x150.png' => 'assets/icons/mstile-150x150.png',
    '/producto' => 'pages/producto.html',
    '/carrito' => 'pages/carrito.html',
    '/trabajador' => 'pages/trabajador.html',
    '/ayuda' => 'pages/ayuda.html',
    '/tienda/carrito' => 'pages/carrito.html',
    '/tienda/trabajador' => 'pages/trabajador.html',
    '/tienda/trabajador/perfil' => 'pages/trabajador/perfil.html',
    '/trabajador/perfil' => 'pages/trabajador/perfil.html',
    '/tienda/trabaja-con-nosotros' => 'pages/trabaja-con-nosotros.html',
    '/trabaja-con-nosotros' => 'pages/trabaja-con-nosotros.html',
    '/tienda/ayuda' => 'pages/ayuda.html',
    '/tienda/quienes-somos' => 'pages/quienes-somos.html',
    '/tienda/terminos' => 'pages/terminos.html',
    '/quienes-somos' => 'pages/quienes-somos.html',
    '/quienes-somos.html' => 'pages/quienes-somos.html',
    '/terminos' => 'pages/terminos.html',
    '/terminos.html' => 'pages/terminos.html',
];

if (isset($rutas[$uri])) {
    servir(__DIR__.'/'.$rutas[$uri]);

    return true;
}

if (preg_match('#^/tienda/producto/(\d+)$#', $uri)) {
    servir(__DIR__.'/pages/producto.html');

    return true;
}

if (preg_match('#^/tienda/recursos/(.+)$#', $uri, $coincidencia)) {
    $archivo = __DIR__.'/'.$coincidencia[1];

    if (is_file($archivo)) {
        servir($archivo);

        return true;
    }

    http_response_code(404);
    servir(__DIR__.'/404.html');

    return true;
}

/* Assets del sitio (iconos, marca, imágenes, fuentes, datos y OG). */
if (preg_match('#^/assets/(.+)$#', $uri, $coincidencia)) {
    $archivo = __DIR__.'/assets/'.$coincidencia[1];

    if (is_file($archivo)) {
        servir($archivo);

        return true;
    }

    http_response_code(404);
    servir(__DIR__.'/404.html');

    return true;
}

/* En producción las imágenes viven en la raíz (/imagenes/...); se replica en local. */
if (preg_match('#^/imagenes/(.+)$#', $uri, $coincidencia)) {
    $archivo = __DIR__.'/imagenes/'.$coincidencia[1];

    if (is_file($archivo)) {
        servir($archivo);

        return true;
    }

    http_response_code(404);
    servir(__DIR__.'/404.html');

    return true;
}

/* HTML interno en pages/ (acceso directo y clean URLs). */
if (preg_match('#^/pages/(.+)$#', $uri, $coincidencia)) {
    $archivo = __DIR__.'/pages/'.$coincidencia[1];

    if (! is_file($archivo) && is_file($archivo.'.html')) {
        $archivo .= '.html';
    }

    if (is_file($archivo)) {
        servir($archivo);

        return true;
    }

    http_response_code(404);
    servir(__DIR__.'/404.html');

    return true;
}

/* Cualquier otra ruta: página 404 con su propio estado. */
http_response_code(404);
servir(__DIR__.'/404.html');

return true;
