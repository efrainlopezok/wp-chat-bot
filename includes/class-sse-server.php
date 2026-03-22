<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WPCB_SSE
 *
 * Push para el BO. push() escribe una señal en la BD.
 * stream() detecta señales nuevas y envía los mensajes via SSE.
 *
 * Adaptado al nuevo esquema: los mensajes están en el campo JSON
 * de wpcb_conversations, se recuperan con WPCB_DB::get_messages_since().
 */
class WPCB_SSE {

    public static function push( int $conv_id ): void {
        global $wpdb;
        $wpdb->replace(
            $wpdb->prefix . 'wpcb_sse_signals',
            [
                'conv_id'    => $conv_id,
                'created_at' => current_time( 'mysql' ),
            ],
            [ '%d', '%s' ]
        );
    }

    public static function install_table(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wpcb_sse_signals (
  conv_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (conv_id)
) $charset;" );
    }

    public static function stream( WP_REST_Request $req ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_REST_Response( [ 'error' => 'No autorizado' ], 403 );
        }

        while ( ob_get_level() > 0 ) { ob_end_clean(); }
        @set_time_limit( 0 );
        @ini_set( 'output_buffering', 'off' );
        @ini_set( 'zlib.output_compression', false );

        header( 'Content-Type: text/event-stream; charset=UTF-8' );
        header( 'Cache-Control: no-cache, no-store, must-revalidate' );
        header( 'Pragma: no-cache' );
        header( 'Expires: 0' );
        header( 'X-Accel-Buffering: no' );
        header( 'Connection: keep-alive' );

        self::event( 'open', [ 't' => time() ] );

        global $wpdb;
        $last_check  = current_time( 'mysql' );
        $start       = time();
        $heartbeat   = 0;
        $max_runtime = 50;

        while ( true ) {
            if ( connection_aborted() ) break;
            if ( ( time() - $start ) > $max_runtime ) {
                self::event( 'reconnect', [ 't' => time() ] );
                break;
            }

            // Señales nuevas desde la última revisión
            $signals = $wpdb->get_results( $wpdb->prepare(
                "SELECT conv_id FROM {$wpdb->prefix}wpcb_sse_signals
                 WHERE created_at >= %s",
                $last_check
            ), ARRAY_A );

            if ( ! empty( $signals ) ) {
                foreach ( $signals as $sig ) {
                    $conv_id = (int) $sig['conv_id'];
                    // Obtener mensajes nuevos desde el campo JSON
                    $msgs = WPCB_DB::get_messages_since( $conv_id, $last_check );
                    if ( ! empty( $msgs ) ) {
                        self::event( 'messages', [
                            'conv_id'  => $conv_id,
                            'messages' => $msgs,
                        ] );
                    }
                }
                $last_check = current_time( 'mysql' );
            }

            $heartbeat++;
            if ( $heartbeat % 15 === 0 ) {
                self::event( 'ping', [ 't' => time() ] );
            }

            flush();
            sleep( 1 );
        }

        exit;
    }

    private static function event( string $name, array $data ): void {
        echo "event: {$name}\n";
        echo 'data: ' . wp_json_encode( $data ) . "\n\n";
        flush();
    }
}
