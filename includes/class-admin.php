<?php
defined( 'ABSPATH' ) || exit;

if ( class_exists( 'WBI_Admin' ) ) {
    return;
}

/**
 * Panel de administración del plugin en WP Admin.
 */
class WBI_Admin {

    private const MENU_SLUG    = 'wp-blog-importer';
    private const OPTION_GROUP = 'wbi_settings_group';
    private const NONCE_ACTION = 'wbi_admin_action';

    public static function init(): void {
        add_action( 'admin_menu',                [ self::class, 'register_menu' ] );
        add_action( 'admin_init',                [ self::class, 'register_settings' ] );
        add_action( 'admin_post_wbi_import_now', [ self::class, 'handle_import_now' ] );
        add_action( 'admin_post_wbi_clear_log',  [ self::class, 'handle_clear_log' ] );
        add_action( 'admin_enqueue_scripts',     [ self::class, 'enqueue_styles' ] );
    }

    public static function register_menu(): void {
        add_options_page(
            __( 'WP Blog Importer', 'wp-blog-importer' ),
            __( 'Blog Importer', 'wp-blog-importer' ),
            'manage_options',
            self::MENU_SLUG,
            [ self::class, 'render_page' ]
        );
    }

    public static function register_settings(): void {
        register_setting( self::OPTION_GROUP, 'wai_gemini_api_key', [
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '',
        ] );
        register_setting( self::OPTION_GROUP, 'wai_gemini_model', [
            'sanitize_callback' => [ self::class, 'sanitize_model' ],
            'default'           => 'gemini-2.0-flash',
        ] );
        register_setting( self::OPTION_GROUP, 'wai_feed_url', [
            'sanitize_callback' => 'esc_url_raw',
            'default'           => '',
        ] );
        register_setting( self::OPTION_GROUP, 'wai_per_run', [
            'sanitize_callback' => [ self::class, 'sanitize_per_run' ],
            'default'           => 5,
        ] );
        register_setting( self::OPTION_GROUP, 'wai_cron_frequency', [
            'sanitize_callback' => [ self::class, 'sanitize_frequency' ],
            'default'           => 'hourly',
        ] );

        // Reprogramar el cron si cambia la frecuencia.
        add_action( 'update_option_wai_cron_frequency', [ self::class, 'on_frequency_change' ], 10, 2 );
    }

    public static function sanitize_model( string $value ): string {
        $value = sanitize_text_field( $value );
        return $value !== '' ? $value : 'gemini-2.0-flash';
    }

    public static function sanitize_per_run( $value ): int {
        return max( 1, min( 20, absint( $value ) ) );
    }

    public static function sanitize_frequency( $value ): string {
        $allowed = [ 'wai_every_30min', 'hourly', 'wai_every_2hours', 'wai_every_6hours', 'wai_every_12hours', 'daily' ];
        $value   = is_string( $value ) ? $value : 'hourly';
        return in_array( $value, $allowed, true ) ? $value : 'hourly';
    }

    public static function on_frequency_change( $old, $new ): void {
        WBI_Cron::reschedule( (string) $new );
    }

    public static function enqueue_styles( string $hook ): void {
        if ( 'settings_page_' . self::MENU_SLUG !== $hook ) {
            return;
        }
        wp_add_inline_style( 'wp-admin', self::inline_css() );
    }

    // -------------------------------------------------------------------------
    // Acciones POST
    // -------------------------------------------------------------------------

    public static function handle_import_now(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Sin permisos.', 'wp-blog-importer' ) );
        }
        check_admin_referer( self::NONCE_ACTION );

        $importer = new WBI_Importer();
        $stats    = $importer->run();

        $msg = sprintf(
            'Importación completada: %d importados, %d omitidos, %d errores.',
            $stats['imported'],
            $stats['skipped'],
            $stats['errors']
        );

