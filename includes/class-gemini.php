<?php
defined( 'ABSPATH' ) || exit;

if ( class_exists( 'WBI_Gemini' ) ) {
    return;
}

/**
 * Wrapper para la API de Gemini.
 * Devuelve título y cuerpo separados usando JSON mode (responseSchema).
 */
class WBI_Gemini {

    private const API_BASE      = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s';
    private const DEFAULT_MODEL = 'gemini-2.0-flash';

    private string $api_key;
    private string $model;

    public function __construct( string $api_key, string $model = self::DEFAULT_MODEL ) {
        $this->api_key = $api_key;
        $this->model   = $model;
    }

    /**
     * @param array $data Datos del ítem RSS.
     * @return array{title: string, body: string} Título y cuerpo (vacíos si falla).
     */
    public function generate( array $data ): array {
        $empty = [ 'title' => '', 'body' => '' ];

        $prompt = $this->build_prompt( $data );
        $url    = sprintf( self::API_BASE, $this->model, $this->api_key );

        $body = wp_json_encode( [
            'contents' => [
                [
                    'parts' => [
                        [ 'text' => $prompt ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature'      => 0.85,
                'topK'             => 40,
                'topP'             => 0.95,
                'maxOutputTokens'  => 4096,
                'responseMimeType' => 'application/json',
                'responseSchema'   => [
                    'type'       => 'object',
                    'properties' => [
                        'title' => [
                            'type'        => 'string',
                            'description' => 'Título atractivo, claro, de 40 a 90 caracteres, sin HTML.',
                        ],
                        'body'  => [
                            'type'        => 'string',
                            'description' => 'Cuerpo del artículo en texto plano. Mínimo 500 palabras. Párrafos separados por doble salto de línea. Sin HTML ni markdown.',
                        ],
                    ],
                    'required'   => [ 'title', 'body' ],
                ],
            ],
            'safetySettings' => [
                [ 'category' => 'HARM_CATEGORY_HARASSMENT',        'threshold' => 'BLOCK_MEDIUM_AND_ABOVE' ],
                [ 'category' => 'HARM_CATEGORY_HATE_SPEECH',       'threshold' => 'BLOCK_MEDIUM_AND_ABOVE' ],
                [ 'category' => 'HARM_CATEGORY_SEXUALLY_EXPLICIT', 'threshold' => 'BLOCK_MEDIUM_AND_ABOVE' ],
                [ 'category' => 'HARM_CATEGORY_DANGEROUS_CONTENT', 'threshold' => 'BLOCK_MEDIUM_AND_ABOVE' ],
            ],
        ] );

        $response = wp_remote_post( $url, [
            'timeout' => 60,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => $body,
        ] );

        if ( is_wp_error( $response ) ) {
            WBI_Importer::log( 'ERROR', 'Gemini request failed: ' . $response->get_error_message() );
            return $empty;
        }

        $status = wp_remote_retrieve_response_code( $response );
        if ( 200 !== (int) $status ) {
            $raw = wp_remote_retrieve_body( $response );
            WBI_Importer::log( 'ERROR', "Gemini API returned HTTP {$status}: " . substr( $raw, 0, 300 ) );
            return $empty;
        }

        return $this->parse_response( wp_remote_retrieve_body( $response ) );
    }

    private function build_prompt( array $data ): string {
        $title       = $data['title']       ?? '';
        $description = $data['description'] ?? '';
        $source_link = $data['link']        ?? '';
        $date        = $data['date']        ?? '';
        $category    = $data['category']    ?? '';

        return <<<PROMPT
Eres un redactor experto en cultura pop japonesa (anime, manga, videojuegos). Escribes para una audiencia hispanoamericana joven y entusiasta.

Se te da una noticia de referencia. Debes producir un artículo COMPLETAMENTE ORIGINAL en español, con estructura y redacción propias.

REGLAS OBLIGATORIAS:

1. TÍTULO (campo JSON "title"): atractivo, claro, informativo, entre 40 y 90 caracteres. NO copies literalmente el título original: reescríbalo con tu estilo conservando el hecho central. NO empieces con artículos como "El", "La", "Los", "Las" a menos que sea imprescindible. Sin HTML.

2. CUERPO (campo JSON "body"): texto plano, sin HTML, sin markdown, sin bullets, sin subtítulos. MÍNIMO 500 palabras, ideal entre 600 y 800. Desarrolla la noticia con contexto, antecedentes, detalles y una conclusión natural. Párrafos separados por DOBLE salto de línea.

3. Conserva TODOS los datos concretos del original: nombres propios, títulos de obras, fechas, cifras, estudios, plataformas.

4. Estilo natural, fluido, apasionado. Prohibido: "En el mundo del anime...", "En conclusión...", "Es importante destacar...", "En resumen...". No menciones IA, ni la fuente original, ni incluyas el link.

5. El artículo debe leerse como si lo hubiera escrito un redactor humano conocedor del tema.

--- NOTICIA ORIGINAL ---
Título: {$title}
Fecha: {$date}
Categoría sugerida: {$category}
Contenido:
{$description}
Fuente: {$source_link}
--- FIN ---

Devuelve EXCLUSIVAMENTE un JSON válido con las claves "title" y "body".
PROMPT;
    }

    /**
     * @return array{title: string, body: string}
     */
    private function parse_response( string $raw_body ): array {
        $empty = [ 'title' => '', 'body' => '' ];

        $data = json_decode( $raw_body, true );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            WBI_Importer::log( 'ERROR', 'Gemini outer response JSON decode failed.' );
            return $empty;
        }

        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';

        if ( empty( $text ) ) {
            $finish_reason = $data['candidates'][0]['finishReason'] ?? 'UNKNOWN';
            WBI_Importer::log( 'WARNING', "Gemini returned empty text. Finish reason: {$finish_reason}" );
            return $empty;
        }

        $text = trim( $text );

        // Quitar bloques ```json ... ```
        $text = preg_replace( '/^```(?:json)?\s*/i', '', $text );
        $text = preg_replace( '/\s*```$/', '', $text );
        $text = trim( $text );

        $parsed = json_decode( $text, true );

        if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $parsed ) ) {
            if ( preg_match( '/\{.*\}/s', $text, $m ) ) {
                $parsed = json_decode( $m[0], true );
            }
        }

        if ( ! is_array( $parsed ) ) {
            WBI_Importer::log( 'ERROR', 'Gemini inner JSON parse failed: ' . substr( $text, 0, 200 ) );
            return $empty;
        }

        $title = wp_strip_all_tags( trim( (string) ( $parsed['title'] ?? '' ) ) );
        $title = trim( $title, "*# \t\n\r\0\x0B" );
        $body  = trim( (string) ( $parsed['body'] ?? '' ) );

        return [
            'title' => $title,
            'body'  => $body,
        ];
    }
}