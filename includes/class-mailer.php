<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WPCB_Mailer
 * Envía email cuando llega el PRIMER mensaje de una conversación fuera de horario.
 * Se llama directamente desde WPCB_Chat_Handler (ya verificó que es el primer mensaje).
 */
class WPCB_Mailer {

    public static function get_opts(): array {
        return wp_parse_args( get_option( 'wpcb_mailer', [] ), [
            'enabled' => false,
            'emails'  => '',
            'subject' => 'Nuevo mensaje fuera de horario — {site}',
        ] );
    }

    /** Envía la notificación. Llamar solo cuando corresponda. */
    public static function notify( int $conv_id, string $user_message ): void {
        $opts = self::get_opts();
        if ( empty( $opts['enabled'] ) ) return;

        $emails = array_filter(
            array_map( 'trim', preg_split( '/[\n,]+/', $opts['emails'] ) ),
            'is_email'
        );
        if ( empty( $emails ) ) return;

        $site      = get_bloginfo( 'name' );
        $inbox_url = admin_url( 'admin.php?page=wpcb-inbox&conv=' . $conv_id );
        $subject   = str_replace( '{site}', $site, $opts['subject'] );
        $status    = WPCB_Schedule::get_status_info();

        // Historial (incluye el bot si ya respondió)
        $history      = WPCB_DB::get_history( $conv_id, 20 );
        $history_html = '';
        foreach ( $history as $msg ) {
            $who   = $msg['sender'] === 'user'  ? '👤 Usuario'
                   : ( $msg['sender'] === 'bot' ? '🤖 Bot' : '🧑‍💼 Agente' );
            $bg    = $msg['sender'] === 'user'  ? '#DCF8C6' : '#f1f0f0';
            $align = $msg['sender'] === 'user'  ? 'right'   : 'left';
            $time  = date_i18n( 'H:i', strtotime( $msg['created_at'] ) );
            $text  = nl2br( esc_html( $msg['message'] ) );
            $history_html .= "
            <tr><td style='padding:4px 0;text-align:{$align}'>
              <div style='display:inline-block;max-width:80%;background:{$bg};border-radius:8px;padding:7px 11px;font-size:13px;line-height:1.45'>
                <div style='font-size:11px;color:#888;margin-bottom:3px'>{$who} · {$time}</div>
                {$text}
              </div>
            </td></tr>";
        }

        $next = $status['next_open']
            ? "<p style='font-size:13px;color:#555'>Próxima apertura: <strong>{$status['next_open']}</strong></p>"
            : '';

        $body = "<!DOCTYPE html><html><head><meta charset='UTF-8'></head>
        <body style='margin:0;padding:0;background:#f4f4f4;font-family:Arial,sans-serif'>
        <table width='100%' cellpadding='0' cellspacing='0' style='padding:24px 0'>
          <tr><td align='center'>
            <table width='540' cellpadding='0' cellspacing='0' style='background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.1)'>
              <tr><td style='background:#075E54;padding:16px 24px'>
                <h2 style='margin:0;color:#fff;font-size:16px'>🌙 Mensaje fuera de horario — {$site}</h2>
              </td></tr>
              <tr><td style='padding:18px 24px 10px'>
                <p style='margin:0 0 6px;font-size:14px;color:#333'>Llegó un nuevo mensaje mientras la oficina estaba <strong>cerrada</strong>.</p>
                {$next}
                <p style='font-size:12px;color:#888'>Conversación #<strong>{$conv_id}</strong></p>
              </td></tr>
              <tr><td style='padding:0 24px 18px'>
                <div style='background:#ECE5DD;border-radius:8px;padding:10px'>
                  <table width='100%' cellpadding='0' cellspacing='0'>{$history_html}</table>
                </div>
              </td></tr>
              <tr><td style='padding:10px 24px 24px;text-align:center'>
                <a href='{$inbox_url}' style='display:inline-block;background:#25D366;color:#fff;text-decoration:none;padding:11px 28px;border-radius:6px;font-size:14px;font-weight:bold'>
                  Ver conversación y responder →
                </a>
              </td></tr>
              <tr><td style='background:#f9f9f9;padding:10px 24px;text-align:center;font-size:11px;color:#aaa;border-top:1px solid #eee'>
                WP Chat Bot · {$site}
              </td></tr>
            </table>
          </td></tr>
        </table>
        </body></html>";

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $site . ' <' . get_option( 'admin_email' ) . '>',
        ];

        foreach ( $emails as $email ) {
            wp_mail( $email, $subject, $body, $headers );
        }
    }
}
