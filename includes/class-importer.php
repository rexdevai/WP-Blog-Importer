<?php
defined( 'ABSPATH' ) || exit;

if ( class_exists( 'WBI_Importer' ) ) {
    return;
}

/**
 * Orquesta el flujo completo: RSS → Gemini → categoría → imágenes → post.
 */
class WBI_Importer {

    private int $per_run;
    private string $feed_url;
    private WBI_Gemini $gemini;

    public function __construct() {
        $this->feed_url = (string) get_option( 'wai_feed_url', '' );
        $this->per_run  = max( 1, (int) get_option( 'wai_per_run', 5 ) );
        $api_key        = (string) get_option( 'wai_gemini_api_key', '' );
        $model          = (string) get_option( 'wai_gemini_model', 'gemini-2.0-flash' );
        $this->gemini   = new WBI_Gemini( $api_key, $model );
    }

    /**
     * @return array{imported: int, skipped: int, errors: int}
     */
    public function run(): array {
        $stats = [ 'imported' => 0, 'skipped' => 0, 'errors' => 0 ];

        $api_key = (string) get_option( 'wai_gemini_api_key', '' );
        if ( $api_key === '' ) {
            self::log( 'ERROR', 'Gemini API key not configured. Import aborted.' );
            $this->update_last_run( $stats );
            return $stats;
        }

        if ( $this->feed_url === '' ) {
            self::log( 'ERROR', 'RSS feed URL not configured. Import aborted.' );
            $this->update_last_run( $stats );
            return $stats;
        }

        // Leer MUCHOS más ítems que per_run, para poder saltar duplicados y seguir avanzando.
        $fetch_limit = min( max( WBI_FETCH_LIMIT, $this->per_run * 3 ), 100 );
        self::log( 'INFO', "Import started. Feed: {$this->feed_url} (per_run={$this->per_run}, fetch_limit={$fetch_limit})" );

        $items = WBI_RSS_Reader::fetch( $this->feed_url, $fetch_limit );

        if ( empty( $items ) ) {
            self::log( 'WARNING', 'No items returned from RSS feed.' );
            $this->update_last_run( $stats );
            return $stats;
        }

        $imported = 0;
        foreach ( $items as $item ) {
            if ( $imported >= $this->per_run ) {
                break; // Ya alcanzamos la cuota de nuevos posts.
            }

            $result = $this->process_item( $item );
            $stats[ $result ]++;

            if ( 'imported' === $result ) {
                $imported++;
            }
        }

        $summary = "Import finished. Imported: {$stats['imported']}, Skipped: {$stats['skipped']}, Errors: {$stats['errors']}";
        self::log( 'INFO', $summary );
        $this->update_last_run( $stats );

        return $stats;
    }

    private function process_item( array $item ): string {
        $source_url = $item['link'];

        if ( $this->is_duplicate( $source_url ) ) {
            self::log( 'INFO', "Skipped (duplicate): {$source_url}" );
            return 'skipped';
        }

        $generated = $this->gemini->generate( $item );

        if ( empty( $generated['title'] ) || empty( $generated['body'] ) ) {
            self::log( 'ERROR', "Gemini returned empty content for: {$source_url}" );
            return 'errors';
        }

        $post_title   = sanitize_text_field( $generated['title'] );
        $post_content = $this->format_content( $generated['body'] );

        if ( $post_title === '' ) {
            $post_title = sanitize_text_field( $item['title'] );
        }

        // Crear post como borrador. post_date en hora LOCAL del sitio.
        $post_id = wp_insert_post( [
            'post_title'   => $post_title,
            'post_content' => wp_kses_post( $post_content ),
            'post_status'  => 'draft',
            'post_type'    => 'post',
            'post_date'    => $this->parse_date_local( $item['date'] ), // '' usa fecha actual
        ], true );

        if ( is_wp_error( $post_id ) ) {
            self::log( 'ERROR', 'wp_insert_post failed: ' . $post_id->get_error_message() );
            return 'errors';
        }

        // Guardar URL original para deduplicación.
        update_post_meta( $post_id, 'wai_source_url', esc_url_raw( $source_url ) );

        // Categoría desde el feed.
        $this->assign_category( $post_id, $item );

        // Imagen destacada.
        if ( ! empty( $item['image'] ) ) {
            $this->attach_featured_image( $post_id, $item['image'] );
        }

        // Imágenes dentro del contenido (todas menos la destacada).
        $this->insert_content_images( $post_id, $item['images'] ?? [] );

        self::log( 'INFO', "Imported post ID {$post_id}: {$post_title}" );
        return 'imported';
    }

    /**
     * Crea (si no existe) y asigna la categoría del ítem RSS al post.
     */
    private function assign_category( int $post_id, array $item ): void {
        $name = trim( (string) ( $item['category'] ?? '' ) );
        if ( $name === '' ) {
            return;
        }

        $term = get_term_by( 'name', $name, 'category' );

        if ( $term instanceof WP_Term ) {
            $term_id = (int) $term->term_id;
        } else {
            $created = wp_insert_term( $name, 'category' );
            if ( is_wp_error( $created ) ) {
                $existing_id = $created->get_error_data( 'term_exists' );
                if ( ! $existing_id ) {
                    self::log( 'WARNING', "Could not create category '{$name}': " . $created->get_error_message() );
                    return;
                }
                $term_id = (int) $existing_id;
            } else {
                $term_id = (int) $created['term_id'];
            }
        }

        $result = wp_set_post_categories( $post_id, [ $term_id ], false );
        if ( is_wp_error( $result ) ) {
            self::log( 'WARNING', "Could not assign category '{$name}' to post {$post_id}." );
        }
    }

