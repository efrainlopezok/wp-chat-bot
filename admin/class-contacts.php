<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WPCB_Contacts
 * Página "Contactos" en el BO: lista todos los visitantes que dejaron
 * nombre y/o email durante el chat, con búsqueda, filtros y descarga CSV.
 */
class WPCB_Contacts {

    public function __construct() {
        add_action( 'wp_ajax_wpcb_contacts_csv', [ $this, 'download_csv' ] );
    }

    /* ══════════════════════════════════════════════
       RENDER PÁGINA
    ══════════════════════════════════════════════ */

    public function render(): void {
        $search  = sanitize_text_field( $_GET['s']      ?? '' );
        $filter  = sanitize_text_field( $_GET['filter'] ?? '' ); // has_email | has_name | all
        $paged   = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
        $per_page = 25;

        [ $rows, $total ] = self::get_contacts( $search, $filter, $paged, $per_page );
        $total_pages = (int) ceil( $total / $per_page );

        $csv_url = wp_nonce_url(
            admin_url( 'admin-ajax.php?action=wpcb_contacts_csv&s=' . urlencode( $search ) . '&filter=' . urlencode( $filter ) ),
            'wpcb_contacts_csv'
        );
        ?>
        <div class="wrap wpcb-wrap">
          <h1>👥 Contactos capturados</h1>
          <p>Visitantes que dejaron su nombre y/o email durante el chat.</p>

          <!-- Barra de herramientas -->
          <div class="wpcb-contacts-toolbar">
            <form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
              <input type="hidden" name="page" value="wpcb-contacts">
              <input type="text" name="s" value="<?php echo esc_attr( $search ); ?>"
                     placeholder="🔍 Buscar nombre o email…" class="regular-text">
              <select name="filter">
                <option value=""       <?php selected( $filter, '' );          ?>>Todos</option>
                <option value="has_email" <?php selected( $filter, 'has_email' ); ?>>Con email</option>
                <option value="has_name"  <?php selected( $filter, 'has_name' );  ?>>Con nombre</option>
                <option value="no_email"  <?php selected( $filter, 'no_email' );  ?>>Sin email</option>
              </select>
              <?php submit_button( 'Filtrar', 'secondary', '', false ); ?>
            </form>
            <a href="<?php echo esc_url( $csv_url ); ?>" class="button button-primary" style="margin-left:auto">
              ⬇ Descargar CSV
            </a>
          </div>

          <!-- Estadísticas rápidas -->
          <?php $stats = self::get_stats(); ?>
          <div class="wpcb-contacts-stats">
            <div class="stat-box">
              <span class="stat-num"><?php echo $stats['total']; ?></span>
              <span class="stat-lbl">Total conversaciones</span>
            </div>
            <div class="stat-box stat-highlight">
              <span class="stat-num"><?php echo $stats['with_email']; ?></span>
              <span class="stat-lbl">Con email</span>
            </div>
            <div class="stat-box">
              <span class="stat-num"><?php echo $stats['with_name']; ?></span>
              <span class="stat-lbl">Con nombre</span>
            </div>
            <div class="stat-box">
              <span class="stat-num"><?php echo $stats['today']; ?></span>
              <span class="stat-lbl">Hoy</span>
            </div>
          </div>

          <!-- Tabla -->
          <table class="wp-list-table widefat fixed striped wpcb-contacts-table">
            <thead>
              <tr>
                <th style="width:40px">#</th>
                <th>Nombre</th>
                <th>Email</th>
                <th style="width:110px">Estado</th>
                <th style="width:130px">Primer contacto</th>
                <th style="width:130px">Última actividad</th>
                <th style="width:80px">Mensajes</th>
                <th style="width:80px">Acciones</th>
              </tr>
            </thead>
            <tbody>
              <?php if ( empty( $rows ) ) : ?>
                <tr><td colspan="8" style="text-align:center;padding:24px;color:#999">
                  <?php echo $search || $filter ? 'Sin resultados para la búsqueda.' : 'Aún no hay contactos con datos capturados.'; ?>
                </td></tr>
              <?php else : ?>
                <?php foreach ( $rows as $r ) : ?>
                  <?php
                  $name   = trim( $r['user_name'] )  ?: '<span style="color:#bbb">—</span>';
                  $email  = trim( $r['user_email'] ) ?: '<span style="color:#bbb">—</span>';
                  $has_em = ! empty( trim( $r['user_email'] ) );
                  $inbox_url = admin_url( 'admin.php?page=wpcb-inbox&conv=' . $r['id'] );
                  ?>
                  <tr>
                    <td style="color:#999"><?php echo (int) $r['id']; ?></td>
                    <td><strong><?php echo $has_em ? esc_html( $r['user_name'] ) : $name; ?></strong></td>
                    <td>
                      <?php if ( $has_em ) : ?>
                        <a href="mailto:<?php echo esc_attr( $r['user_email'] ); ?>"><?php echo esc_html( $r['user_email'] ); ?></a>
                      <?php else : ?>
                        <?php echo $email; ?>
                      <?php endif; ?>
                    </td>
                    <td>
                      <span class="wpcb-status-pill pill-<?php echo esc_attr( $r['status'] ); ?>">
                        <?php
                        if ( $r['status'] === 'open' )          echo '🟢 Abierta';
                        elseif ( $r['status'] === 'pending' )   echo '🟡 Pendiente';
                        elseif ( $r['status'] === 'resolved' )  echo '⚪ Resuelta';
                        else                                    echo esc_html( $r['status'] );
                        ?>
                      </span>
                    </td>
                    <td style="color:#555;font-size:12px"><?php echo date_i18n( 'd/m/Y H:i', strtotime( $r['created_at'] ) ); ?></td>
                    <td style="color:#555;font-size:12px"><?php echo date_i18n( 'd/m/Y H:i', strtotime( $r['updated_at'] ) ); ?></td>
                    <td style="text-align:center"><?php echo (int) $r['msg_count']; ?></td>
                    <td>
                      <a href="<?php echo esc_url( $inbox_url ); ?>" class="button button-small">Ver chat</a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>

          <!-- Paginación -->
          <?php if ( $total_pages > 1 ) : ?>
          <div class="tablenav bottom">
            <div class="tablenav-pages">
              <span class="displaying-num"><?php echo $total; ?> elementos</span>
              <?php
              echo paginate_links( [
                'base'      => add_query_arg( 'paged', '%#%' ),
                'format'    => '',
                'current'   => $paged,
                'total'     => $total_pages,
                'prev_text' => '‹',
                'next_text' => '›',
              ] );
              ?>
            </div>
          </div>
          <?php endif; ?>

        </div>

        <style>
        .wpcb-contacts-toolbar {
          display: flex;
          align-items: center;
          gap: 8px;
          margin: 16px 0;
          flex-wrap: wrap;
        }
        .wpcb-contacts-stats {
          display: flex;
          gap: 12px;
          margin-bottom: 20px;
          flex-wrap: wrap;
        }
        .stat-box {
          background: #fff;
          border: 1px solid #e0e0e0;
          border-radius: 8px;
          padding: 14px 22px;
          text-align: center;
          min-width: 110px;
        }
        .stat-box.stat-highlight {
          border-color: #25D366;
          background: #f0fff5;
        }
        .stat-num {
          display: block;
          font-size: 28px;
          font-weight: 700;
          color: #1d2327;
          line-height: 1.2;
        }
        .stat-lbl {
          display: block;
          font-size: 11px;
          color: #777;
          margin-top: 2px;
        }
        .wpcb-contacts-table th,
        .wpcb-contacts-table td {
          padding: 10px 12px;
          vertical-align: middle;
        }
        .wpcb-status-pill {
          display: inline-block;
          padding: 2px 8px;
          border-radius: 12px;
          font-size: 11px;
          font-weight: 600;
        }
        .pill-open     { background:#e6f9ee; color:#1a7a40; }
        .pill-pending  { background:#fff8e1; color:#8a6200; }
        .pill-resolved { background:#f0f0f0; color:#555;    }
        </style>
        <?php
    }

    /* ══════════════════════════════════════════════
       DATOS
    ══════════════════════════════════════════════ */

    private static function get_contacts( string $search, string $filter, int $page, int $per_page ): array {
        global $wpdb;
        $table  = $wpdb->prefix . 'wpcb_conversations';
        $offset = ( $page - 1 ) * $per_page;

        $where = 'WHERE 1=1';
        $args  = [];

        if ( $search ) {
            $like   = '%' . $wpdb->esc_like( $search ) . '%';
            $where .= ' AND (user_name LIKE %s OR user_email LIKE %s)';
            $args[] = $like;
            $args[] = $like;
        }

        switch ( $filter ) {
            case 'has_email': $where .= " AND user_email != '' AND user_email IS NOT NULL"; break;
            case 'has_name':  $where .= " AND user_name  != '' AND user_name  IS NOT NULL"; break;
            case 'no_email':  $where .= " AND (user_email = '' OR user_email IS NULL)"; break;
        }

        // Contar total para paginación
        $count_q = "SELECT COUNT(*) FROM {$table} {$where}";
        $total   = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_q, ...$args ) ) : $wpdb->get_var( $count_q ) );

        // Calcular msg_count desde el JSON (longitud del array)
        $data_q = "SELECT id, user_name, user_email, status, created_at, updated_at,
                          JSON_LENGTH(messages) as msg_count
                   FROM {$table}
                   {$where}
                   ORDER BY updated_at DESC
                   LIMIT %d OFFSET %d";

        $args_paged   = array_merge( $args, [ $per_page, $offset ] );
        $rows         = $wpdb->get_results( $wpdb->prepare( $data_q, ...$args_paged ), ARRAY_A );

        // Fallback para MySQL sin soporte JSON_LENGTH (MySQL < 5.7)
        if ( $wpdb->last_error ) {
            $data_q2 = "SELECT id, user_name, user_email, status, created_at, updated_at, 0 as msg_count
                        FROM {$table} {$where} ORDER BY updated_at DESC LIMIT %d OFFSET %d";
            $rows    = $wpdb->get_results( $wpdb->prepare( $data_q2, ...$args_paged ), ARRAY_A );
        }

        return [ $rows ?: [], $total ];
    }

