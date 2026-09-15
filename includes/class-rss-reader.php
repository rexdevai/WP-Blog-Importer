<?php
defined( 'ABSPATH' ) || exit;

if ( class_exists( 'WBI_RSS_Reader' ) ) {
    return;
}

/**
 * Lee y parsea feeds RSS.
 * Extrae: título, descripción, link, fecha, imágenes (todas) y categorías.
 */
class WBI_RSS_Reader {

    /**
     * @return array<int, array{
     *   title: string, description: string, link: string, date: string,
     *   image: string, images: string[], category: string, categories: string[]
     * }>
     */
    public static function fetch( string $feed_url, int $limit = 10 ): array {
        if ( empty( $feed_url ) ) {
            WBI_Importer::log( 'ERROR', 'RSS feed URL is empty.' );
            return [];
        }

        $response = wp_remote_get( $feed_url, [
            'timeout'    => 25,
            'user-agent' => 'Mozilla/5.0 (compatible; WP-Blog-Importer/' . WBI_VERSION . ')',
        ] );

        if ( is_wp_error( $response ) ) {
            WBI_Importer::log( 'ERROR', 'RSS fetch failed: ' . $response->get_error_message() );
            return [];
        }

        $status = wp_remote_retrieve_response_code( $response );
        if ( 200 !== (int) $status ) {
            WBI_Importer::log( 'ERROR', "RSS fetch returned HTTP {$status} for {$feed_url}" );
            return [];
        }

        $body = wp_remote_retrieve_body( $response );
        if ( empty( $body ) ) {
            WBI_Importer::log( 'WARNING', 'RSS feed returned empty body.' );
            return [];
        }

        return self::parse( $body, $limit );
    }

    private static function parse( string $xml_body, int $limit ): array {
        libxml_use_internal_errors( true );
        $xml = simplexml_load_string( $xml_body, 'SimpleXMLElement', LIBXML_NOCDATA );

        if ( false === $xml ) {
            $errors = libxml_get_errors();
            libxml_clear_errors();
            $msg = ! empty( $errors ) ? $errors[0]->message : 'Unknown XML error';
            WBI_Importer::log( 'ERROR', 'XML parse failed: ' . trim( $msg ) );
            return [];
        }
        libxml_clear_errors();

        $namespaces = $xml->getNamespaces( true );
        $channel    = $xml->channel ?? null;

        if ( null === $channel ) {
            WBI_Importer::log( 'ERROR', 'RSS channel element not found.' );
            return [];
        }

        $items = [];
        $count = 0;

        foreach ( $channel->item as $item ) {
            if ( $count >= $limit ) {
                break;
            }

            $title       = self::clean_text( (string) $item->title );
            $link        = self::clean_text( (string) $item->link );
            $pub_date    = self::clean_text( (string) $item->pubDate );
            $description = self::extract_description( $item, $namespaces );
            $images      = self::extract_images( $item, $namespaces );
            $categories  = self::extract_categories( $item );

            if ( empty( $title ) || empty( $link ) ) {
                continue;
            }

            $items[] = [
                'title'       => $title,
                'description' => $description,
                'link'        => $link,
                'date'        => $pub_date,
                'image'       => $images[0] ?? '',
                'images'      => $images,
                'category'    => $categories[0] ?? '',
                'categories'  => $categories,
            ];

            $count++;
        }

        return $items;
    }

    private static function extract_description( SimpleXMLElement $item, array $namespaces ): string {
        if ( isset( $namespaces['content'] ) ) {
            $content_ns = $item->children( $namespaces['content'] );
            $encoded    = (string) ( $content_ns->encoded ?? '' );
            if ( ! empty( $encoded ) ) {
                return self::strip_html( $encoded );
            }
        }
        $description = (string) ( $item->description ?? '' );
        return self::strip_html( $description );
    }

    /**
     * Extrae TODAS las imágenes del ítem en orden de preferencia:
     * media:content → media:thumbnail → enclosure → <img> del HTML.
     *
     * @return string[]
     */
    private static function extract_images( SimpleXMLElement $item, array $namespaces ): array {
        $images = [];

        // 1. media:content y media:thumbnail
        if ( isset( $namespaces['media'] ) ) {
            $media = $item->children( $namespaces['media'] );

            if ( ! empty( $media->content ) ) {
                foreach ( $media->content as $mc ) {
                    $attrs = $mc->attributes();
                    $url   = (string) ( $attrs['url'] ?? '' );
                    if ( $url !== '' ) {
                        $images[] = $url;
                    }
                }
            }
            if ( ! empty( $media->thumbnail ) ) {
                foreach ( $media->thumbnail as $mt ) {
                    $attrs = $mt->attributes();
                    $url   = (string) ( $attrs['url'] ?? '' );
                    if ( $url !== '' ) {
                        $images[] = $url;
                    }
                }
            }
        }

        // 2. enclosure
        if ( ! empty( $item->enclosure ) ) {
            foreach ( $item->enclosure as $enc ) {
                $attrs = $enc->attributes();
                $url   = (string) ( $attrs['url'] ?? '' );
                $type  = (string) ( $attrs['type'] ?? '' );
                if ( $url !== '' && ( str_starts_with( $type, 'image/' ) || self::looks_like_image( $url ) ) ) {
                    $images[] = $url;
                }
            }
        }

        // 3. <img> dentro del HTML
        $html_sources = [];
        if ( isset( $namespaces['content'] ) ) {
            $content_ns = $item->children( $namespaces['content'] );
            $html_sources[] = (string) ( $content_ns->encoded ?? '' );
        }
        $html_sources[] = (string) ( $item->description ?? '' );

        foreach ( $html_sources as $html ) {
            if ( $html === '' ) {
                continue;
            }
            if ( preg_match_all( '/<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $html, $m ) ) {
                foreach ( $m[1] as $url ) {
                    $images[] = $url;
                }
            }
        }

        // Deduplicar conservando orden.
        $clean = [];
        foreach ( $images as $url ) {
            $url = trim( (string) $url );
            if ( $url !== '' && ! in_array( $url, $clean, true ) ) {
                $clean[] = $url;
            }
        }

        return $clean;
    }

    /** @return string[] */
    private static function extract_categories( SimpleXMLElement $item ): array {
        $categories = [];
        if ( ! empty( $item->category ) ) {
            foreach ( $item->category as $cat ) {
                $name = self::clean_text( (string) $cat );
                if ( $name !== '' && ! in_array( $name, $categories, true ) ) {
                    $categories[] = $name;
                }
            }
        }
        return $categories;
    }

    private static function looks_like_image( string $url ): bool {
        $path = strtolower( parse_url( $url, PHP_URL_PATH ) ?? '' );
        foreach ( [ '.jpg', '.jpeg', '.png', '.gif', '.webp', '.avif', '.bmp' ] as $ext ) {
            if ( str_ends_with( $path, $ext ) ) {
                return true;
            }
        }
        return false;
    }

    private static function clean_text( string $text ): string {
        return trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
    }

    private static function strip_html( string $html ): string {
        $html = preg_replace( '/<br\s*\/?>/i', "\n", $html );
        $html = preg_replace( '/<\/p>/i', "\n\n", $html );
        $text = wp_strip_all_tags( $html );
        $text = preg_replace( '/\n{3,}/', "\n\n", $text );
        return trim( $text ?? '' );
    }
}