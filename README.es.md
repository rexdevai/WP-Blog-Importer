# WP Blog Importer

> Plugin de WordPress — Importa posts desde cualquier feed RSS y los reescribe con Gemini AI generando artículos originales en español.

**Autor:** Rexdevai  
**Versión:** 1.1.0  
**Requiere:** WordPress 6.0+ · PHP 8.1+  
**Licencia:** GPL v2 o posterior

---

## ¿Qué hace?

WP Blog Importer lee ítems de cualquier feed RSS 2.0 y usa la API de Google Gemini para generar artículos completamente originales en español. El resultado conserva todos los datos clave (nombres, fechas, títulos, cifras) pero reescribe estructura, tono y redacción desde cero — produciendo contenido que suena como si lo hubiera escrito una persona, no una máquina.

Los posts se crean como **borradores** para revisión manual antes de publicar. Un endpoint de cron del servidor permite importaciones totalmente autónomas sin depender del tráfico del sitio.

---

## Características principales

**Motor de importación**

- Lee cualquier feed RSS 2.0 estándar — no está atado a ningún sitio específico
- Detección de duplicados via postmeta `wai_source_url` — cada artículo se importa solo una vez
- Caché de URLs en memoria cargado al inicio de cada run para deduplicación eficiente a escala
- Lock de concurrencia (basado en transient) para evitar runs solapados
- Artículos por ejecución configurables (1–20)

**Reescritura con Gemini AI**

- Salida JSON estructurada (`responseSchema`) que garantiza una separación limpia de `title` + `body`
- Longitud adaptativa: Gemini ajusta la extensión del artículo a la información disponible en la fuente
- Salida HTML semántico: `<p>`, `<h2>`, `<h3>`, `<ul>`, `<strong>`, `<blockquote>`, `<iframe>`
- Detección de embeds: iframes de YouTube/Vimeo encontrados en el feed se incluyen en el artículo generado
- Cooldown automático ante errores fatales de API (429, 401, 403, 400) — duración de pausa configurable

**Manejo de medios**

- Imagen destacada descargada via `wp_remote_get` + `media_handle_sideload` (funciona aunque `allow_url_fopen` esté desactivado)
- Imágenes inline adicionales del feed insertadas entre párrafos automáticamente
- Embeds de video validados contra una lista blanca de hosts confiables antes de inserción
- Todas las operaciones de imagen son no fatales — el post se crea independientemente del éxito de la imagen

**Asignación de categorías**

- Las etiquetas `<category>` del RSS se leen de cada ítem del feed
- La categoría se crea automáticamente si no existe en WordPress
- El post queda asignado a la categoría en el momento de la importación

**Panel de administración**

- Entrada de menú de primer nivel con dashicon (Blog Importer)
- Página de configuración: API key, selector de modelo (con campo de texto libre para modelo personalizado), URL del feed, artículos por ejecución, estado del post, autor del post, horas de cooldown
- Panel de estado: timestamp del último run, estadísticas por ejecución (importados / omitidos / errores / fatal)
- Log de actividad con buffer rotativo de 200 entradas, con código de color por nivel (INFO / WARNING / ERROR)
- Subpágina de posts importados con búsqueda, filtro por estado, paginación, categoría, estado de imagen y URL de fuente
- Botón "Importar ahora" para ejecuciones manuales bajo demanda
- Banner de cooldown con reset en un clic cuando Gemini devuelve un error fatal

**Cron del servidor (recomendado)**

- Endpoint REST: `GET /wp-json/wp-blog-importer/v1/run?secret={token}`
- Secret autogenerado en la activación, visible en el panel de configuración
- Funciona independientemente del tráfico del sitio — ideal para sitios con `DISABLE_WP_CRON = true`
- Comando crontab completo mostrado en el panel, listo para pegar en cPanel

---

## Instalación

