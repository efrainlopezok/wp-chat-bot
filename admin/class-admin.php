<?php
if ( ! defined('ABSPATH') ) exit;

class WPCB_Admin {

    public function __construct() {
        add_action('admin_menu',            [$this,'register_menu']);
        add_action('admin_init',            [$this,'register_settings']);
        add_action('admin_enqueue_scripts', [$this,'enqueue']);
        add_action('wp_ajax_wpcb_save_fallback', [$this,'ajax_save_fallback']);
        add_action('wp_ajax_wpcb_restore_rules', [$this,'ajax_restore_rules']);
        add_action('wp_ajax_wpcb_test_message',  [$this,'ajax_test_message']);
    }

    public function register_menu() {
        add_menu_page('WP Chat Bot','Chat Bot','manage_options','wp-chat-bot',[$this,'page_dashboard'],'dashicons-format-chat',58);
        add_submenu_page('wp-chat-bot','Panel',             'Panel',             'manage_options','wp-chat-bot',  [$this,'page_dashboard']);
        add_submenu_page('wp-chat-bot','Bandeja 📬',        'Bandeja 📬',        'manage_options','wpcb-inbox',    [$this,'page_inbox']);
        add_submenu_page('wp-chat-bot','Contactos 👥',      'Contactos 👥',      'manage_options','wpcb-contacts', [$this,'page_contacts']);
        add_submenu_page('wp-chat-bot','Horarios',          'Horarios',          'manage_options','wpcb-schedule',[$this,'page_schedule']);
        add_submenu_page('wp-chat-bot','Respuestas del Bot','Respuestas del Bot','manage_options','wpcb-fallback',[$this,'page_fallback']);
        add_submenu_page('wp-chat-bot','Notificaciones 📧', 'Notificaciones 📧', 'manage_options','wpcb-mailer',  [$this,'page_mailer']);
        add_submenu_page('wp-chat-bot','Apariencia',        'Apariencia',        'manage_options','wpcb-ui',      [$this,'page_ui']);
        add_submenu_page('wp-chat-bot','Info',              'Info',              'manage_options','wpcb-about',   [$this,'page_about']);
    }

    public function register_settings() {
        register_setting('wpcb_schedule_group','wpcb_schedule',['sanitize_callback'=>[$this,'san_schedule']]);
        register_setting('wpcb_ui_group',      'wpcb_ui',      ['sanitize_callback'=>[$this,'san_ui']]);
        register_setting('wpcb_mailer_group',  'wpcb_mailer',  ['sanitize_callback'=>[$this,'san_mailer']]);
    }

