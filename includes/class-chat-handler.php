<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class WPCB_Chat_Handler {

    public static function rest_send_message( WP_REST_Request $req ): WP_REST_Response {
        $message    = sanitize_text_field( $req->get_param( 'message' ) );
        $session_id = sanitize_text_field( $req->get_param( 'session_id' ) );

        if ( empty( $message ) || empty( $session_id ) ) {
            return new WP_REST_Response( [ 'error' => 'Parámetros inválidos.' ], 400 );
        }

        $conv_id = WPCB_DB::get_or_create_conversation( $session_id );

        // ¿Es el primer mensaje del usuario?
        $is_first = ( WPCB_DB::count_user_messages( $conv_id ) === 0 );

        // Guardar mensaje del usuario
        WPCB_DB::save_message( $conv_id, 'user', $message );

        // Notificar al BO (SSE)
        WPCB_SSE::push( $conv_id );

        // ── DENTRO DE HORARIO: agente atiende ──────────────────────
        if ( WPCB_Schedule::is_office_open() ) {
            return new WP_REST_Response( [
                'success'        => true,
                'is_office_open' => true,
                'bot_reply'      => null,
                'agent_mode'     => true,
            ] );
        }

        // ── FUERA DE HORARIO: bot responde ─────────────────────────
        $bot_reply = WPCB_Bot::reply( $message, $conv_id );
        WPCB_DB::save_message( $conv_id, 'bot', $bot_reply );
        WPCB_SSE::push( $conv_id );

        // Email solo al primer mensaje
        if ( $is_first ) {
            WPCB_Mailer::notify( $conv_id, $message );
        }

        return new WP_REST_Response( [
            'success'        => true,
            'is_office_open' => false,
            'bot_reply'      => $bot_reply,
        ] );
    }

    public static function rest_get_history( WP_REST_Request $req ): WP_REST_Response {
        $session_id = sanitize_text_field( $req->get_param( 'session_id' ) );
        if ( empty( $session_id ) ) {
            return new WP_REST_Response( [ 'messages' => [], 'conv_id' => 0 ] );
        }
        $conv_id  = WPCB_DB::get_or_create_conversation( $session_id );
        $messages = WPCB_DB::get_history( $conv_id );
        return new WP_REST_Response( [ 'messages' => $messages, 'conv_id' => $conv_id ] );
    }

    public static function rest_get_status( WP_REST_Request $req ): WP_REST_Response {
        return new WP_REST_Response( WPCB_Schedule::get_status_info() );
    }

    public static function rest_poll( WP_REST_Request $req ): WP_REST_Response {
        $session_id = sanitize_text_field( $req->get_param( 'session_id' ) );
        $since      = sanitize_text_field( $req->get_param( 'since' ) ) ?: '1970-01-01 00:00:00';
        if ( empty( $session_id ) ) {
            return new WP_REST_Response( [ 'messages' => [] ] );
        }
        $conv_id  = WPCB_DB::get_or_create_conversation( $session_id );
        $messages = WPCB_DB::get_messages_since( $conv_id, $since );
        return new WP_REST_Response( [ 'messages' => $messages ] );
    }

    public static function render_bubble(): void {
        $ui = wp_parse_args( get_option( 'wpcb_ui', [] ), [
            'position' => 'right',
            'color'    => '#25D366',
        ] );
        echo '<div id="wpcb-bubble-root"'
           . ' data-position="' . esc_attr( $ui['position'] ) . '"'
           . ' style="--wpcb-primary:' . esc_attr( $ui['color'] ) . '">'
           . '</div>';
    }
}
