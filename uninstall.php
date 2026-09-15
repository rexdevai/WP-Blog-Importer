<?php
/**
 * Se ejecuta cuando el plugin se elimina desde WP Admin.
 * Limpia todas las opciones del plugin de la base de datos.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$options = [
    'wai_gemini_api_key',
    'wai_gemini_model',
    'wai_feed_url',
    'wai_cron_frequency',
    'wai_per_run',
    'wai_last_run',
    'wai_activity_log',
    'wbi_cron_secret',
];

foreach ( $options as $option ) {
    delete_option( $option );
}

$timestamp = wp_next_scheduled( 'wai_import_cron_hook' );
if ( $timestamp ) {
    wp_unschedule_event( $timestamp, 'wai_import_cron_hook' );
}

// Nota: los posts importados y sus postmeta (wai_source_url) se conservan
// intencionalmente. Son contenido del sitio, no datos del plugin.