<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WPCB_Bot  —  Motor de respuestas con contexto de conversación
 *
 * Flujo de captura de datos (fuera de horario):
 *   1. Saludo → pide el nombre
 *   2. Recibe nombre → lo guarda en conversations.user_name, pide email
 *   3. Recibe email → lo guarda en conversations.user_email, pide consulta
 *   4. A partir del 2º mensaje con email ya conocido → responde por keywords
 *      y muestra el company_info si está configurado
 *
 * Motor de scoring (keywords):
 *   - Frase exacta encontrada   → peso 10 × palabras
 *   - Todas las palabras juntas → peso  7
 *   - Palabra individual exacta → peso  5
 *   - Substring parcial         → peso  2
 *   - Tokens de ruido (gmail, com, etc.) → ignorados
 */
class WPCB_Bot {

    /* ══════════════════════════════════════════════
     *  PUNTO DE ENTRADA PRINCIPAL
     * ══════════════════════════════════════════════ */

    /**
     * @param string $user_message  Texto enviado por el usuario
     * @param int    $conv_id       ID de la conversación (0 si no se conoce aún)
     * @return string               Respuesta que verá el usuario
     */
    public static function reply( string $user_message, int $conv_id = 0 ): string {

        // ── 1. Detección de patrones especiales (antes de normalizar) ──

        // Email real válido (usuario@dominio.tld):
        // Con conv_id → guided_flow lo maneja para dar respuesta personalizada.
        // Sin conv_id → respuesta genérica de captura.
        if ( self::contains_real_email( $user_message ) ) {
            if ( $conv_id ) {
                // Dejar que guided_flow lo procese (guarda email + responde)
                $guided = self::guided_flow( $user_message, $conv_id );
                return $guided ?? self::email_captured_reply();
            }
            return self::email_captured_reply();
        }

        // Patrón de email inválido o wildcard (*@gmail.com, @algo, etc.)
        // DESPUÉS de descartar emails válidos para no bloquearlos.
        if ( self::contains_email_pattern( $user_message ) ) {
            return self::generic_reply();
        }

        if ( self::contains_url( $user_message ) ) {
            return self::generic_reply();
        }

        if ( self::contains_phone( $user_message ) ) {
            if ( $conv_id ) {
                $conv = WPCB_DB::get_conversation( $conv_id );
                if ( $conv && empty( $conv->user_name ) ) {
                    WPCB_DB::update_conversation_contact( $conv_id, self::extract_phone( $user_message ), null );
                }
            }
            return self::phone_captured_reply();
        }

        // ── 2. Flujo guiado de captura de datos ───────────────────────
        if ( $conv_id ) {
            $guided = self::guided_flow( $user_message, $conv_id );
            if ( $guided !== null ) return $guided;
        }

        // ── 3. Motor normal de keywords ───────────────────────────────
        $rules = self::get_rules();
        if ( empty( $rules ) ) return self::generic_reply();

        $normalized = self::normalize( $user_message );
        $words      = self::tokenize( $normalized );

        $best_score = 0;
        $best_reply = '';

        foreach ( $rules as $rule ) {
            if ( empty( $rule['active'] ) || empty( $rule['keywords'] ) || empty( $rule['reply'] ) ) continue;
            $score = self::score( $normalized, $words, $rule['keywords'] );
            if ( $score > $best_score ) {
                $best_score = $score;
                $best_reply = $rule['reply'];
            }
        }

        if ( $best_score > 0 ) {
            return $best_reply;
        }

        return self::generic_reply();
    }

    /* ══════════════════════════════════════════════
     *  FLUJO GUIADO DE CAPTURA DE DATOS
     * ══════════════════════════════════════════════ */

