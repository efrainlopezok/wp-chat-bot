<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class WPCB_Inbox {

    public function __construct() {
        add_action( 'admin_enqueue_scripts',      [ $this, 'enqueue'           ] );
        add_action( 'wp_ajax_wpcb_inbox_list',    [ $this, 'ajax_list'         ] );
        add_action( 'wp_ajax_wpcb_new_messages',  [ $this, 'ajax_new_messages' ] );
        add_action( 'wp_ajax_wpcb_agent_reply',   [ $this, 'ajax_reply'        ] );
        add_action( 'wp_ajax_wpcb_conv_status',   [ $this, 'ajax_status'       ] );
        add_action( 'wp_ajax_wpcb_mark_read',     [ $this, 'ajax_mark_read'    ] );
    }

    public function enqueue( string $hook ): void {
        if ( strpos( $hook, 'wpcb-inbox' ) === false ) return;
        wp_enqueue_style(  'wpcb-inbox', WPCB_URL . 'assets/inbox.css', [], WPCB_VERSION );
        wp_enqueue_script( 'wpcb-inbox', WPCB_URL . 'assets/inbox.js',  [ 'jquery' ], WPCB_VERSION, true );
        wp_localize_script( 'wpcb-inbox', 'WPCBInbox', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'wpcb_inbox' ),
            'conv_id'  => (int) ( $_GET['conv'] ?? 0 ),
        ] );
    }

    /* ════════════════════════════════════════════
       RENDER PÁGINA
    ════════════════════════════════════════════ */
    public function render(): void {
        $sel = (int) ( $_GET['conv'] ?? 0 );
        ?>
        <div class="wrap" id="wpcb-inbox-wrap" style="max-width:1180px">
          <h1>📬 Bandeja de conversaciones</h1>
          <div class="inbox-layout">

            <div class="inbox-sidebar">
              <div class="inbox-filters">
                <input type="text" id="inbox-search" placeholder="🔍 Buscar...">
                <select id="inbox-filter">
                  <option value="">Todas</option>
                  <option value="open">Abiertas</option>
                  <option value="pending">Pendientes</option>
                  <option value="resolved">Resueltas</option>
                </select>
              </div>
              <div id="inbox-list">
                <?php $this->render_list( $sel ); ?>
              </div>
            </div>

            <div class="inbox-main" id="inbox-main">
              <?php $sel ? $this->render_chat( $sel ) : $this->render_empty(); ?>
            </div>

          </div>
        </div>
        <?php
    }

    /* ── Lista de conversaciones ─────────────── */
    public function render_list( int $selected = 0, string $filter = '', string $search = '' ): void {
        $rows = WPCB_DB::get_conversations_list( $filter, $search );

        if ( empty( $rows ) ) {
            echo '<div class="inbox-none">No hay conversaciones aún.<br>'
               . '<small>Cuando un usuario escriba en el chat aparecerá aquí.</small></div>';
            return;
        }

        foreach ( $rows as $c ) :
            $active  = (int) $c['id'] === $selected ? 'conv-active' : '';
            $unread  = (int) $c['unread'];
            $name    = trim( $c['user_name'] ) ?: 'Visitante #' . $c['id'];
            $preview = $c['last_msg']
                ? esc_html( mb_substr( $c['last_msg'], 0, 52 ) ) . ( mb_strlen( $c['last_msg'] ) > 52 ? '…' : '' )
                : '—';
            $prefix  = '';
            if ( $c['last_sender'] === 'agent' ) $prefix = 'Agente: ';
            if ( $c['last_sender'] === 'bot'   ) $prefix = 'Bot: ';
            $time = $this->human_time( $c['updated_at'] );
            ?>
            <div class="conv-row <?php echo $active; ?>"
                 data-id="<?php echo (int) $c['id']; ?>"
                 onclick="wpcbOpenConv(<?php echo (int) $c['id']; ?>)">
              <div class="conv-top">
                <span class="conv-name"><?php echo esc_html( $name ); ?></span>
                <span class="conv-time"><?php echo esc_html( $time ); ?></span>
              </div>
              <div class="conv-bottom">
                <span class="conv-preview"><?php echo esc_html( $prefix ) . $preview; ?></span>
                <span class="status-dot sdot-<?php echo esc_attr( $c['status'] ); ?>"></span>
                <?php if ( $unread > 0 ) : ?>
                  <span class="conv-badge"><?php echo $unread; ?></span>
                <?php endif; ?>
              </div>
            </div>
        <?php endforeach;
    }

    /* ── Panel de chat ───────────────────────── */
    public function render_chat( int $conv_id ): void {
        $conv = WPCB_DB::get_conversation( $conv_id );
        if ( ! $conv ) { $this->render_empty(); return; }

        $msgs = WPCB_DB::get_history( $conv_id, 200 );

        // Marcar como leído
        WPCB_DB::mark_read( $conv_id );

        $name  = trim( $conv->user_name )  ?: 'Visitante #' . $conv_id;
        $email = trim( $conv->user_email ) ?: '—';
        $since = date_i18n( 'd/m/Y H:i', strtotime( $conv->created_at ) );
        $total = count( $msgs );
        ?>
        <div class="chat-header">
          <div class="chat-header-info">
            <strong><?php echo esc_html( $name ); ?></strong>
            <span>
              <?php echo esc_html( $email ); ?> &nbsp;·&nbsp;
              Desde <?php echo $since; ?> &nbsp;·&nbsp;
              <?php echo $total; ?> mensaje<?php echo $total !== 1 ? 's' : ''; ?>
            </span>
          </div>
          <div class="chat-header-right">
            <select class="conv-status-sel" data-id="<?php echo $conv_id; ?>">
              <option value="open"     <?php selected( $conv->status, 'open' );     ?>>🟢 Abierta</option>
              <option value="pending"  <?php selected( $conv->status, 'pending' );  ?>>🟡 Pendiente</option>
              <option value="resolved" <?php selected( $conv->status, 'resolved' ); ?>>⚪ Resuelta</option>
            </select>
          </div>
        </div>

        <div class="chat-messages" id="chat-messages"
             data-conv="<?php echo $conv_id; ?>"
             data-last-idx="<?php echo max( 0, $total - 1 ); ?>">
          <?php foreach ( $msgs as $msg ) : ?>
            <?php $this->render_bubble( $msg ); ?>
          <?php endforeach; ?>
        </div>

        <div class="chat-reply">
          <textarea id="agent-input"
            placeholder="Escribe tu respuesta como agente… (Enter = enviar · Shift+Enter = nueva línea)"
            rows="2"></textarea>
          <button class="button button-primary" id="agent-send" data-conv="<?php echo $conv_id; ?>">
            Enviar ✉️
          </button>
        </div>
        <?php
    }

    public function render_empty(): void {
        echo '<div class="inbox-empty"><span>💬</span><p>Selecciona una conversación para verla</p></div>';
    }

    public function render_bubble( array $msg ): void {
        $idx    = (int) ( $msg['id'] ?? 0 );
        $sender = esc_attr( $msg['sender'] );
        $time   = date_i18n( 'H:i', strtotime( $msg['created_at'] ) );
        $text   = nl2br( esc_html( $msg['message'] ) );

        switch ( $msg['sender'] ) {
            case 'bot':   $label = '<span class="bbl-label bbl-label-bot">🤖 Bot</span>';      break;
            case 'agent': $label = '<span class="bbl-label bbl-label-agent">🧑 Agente</span>'; break;
            default:      $label = '<span class="bbl-label bbl-label-user">👤 Usuario</span>';  break;
        }

        echo "<div class='chat-bbl bbl-{$sender}' data-idx='{$idx}'>"
           .   "<div class='bbl-inner'>"
           .     $label
           .     "<div class='bbl-text'>{$text}</div>"
           .     "<div class='bbl-time'>{$time}</div>"
           .   "</div>"
           . "</div>\n";
    }

    /* ════════════════════════════════════════════
       AJAX
    ════════════════════════════════════════════ */

    public function ajax_list(): void {
        check_ajax_referer( 'wpcb_inbox', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( '', 403 );
        ob_start();
        $this->render_list(
            (int) ( $_POST['selected'] ?? 0 ),
            sanitize_text_field( $_POST['filter'] ?? '' ),
            sanitize_text_field( $_POST['search'] ?? '' )
        );
        wp_send_json_success( [ 'html' => ob_get_clean() ] );
    }

    /**
     * Mensajes nuevos desde el último índice conocido por el JS.
     * El JS envía data-last-idx del contenedor #chat-messages.
     */
    public function ajax_new_messages(): void {
        check_ajax_referer( 'wpcb_inbox', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( '', 403 );

        $conv_id  = (int) ( $_POST['conv_id']      ?? 0 );
        $last_idx = (int) ( $_POST['last_msg_id']  ?? -1 );

        if ( ! $conv_id ) wp_send_json_error();

        $msgs = WPCB_DB::get_messages_since_idx( $conv_id, $last_idx );

        if ( empty( $msgs ) ) {
            wp_send_json_success( [ 'html' => '', 'last_id' => $last_idx ] );
            return;
        }

        WPCB_DB::mark_read( $conv_id );

        ob_start();
        foreach ( $msgs as $msg ) $this->render_bubble( $msg );

        $new_last = (int) end( $msgs )['id'];
        wp_send_json_success( [
            'html'    => ob_get_clean(),
            'last_id' => $new_last,
            'count'   => count( $msgs ),
        ] );
    }

    public function ajax_reply(): void {
        check_ajax_referer( 'wpcb_inbox', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( '', 403 );

        $conv_id = (int) ( $_POST['conv_id'] ?? 0 );
        $message = sanitize_textarea_field( $_POST['message'] ?? '' );
        if ( ! $conv_id || ! $message ) wp_send_json_error( 'Datos inválidos' );

        $idx = WPCB_DB::save_message( $conv_id, 'agent', $message );

        ob_start();
        $this->render_bubble( [
            'id'         => $idx,
            'sender'     => 'agent',
            'message'    => $message,
            'created_at' => current_time( 'mysql' ),
        ] );

        wp_send_json_success( [ 'html' => ob_get_clean() ] );
    }

    public function ajax_status(): void {
        check_ajax_referer( 'wpcb_inbox', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( '', 403 );
        $conv_id = (int) ( $_POST['conv_id'] ?? 0 );
        $status  = sanitize_text_field( $_POST['status'] ?? '' );
        if ( ! in_array( $status, [ 'open', 'pending', 'resolved' ], true ) ) wp_send_json_error();
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'wpcb_conversations',
            [ 'status' => $status ], [ 'id' => $conv_id ],
            [ '%s' ], [ '%d' ]
        );
        wp_send_json_success();
    }

    public function ajax_mark_read(): void {
        check_ajax_referer( 'wpcb_inbox', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( '', 403 );
        $conv_id = (int) ( $_POST['conv_id'] ?? 0 );
        if ( ! $conv_id ) wp_send_json_error();
        WPCB_DB::mark_read( $conv_id );
        wp_send_json_success();
    }

    private function human_time( string $dt ): string {
        $diff = time() - strtotime( $dt );
        if ( $diff < 60 )    return 'ahora';
        if ( $diff < 3600 )  return round( $diff / 60 )  . 'm';
        if ( $diff < 86400 ) return round( $diff / 3600 ) . 'h';
        return date_i18n( 'd/m', strtotime( $dt ) );
    }
}