    private static function get_stats(): array {
        global $wpdb;
        $t = $wpdb->prefix . 'wpcb_conversations';
        return [
            'total'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ),
            'with_email' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE user_email != '' AND user_email IS NOT NULL" ),
            'with_name'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE user_name  != '' AND user_name  IS NOT NULL" ),
            'today'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE DATE(created_at) = CURDATE()" ),
        ];
    }

    /* ══════════════════════════════════════════════
       DESCARGA CSV
    ══════════════════════════════════════════════ */

    public function download_csv(): void {
        check_ajax_referer( 'wpcb_contacts_csv' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( '', 403 );

        $search = sanitize_text_field( $_GET['s']      ?? '' );
        $filter = sanitize_text_field( $_GET['filter'] ?? '' );

        [ $rows, ] = self::get_contacts( $search, $filter, 1, 99999 );

        $filename = 'contactos-chat-' . date( 'Y-m-d' ) . '.csv';

        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
        header( 'Pragma: no-cache' );
        header( 'Expires: 0' );

        $out = fopen( 'php://output', 'w' );

        // BOM para que Excel abra correctamente con UTF-8
        fputs( $out, "\xEF\xBB\xBF" );

        // Cabecera
        fputcsv( $out, [ 'ID', 'Nombre', 'Email', 'Estado', 'Mensajes', 'Primer contacto', 'Última actividad' ] );

        foreach ( $rows as $r ) {
            fputcsv( $out, [
                $r['id'],
                $r['user_name']  ?? '',
                $r['user_email'] ?? '',
                $r['status']     ?? '',
                $r['msg_count']  ?? '',
                $r['created_at'] ?? '',
                $r['updated_at'] ?? '',
            ] );
        }

        fclose( $out );
        exit;
    }
}
