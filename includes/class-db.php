<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WPCB_DB
 *
 * Esquema nuevo (una sola tabla de mensajes eliminada):
 *
 *  wpcb_conversations
 *    id, session_id, user_name, user_email, status,
 *    messages  TEXT  — JSON array de {sender, message, created_at}
 *    has_unread TINYINT(1)  — 1 si hay mensajes de usuario no leídos
 *    last_sender VARCHAR(10)
 *    last_message TEXT
 *    created_at, updated_at
 *
 *  wpcb_pending_bot  (sin cambios)
 */
class WPCB_DB {

    /* ══════════════════════════════════════════════
       INSTALACIÓN / MIGRACIÓN
    ══════════════════════════════════════════════ */

    public static function install(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // ── Tabla principal de conversaciones ────────────────────────
        // IMPORTANTE: dbDelta() requiere formato muy estricto:
        // - 2 espacios exactos de indentación por línea
        // - TEXT/LONGTEXT NO pueden tener DEFAULT (falla en MySQL<8 / MariaDB<10.2)
        // - KEY sin espacios extra entre nombre e índice
        // Los DEFAULT de las columnas TEXT se aplican vía maybe_add_new_columns().
        dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wpcb_conversations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id VARCHAR(64) NOT NULL DEFAULT '',
  user_name VARCHAR(120) NOT NULL DEFAULT '',
  user_email VARCHAR(180) NOT NULL DEFAULT '',
  status ENUM('open','resolved','pending') NOT NULL DEFAULT 'open',
  messages LONGTEXT NOT NULL,
  has_unread TINYINT(1) NOT NULL DEFAULT 0,
  last_sender VARCHAR(10) NOT NULL DEFAULT '',
  last_message TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY session_id (session_id),
  KEY status (status),
  KEY has_unread (has_unread)
) $charset;" );

        // ── Cola bot diferido (sin cambios) ──────────────────────────
        dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wpcb_pending_bot (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  conv_id BIGINT UNSIGNED NOT NULL,
  message TEXT NOT NULL,
  fire_at DATETIME NOT NULL,
  done TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY conv_fire (conv_id,done),
  KEY fire_due (fire_at,done)
) $charset;" );

        // ── Agregar columnas nuevas si la tabla ya existía (upgrade) ─
        self::maybe_add_new_columns();

        // ── Migración: si existe la tabla vieja, migrar y borrarla ───
        self::maybe_migrate_old_messages_table();

