<?php
/**
 * Plugin Name: WP Chat Bot
 * Plugin URI:  https://github.com/efrainlopezok/wp-chat-bot
 * Description: Chat WhatsApp flotante. Fuera de horario: bot responde. En horario: agente atiende desde el BO.
 * Version:     3.3.1
 * Author:      Evolution Design/Efrain Lopez
 * License:     GPL-2.0+
 * Text Domain: wp-chat-bot
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'WPCB_VERSION', '3.3.1' );
define( 'WPCB_PATH',    plugin_dir_path( __FILE__ ) );
define( 'WPCB_URL',     plugin_dir_url( __FILE__ ) );
define( 'WPCB_DB_VER',  '6' );

require_once WPCB_PATH . 'includes/class-db.php';
require_once WPCB_PATH . 'includes/class-schedule.php';
require_once WPCB_PATH . 'includes/class-bot.php';
require_once WPCB_PATH . 'includes/class-mailer.php';
require_once WPCB_PATH . 'includes/class-sse-server.php';
require_once WPCB_PATH . 'includes/class-chat-handler.php';
require_once WPCB_PATH . 'admin/class-inbox.php';
require_once WPCB_PATH . 'admin/class-contacts.php';
require_once WPCB_PATH . 'admin/class-admin.php';

/* ── Activación / Desactivación ─────────────── */
register_activation_hook( __FILE__, function () {
    WPCB_DB::install();
    WPCB_SSE::install_table();
} );
register_deactivation_hook( __FILE__, function () {
    wp_clear_scheduled_hook( 'wpcb_cleanup' );
} );

/* ── Upgrade de BD ──────────────────────────── */
add_action( 'plugins_loaded', function () {
    if ( get_option( 'wpcb_db_version' ) !== WPCB_DB_VER ) {
        WPCB_DB::install();
        WPCB_SSE::install_table();
        update_option( 'wpcb_db_version', WPCB_DB_VER );
    }

    /*
     * IMPORTANTE: instanciar SIEMPRE, no solo en is_admin().
     * is_admin() devuelve FALSE en peticiones AJAX (admin-ajax.php),
     * lo que hace que los hooks wp_ajax_* nunca se registren.
     * La solución correcta es instanciar en plugins_loaded, siempre.
     */
    new WPCB_Inbox();
    new WPCB_Contacts();
    new WPCB_Admin();


} );

/* ── Frontend: burbuja flotante ─────────────── */
add_action( 'wp_footer', [ 'WPCB_Chat_Handler', 'render_bubble' ] );

add_action( 'wp_enqueue_scripts', function () {
    wp_enqueue_style(  'wpcb-chat', WPCB_URL . 'assets/chat.css', [], WPCB_VERSION );
    wp_enqueue_script( 'wpcb-chat', WPCB_URL . 'assets/chat.js',  [], WPCB_VERSION, true );

    $status  = WPCB_Schedule::get_status_info();
    $is_open = WPCB_Schedule::is_office_open();
    $ui      = wp_parse_args( get_option( 'wpcb_ui', [] ), [
        'title'       => 'Atención al Cliente',
        'placeholder' => 'Escribe un mensaje...',
        'bot_avatar'  => '💬',
        'color'       => '#25D366',
        'position'    => 'right',
    ] );

    wp_localize_script( 'wpcb-chat', 'WPCB', [
        'rest_url'    => esc_url( rest_url( 'wpcb/v1' ) ),
        'nonce'       => wp_create_nonce( 'wp_rest' ),
        'is_open'     => $is_open ? 1 : 0,
        'bot_avatar'  => esc_html( $ui['bot_avatar'] ),
        'welcome_msg' => esc_html( $status['welcome_msg'] ?? '' ),
        'away_msg'    => esc_html( $status['away_message'] ),
        'placeholder' => esc_html( $ui['placeholder'] ),
        'title'       => esc_html( $ui['title'] ),
        'color'       => esc_attr( $ui['color'] ),
        'poll_ms'     => 4000,
    ] );
} );

/* ── REST API ───────────────────────────────── */
add_action( 'rest_api_init', function () {

    register_rest_route( 'wpcb/v1', '/message', [
        'methods'             => 'POST',
        'callback'            => [ 'WPCB_Chat_Handler', 'rest_send_message' ],
        'permission_callback' => '__return_true',
    ] );

    register_rest_route( 'wpcb/v1', '/history', [
        'methods'             => 'GET',
        'callback'            => [ 'WPCB_Chat_Handler', 'rest_get_history' ],
        'permission_callback' => '__return_true',
    ] );

    register_rest_route( 'wpcb/v1', '/status', [
        'methods'             => 'GET',
        'callback'            => [ 'WPCB_Chat_Handler', 'rest_get_status' ],
        'permission_callback' => '__return_true',
    ] );

    register_rest_route( 'wpcb/v1', '/poll', [
        'methods'             => 'GET',
        'callback'            => [ 'WPCB_Chat_Handler', 'rest_poll' ],
        'permission_callback' => '__return_true',
    ] );
} );

/* ── Cron diario ────────────────────────────── */
if ( ! wp_next_scheduled( 'wpcb_cleanup' ) ) {
    wp_schedule_event( time(), 'daily', 'wpcb_cleanup' );
}
add_action( 'wpcb_cleanup', function () {
    WPCB_DB::cleanup_old_sessions();
} );
