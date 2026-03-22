jQuery(function ($) {
  'use strict';

  /* ── Hora en vivo según zona ─────────────────── */
  function updateClock() {
    const tz = $('#wpcb-timezone').val();
    const el = document.getElementById('wpcb-current-time');
    if (!el || !tz) return;
    try {
      el.textContent = new Date().toLocaleString('es-BO', {
        timeZone: tz, weekday:'short', day:'numeric', month:'short',
        hour:'2-digit', minute:'2-digit', second:'2-digit'
      });
    } catch(e) { el.textContent = 'Zona inválida'; }
  }
  updateClock();
  setInterval(updateClock, 1000);
  $(document).on('change', '#wpcb-timezone', updateClock);

  /* ── Toggle día activo ───────────────────────── */
  $(document).on('change', '.day-toggle', function() {
    $(this).closest('tr').toggleClass('day-enabled', this.checked).toggleClass('day-disabled', !this.checked);
  });

  /* ── Festivos ────────────────────────────────── */
  $('#wpcb-add-holiday').on('click', function() {
    $('#wpcb-holidays').append(
      '<div class="holiday-row">' +
        '<input type="date" name="wpcb_schedule[holidays][]" class="wpcb-date">' +
        '<button type="button" class="button wpcb-remove-holiday">✕</button>' +
      '</div>'
    );
  });
  $(document).on('click', '.wpcb-remove-holiday', function() { $(this).closest('.holiday-row').remove(); });

  /* ── Color picker sync ───────────────────────── */
  $('#wpcb-color-picker').on('input', function() { $('#wpcb-color-text').val(this.value); });
  $('#wpcb-color-text').on('input', function() {
    if (/^#[0-9a-fA-F]{6}$/.test(this.value)) $('#wpcb-color-picker').val(this.value);
  });

  /* ══════════════════════════════════════════════
     REGLAS DE FALLBACK
  ══════════════════════════════════════════════ */

  let ruleIdx = $('#wpcb-rules-list .wpcb-rule-row').length;

  /* Nueva regla */
  $('#wpcb-add-rule').on('click', function() {
    const tpl = $('#wpcb-rule-tpl').html().replace(/__IDX__/g, 'n' + ruleIdx++);
    $('#wpcb-rules-list').append(tpl);
    $('#wpcb-rules-list .wpcb-rule-row:last-child .rule-kw').focus();
  });

  /* Restaurar ejemplos */
  $('#wpcb-restore-rules').on('click', function() {
    if (!confirm('¿Restaurar las reglas de ejemplo? Se perderán los cambios no guardados.')) return;
    $.post(WPCB_Admin.ajax_url, { action:'wpcb_restore_rules', nonce:WPCB_Admin.nonce })
     .done(function() { location.reload(); });
  });

  /* Eliminar regla */
  $(document).on('click', '.rule-del', function() { $(this).closest('.wpcb-rule-row').remove(); });

  /* Toggle activo/inactivo */
  $(document).on('change', '.rule-active', function() {
    $(this).closest('.wpcb-rule-row').toggleClass('rule-off', !this.checked);
  });

  /* Guardar */
  $('#wpcb-save-fallback').on('click', function() {
    const btn    = $(this).prop('disabled', true).text('Guardando...');
    const result = $('#wpcb-save-result').css('color','#888').text('');
    const rules  = [];

    $('#wpcb-rules-list .wpcb-rule-row').each(function() {
      rules.push({
        active:   $(this).find('.rule-active').is(':checked') ? 1 : 0,
        keywords: $(this).find('.rule-kw').val(),
        reply:    $(this).find('.rule-reply').val(),
      });
    });

    $.post(WPCB_Admin.ajax_url, {
      action:        'wpcb_save_fallback',
      nonce:         WPCB_Admin.nonce,
      rules:         rules,
      default_reply: $('#wpcb-fallback-default').val(),
    })
    .done(function(res) {
      btn.prop('disabled', false).text('💾 Guardar todas las reglas');
      if (res.success) result.css('color','#00a32a').text('✅ ' + res.data.count + ' reglas guardadas.');
      else result.css('color','#c00').text('❌ Error al guardar.');
    })
    .fail(function() {
      btn.prop('disabled', false).text('💾 Guardar todas las reglas');
      result.css('color','#c00').text('❌ Error de conexión.');
    });
  });

  /* ── Tester de respuestas ────────────────────── */
  $('#wpcb-test-btn').on('click', function() {
    const msg = $('#wpcb-test-input').val().trim();
    if (!msg) return;

    $(this).prop('disabled',true).text('...');
    const out = $('#wpcb-test-output');

    $.post(WPCB_Admin.ajax_url, { action:'wpcb_test_message', nonce:WPCB_Admin.nonce, message:msg })
    .done(function(res) {
      $('#wpcb-test-btn').prop('disabled',false).text('▶ Probar');
      if (res.success) {
        out.html('<strong>Bot respondería:</strong><br>' + $('<div>').text(res.data.reply).html()).show();
      }
    })
    .fail(function() { $('#wpcb-test-btn').prop('disabled',false).text('▶ Probar'); });
  });

  $('#wpcb-test-input').on('keydown', function(e) {
    if (e.key === 'Enter') $('#wpcb-test-btn').trigger('click');
  });
});