    /**
     * Gestiona el flujo nombre → email → consulta libre.
     * Devuelve string si debe interceptar el mensaje, null si debe continuar
     * con el motor de keywords normal.
     */
    private static function guided_flow( string $message, int $conv_id ): ?string {
        $conv = WPCB_DB::get_conversation( $conv_id );
        if ( ! $conv ) return null;

        $has_name  = ! empty( trim( $conv->user_name  ?? '' ) );
        $has_email = ! empty( trim( $conv->user_email ?? '' ) );

        // Contar mensajes del usuario en esta conversación
        $msg_count = WPCB_DB::count_user_messages( $conv_id );

        // ── Primer mensaje: detectar si es saludo o pregunta directa ──
        if ( $msg_count === 1 ) {
            if ( self::is_greeting( $message ) ) {
                // Es un saludo → pedir nombre
                return self::build_greeting_reply();
            }
            // Es una pregunta directa → responder y luego pedir datos
            if ( ! $has_name ) {
                $kw_reply = self::keyword_reply( $message );
                return $kw_reply
                    . "\n\nPara darte seguimiento, ¿me podrías indicar tu nombre? 😊";
            }
        }

        // ── Esperando nombre (tiene mensajes previos, sin nombre aún) ──
        if ( ! $has_name && $msg_count >= 2 ) {
            $name = self::extract_name( $message );
            if ( $name ) {
                WPCB_DB::update_conversation_contact( $conv_id, $name, null );
                return "¡Mucho gusto, {$name}! 😊 ¿Me podrías dejar tu email para hacerte llegar la información?";
            }
            // Si no parece un nombre, responder normalmente pero insistir suavemente
            $kw_reply = self::keyword_reply( $message );
            return $kw_reply . "\n\n_(Por cierto, ¿me dices tu nombre para darte mejor atención?)_";
        }

        // ── Tiene nombre pero no email ─────────────────────────────────
        if ( $has_name && ! $has_email ) {
            // Verificar si este mensaje contiene un email
            if ( self::contains_real_email( $message ) ) {
                $email = self::extract_email( $message );
                WPCB_DB::update_conversation_contact( $conv_id, null, $email );
                $name = $conv->user_name;
                // Intentar responder la keyword que el usuario pudo haber escrito junto al email
                $pending = self::keyword_reply( $message );
                $reply   = "¡Perfecto, {$name}! ✅ Anotamos tu email. Un agente te contactará a la brevedad. 😊";
                if ( $pending ) {
                    $reply .= "\n\n" . $pending;
                } else {
                    $reply .= " ¿Hay algo más en lo que pueda ayudarte?";
                }
                return $reply;
            }
            // Si preguntó algo con keywords, responder y volver a pedir email
            $kw_reply = self::keyword_reply( $message );
            if ( $kw_reply ) {
                return $kw_reply . "\n\n_(Para darte seguimiento, ¿me podrías compartir tu email?)_";
            }
            // Parece que está respondiendo con el email pero sin @
            return "Entendido 😊. Para que podamos contactarte, ¿me podrías compartir tu dirección de email?";
        }

        // ── Ya tiene nombre y email → flujo libre con keywords ─────────
        return null; // continúa con motor normal
    }

    /**
     * Llama al motor de keywords sin el flujo guiado (uso interno).
     * Devuelve string vacío si no hay match.
     */
    private static function keyword_reply( string $message ): string {
        $rules      = self::get_rules();
        $normalized = self::normalize( $message );
        $words      = self::tokenize( $normalized );
        $best_score = 0;
        $best_reply = '';

        foreach ( $rules as $rule ) {
            if ( empty( $rule['active'] ) || empty( $rule['keywords'] ) || empty( $rule['reply'] ) ) continue;
            $score = self::score( $normalized, $words, $rule['keywords'] );
            if ( $score > $best_score ) {
                $best_score = $score;
                $best_reply = $rule['reply'];
            }
        }
        return $best_score > 0 ? $best_reply : '';
    }

    /* ══════════════════════════════════════════════
     *  DETECTORES DE PATRONES
     * ══════════════════════════════════════════════ */

    /** Email real: usuario@dominio.tld */
    private static function contains_real_email( string $text ): bool {
        return (bool) preg_match(
            '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/u', $text
        );
    }

    /** Extrae el primer email del texto */
    private static function extract_email( string $text ): string {
        preg_match( '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/u', $text, $m );
        return $m[0] ?? '';
    }

    /** Patrón wildcard de email o @ suelto */
    private static function contains_email_pattern( string $text ): bool {
        if ( preg_match( '/[\*\?]?\s*@\s*[\w\.\*]+/u', $text ) ) return true;
        if ( preg_match( '/[\w\.\*]+\s*@\s*[\*\?]/u', $text ) )   return true;
        if ( mb_strpos( $text, '@' ) !== false )                   return true;
        return false;
    }

