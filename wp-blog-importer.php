<?php
/**
 * Plugin Name: WP Blog Importer
 * Plugin URI:  https://github.com/
 * Description: Importa noticias desde feeds RSS y las reescribe con Gemini AI generando artículos originales en español.
 * Version:     1.1.0
 * Author:      Rexdevai
 * License:     GPL-2.0+
 * Text Domain: wp-blog-importer
 */

defined( 'ABSPATH' ) || exit;

define( 'WBI_VERSION',     '1.1.0' );
define( 'WBI_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'WBI_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
define( 'WBI_PLUGIN_FILE', __FILE__ );

/** Máximo de ítems del feed a leer por ejecución (para saltar duplicados y seguir avanzando). */
define( 'WBI_FETCH_LIMIT', 60 );

function wbi_load_classes(): void {
    require_once WBI_PLUGIN_DIR . 'includes/class-rss-reader.php';
    require_once WBI_PLUGIN_DIR . 'includes/class-gemini.php';
    require_once WBI_PLUGIN_DIR . 'includes/class-importer.php';
    require_once WBI_PLUGIN_DIR . 'includes/class-cron.php';

    if ( is_admin() ) {
        require_once WBI_PLUGIN_DIR . 'includes/class-admin.php';
        WBI_Admin::init();
    }

    WBI_Cron::init();
}
add_action( 'plugins_loaded', 'wbi_load_classes' );

function wbi_activate(): void {
    // Generar secret si no existe (evita el fallo del primer acceso al panel).
    if ( empty( get_option( 'wbi_cron_secret', '' ) ) ) {
        update_option( 'wbi_cron_secret', wp_generate_password( 32, false ) );
    }

    $frequency = get_option( 'wai_cron_frequency', 'hourly' );
    if ( ! wp_next_scheduled( 'wai_import_cron_hook' ) ) {
        wp_schedule_event( time(), $frequency, 'wai_import_cron_hook' );
    }
}
register_activation_hook( WBI_PLUGIN_FILE, 'wbi_activate' );

function wbi_deactivate(): void {
    $timestamp = wp_next_scheduled( 'wai_import_cron_hook' );
    if ( $timestamp ) {
        wp_unschedule_event( $timestamp, 'wai_import_cron_hook' );
    }
}
register_deactivation_hook( WBI_PLUGIN_FILE, 'wbi_deactivate' );

function wbi_register_rest_endpoint(): void {
    register_rest_route( 'wp-blog-importer/v1', '/run', [
        'methods'             => 'GET',
        'callback'            => 'wbi_rest_run_import',
        'permission_callback' => 'wbi_rest_permission',
    ] );
}
add_action( 'rest_api_init', 'wbi_register_rest_endpoint' );

function wbi_rest_permission( WP_REST_Request $request ): bool {
    $secret = (string) get_option( 'wbi_cron_secret', '' );
    if ( $secret === '' ) {
        return false;
    }
    $provided = (string) $request->get_param( 'secret' );
    return $provided !== '' && hash_equals( $secret, $provided );
}

function wbi_rest_run_import(): WP_REST_Response {
    $importer = new WBI_Importer();
    $stats    = $importer->run();
    return new WP_REST_Response( $stats, 200 );
}