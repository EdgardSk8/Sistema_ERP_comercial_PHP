/* ╔══════════════════════════════════════════════════════════════╗
   ║  Tienda · Fotos de productos y descuentos                     ║
   ║  Se muestran al final del catálogo y de la ficha de producto  ║
   ║  Carrusel horizontal con Splide (arrastrar y flechas)         ║
   ║  Configuración: data/promociones.json                         ║
   ╚══════════════════════════════════════════════════════════════╝ */

(() => {
    const seccion = document.getElementById('promos');
    const contenedor = document.getElementById('promosGrid');
    const enlaceNav = document.getElementById('navPromociones');

    if (!seccion || !contenedor) return;

    /* El enlace del header solo aparece cuando hay promociones que mostrar. */
    function mostrarSeccion() {
        seccion.hidden = false;
        if (enlaceNav) enlaceNav.hidden = false;
    }

    const carruselRaiz = contenedor.closest('.splide');
    let carrusel = null;
    let promocionesDesdeErp = false;

    /* ╔══════════════════════════════════════════════════════════╗
       ║  Splide a demanda                                         ║
       ║  La sección está bajo el pliegue: no bloquea la carga.    ║
       ╚══════════════════════════════════════════════════════════╝ */
    const SPLIDE_CSS_URL = 'https://cdn.jsdelivr.net/npm/@splidejs/splide@4.1.4/dist/css/splide.min.css';
    const SPLIDE_JS_URL = 'https://cdn.jsdelivr.net/npm/@splidejs/splide@4.1.4/dist/js/splide.min.js';
    let splideCargando = null;

    function cargarCss(href) {
        return new Promise((resolver) => {
            const enlace = document.createElement('link');
            enlace.rel = 'stylesheet';
            enlace.href = href;
            enlace.onload = resolver;
            enlace.onerror = resolver;
            document.head.appendChild(enlace);
        });
    }

    function cargarScript(src) {
        return new Promise((resolver, rechazar) => {
            const script = document.createElement('script');
            script.src = src;
            script.async = true;
            script.onload = resolver;
            script.onerror = rechazar;
            document.head.appendChild(script);
        });
    }

    function cargarSplide() {
        if (typeof Splide !== 'undefined') return Promise.resolve();
        if (splideCargando) return splideCargando;

        splideCargando = (async () => {
            try {
                const cssListo = cargarCss(SPLIDE_CSS_URL);
                await cargarScript(SPLIDE_JS_URL);
                await cssListo;
            } catch (error) {
                console.warn('No se pudo cargar el carrusel de promociones.', error);
            }
        })();

        return splideCargando;
    }

    const escapar = window.TiendaUtil.escapar;


    /* ╔══════════════════════════════════════════════════════════╗
       ║  Carrusel horizontal con Splide                          ║
       ╚══════════════════════════════════════════════════════════╝ */

    async function montarCarrusel() {
        if (!carruselRaiz) return false;

        if (typeof Splide === 'undefined') await cargarSplide();
        if (typeof Splide === 'undefined') return false;

        if (carrusel) {
            carrusel.destroy(true);
            carrusel = null;
        }

        if (!contenedor.children.length) return false;

        /*
           autoWidth respeta el ancho de cada tarjeta definido en CSS:
           se ven varias promociones y la siguiente asoma al deslizar.
        */
        carrusel = new Splide(carruselRaiz, {
            autoWidth: true,
            perMove: 1,
            gap: '12px',
            pagination: false,
            drag: 'free',
            snap: true,
            speed: 400,
            focus: 0,
            omitEnd: true,
            i18n: {
                prev: 'Promociones anteriores',
                next: 'Promociones siguientes',
                slideLabel: '%s de %s',
            },
            breakpoints: { 768: { arrows: false } },
        });

        carrusel.mount();
        return true;
    }

    function programarCarrusel() {
        if (!carruselRaiz) return;

        if (carrusel) {
            void montarCarrusel();
            return;
        }

        const visible = () => seccion.getBoundingClientRect().top < window.innerHeight - 40;

        if (visible()) {
            void montarCarrusel();
            return;
        }

        const alDesplazar = () => {
            if (!visible()) return;
            window.removeEventListener('scroll', alDesplazar);
            void montarCarrusel();
        };

        window.addEventListener('scroll', alDesplazar, { passive: true });
    }

    function tarjeta(foto, indice) {
        const imagen = window.urlImagenTienda?.(foto.imagen) || foto.imagen;
        const titulo = foto.titulo
            ? `<span class="promo__titulo">${escapar(foto.titulo)}</span>`
            : '';

        const cta = foto.enlace
            ? '<span class="promo__cta">Ver producto <i class="bi bi-arrow-right" aria-hidden="true"></i></span>'
            : '';

        const descuento = foto.descuento
            ? `<span class="promo__descuento${foto.descuentoClase ? ` promo__descuento--${foto.descuentoClase}` : ''}">${escapar(foto.descuento)}</span>`
            : '';

        const pie = (titulo || cta)
            ? `<span class="promo__pie">${titulo}${cta}</span>`
            : '';

        const fuente = `src="${escapar(imagen)}" loading="lazy" fetchpriority="low"`;
        const srcset = window.srcsetImagen?.(imagen) || '';
        const tamano = srcset
            ? `srcset="${escapar(srcset)}" sizes="(min-width: 992px) 340px, 270px"`
            : '';

        const contenido = `
            <span class="promo__media">
                ${descuento}
                <img ${fuente} ${tamano} alt="${escapar(foto.titulo || `Promoción ${indice + 1}`)}" width="270" height="270" decoding="async"
                     onerror="if(!this.dataset.original){this.dataset.original='1';this.removeAttribute('srcset');this.removeAttribute('data-splide-lazy-srcset');this.src='${escapar(imagen)}';}">
            </span>
            ${pie}
        `;

        if (!foto.enlace) {
            return `<div class="promo">${contenido}</div>`;
        }

        const externo = /^https?:\/\//i.test(foto.enlace);
        const extras = externo ? ' target="_blank" rel="noopener noreferrer"' : '';

        return `<a class="promo" href="${escapar(foto.enlace)}"${extras}>${contenido}</a>`;
    }

    function diapositiva(foto, indice) {
        return `<li class="splide__slide">${tarjeta(foto, indice)}</li>`;
    }

    function urlImagenPromocion(nombre) {
        const texto = String(nombre ?? '').trim();

        if (!texto) return '';
        if (/^https?:\/\//i.test(texto) || texto.startsWith('/')) return texto;
        if (/^[a-z0-9._\-/]+$/i.test(texto)) return `/imagenes/promociones/${encodeURIComponent(texto)}`;

        return '';
    }

    function textoDescuento(tipo, valor) {
        const numero = Number(valor) || 0;

        if (!tipo || numero <= 0) return '';

        if (tipo === 'porcentaje') {
            return `${Math.round(numero)}% DESCUENTO`;
        }

        if (tipo === 'monto') {
            return `-C$ ${numero.toFixed(2)}`;
        }

        if (tipo === 'precio') {
            return `Ahora C$ ${numero.toFixed(2)}`;
        }

        return '';
    }

    async function cargarDesdeErp() {
        if (!window.TiendaAPI?.get) return [];

        try {
            const datos = await window.TiendaAPI.get('/tienda/api/promociones');

            return (datos?.promociones || [])
                .map((promocion) => ({
                    imagen: urlImagenPromocion(promocion.imagen),
                    titulo: promocion.producto,
                    descuento: textoDescuento(promocion.tipo_descuento, promocion.valor_descuento),
                    descuentoClase: promocion.tipo_descuento,
                    enlace: `/producto?p=${Number(promocion.id_producto)}`,
                }))
                .filter((promocion) => promocion.imagen);
        } catch (error) {
            console.warn('No se pudieron cargar las promociones del ERP.', error);

            return [];
        }
    }

    async function cargar() {
        try {
            const promocionesErp = await cargarDesdeErp();

            if (promocionesErp.length) {
                promocionesDesdeErp = true;
                contenedor.innerHTML = promocionesErp.map(diapositiva).join('');
                mostrarSeccion();
                programarCarrusel();
                return;
            }

            const respuesta = await fetch('/tienda/recursos/assets/data/promociones.json', {
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });

            if (!respuesta.ok) return;

            const datos = await respuesta.json();

            const fotos = (Array.isArray(datos) ? datos : [])
                .map((foto) => (typeof foto === 'string' ? { imagen: foto } : foto))
                .filter((foto) => foto && foto.imagen);

            if (!fotos.length) return;

            contenedor.innerHTML = fotos.map(diapositiva).join('');
            mostrarSeccion();
            programarCarrusel();
        } catch (error) {
            console.warn('No se pudieron cargar las promociones.', error);
        }
    }

    /* Si la home cargó el respaldo estático, se refresca al resolver la sesión. */
    document.addEventListener('tienda:sesion', () => {
        if (!promocionesDesdeErp && window.TiendaAPI?.get) cargar();
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', cargar);
    } else {
        cargar();
    }
})();