    /** URL o dominio */
    private static function contains_url( string $text ): bool {
        return (bool) preg_match(
            '/https?:\/\/|www\.|[\w\-]+\.(com|net|org|bo|ar|mx|pe|cl|co|io|app|web|info|biz)(\b|\/)/ui',
            $text
        );
    }

    /** Teléfono: 7+ dígitos */
    private static function contains_phone( string $text ): bool {
        $digits = preg_replace( '/[^\d+]/', '', $text );
        return (bool) preg_match( '/\+?\d{7,}/', $digits );
    }

    /** Extrae el primer número de teléfono del texto */
    private static function extract_phone( string $text ): string {
        preg_match( '/[\+\d][\d\s\-\(\)]{6,}/', $text, $m );
        return isset( $m[0] ) ? trim( $m[0] ) : '';
    }

    /** Detecta si el mensaje es un saludo */
    private static function is_greeting( string $message ): bool {
        $norm     = self::normalize( $message );
        $greetings = [ 'hola', 'buenos dias', 'buenas tardes', 'buenas noches',
                       'buenas', 'hey', 'hi', 'buen dia', 'saludos', 'ola' ];
        foreach ( $greetings as $g ) {
            if ( mb_strpos( $norm, $g ) !== false ) return true;
        }
        // También es saludo si el mensaje tiene menos de 4 palabras y nada más
        $words = self::tokenize( $norm );
        return count( $words ) <= 2;
    }

    /**
     * Intenta extraer un nombre propio del mensaje.
     * Estrategia: capitalizar + descartar si parece keyword de negocio.
     */
    private static function extract_name( string $message ): string {
        $clean = trim( strip_tags( $message ) );

        // Si es muy largo (>40 chars), probablemente no es solo un nombre
        if ( mb_strlen( $clean ) > 40 ) return '';

        // Quitar signos de puntuación al inicio/final
        $clean = trim( preg_replace( '/^[^a-záéíóúüñA-Z]+|[^a-záéíóúüñA-Z]+$/u', '', $clean ) );

        // Descartar si contiene números
        if ( preg_match( '/\d/', $clean ) ) return '';

        // Descartar si coincide con alguna keyword conocida del negocio
        $noise = self::normalize( $clean );
        $noise_words = self::tokenize( $noise );
        $biz_terms   = [ 'precio', 'costo', 'hola', 'ok', 'gracias', 'envio',
                         'comprar', 'pago', 'garantia', 'factura', 'telefono',
                         'horario', 'si', 'no', 'nada', 'bien', 'mal' ];
        foreach ( $noise_words as $w ) {
            if ( in_array( $w, $biz_terms, true ) ) return '';
        }

        // Capitalizar cada palabra (nombre propio)
        $words = explode( ' ', $clean );
        if ( count( $words ) > 4 ) return ''; // demasiadas palabras para un nombre
        $capitalized = implode( ' ', array_map( 'mb_convert_case', $words,
            array_fill( 0, count( $words ), MB_CASE_TITLE ),
            array_fill( 0, count( $words ), 'UTF-8' )
        ) );

        return mb_strlen( $capitalized ) >= 2 ? $capitalized : '';
    }

    /* ══════════════════════════════════════════════
     *  SUFIJO DE INFORMACIÓN DE EMPRESA
     * ══════════════════════════════════════════════ */

    /**
     * Agrega el company_info al final de una respuesta si está configurado
     * y si la conversación ya tiene nombre+email (usuario "calificado").
     */
    private static function company_info_suffix( int $conv_id ): string {
        if ( ! $conv_id ) return '';

        $opts = WPCB_Schedule::get_options();
        $info = trim( $opts['company_info'] ?? '' );
        if ( ! $info ) return '';

        // Solo mostrar si la conversación ya tiene email registrado
        $conv = WPCB_DB::get_conversation( $conv_id );
        if ( ! $conv || empty( $conv->user_email ) ) return '';

        return "\n\n📌 " . $info;
    }

    /* ══════════════════════════════════════════════
     *  RESPUESTAS ESPECIALES
     * ══════════════════════════════════════════════ */