    private function is_duplicate( string $source_url ): bool {
        $existing = get_posts( [
            'post_type'        => 'post',
            'post_status'      => 'any',
            'meta_key'         => 'wai_source_url',
            'meta_value'       => esc_url_raw( $source_url ),
            'numberposts'      => 1,
            'fields'           => 'ids',
            'suppress_filters' => false,
        ] );

        return ! empty( $existing );
    }

    private function format_content( string $text ): string {
        // Limpiar marcadores markdown residuales.
        $text = preg_replace( '/\*{1,2}([^*]+)\*{1,2}/', '$1', $text );
        $text = preg_replace( '/_{1,2}([^_]+)_{1,2}/', '$1', $text );

        $paragraphs = preg_split( '/\n{2,}/', $text );
        $html       = '';

        foreach ( $paragraphs as $p ) {
            $p = trim( str_replace( "\n", ' ', (string) $p ) );
            if ( $p !== '' ) {
                $html .= '<p>' . esc_html( $p ) . '</p>' . "\n";
            }
        }

        return trim( $html );
    }

    private function attach_featured_image( int $post_id, string $image_url ): void {
        $attachment_id = $this->sideload_image( $image_url, $post_id );

        if ( ! $attachment_id ) {
            return;
        }

        set_post_thumbnail( $post_id, $attachment_id );
    }

    /**
     * Descarga las imágenes del ítem (excepto la destacada) y las inserta
     * intercaladas entre los párrafos del post.
     *
     * @param string[] $images
     */
    private function insert_content_images( int $post_id, array $images ): void {
        $inline = array_slice( $images, 1 ); // Excluir la primera (ya es destacada).
        if ( empty( $inline ) ) {
            return;
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            return;
        }

        $img_tags = [];
        foreach ( $inline as $url ) {
            $att_id = $this->sideload_image( $url, $post_id );
            if ( ! $att_id ) {
                continue;
            }
            $src = wp_get_attachment_image_url( $att_id, 'large' );
            if ( ! $src ) {
                continue;
            }
            $alt = (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true );
            $img_tags[] = sprintf(
                '<figure class="wp-block-image size-large"><img src="%s" alt="%s" /></figure>',
                esc_url( $src ),
                esc_attr( $alt )
            );
        }

        if ( empty( $img_tags ) ) {
            return;
        }

        // Repartir una imagen después de cada 2º </p>.
        $parts     = preg_split( '/(<\/p>)/', $post->post_content, -1, PREG_SPLIT_DELIM_CAPTURE );
        $output    = '';
        $p_counter = 0;
        $img_index = 0;
        $total     = count( $img_tags );

        foreach ( $parts as $chunk ) {
            $output .= $chunk;
            if ( $chunk === '</p>' ) {
                $p_counter++;
                if ( $p_counter % 2 === 0 && $img_index < $total ) {
                    $output .= "\n" . $img_tags[ $img_index ] . "\n";
                    $img_index++;
                }
            }
        }

        // Sobrantes al final.
        while ( $img_index < $total ) {
            $output .= "\n" . $img_tags[ $img_index ] . "\n";
            $img_index++;
        }

        wp_update_post( [
            'ID'           => $post_id,
            'post_content' => $output,
        ] );
    }

    /**
     * Descarga una imagen remota y la guarda como adjunto.
     * @return int Attachment ID o 0 si falla.
     */
    private function sideload_image( string $image_url, int $post_id ): int {
        if ( $image_url === '' ) {
            return 0;
        }

        if ( ! function_exists( 'media_sideload_image' ) ) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $result = media_sideload_image( $image_url, $post_id, null, 'id' );

        if ( is_wp_error( $result ) ) {
            self::log( 'WARNING', "Image sideload failed ({$image_url}): " . $result->get_error_message() );
            return 0;
        }

        return (int) $result;
    }

    /**
     * Convierte una fecha RSS al formato MySQL en hora LOCAL del sitio.
     * @return string '' para que WP use la fecha actual.
     */
    private function parse_date_local( string $rss_date ): string {
        if ( $rss_date === '' ) {
            return '';
        }

        $timestamp = strtotime( $rss_date );
        if ( false === $timestamp ) {
            return '';
        }

        $gmt   = gmdate( 'Y-m-d H:i:s', $timestamp );
        $local = get_date_from_gmt( $gmt );

        return $local ?: '';
    }

    private function update_last_run( array $stats ): void {
        update_option( 'wai_last_run', [
            'timestamp' => current_time( 'mysql' ),
            'stats'     => $stats,
        ] );
    }

    public static function log( string $level, string $message ): void {
        $timestamp = current_time( 'Y-m-d H:i:s' );
        $entry     = "[{$timestamp}] [{$level}] {$message}";

        $log = get_option( 'wai_activity_log', [] );
        if ( ! is_array( $log ) ) {
            $log = [];
        }

        array_unshift( $log, $entry );
        if ( count( $log ) > 200 ) {
            $log = array_slice( $log, 0, 200 );
        }
        update_option( 'wai_activity_log', $log );

        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( 'WP-Blog-Importer: ' . $entry );
        }
    }
}