1. Sube la carpeta `wp-blog-importer/` a `/wp-content/plugins/`.
2. Activa desde **WordPress → Plugins**.
3. Ve a **Blog Importer → Configuración**.
4. Introduce tu API key de Gemini (obtenla en [Google AI Studio](https://aistudio.google.com/app/apikey)).
5. Configura la URL del feed RSS y los artículos por ejecución.
6. Copia el comando crontab del panel en el programador de cron de tu servidor.
7. Haz clic en **Importar ahora** para probar.

---

## Configuración del cron del servidor

Con `DISABLE_WP_CRON` activo, añade una de estas líneas a tu crontab (cPanel → Cron Jobs):

```
# Cada hora
0 * * * * curl -s "https://tusitio.com/wp-json/wp-blog-importer/v1/run?secret=TU_SECRET" >/dev/null 2>&1

# Cada 30 minutos
*/30 * * * * curl -s "https://tusitio.com/wp-json/wp-blog-importer/v1/run?secret=TU_SECRET" >/dev/null 2>&1
```

El comando exacto con tu secret se muestra en el panel de configuración.

---

## Opciones de configuración

| Opción | Por defecto | Descripción |
|---|---|---|
| API Key de Gemini | — | Obligatoria. Desde Google AI Studio |
| Modelo Gemini | `gemini-2.0-flash` | Selector + texto libre para cualquier modelo |
| URL del feed RSS | — | Cualquier feed RSS 2.0 |
| Artículos por ejecución | `5` | 1–20. Cada artículo = una llamada a la API de Gemini |
| Estado del post | `draft` | draft / publish / pending / private |
| Autor del post | Primer admin | Cualquier usuario con capacidad `edit_posts` |
| Horas de cooldown | `24` | Pausa tras error fatal de Gemini (1–168h) |
| Selectores a excluir | — | Selectores CSS a eliminar al hacer scraping de páginas |

---

## Estructura de archivos

```
wp-blog-importer/
├── wp-blog-importer.php          Archivo principal: constantes, loader, hooks de activación, endpoint REST
├── includes/
│   ├── class-rss-reader.php      Fetch RSS + parseo XML, extracción de imágenes/embeds/categorías
│   ├── class-gemini.php          Wrapper de la API de Gemini, constructor del prompt, parser de respuesta JSON
│   ├── class-importer.php        Orquesta el flujo completo: RSS → Gemini → medios → post → categoría
│   ├── class-cron.php            Intervalos de WP-Cron personalizados, registro del hook de cron
│   └── class-admin.php           Menú admin, registro de configuración, render, handlers de acciones
├── uninstall.php                 Limpia todas las opciones del plugin al eliminarlo (los posts se conservan)
└── readme.txt                    Readme para WordPress.org
```

---

## Compatibilidad

- WordPress 6.0+
- PHP 8.1+ (usa `str_starts_with`, `str_contains`, argumentos nombrados, union types)
- Sin Composer, sin npm, sin dependencias externas
- Compatible con LiteSpeed, Cloudflare y servidores con `DISABLE_WP_CRON = true`
- Diseñado para coexistir con otros plugins de prefijos similares — todas las clases y constantes usan el prefijo `WBI_`

---

## Seguridad

- Endpoint REST protegido por un token secreto de 32 caracteres (autogenerado, almacenado en `wp_options`)
- Todas las acciones admin verificadas con `check_admin_referer()` y comprobación de capacidad `manage_options`
- Configuración guardada via `options.php` + `settings_fields()` de WordPress — nonce gestionado por el core
- `wp_kses_post()` aplicado a todo el HTML generado por Gemini antes de inserción
- Fuentes de `<iframe>` validadas contra una lista blanca explícita de hosts de embeds
- Nombres de archivo de imágenes sanitizados con `sanitize_file_name()` antes de subida

---

## Créditos

Desarrollado por **Rexdevai** usando buenas prácticas de WordPress y flujos de desarrollo asistidos por IA. Todas las decisiones de producto, arquitectura y diseño de funcionalidades fueron definidas por el autor.

---

*[EN] English version available at [README.md](README.md)*