    private static function build_greeting_reply(): string {
        $custom = get_option( 'wpcb_reply_greeting', '' );
        if ( $custom ) return $custom;
        $opts = WPCB_Schedule::get_options();
        $name = $opts['bot_name'] ?? 'Asistente';
        return "¡Hola! 👋 Soy {$name}. Para atenderte mejor, ¿me podrías decir tu nombre?";
    }

    private static function email_captured_reply(): string {
        $custom = get_option( 'wpcb_reply_email_captured', '' );
        if ( $custom ) return $custom;
        return '✅ ¡Gracias! Recibimos tu email. Un agente te contactará a la brevedad en horario de atención. 😊';
    }

    private static function phone_captured_reply(): string {
        $custom = get_option( 'wpcb_reply_phone_captured', '' );
        if ( $custom ) return $custom;
        return '✅ ¡Gracias! Anotamos tu número. Un agente te contactará a la brevedad en horario de atención. 📞';
    }

    /* ══════════════════════════════════════════════
     *  MOTOR DE SCORING
     * ══════════════════════════════════════════════ */

    private static function score( string $normalized, array $words, string $keywords_str ): int {
        $keywords = array_filter( array_map( 'trim', explode( ',', self::normalize( $keywords_str ) ) ) );
        $score    = 0;

        foreach ( $keywords as $kw ) {
            if ( self::is_noise_token( $kw ) ) continue;
            $kw_words = self::tokenize( $kw );

            // 1. Frase exacta
            if ( mb_strpos( $normalized, $kw ) !== false ) {
                $score += count( $kw_words ) > 1 ? 10 * count( $kw_words ) : 10;
                continue;
            }

            // 2. Todas las palabras presentes (cualquier orden)
            $all_present = true;
            foreach ( $kw_words as $kw_word ) {
                if ( ! in_array( $kw_word, $words, true ) ) { $all_present = false; break; }
            }
            if ( $all_present && count( $kw_words ) > 1 ) { $score += 7; continue; }

            // 3. Palabra individual o substring
            foreach ( $kw_words as $kw_word ) {
                if ( mb_strlen( $kw_word ) < 3 ) continue;
                if ( in_array( $kw_word, $words, true ) )           $score += 5;
                elseif ( mb_strpos( $normalized, $kw_word ) !== false ) $score += 2;
            }
        }

        return $score;
    }

    /** Descarta tokens de ruido (dominios de email, TLDs, etc.) */
    private static function is_noise_token( string $kw ): bool {
        static $noise = [
            'gmail','hotmail','yahoo','outlook','live','msn',
            'icloud','protonmail','zoho','aol','gmx',
            'com','net','org','bo','ar','mx','pe','cl','co','io','app','info','biz',
        ];
        $single = self::tokenize( $kw );
        return count( $single ) === 1 && in_array( trim( $kw ), $noise, true );
    }

    /* ══════════════════════════════════════════════
     *  NORMALIZACIÓN
     * ══════════════════════════════════════════════ */

    public static function normalize( string $text ): string {
        $text = mb_strtolower( $text, 'UTF-8' );
        $from = [ 'á','é','í','ó','ú','ü','ñ','¿','¡','à','è','ì','ò','ù' ];
        $to   = [ 'a','e','i','o','u','u','n','', '', 'a','e','i','o','u' ];
        $text = str_replace( $from, $to, $text );
        $text = preg_replace( '/[^\w\s]/u', ' ', $text );
        return preg_replace( '/\s+/', ' ', trim( $text ) );
    }

    public static function tokenize( string $text ): array {
        return array_values( array_filter(
            explode( ' ', $text ),
            array( __CLASS__, '_filter_word' )
        ) );
    }

    /* ══════════════════════════════════════════════
     *  RESPUESTA GENÉRICA
     * ══════════════════════════════════════════════ */

    public static function generic_reply(): string {
        $custom = get_option( 'wpcb_fallback_default', '' );
        if ( $custom ) return $custom;
        $away = WPCB_Schedule::get_options()['away_message'] ?? '';
        if ( $away ) return $away;
        return 'Gracias por tu mensaje 😊. Por favor déjanos tu nombre y email y te contactaremos a la brevedad.';
    }

    /* ══════════════════════════════════════════════
     *  CRUD DE REGLAS
     * ══════════════════════════════════════════════ */

    public static function get_rules(): array {
        $saved = get_option( 'wpcb_fallback_rules', null );
        if ( $saved !== null ) return (array) $saved;
        return self::default_rules();
    }