        update_option( 'wpcb_db_version', WPCB_DB_VER );
    }

    /**
     * dbDelta() NO agrega columnas nuevas a tablas existentes de forma fiable.
     * Este método comprueba cada columna nueva y hace ALTER TABLE si falta.
     */
    private static function maybe_add_new_columns(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'wpcb_conversations';

        // Verificar si la tabla existe
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( ! $exists ) return;

        $cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 );

        // TEXT/LONGTEXT no admiten DEFAULT en MySQL<8 / MariaDB<10.2,
        // por eso se agregan sin DEFAULT y luego se inicializan con UPDATE.
        $to_add = [
            'messages'     => "LONGTEXT    NULL          AFTER status",
            'has_unread'   => "TINYINT(1)  NOT NULL DEFAULT 0   AFTER messages",
            'last_sender'  => "VARCHAR(10) NOT NULL DEFAULT ''  AFTER has_unread",
            'last_message' => "TEXT        NULL                 AFTER last_sender",
        ];

        foreach ( $to_add as $col => $definition ) {
            if ( ! in_array( $col, $cols, true ) ) {
                $wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$col} {$definition}" );
            }
        }

        // Inicializar NULLs en filas ya existentes
        $wpdb->query( "UPDATE {$table} SET messages = '[]' WHERE messages IS NULL" );
        $wpdb->query( "UPDATE {$table} SET last_message = '' WHERE last_message IS NULL" );

        // Agregar índice has_unread si falta
        $idx = $wpdb->get_col( "SHOW INDEX FROM {$table} WHERE Key_name = 'has_unread'", 0 );
        if ( empty( $idx ) ) {
            $wpdb->query( "ALTER TABLE {$table} ADD KEY has_unread (has_unread)" );
        }
    }

    /**
     * Si todavía existe wp_wpcb_messages (esquema viejo), vuelca su contenido
     * en el campo JSON de wpcb_conversations y la elimina.
     * Se ejecuta solo una vez; es idempotente.
     */
    private static function maybe_migrate_old_messages_table(): void {
        global $wpdb;
        $old_table = $wpdb->prefix . 'wpcb_messages';

        // ¿Existe la tabla vieja?
        $exists = $wpdb->get_var(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table )
        );
        if ( ! $exists ) return;

        // Leer todos los mensajes ordenados
        $rows = $wpdb->get_results(
            "SELECT conversation_id, sender, message, created_at
             FROM {$old_table}
             ORDER BY conversation_id ASC, created_at ASC",
            ARRAY_A
        );

        // Agrupar por conversación
        $by_conv = [];
        foreach ( $rows as $r ) {
            $by_conv[ (int) $r['conversation_id'] ][] = [
                'sender'     => $r['sender'],
                'message'    => $r['message'],
                'created_at' => $r['created_at'],
            ];
        }

        foreach ( $by_conv as $conv_id => $msgs ) {
            $last        = end( $msgs );
            $has_unread  = (int) count( array_filter( $msgs, create_function('$m', "return \$m['sender'] === 'user';") ) ) > 0;
            $wpdb->update(
                $wpdb->prefix . 'wpcb_conversations',
                [
                    'messages'     => wp_json_encode( $msgs, JSON_UNESCAPED_UNICODE ),
                    'has_unread'   => $has_unread,
                    'last_sender'  => $last['sender'],
                    'last_message' => mb_substr( $last['message'], 0, 500 ),
                ],
                [ 'id' => $conv_id ],
                [ '%s', '%d', '%s', '%s' ],
                [ '%d' ]
            );
        }

        // Borrar tabla vieja
        $wpdb->query( "DROP TABLE IF EXISTS {$old_table}" );
    }

    /* ══════════════════════════════════════════════
       CONVERSACIONES
    ══════════════════════════════════════════════ */

    public static function get_or_create_conversation( string $session_id ): int {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}wpcb_conversations WHERE session_id=%s", $session_id
        ) );
        if ( $row ) return (int) $row->id;

        $wpdb->insert(
            $wpdb->prefix . 'wpcb_conversations',
            [ 'session_id' => $session_id, 'messages' => '[]' ],
            [ '%s', '%s' ]
        );
        return (int) $wpdb->insert_id;
    }

    public static function get_conversation( int $conv_id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}wpcb_conversations WHERE id=%d", $conv_id
        ) ) ?: null;
    }

    /** Actualiza nombre y/o email del contacto (solo si no son null). */
    public static function update_conversation_contact( int $conv_id, ?string $name, ?string $email ): void {
        global $wpdb;
        $data = []; $format = [];
        if ( $name  !== null ) { $data['user_name']  = sanitize_text_field( $name );  $format[] = '%s'; }
        if ( $email !== null ) { $data['user_email'] = sanitize_email( $email );       $format[] = '%s'; }
        if ( empty( $data ) ) return;
        $wpdb->update(
            $wpdb->prefix . 'wpcb_conversations',
            $data, [ 'id' => $conv_id ], $format, [ '%d' ]
        );
    }

    /* ══════════════════════════════════════════════
       MENSAJES (JSON en la columna `messages`)
    ══════════════════════════════════════════════ */

    /**
     * Agrega un mensaje al array JSON de la conversación.
     * Devuelve el índice (0-based) del mensaje recién agregado.
     */
    public static function save_message( int $conv_id, string $sender, string $message ): int {
        global $wpdb;

        // Leer mensajes actuales
        $raw  = $wpdb->get_var( $wpdb->prepare(
            "SELECT messages FROM {$wpdb->prefix}wpcb_conversations WHERE id=%d", $conv_id
        ) );
        $msgs = $raw ? json_decode( $raw, true ) : [];
        if ( ! is_array( $msgs ) ) $msgs = [];

        $new_msg = [
            'sender'     => $sender,
            'message'    => $message,
            'created_at' => current_time( 'mysql' ),
        ];
        $msgs[] = $new_msg;
        $idx    = count( $msgs ) - 1;

        $has_unread = (int) ( $sender === 'user'
            ? 1
            : ( (bool) array_filter( $msgs, create_function('$m', "return \$m['sender'] === 'user';") ) )
        );

        $wpdb->update(
            $wpdb->prefix . 'wpcb_conversations',
            [
                'messages'     => wp_json_encode( $msgs, JSON_UNESCAPED_UNICODE ),
                'updated_at'   => current_time( 'mysql' ),
                'last_sender'  => $sender,
                'last_message' => mb_substr( $message, 0, 500 ),
                'has_unread'   => $has_unread,
            ],
            [ 'id' => $conv_id ],
            [ '%s', '%s', '%s', '%s', '%d' ],
            [ '%d' ]
        );

        return $idx;
    }

    /**
     * Devuelve todos los mensajes de una conversación como array de arrays.
     * Cada elemento: ['sender' => string, 'message' => string, 'created_at' => string, 'idx' => int]
     */
    public static function get_history( int $conv_id, int $limit = 200 ): array {
        global $wpdb;
        $raw  = $wpdb->get_var( $wpdb->prepare(
            "SELECT messages FROM {$wpdb->prefix}wpcb_conversations WHERE id=%d", $conv_id
        ) );
        $msgs = $raw ? json_decode( $raw, true ) : [];
        if ( ! is_array( $msgs ) ) return [];

        // Agregar idx para compatibilidad con el frontend
        $result = [];
        foreach ( array_slice( $msgs, -$limit ) as $i => $m ) {
            $result[] = [
                'id'         => $i,   // posición en el array (pseudo-id)
                'sender'     => $m['sender'],
                'message'    => $m['message'],
                'created_at' => $m['created_at'],
            ];
        }
        return $result;
    }

    /**
     * Mensajes desde un índice dado (para el poll del agente).
     * $since_idx = último idx conocido por el cliente.
     */
    public static function get_messages_since_idx( int $conv_id, int $since_idx ): array {
        $all    = self::get_history( $conv_id, 200 );
        $result = [];
        foreach ( $all as $m ) {
            if ( (int) $m['id'] > $since_idx ) $result[] = $m;
        }
        return $result;
    }

    /**
     * Compatibilidad con el endpoint /poll que usa timestamp.
     * Devuelve mensajes cuyo created_at > $since.
     */
    public static function get_messages_since( int $conv_id, string $since ): array {
        $all    = self::get_history( $conv_id, 200 );
        $result = [];
        foreach ( $all as $m ) {
            if ( $m['created_at'] > $since ) $result[] = $m;
        }
        return $result;
    }

    /** ¿El agente respondió recientemente? */
    public static function agent_replied_recently( int $conv_id, int $seconds = 300 ): bool {
        $all   = self::get_history( $conv_id, 200 );
        $since = date( 'Y-m-d H:i:s', time() - $seconds );
        foreach ( array_reverse( $all ) as $m ) {
            if ( $m['sender'] === 'agent' && $m['created_at'] >= $since ) return true;
        }
        return false;
    }

    /** Cuenta mensajes del usuario en la conversación. */
    public static function count_user_messages( int $conv_id ): int {
        $all = self::get_history( $conv_id );
        return count( array_filter( $all, create_function('$m', "return \$m['sender'] === 'user';") ) );
    }

    /** Marca conversación como leída (has_unread = 0). */
    public static function mark_read( int $conv_id ): void {
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'wpcb_conversations',
            [ 'has_unread' => 0 ],
            [ 'id' => $conv_id ],
            [ '%d' ], [ '%d' ]
        );
    }

    /* ══════════════════════════════════════════════
       STATS / LISTAS
    ══════════════════════════════════════════════ */

    public static function get_unread_count(): int {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}wpcb_conversations WHERE has_unread=1"
        );
    }

    public static function get_conversations_list( string $filter = '', string $search = '' ): array {
        global $wpdb;

        $where = 'WHERE 1=1';
        $args  = [];
        if ( $filter ) { $where .= ' AND status=%s'; $args[] = $filter; }
        if ( $search ) {
            $like   = '%' . $wpdb->esc_like( $search ) . '%';
            $where .= ' AND (user_name LIKE %s OR user_email LIKE %s OR last_message LIKE %s)';
            $args   = array_merge( $args, [ $like, $like, $like ] );
        }

        $q = "SELECT id, session_id, user_name, user_email, status,
                     has_unread, last_sender, last_message, created_at, updated_at
              FROM {$wpdb->prefix}wpcb_conversations
              $where
              ORDER BY updated_at DESC
              LIMIT 100";

        $rows = $args
            ? $wpdb->get_results( $wpdb->prepare( $q, ...$args ), ARRAY_A )
            : $wpdb->get_results( $q, ARRAY_A );

        // Normalizar nombres de columnas para compatibilidad con la vista
        return array_map( function( $r ) {
            return [
                'id'          => $r['id'],
                'status'      => $r['status'],
                'updated_at'  => $r['updated_at'],
                'user_name'   => $r['user_name'],
                'user_email'  => $r['user_email'],
                'unread'      => $r['has_unread'] ? 1 : 0,
                'last_msg'    => $r['last_message'],
                'last_sender' => $r['last_sender'],
            ];
        }, $rows ?: [] );
    }

    /* ══════════════════════════════════════════════
       COLA BOT DIFERIDO (sin cambios)
    ══════════════════════════════════════════════ */

    public static function enqueue_bot_reply( int $conv_id, string $message, int $delay_seconds ): void {
        global $wpdb;
        $fire_at = date( 'Y-m-d H:i:s', time() + $delay_seconds );
        $exists  = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}wpcb_pending_bot WHERE conv_id=%d AND done=0", $conv_id
        ) );
        if ( $exists ) {
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->prefix}wpcb_pending_bot SET message=%s, fire_at=%s WHERE conv_id=%d AND done=0",
                $message, $fire_at, $conv_id
            ) );
        } else {
            $wpdb->insert( $wpdb->prefix . 'wpcb_pending_bot',
                [ 'conv_id' => $conv_id, 'message' => $message, 'fire_at' => $fire_at ],
                [ '%d', '%s', '%s' ]
            );
        }
    }

    public static function get_due_pending_bot(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}wpcb_pending_bot WHERE done=0 AND fire_at<=NOW() ORDER BY fire_at ASC LIMIT 50",
            ARRAY_A
        );
    }

    public static function mark_pending_done( int $id ): void {
        global $wpdb;
        $wpdb->update( $wpdb->prefix . 'wpcb_pending_bot',
            [ 'done' => 1 ], [ 'id' => $id ], [ '%d' ], [ '%d' ]
        );
    }

    /* ══════════════════════════════════════════════
       LIMPIEZA
    ══════════════════════════════════════════════ */

    public static function cleanup_old_sessions(): void {
        global $wpdb;
        $wpdb->query(
            "DELETE FROM {$wpdb->prefix}wpcb_conversations
             WHERE updated_at < DATE_SUB(NOW(), INTERVAL 30 DAY)"
        );
        $wpdb->query(
            "DELETE FROM {$wpdb->prefix}wpcb_pending_bot
             WHERE done=1 AND created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)"
        );
    }

    /* ══════════════════════════════════════════════
       LEGADO — mantenido solo por compatibilidad
       (recover_orphan_conversations no aplica con el nuevo esquema)
    ══════════════════════════════════════════════ */
    public static function recover_orphan_conversations(): void { /* no-op */ }

    /** Callback PHP 7.x compatible para array_filter — filtra mensajes de usuario */
    public static function _is_user_msg( array $m ): bool {
        return isset( $m['sender'] ) && $m['sender'] === 'user';
    }
}