        wp_safe_redirect( add_query_arg( [
            'page'       => self::MENU_SLUG,
            'wbi_notice' => rawurlencode( $msg ),
        ], admin_url( 'options-general.php' ) ) );
        exit;
    }

    public static function handle_clear_log(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Sin permisos.', 'wp-blog-importer' ) );
        }
        check_admin_referer( self::NONCE_ACTION );
        update_option( 'wai_activity_log', [] );

        wp_safe_redirect( add_query_arg( [
            'page'       => self::MENU_SLUG,
            'wbi_notice' => rawurlencode( 'Log limpiado.' ),
        ], admin_url( 'options-general.php' ) ) );
        exit;
    }

    // -------------------------------------------------------------------------
    // Render
    // -------------------------------------------------------------------------

    public static function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $api_key    = (string) get_option( 'wai_gemini_api_key', '' );
        $model      = (string) get_option( 'wai_gemini_model', 'gemini-2.0-flash' );
        $feed_url   = (string) get_option( 'wai_feed_url', '' );
        $per_run    = (int) get_option( 'wai_per_run', 5 );
        $frequency  = (string) get_option( 'wai_cron_frequency', 'hourly' );
        $last_run   = get_option( 'wai_last_run', null );
        $log        = get_option( 'wai_activity_log', [] );
        $notice     = isset( $_GET['wbi_notice'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['wbi_notice'] ) ) ) : '';
        $settings_updated = isset( $_GET['settings-updated'] ) && $_GET['settings-updated'];

        // Secret ya generado en activación; si por alguna razón no existe, generarlo aquí.
        $cron_secret = (string) get_option( 'wbi_cron_secret', '' );
        if ( $cron_secret === '' ) {
            $cron_secret = wp_generate_password( 32, false );
            update_option( 'wbi_cron_secret', $cron_secret );
        }
        $rest_run_url = rest_url( 'wp-blog-importer/v1/run' ) . '?secret=' . rawurlencode( $cron_secret );

        $known_models = [
            'gemini-2.0-flash',
            'gemini-2.0-flash-lite',
            'gemini-1.5-flash',
            'gemini-1.5-pro',
            'gemini-2.5-flash',
            'gemini-2.5-pro',
        ];
        $is_custom_model = ! in_array( $model, $known_models, true );

        $freq_options = [
            'wai_every_30min'   => 'Cada 30 minutos',
            'hourly'            => 'Cada hora',
            'wai_every_2hours'  => 'Cada 2 horas',
            'wai_every_6hours'  => 'Cada 6 horas',
            'wai_every_12hours' => 'Cada 12 horas',
            'daily'             => 'Una vez al día',
        ];

        ?>
        <div class="wrap wbi-wrap">
            <h1><span class="wbi-icon">&#x1F4E1;</span> <?php esc_html_e( 'WP Blog Importer', 'wp-blog-importer' ); ?></h1>

            <?php if ( $settings_updated ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Configuración guardada.', 'wp-blog-importer' ); ?></p></div>
            <?php endif; ?>
            <?php if ( $notice !== '' ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
            <?php endif; ?>

            <div class="wbi-grid">

                <div class="wbi-card">
                    <h2><?php esc_html_e( 'Configuración', 'wp-blog-importer' ); ?></h2>

                    <form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
                        <?php settings_fields( self::OPTION_GROUP ); ?>

                        <table class="form-table" role="presentation">
                            <tr>
                                <th scope="row"><label for="wai_gemini_api_key"><?php esc_html_e( 'API Key de Gemini', 'wp-blog-importer' ); ?></label></th>
                                <td>
                                    <input type="password" id="wai_gemini_api_key" name="wai_gemini_api_key"
                                           value="<?php echo esc_attr( $api_key ); ?>"
                                           class="regular-text" autocomplete="off">
                                    <p class="description">
                                        <?php esc_html_e( 'Obtén tu clave en', 'wp-blog-importer' ); ?>
                                        <a href="https://aistudio.google.com/app/apikey" target="_blank" rel="noopener">Google AI Studio</a>.
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wai_gemini_model"><?php esc_html_e( 'Modelo Gemini', 'wp-blog-importer' ); ?></label></th>
                                <td>
                                    <select id="wbi_model_select" onchange="document.getElementById('wai_gemini_model').value=this.value; document.getElementById('wbi_model_custom').style.display=this.value==='__custom'?'block':'none';">
                                        <?php foreach ( $known_models as $m ) : ?>
                                            <option value="<?php echo esc_attr( $m ); ?>" <?php selected( ! $is_custom_model && $model === $m ); ?>>
                                                <?php echo esc_html( $m ); ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <option value="__custom" <?php selected( $is_custom_model ); ?>>Otro (especificar)...</option>
                                    </select>
                                    <div id="wbi_model_custom" style="margin-top:6px;<?php echo $is_custom_model ? '' : 'display:none'; ?>">
                                        <input type="text" placeholder="ej: gemini-2.0-flash-exp"
                                               value="<?php echo $is_custom_model ? esc_attr( $model ) : ''; ?>"
                                               oninput="document.getElementById('wai_gemini_model').value=this.value"
                                               class="regular-text">
                                    </div>
                                    <input type="hidden" id="wai_gemini_model" name="wai_gemini_model" value="<?php echo esc_attr( $model ); ?>">
                                    <p class="description"><?php esc_html_e( 'Puedes escribir cualquier modelo disponible en tu cuenta de Google AI.', 'wp-blog-importer' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wai_feed_url"><?php esc_html_e( 'URL del feed RSS', 'wp-blog-importer' ); ?></label></th>
                                <td>
                                    <input type="url" id="wai_feed_url" name="wai_feed_url"
                                           value="<?php echo esc_attr( $feed_url ); ?>"
                                           class="regular-text" placeholder="https://sitio.com/feed/">
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wai_per_run"><?php esc_html_e( 'Artículos por ejecución', 'wp-blog-importer' ); ?></label></th>
                                <td>
                                    <input type="number" id="wai_per_run" name="wai_per_run"
                                           value="<?php echo esc_attr( $per_run ); ?>"
                                           min="1" max="20" class="small-text">
                                    <p class="description"><?php esc_html_e( 'Entre 1 y 20. Cada artículo consume una llamada a Gemini.', 'wp-blog-importer' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wai_cron_frequency"><?php esc_html_e( 'Frecuencia de importación', 'wp-blog-importer' ); ?></label></th>
                                <td>
                                    <select id="wai_cron_frequency" name="wai_cron_frequency">
                                        <?php foreach ( $freq_options as $slug => $label ) : ?>
                                            <option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $frequency === $slug ); ?>>
                                                <?php echo esc_html( $label ); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <p class="description"><?php esc_html_e( 'Solo aplica si usas WP-Cron. Si usas cron del servidor (recomendado), ignora esta opción.', 'wp-blog-importer' ); ?></p>
                                </td>
                            </tr>
                        </table>

                        <?php submit_button( __( 'Guardar configuración', 'wp-blog-importer' ) ); ?>
                    </form>

                    <hr style="margin:24px 0;">
                    <h3 style="margin-top:0;"><?php esc_html_e( 'Cron del servidor (recomendado)', 'wp-blog-importer' ); ?></h3>
                    <p class="description"><?php esc_html_e( 'Usa estos comandos en el crontab de tu servidor para ejecutar la importación de forma independiente a las visitas del sitio.', 'wp-blog-importer' ); ?></p>
                    <p><strong><?php esc_html_e( 'Comando crontab (cada hora):', 'wp-blog-importer' ); ?></strong></p>
                    <pre class="wbi-pre"><?php echo esc_html( '0 * * * * curl -s "' . $rest_run_url . '" >/dev/null 2>&1' ); ?></pre>
                    <p><strong><?php esc_html_e( 'Cada 30 minutos:', 'wp-blog-importer' ); ?></strong></p>
                    <pre class="wbi-pre"><?php echo esc_html( '*/30 * * * * curl -s "' . $rest_run_url . '" >/dev/null 2>&1' ); ?></pre>
                    <p class="description">
                        <?php esc_html_e( 'Copia el comando en el crontab de tu servidor (cPanel > Cron Jobs).', 'wp-blog-importer' ); ?>
                        <br><strong><?php esc_html_e( 'Secret actual:', 'wp-blog-importer' ); ?></strong> <code><?php echo esc_html( $cron_secret ); ?></code>
                    </p>
                </div>

                <div>
                    <div class="wbi-card">
                        <h2><?php esc_html_e( 'Estado', 'wp-blog-importer' ); ?></h2>
                        <table class="wbi-status-table">
                            <tr>
                                <td><?php esc_html_e( 'API Key', 'wp-blog-importer' ); ?></td>
                                <td>
                                    <?php if ( $api_key !== '' ) : ?>
                                        <span class="wbi-badge wbi-badge--ok"><?php esc_html_e( 'Configurada', 'wp-blog-importer' ); ?></span>
                                    <?php else : ?>
                                        <span class="wbi-badge wbi-badge--err"><?php esc_html_e( 'No configurada', 'wp-blog-importer' ); ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr>
                                <td><?php esc_html_e( 'Modelo activo', 'wp-blog-importer' ); ?></td>
                                <td><code><?php echo esc_html( $model ); ?></code></td>
                            </tr>
                            <tr>
                                <td><?php esc_html_e( 'Feed configurado', 'wp-blog-importer' ); ?></td>
                                <td>
                                    <?php if ( $feed_url !== '' ) : ?>
                                        <span class="wbi-badge wbi-badge--ok"><?php esc_html_e( 'Sí', 'wp-blog-importer' ); ?></span>
                                    <?php else : ?>
                                        <span class="wbi-badge wbi-badge--err"><?php esc_html_e( 'No configurado', 'wp-blog-importer' ); ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php if ( $last_run ) : ?>
                            <tr>
                                <td><?php esc_html_e( 'Última ejecución', 'wp-blog-importer' ); ?></td>
                                <td><strong><?php echo esc_html( $last_run['timestamp'] ); ?></strong></td>
                            </tr>
                            <tr>
                                <td><?php esc_html_e( 'Resultado', 'wp-blog-importer' ); ?></td>
                                <td>
                                    <?php
                                    $s = $last_run['stats'];
                                    printf(
                                        '<span class="wbi-badge wbi-badge--ok">%d import.</span> <span class="wbi-badge">%d omit.</span> <span class="wbi-badge wbi-badge--err">%d err.</span>',
                                        (int) $s['imported'],
                                        (int) $s['skipped'],
                                        (int) $s['errors']
                                    );
                                    ?>
                                </td>
                            </tr>
                            <?php endif; ?>
                        </table>

                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;">
                            <input type="hidden" name="action" value="wbi_import_now">
                            <?php wp_nonce_field( self::NONCE_ACTION ); ?>
                            <?php submit_button(
                                __( 'Importar ahora', 'wp-blog-importer' ),
                                ( $api_key === '' || $feed_url === '' ) ? 'secondary' : 'primary',
                                'submit',
                                false,
                                ( $api_key === '' || $feed_url === '' ) ? [ 'disabled' => 'disabled' ] : []
                            ); ?>
                            <?php if ( $api_key === '' || $feed_url === '' ) : ?>
                                <p class="description" style="color:#d63638;"><?php esc_html_e( 'Configura la API Key y el feed antes de importar.', 'wp-blog-importer' ); ?></p>
                            <?php endif; ?>
                        </form>
                    </div>

                    <div class="wbi-card">
                        <h2>
                            <?php esc_html_e( 'Log de actividad', 'wp-blog-importer' ); ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:12px;">
                                <input type="hidden" name="action" value="wbi_clear_log">
                                <?php wp_nonce_field( self::NONCE_ACTION ); ?>
                                <button type="submit" class="button button-small"><?php esc_html_e( 'Limpiar log', 'wp-blog-importer' ); ?></button>
                            </form>
                        </h2>
                        <?php if ( empty( $log ) ) : ?>
                            <p class="description"><?php esc_html_e( 'Sin entradas aún.', 'wp-blog-importer' ); ?></p>
                        <?php else : ?>
                            <div class="wbi-log">
                                <?php foreach ( array_slice( $log, 0, 50 ) as $entry ) :
                                    $cls = 'wbi-log__entry';
                                    if ( str_contains( $entry, '[ERROR]' ) )   $cls .= ' wbi-log__entry--error';
                                    if ( str_contains( $entry, '[WARNING]' ) ) $cls .= ' wbi-log__entry--warn';
                                ?>
                                    <div class="<?php echo esc_attr( $cls ); ?>"><?php echo esc_html( $entry ); ?></div>
                                <?php endforeach; ?>
                            </div>
                            <?php if ( count( $log ) > 50 ) : ?>
                                <p class="description"><?php printf( esc_html__( 'Mostrando 50 de %d entradas.', 'wp-blog-importer' ), count( $log ) ); ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>
        <?php
    }

    private static function inline_css(): string {
        return '
        .wbi-wrap{max-width:1100px}
        .wbi-wrap h1{display:flex;align-items:center;gap:8px}
        .wbi-icon{font-size:24px}
        .wbi-grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:20px}
        @media(max-width:900px){.wbi-grid{grid-template-columns:1fr}}
        .wbi-card{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:20px;margin-bottom:20px}
        .wbi-card h2{margin-top:0;border-bottom:1px solid #f0f0f0;padding-bottom:10px}
        .wbi-status-table{width:100%;border-collapse:collapse}
        .wbi-status-table td{padding:6px 4px;border-bottom:1px solid #f0f0f0;vertical-align:middle}
        .wbi-status-table td:first-child{color:#646970;width:55%}
        .wbi-badge{display:inline-block;padding:2px 8px;border-radius:3px;font-size:12px;font-weight:600;background:#f0f0f0;color:#3c434a}
        .wbi-badge--ok{background:#d1e7dd;color:#0a3622}
        .wbi-badge--warn{background:#fff3cd;color:#664d03}
        .wbi-badge--err{background:#f8d7da;color:#58151c}
        .wbi-log{font-family:monospace;font-size:12px;max-height:320px;overflow-y:auto;background:#f6f7f7;border:1px solid #dcdcde;border-radius:3px;padding:8px}
        .wbi-log__entry{padding:3px 0;border-bottom:1px solid #ebebeb}
        .wbi-log__entry--error{color:#d63638}
        .wbi-log__entry--warn{color:#996800}
        .wbi-pre{background:#1e1e1e;color:#d4d4d4;padding:10px 14px;border-radius:4px;font-size:12px;overflow-x:auto;white-space:pre}
        ';
    }
}