    public static function default_rules(): array {
        return [
            [
                'active'   => true,
                'keywords' => 'hola, buenos dias, buenas tardes, buenas noches, hey, saludos, hi, buen dia',
                'reply'    => '¡Hola! 👋 Gracias por escribirnos. ¿En qué podemos ayudarte hoy?',
            ],
            [
                'active'   => true,
                'keywords' => 'precio, precios, costo, costos, cuanto cuesta, cuanto vale, valor, tarifa, tarifas, cotizacion, cotizar, presupuesto',
                'reply'    => '💰 Con gusto te informamos sobre precios. Para darte una cotización precisa, déjanos tu nombre y email y te contactamos a la brevedad.',
            ],
            [
                'active'   => true,
                'keywords' => 'horario, hora, cuando abren, que dias atienden, dias de atencion, cuando estan, disponible, abren, cierran',
                'reply'    => '🕐 Nuestro horario de atención es de Lunes a Viernes de 9:00 a 18:00 (hora Bolivia). ¡Te esperamos!',
            ],
            [
                'active'   => true,
                'keywords' => 'direccion, ubicacion, donde estan, donde queda, donde se encuentran, local, oficina, sucursal, sede',
                'reply'    => '📍 Puedes encontrar nuestra dirección en la sección de contacto de nuestra web. ¿Necesitas algo más?',
            ],
            [
                'active'   => true,
                'keywords' => 'telefono, whatsapp, numero, celular, llamar, contacto, comunicarme, escribir',
                'reply'    => '📞 Puedes contactarnos por WhatsApp o teléfono en nuestro horario de atención. El número está en la sección de contacto.',
            ],
            [
                'active'   => true,
                'keywords' => 'pedido, pedir, comprar, quiero comprar, como compro, orden, solicitar, encargar, adquirir',
                'reply'    => '🛒 Para realizar un pedido escríbenos en horario de atención o déjanos tu nombre y email y te contactamos.',
            ],
            [
                'active'   => true,
                'keywords' => 'envio, delivery, despacho, entrega, cuando llega, tiempo de entrega, plazo, demora, cuanto demora, llega',
                'reply'    => '🚚 Los plazos de entrega dependen de tu ubicación. Escríbenos en horario de oficina y te damos información exacta.',
            ],
            [
                'active'   => true,
                'keywords' => 'problema, falla, error, no funciona, roto, defecto, reclamo, queja, mal, defectuoso, averiado',
                'reply'    => '😟 Lamentamos el inconveniente. Déjanos tu nombre, email y descripción del problema y lo atendemos con prioridad.',
            ],
            [
                'active'   => true,
                'keywords' => 'garantia, devolucion, cambio, reembolso, politica, politica de devolucion',
                'reply'    => '🔄 Contamos con garantía y política de devoluciones. Escríbenos en horario de atención para asistirte con tu caso.',
            ],
            [
                'active'   => true,
                'keywords' => 'factura, boleta, comprobante, fiscal, nit, facturacion',
                'reply'    => '🧾 Para consultas de facturación déjanos tu nombre, NIT y email. Te enviamos la información a la brevedad.',
            ],
            [
                'active'   => true,
                'keywords' => 'pago, como pago, metodo de pago, transferencia, deposito, tarjeta, efectivo, qr',
                'reply'    => '💳 Aceptamos varios métodos de pago. Escríbenos en horario de atención y te indicamos las opciones disponibles.',
            ],
            [
                'active'   => true,
                'keywords' => 'gracias, muchas gracias, ok, listo, entendido, perfecto, genial, de acuerdo, bien',
                'reply'    => '😊 ¡Con mucho gusto! Si necesitas algo más estamos aquí para ayudarte. ¡Que tengas un excelente día!',
            ],
            [
                'active'   => true,
                'keywords' => 'hablar con persona, hablar con alguien, agente humano, atencion humana, persona real, representante',
                'reply'    => '👤 Entendido. Un agente te atenderá en nuestro horario de oficina. Déjanos tu nombre y email para darte seguimiento.',
            ],
        ];
    }

    /** Callback PHP 7.x compatible para array_filter — filtra palabras cortas */
    public static function _filter_word( string $w ): bool {
        return mb_strlen( $w ) >= 2;
    }
}
