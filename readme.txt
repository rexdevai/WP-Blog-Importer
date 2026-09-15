=== WP Blog Importer ===
Contributors: Rexdevai
Tags: rss, importer, gemini, ai, anime, noticias
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Importa noticias desde cualquier feed RSS y las reescribe con Gemini AI generando artículos originales en español.

== Description ==

WP Blog Importer lee ítems de cualquier feed RSS y usa la API de Gemini para generar artículos completamente originales en español, con redacción natural y atractiva. Los posts se crean como borradores para revisión manual antes de publicar.

Características principales:

* Importación automática vía WP-Cron con frecuencia configurable (mínimo 30 minutos)
* Reescritura con Gemini AI: conserva datos clave (nombres, fechas, títulos) pero con redacción 100% original
* Detección de duplicados por URL de origen (postmeta wai_source_url)
* Descarga automática de imagen destacada desde el feed
* Tolerante a fallos: si Gemini o la imagen fallan, el flujo continúa
* Log de actividad con timestamps y niveles INFO / WARNING / ERROR
* Panel de administración completo con estado del cron e importación manual

== Installation ==

1. Sube la carpeta `wp-blog-importer` a `/wp-content/plugins/`
2. Activa el plugin desde el menú Plugins de WordPress
3. Ve a Ajustes > Blog Importer
4. Introduce tu API Key de Gemini (obtenida en https://aistudio.google.com/app/apikey)
5. Configura la URL del feed RSS y la frecuencia de importación
6. Haz clic en "Importar ahora" para probar

== Frequently Asked Questions ==

= ¿Qué modelo de Gemini se recomienda? =
`gemini-2.0-flash` ofrece el mejor balance entre calidad y velocidad. Es el valor por defecto.

= ¿Los posts se publican automáticamente? =
No. Todos los posts se crean como borradores para que puedas revisarlos antes de publicar.

= ¿Qué pasa si Gemini devuelve un error? =
El ítem se registra en el log como ERROR y se omite. El resto de ítems del mismo ciclo se procesan normalmente.

= ¿Puedo usar cualquier feed RSS? =
Sí. El plugin es compatible con cualquier feed RSS 2.0 estándar. Soporta imágenes via media:content, enclosure y la primera img del contenido.

= ¿Dónde se guarda la URL original? =
En el postmeta `wai_source_url` de cada post importado. Este campo también sirve para evitar duplicados.

== Changelog ==

= 1.0.0 =
* Versión inicial.

== Upgrade Notice ==

= 1.0.0 =
Primera versión estable.