    public function enqueue($hook) {
        if (strpos($hook,'wp-chat-bot')===false && strpos($hook,'wpcb-')===false) return;
        wp_enqueue_style( 'wpcb-admin',WPCB_URL.'assets/admin.css',[],WPCB_VERSION);
        wp_enqueue_script('wpcb-admin',WPCB_URL.'assets/admin.js',['jquery'],WPCB_VERSION,true);
        wp_localize_script('wpcb-admin','WPCB_Admin',['ajax_url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('wpcb_admin')]);
    }

    /* ── Dashboard ──────────────────────────────── */
    public function page_dashboard() {
        $status = WPCB_Schedule::get_status_info();
        $unread = WPCB_DB::get_unread_count();
        $mailer = WPCB_Mailer::get_opts();
        $rules  = WPCB_Bot::get_rules();
        $active = count(array_filter($rules,fn($r)=>!empty($r['active'])));
        ?>
        <div class="wrap wpcb-wrap">
          <h1>🗨️ WP Chat Bot</h1>

          <!-- Estado del horario -->
          <div class="wpcb-card <?php echo $status['is_open']?'card-green':'card-orange'; ?>" style="margin-bottom:16px">
            <h2><?php echo $status['is_open']?'✅ Oficina ABIERTA — el agente atiende desde la Bandeja':'🌙 Fuera de horario — el bot responde automáticamente'; ?></h2>
            <p>Zona: <strong><?php echo esc_html($status['timezone']); ?></strong> · Hora actual: <strong><?php echo esc_html($status['current_time']); ?></strong>
            <?php if(!$status['is_open']&&$status['next_open']): ?> · Próxima apertura: <strong><?php echo esc_html($status['next_open']); ?></strong><?php endif; ?></p>
            <a href="?page=wpcb-schedule" class="button">Editar horarios</a>
          </div>

          <div class="wpcb-cards">
            <div class="wpcb-card <?php echo $unread>0?'card-orange':''; ?>">
              <h2>📬 Bandeja</h2>
              <?php if($unread>0): ?>
              <p>⚡ <strong><?php echo $unread; ?></strong> mensajes sin leer</p>
              <?php else: ?><p>Sin mensajes nuevos</p><?php endif; ?>
              <a href="?page=wpcb-inbox" class="button button-primary">Abrir bandeja</a>
            </div>
            <div class="wpcb-card">
              <h2>🤖 Bot</h2>
              <p><strong><?php echo $active; ?></strong> reglas activas</p>
              <p style="font-size:12px;color:#666">Activo solo fuera de horario</p>
              <a href="?page=wpcb-fallback" class="button">Editar respuestas</a>
            </div>
            <div class="wpcb-card">
              <h2>📧 Notificaciones</h2>
              <p><?php echo !empty($mailer['enabled'])?'✅ Activadas':'⏸️ Desactivadas'; ?></p>
              <?php if(!empty($mailer['enabled'])&&$mailer['emails']): ?>
              <p style="font-size:12px;color:#555"><?php echo esc_html(substr($mailer['emails'],0,60)); ?></p>
              <?php endif; ?>
              <a href="?page=wpcb-mailer" class="button">Configurar</a>
            </div>
          </div>

          <div class="wpcb-card card-info">
            <h3>📋 ¿Cómo funciona?</h3>
            <table style="font-size:13px;border-collapse:collapse;width:100%">
              <tr style="background:#e8f0fe">
                <th style="padding:7px 12px;text-align:left;border-radius:6px 0 0 0">Situación</th>
                <th style="padding:7px 12px;text-align:left">Bot</th>
                <th style="padding:7px 12px;text-align:left;border-radius:0 6px 0 0">Email</th>
              </tr>
              <tr>
                <td style="padding:7px 12px">🌙 Fuera de horario</td>
                <td style="padding:7px 12px">✅ Responde inmediatamente con palabras clave</td>
                <td style="padding:7px 12px">📧 Se envía con el primer mensaje de cada conversación</td>
              </tr>
              <tr style="background:#f9f9f9">
                <td style="padding:7px 12px">☀️ En horario</td>
                <td style="padding:7px 12px">🔇 Bot callado</td>
                <td style="padding:7px 12px">El agente responde desde la <a href="?page=wpcb-inbox">Bandeja</a></td>
              </tr>
            </table>
          </div>
        </div>
        <?php
    }

    /* ── Bandeja ─────────────────────────────────── */
    public function page_inbox() { (new WPCB_Inbox())->render(); }

    /* ── Contactos ──────────────────────────────── */
    public function page_contacts() { (new WPCB_Contacts())->render(); }

    /* ── Horarios ────────────────────────────────── */
    public function page_schedule() {
        $opts=$this->sched_opts(); $tz=DateTimeZone::listIdentifiers(DateTimeZone::ALL); $days=WPCB_Schedule::day_labels();
        ?>
        <div class="wrap wpcb-wrap"><h1>📅 Horarios de Atención</h1>
        <form method="post" action="options.php"><?php settings_fields('wpcb_schedule_group'); ?>
          <div class="wpcb-card"><h2>🌍 Zona Horaria</h2>
            <table class="form-table"><tr><th>Zona horaria</th><td>
              <select name="wpcb_schedule[timezone]" id="wpcb-timezone">
                <?php foreach($tz as $t): ?><option value="<?php echo esc_attr($t); ?>" <?php selected($opts['timezone'],$t); ?>><?php echo esc_html($t); ?></option><?php endforeach; ?>
              </select>
              <p class="description">Hora actual: <strong id="wpcb-current-time">—</strong></p>
            </td></tr></table>
          </div>
          <div class="wpcb-card"><h2>🕐 Horario por Día</h2>
            <table class="wpcb-schedule-table">
              <thead><tr><th>Día</th><th>Activo</th><th>Apertura</th><th>Cierre</th></tr></thead>
              <tbody><?php foreach($days as $k=>$l): $d=$opts['office_hours'][$k]; ?>
                <tr class="<?php echo $d['enabled']?'day-enabled':'day-disabled'; ?>">
                  <td><strong><?php echo esc_html($l); ?></strong></td>
                  <td><label class="wpcb-toggle"><input type="checkbox" name="wpcb_schedule[office_hours][<?php echo $k; ?>][enabled]" value="1" <?php checked($d['enabled']); ?> class="day-toggle"><span class="wpcb-toggle-slider"></span></label></td>
                  <td><input type="time" name="wpcb_schedule[office_hours][<?php echo $k; ?>][open]"  value="<?php echo esc_attr($d['open']);  ?>" class="wpcb-time"></td>
                  <td><input type="time" name="wpcb_schedule[office_hours][<?php echo $k; ?>][close]" value="<?php echo esc_attr($d['close']); ?>" class="wpcb-time"></td>
                </tr>
              <?php endforeach; ?></tbody>
            </table>
          </div>
          <div class="wpcb-card"><h2>🎉 Días Festivos</h2>
            <div id="wpcb-holidays"><?php foreach(($opts['holidays']??[]) as $dt): ?>
              <div class="holiday-row"><input type="date" name="wpcb_schedule[holidays][]" value="<?php echo esc_attr($dt); ?>" class="wpcb-date"><button type="button" class="button wpcb-remove-holiday">✕</button></div>
            <?php endforeach; ?></div>
            <button type="button" class="button" id="wpcb-add-holiday" style="margin-top:8px">+ Agregar festivo</button>
          </div>
          <div class="wpcb-card"><h2>💬 Mensaje Fuera de Horario</h2>
            <p class="description">Este texto aparece en el chat como banner cuando la oficina está cerrada.</p>
            <textarea name="wpcb_schedule[away_message]" rows="3" class="large-text"><?php echo esc_textarea($opts['away_message']); ?></textarea>
          </div>
          <div class="wpcb-card"><h2>👋 Mensaje de Bienvenida</h2>
            <textarea name="wpcb_schedule[welcome_msg]" rows="2" class="large-text"><?php echo esc_textarea($opts['welcome_msg']??''); ?></textarea>
          </div>
          <div class="wpcb-card"><h2>ℹ️ Información de la Empresa</h2>
            <textarea name="wpcb_schedule[company_info]" rows="4" class="large-text"><?php echo esc_textarea($opts['company_info']); ?></textarea>
          </div>
          <?php submit_button('Guardar Horarios'); ?>
        </form></div>
        <?php
    }

    /* ── Respuestas del Bot ──────────────────────── */
    public function page_fallback() {
        $rules=WPCB_Bot::get_rules(); $default=get_option('wpcb_fallback_default','');
        ?>
        <div class="wrap wpcb-wrap"><h1>🤖 Respuestas del Bot</h1>
        <p>El bot solo responde <strong>fuera del horario de atención</strong>. En horario, el agente responde desde la Bandeja.</p>
        <div class="wpcb-card card-info" style="margin-bottom:16px">
          <strong>🧠 Motor de scoring:</strong>
          <ul style="margin:6px 0;padding-left:16px;font-size:13px;line-height:1.7">
            <li>Frase exacta encontrada → puntaje alto</li>
            <li>Todas las palabras presentes → puntaje medio</li>
            <li>Alguna palabra coincide → puntaje bajo</li>
            <li>Tildes y mayúsculas se ignoran automáticamente</li>
          </ul>
        </div>
        <div class="wpcb-card" style="margin-bottom:16px"><h2>🧪 Probar respuesta</h2>
          <div style="display:flex;gap:8px;align-items:center">
            <input type="text" id="wpcb-test-input" class="regular-text" placeholder="Ej: cuánto cuesta el envío?">
            <button type="button" class="button" id="wpcb-test-btn">▶ Probar</button>
          </div>
          <div id="wpcb-test-output" style="display:none;margin-top:10px;padding:10px 14px;background:#f0f9f0;border-left:3px solid #25D366;border-radius:4px;font-size:13px"></div>
        </div>
        <div class="wpcb-card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:8px">
            <h2 style="margin:0">📋 Reglas</h2>
            <div>
              <button type="button" class="button button-primary" id="wpcb-add-rule">+ Nueva regla</button>
              <button type="button" class="button" id="wpcb-restore-rules" style="margin-left:6px">↺ Restaurar ejemplos</button>
            </div>
          </div>
          <div id="wpcb-rules-list"><?php foreach($rules as $i=>$r): $this->rule_row($i,$r); endforeach; ?></div>
        </div>
        <div class="wpcb-card"><h2>🔄 Respuesta genérica (sin coincidencia)</h2>
          <textarea id="wpcb-fallback-default" rows="3" class="large-text" placeholder="Respuesta cuando ninguna regla coincida..."><?php echo esc_textarea($default); ?></textarea>
        </div>
        <p>
          <button type="button" class="button button-primary button-large" id="wpcb-save-fallback">💾 Guardar reglas</button>
          <span id="wpcb-save-result" style="margin-left:12px;font-weight:600"></span>
        </p>
        <script type="text/template" id="wpcb-rule-tpl"><?php $this->rule_row('__IDX__',['active'=>true,'keywords'=>'','reply'=>''],true); ?></script>
        </div>
        <?php
    }

    private function rule_row($idx, array $r, bool $tpl=false) {
        $a=!empty($r['active']); $k=esc_attr($r['keywords']??''); $v=esc_textarea($r['reply']??'');
        ?>
        <div class="wpcb-rule-row <?php echo $a?'':'rule-off'; ?>">
          <div class="rule-drag">⠿</div>
          <label class="wpcb-toggle rule-toggle-wrap"><input type="checkbox" class="rule-active" <?php checked($a); ?>><span class="wpcb-toggle-slider"></span></label>
          <div class="rule-content">
            <input type="text" class="rule-kw large-text" placeholder="Palabras clave: precio, costo, cotización, cuánto cuesta" value="<?php echo $k; ?>">
            <textarea class="rule-reply large-text" rows="2" placeholder="Respuesta que verá el usuario..."><?php echo $v; ?></textarea>
          </div>
          <button type="button" class="button rule-del" title="Eliminar">✕</button>
        </div>
        <?php
    }

    /* ── Notificaciones ──────────────────────────── */
    public function page_mailer() {
        $opts=WPCB_Mailer::get_opts();
        ?>
        <div class="wrap wpcb-wrap"><h1>📧 Notificaciones por Email</h1>
        <p>Se envía un email cuando llega el <strong>primer mensaje</strong> de una conversación <strong>fuera del horario de atención</strong>.</p>
        <form method="post" action="options.php"><?php settings_fields('wpcb_mailer_group'); ?>
          <div class="wpcb-card">
            <h2>⚙️ Configuración</h2>
            <table class="form-table">
              <tr><th>Activar</th><td>
                <label><input type="checkbox" name="wpcb_mailer[enabled]" value="1" <?php checked(!empty($opts['enabled'])); ?>>
                Enviar email al recibir el primer mensaje fuera de horario</label>
              </td></tr>
              <tr><th>Emails destinatarios</th><td>
                <textarea name="wpcb_mailer[emails]" rows="4" class="large-text"
                  placeholder="Un email por línea:&#10;admin@empresa.com&#10;ventas@empresa.com"
                ><?php echo esc_textarea($opts['emails']); ?></textarea>
                <p class="description">Un email por línea o separados por coma. Solo se usan emails válidos.</p>
              </td></tr>
              <tr><th>Asunto</th><td>
                <input type="text" name="wpcb_mailer[subject]" value="<?php echo esc_attr($opts['subject']); ?>" class="large-text">
                <p class="description">Usa <code>{site}</code> para el nombre del sitio.</p>
              </td></tr>
            </table>
          </div>
          <div class="wpcb-card card-info">
            <h3>📨 El email incluye</h3>
            <ul style="margin:6px 0;padding-left:18px;font-size:13px;line-height:1.7">
              <li>El historial completo de la conversación (mensaje del usuario + respuesta del bot)</li>
              <li>Hora de recepción y próxima apertura de la oficina</li>
              <li>Botón directo <strong>"Ver conversación y responder →"</strong> que abre la Bandeja en el BO</li>
            </ul>
          </div>
          <?php submit_button('Guardar configuración de emails'); ?>
        </form></div>
        <?php
    }

    /* ── Apariencia ──────────────────────────────── */
    public function page_ui() {
        $ui=wp_parse_args(get_option('wpcb_ui',[]),['title'=>'Atención al Cliente','placeholder'=>'Escribe un mensaje...','bot_name'=>'Asistente','bot_avatar'=>'💬','color'=>'#25D366','position'=>'right']);
        ?>
        <div class="wrap wpcb-wrap"><h1>🎨 Apariencia del Chat</h1>
        <form method="post" action="options.php"><?php settings_fields('wpcb_ui_group'); ?>
          <div class="wpcb-card"><h2>💬 Textos</h2><table class="form-table">
            <tr><th>Título</th><td><input type="text" name="wpcb_ui[title]" value="<?php echo esc_attr($ui['title']); ?>" class="regular-text"></td></tr>
            <tr><th>Nombre del bot</th><td><input type="text" name="wpcb_ui[bot_name]" value="<?php echo esc_attr($ui['bot_name']); ?>" class="regular-text"></td></tr>
            <tr><th>Ícono (emoji)</th><td><input type="text" name="wpcb_ui[bot_avatar]" value="<?php echo esc_attr($ui['bot_avatar']); ?>" class="small-text" maxlength="4"></td></tr>
            <tr><th>Placeholder</th><td><input type="text" name="wpcb_ui[placeholder]" value="<?php echo esc_attr($ui['placeholder']); ?>" class="regular-text"></td></tr>
          </table></div>
          <div class="wpcb-card"><h2>🎨 Estilo</h2><table class="form-table">
            <tr><th>Color principal</th><td>
              <input type="color" name="wpcb_ui[color]" value="<?php echo esc_attr($ui['color']); ?>" id="wpcb-color-picker">
              <input type="text" id="wpcb-color-text" value="<?php echo esc_attr($ui['color']); ?>" class="small-text" maxlength="7">
            </td></tr>
            <tr><th>Posición</th><td>
              <label style="margin-right:16px"><input type="radio" name="wpcb_ui[position]" value="right" <?php checked($ui['position'],'right'); ?>> Derecha</label>
              <label><input type="radio" name="wpcb_ui[position]" value="left"  <?php checked($ui['position'],'left');  ?>> Izquierda</label>
            </td></tr>
          </table></div>
          <?php submit_button('Guardar Apariencia'); ?>
        </form></div>
        <?php
    }

    /* ── AJAX ────────────────────────────────────── */
    public function ajax_save_fallback() {
        check_ajax_referer('wpcb_admin','nonce');
        if(!current_user_can('manage_options')) wp_die('',403);
        $rules=[];
        foreach((array)($_POST['rules']??[]) as $r)
            $rules[]=['active'=>!empty($r['active']),'keywords'=>sanitize_text_field($r['keywords']),'reply'=>sanitize_textarea_field($r['reply'])];
        update_option('wpcb_fallback_rules',$rules);
        update_option('wpcb_fallback_default',sanitize_textarea_field($_POST['default_reply']??''));
        wp_send_json_success(['count'=>count($rules)]);
    }
    public function ajax_restore_rules() {
        check_ajax_referer('wpcb_admin','nonce'); if(!current_user_can('manage_options')) wp_die('',403);
        delete_option('wpcb_fallback_rules'); wp_send_json_success();
    }
    public function ajax_test_message() {
        check_ajax_referer('wpcb_admin','nonce'); if(!current_user_can('manage_options')) wp_die('',403);
        wp_send_json_success(['reply'=>WPCB_Bot::reply(sanitize_text_field($_POST['message']??''))]);
    }

    /* ── Sanitización ────────────────────────────── */
    private function sched_opts() { return WPCB_Schedule::get_options(); }

    public function san_schedule($in): array {
        $c=['timezone'=>sanitize_text_field($in['timezone']??'America/La_Paz'),
            'away_message'=>sanitize_textarea_field($in['away_message']??''),
            'welcome_msg'=>sanitize_textarea_field($in['welcome_msg']??''),
            'company_info'=>sanitize_textarea_field($in['company_info']??''),
            'bot_name'=>sanitize_text_field($in['bot_name']??'Asistente'),
            'bot_enabled'=>!empty($in['bot_enabled'])];
        foreach(array_keys(WPCB_Schedule::day_labels()) as $d) {
            $v=$in['office_hours'][$d]??[];
            $c['office_hours'][$d]=['enabled'=>!empty($v['enabled']),'open'=>sanitize_text_field($v['open']??'09:00'),'close'=>sanitize_text_field($v['close']??'18:00')];
        }
        $c['holidays']=array_values(array_filter(array_map('sanitize_text_field',(array)($in['holidays']??[]))));
        return $c;
    }
    public function san_ui($in): array {
        return ['title'=>sanitize_text_field($in['title']??'Atención al Cliente'),
                'placeholder'=>sanitize_text_field($in['placeholder']??'Escribe un mensaje...'),
                'bot_name'=>sanitize_text_field($in['bot_name']??'Asistente'),
                'bot_avatar'=>sanitize_text_field($in['bot_avatar']??'💬'),
                'color'=>sanitize_hex_color($in['color']??'#25D366')?:'#25D366',
                'position'=>in_array($in['position']??'',['left','right'])?$in['position']:'right'];
    }
    public function san_mailer($in): array {
        return ['enabled'=>!empty($in['enabled']),
                'emails'=>sanitize_textarea_field($in['emails']??''),
                'subject'=>sanitize_text_field($in['subject']??'Nuevo mensaje fuera de horario — {site}')];
    }

	public function page_about() {
		?>
		<div style="max-width:600px;margin:30px auto;padding:25px;border-radius:12px;
			background:#ffffff;box-shadow:0 10px 25px rgba(0,0,0,0.08);text-align:center;
			font-family:system-ui,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">

			<h2 style="margin-bottom:10px;color:#222;">
				❤️ <?= __('Gracias por usar este plugin.', 'wp-chat-bot') ?>
			</h2>

			<p style="font-size:15px;color:#555;line-height:1.6;margin-bottom:15px;">
				<?= __('Este plugin ha sido desarrollado por <strong>Evolution Design</strong> en colaboración con <strong>Xulios</strong>, con el objetivo de ofrecer una solución útil, estable y en constante mejora.', 'wp-chat-bot') ?>
			</p>

			<p style="font-size:15px;color:#555;line-height:1.6;margin-bottom:25px;">
				<?= __('Si este complemento te ha resultado útil o te ha ahorrado tiempo, considera la posibilidad de apoyarnos.', 'wp-chat-bot') ?>
				<?= __('Tu contribución nos permite seguir mejorando y añadiendo nuevas funciones.', 'wp-chat-bot') ?>
			</p>

			<p style="margin-bottom: 0;display:inline-block;padding:12px 22px;border-radius:30px;
				background:#fff;color:#000;text-decoration:none;font-weight:600;
				font-size:15px;">
				<?= __('Invítame a un café', 'wp-chat-bot') ?> ☕
			</p>

			<div id="donate-button-container">
				<div id="donate-button"></div>
				<script src="https://www.paypalobjects.com/donate/sdk/donate-sdk.js" charset="UTF-8"></script>
				<script>
					PayPal.Donation.Button({
						env:'production',
						hosted_button_id:'JDDFZGFXD8MVE',
						image: {
							src:'https://pics.paypal.com/00/s/ZGNjOTQ4ODItYTI1ZC00M2UzLWJkMDItYzY0ZmE0MTg2MGFk/file.PNG',
							alt:'Donar con el botón de PayPal',
							title:'PayPal: ¡La forma más segura y sencilla de donar en línea!',
						}
					}).render('#donate-button');
				</script>
			</div>
			
			<p style="margin-top:20px;font-size:12px;color:#888;">
				<?= __('Cada donación cuenta. ¡Gracias por su apoyo!', 'wp-chat-bot') ?> 🙌
			</p>

		</div>
		<style>
			body {
				background: #111;
				display: flex;
				justify-content: center;
				align-items: center;
				height: 100vh;
			}
		</style>
		<?php 
	}
}
