# Tema navideño (capa desactivable)

Archivos:
- `shared/css/base/navidad.css` — solo decoración y tokens, se apoya en `shared/css/base/estilos.css`, `features/account/css/login.css` y `features/account/css/perfil.css`.
- Respaldo de los CSS originales: `legacy/backup-2026-10-29/css-2026-10-29/`.

Los iconos de la app (favicon y `apple-touch-icon`) **no cambian** con el tema: deben ser siempre el logo de la tienda. El tema solo cambia el logo del encabezado, el `theme-color` y la decoración.

## Apagar sin reconstruir

En `shared/js/core/supabase-config.js`:

```js
window.TEMA_NAVIDAD = false;
```

Recarga la página. El HTML queda igual y el CSS base no se toca.

También puedes quitar `class="tema-navidad"` de `<html>` en las páginas si prefieres desactivarlo sin JavaScript.

## Volver a activar

```js
window.TEMA_NAVIDAD = true;
```

## Si modificas el diseño base

Puedes editar `shared/css/base/estilos.css`, `features/account/css/login.css` o `features/account/css/perfil.css` con normalidad. La capa navideña solo:

- cambia variables (`--acento`, `--borde`, sombras, etc.),
- estiliza clases existentes (`card-producto`, `pie`, `btn-primario`, etc.),
- añade pseudo-elementos decorativos (nieve, cinta del header, estrella del login).

No duplica estructura ni medidas, así que los cambios del CSS original se reflejan automáticamente.

## Quitar el tema por completo

1. Pon `window.TEMA_NAVIDAD = false` (o elimina la línea).
2. Opcional: borra `shared/css/base/navidad.css` y los `<link>` que lo cargan.
3. El respaldo está en `legacy/backup-2026-10-29/css-2026-10-29/` por si necesitas comparar.
