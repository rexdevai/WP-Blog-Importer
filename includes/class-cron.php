<?php
defined( 'ABSPATH' ) || exit;

if ( class_exists( 'WBI_Cron' ) ) {
    return;
}

/**
 * Intervalos de cron personalizados + hook al importer + reprogramación.
 */
class WBI_Cron {

    public static function init(): void {
        add_filter( 'cron_schedules', [ self::class, 'add_intervals' ] );
        add_action( 'wai_import_cron_hook', [ self::class, 'run_import' ] );
    }

    public static function add_intervals( array $schedules ): array {
        if ( ! isset( $schedules['wai_every_30min'] ) ) {
            $schedules['wai_every_30min'] = [
                'interval' => 30 * MINUTE_IN_SECONDS,
                'display'  => __( 'Cada 30 minutos', 'wp-blog-importer' ),
            ];
        }
        if ( ! isset( $schedules['wai_every_2hours'] ) ) {
            $schedules['wai_every_2hours'] = [
                'interval' => 2 * HOUR_IN_SECONDS,
                'display'  => __( 'Cada 2 horas', 'wp-blog-importer' ),
            ];
        }
        if ( ! isset( $schedules['wai_every_6hours'] ) ) {
            $schedules['wai_every_6hours'] = [
                'interval' => 6 * HOUR_IN_SECONDS,
                'display'  => __( 'Cada 6 horas', 'wp-blog-importer' ),
            ];
        }
        if ( ! isset( $schedules['wai_every_12hours'] ) ) {
            $schedules['wai_every_12hours'] = [
                'interval' => 12 * HOUR_IN_SECONDS,
                'display'  => __( 'Cada 12 horas', 'wp-blog-importer' ),
            ];
        }
        return $schedules;
    }

    public static function run_import(): void {
        $importer = new WBI_Importer();
        $importer->run();
    }

    /**
     * Reprograma el cron con una nueva frecuencia.
     * Llamado desde el admin cuando cambia la frecuencia.
     */
    public static function reschedule( string $new_frequency ): void {
        $hook = 'wai_import_cron_hook';

        $timestamp = wp_next_scheduled( $hook );
        if ( $timestamp ) {
            wp_unschedule_event( $timestamp, $hook );
        }

        wp_schedule_event( time(), $new_frequency, $hook );
    }
}