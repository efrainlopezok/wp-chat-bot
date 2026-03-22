/* WP Chat Bot — Frontend v3.3 */
(function () {
  'use strict';

  var REST    = WPCB.rest_url;
  var NONCE   = WPCB.nonce;
  var TITLE   = WPCB.title        || 'Atención al Cliente';
  var AVATAR  = WPCB.bot_avatar   || '💬';
  var WELCOME = WPCB.welcome_msg  || '';
  var AWAY    = WPCB.away_msg     || '';
  var HOLDER  = WPCB.placeholder  || 'Escribe un mensaje...';
  var POLL_MS = parseInt(WPCB.poll_ms) || 4000;
  var IS_OPEN = parseInt(WPCB.is_open) === 1;

  /* ─────────────────────────────────────────────
     SESSION
     - sessionStorage: se borra al cerrar la pestaña
     - isNew: true si este browser NO tenía session_id guardado
               → no cargar historial del servidor (sesión limpia)
  ───────────────────────────────────────────── */
  var isNew   = false;
  var SESSION = (function () {
    var stored = sessionStorage.getItem('wpcb_sid');
    if (stored) return stored;           // ya existía → misma sesión
    isNew = true;                        // nuevo browser/pestaña
    var id = (typeof crypto.randomUUID === 'function')
      ? crypto.randomUUID().replace(/-/g, '')
      : Array.from(crypto.getRandomValues(new Uint8Array(16)))
          .map(function(b){ return b.toString(16).padStart(2,'0'); }).join('');
    sessionStorage.setItem('wpcb_sid', id);
    return id;
  }());

  /* Estado */
  var chatOpen  = false;
  var unread    = 0;
  var lastTs    = '1970-01-01 00:00:00';
  var pollTimer = null;
  var sending   = false;

  /* Init */
  document.addEventListener('DOMContentLoaded', function () {
    buildDOM();
    loadHistory();
    startPoll();
  });

  /* ─────────────────────────────────────────────
     HISTORIAL
     Si isNew === true → sesión nueva, NO pedir historial al servidor.
     El usuario ve pantalla limpia con mensaje de bienvenida.
  ───────────────────────────────────────────── */
  function loadHistory() {
    if (isNew) {
      // Sesión nueva: mostrar solo bienvenida
      if (WELCOME) addBubble('bot', WELCOME, nowStr(), false);
      return;
    }
    // Sesión existente (misma pestaña recargada): cargar historial
    apiFetch(REST + '/history?session_id=' + SESSION)
      .then(function (res) {
        var msgs = res.messages || [];
        msgs.forEach(function (m) {
          addBubble(m.sender, m.message, m.created_at, false);
        });
        if (msgs.length) {
          lastTs = msgs[msgs.length - 1].created_at;
          scrollBottom();
        } else if (WELCOME) {
          addBubble('bot', WELCOME, nowStr(), false);
        }
      })
      .catch(function () {
        if (WELCOME) addBubble('bot', WELCOME, nowStr(), false);
      });
  }

  /* ─────────────────────────────────────────────
     POLL — respuestas del agente
  ───────────────────────────────────────────── */
  function startPoll() {
    clearInterval(pollTimer);
    pollTimer = setInterval(function () {
      apiFetch(REST + '/poll?session_id=' + SESSION + '&since=' + encodeURIComponent(lastTs))
        .then(function (res) {
          (res.messages || []).forEach(function (m) {
            if (m.sender === 'agent') {
              addBubble('agent', m.message, m.created_at, true);
              lastTs = m.created_at;
            }
          });
        })
        .catch(function () {});
    }, POLL_MS);
  }

  /* ─────────────────────────────────────────────
     ENVIAR MENSAJE
  ───────────────────────────────────────────── */
  function sendMessage(text) {
    text = text.trim();
    if (!text || sending) return;
    sending = true;
    clearInput();
    addBubble('user', text, nowStr(), true);
    showTyping();

    apiFetch(REST + '/message', {
      method: 'POST',
      body:   JSON.stringify({ message: text, session_id: SESSION }),
    })
      .then(function (res) {
        hideTyping();
        sending = false;
        if (res.bot_reply) {
          addBubble('bot', res.bot_reply, nowStr(), true);
          lastTs = nowStr();
        } else if (res.agent_mode) {
          addBubble('bot', '⏳ Tu mensaje fue recibido. Un agente te responderá en breve.', nowStr(), true);
        }
      })
      .catch(function () {
        hideTyping();
        sending = false;
        addBubble('bot', '⚠️ No se pudo enviar. Intenta de nuevo.', nowStr(), true);
      });
  }

  /* ─────────────────────────────────────────────
     DOM
  ───────────────────────────────────────────── */
  function buildDOM() {
    var root = document.getElementById('wpcb-bubble-root');
    if (!root) return;
    var pos = root.dataset.position === 'left' ? ' wpcb-left' : '';

    root.innerHTML =
      '<button class="wpcb-fab' + pos + '" id="wpcb-fab" aria-label="Abrir chat">' +
        '<span class="wpcb-fab-icon" id="wpcb-fab-icon">' +
          '<svg class="ico-chat" viewBox="0 0 24 24" width="26" height="26" fill="white">' +
            '<path d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2z"/>' +
          '</svg>' +
          '<svg class="ico-close" viewBox="0 0 24 24" width="22" height="22" fill="white" style="display:none">' +
            '<path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/>' +
          '</svg>' +
        '</span>' +
        '<span class="wpcb-fab-badge" id="wpcb-fab-badge" style="display:none"></span>' +
      '</button>' +
      '<div class="wpcb-panel' + pos + '" id="wpcb-panel" aria-hidden="true">' +
        '<div class="wpcb-header">' +
          '<div class="wpcb-header-left">' +
            '<div class="wpcb-avatar-wrap">' +
              '<span style="font-size:19px;line-height:1">' + escHtml(AVATAR) + '</span>' +
              '<span class="wpcb-dot ' + (IS_OPEN ? 'dot-open' : 'dot-away') + '" id="wpcb-dot"></span>' +
            '</div>' +
            '<div>' +
              '<div class="wpcb-header-name">' + escHtml(TITLE) + '</div>' +
              '<div class="wpcb-header-sub" id="wpcb-header-sub">' +
                (IS_OPEN ? 'En línea' : 'Fuera de horario') +
              '</div>' +
            '</div>' +
          '</div>' +
          '<button class="wpcb-close-btn" id="wpcb-close-btn" aria-label="Cerrar">' +
            '<svg viewBox="0 0 24 24" width="18" height="18" fill="white">' +
              '<path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/>' +
            '</svg>' +
          '</button>' +
        '</div>' +
        '<div class="wpcb-messages" id="wpcb-messages">' +
          (!IS_OPEN && AWAY ? '<div class="wpcb-away-banner">' + escHtml(AWAY) + '</div>' : '') +
        '</div>' +
        '<div class="wpcb-typing-row" id="wpcb-typing" style="display:none">' +
          '<div class="wpcb-typing-bubble"><span></span><span></span><span></span></div>' +
        '</div>' +
        '<div class="wpcb-input-area">' +
          '<textarea id="wpcb-input" class="wpcb-textarea"' +
            ' placeholder="' + escHtml(HOLDER) + '" rows="1" maxlength="1000"></textarea>' +
          '<button class="wpcb-send" id="wpcb-send" aria-label="Enviar">' +
            '<svg viewBox="0 0 24 24" width="20" height="20">' +
              '<path fill="white" d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"/>' +
            '</svg>' +
          '</button>' +
        '</div>' +
        '<div class="wpcb-powered">Powered by WP Chat Bot</div>' +
      '</div>';

    document.getElementById('wpcb-fab').addEventListener('click', toggleChat);
    document.getElementById('wpcb-close-btn').addEventListener('click', closeChat);
    var input = document.getElementById('wpcb-input');
    document.getElementById('wpcb-send').addEventListener('click', function () { sendMessage(input.value); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(input.value); }
    });
    input.addEventListener('input', function () {
      this.style.height = 'auto';
      this.style.height = Math.min(this.scrollHeight, 120) + 'px';
    });
  }

  function toggleChat() { chatOpen ? closeChat() : openChat(); }

  function openChat() {
    chatOpen = true;
    unread   = 0;
    document.getElementById('wpcb-panel').classList.add('wpcb-panel-open');
    document.getElementById('wpcb-panel').setAttribute('aria-hidden', 'false');
    document.querySelector('#wpcb-fab-icon .ico-chat').style.display  = 'none';
    document.querySelector('#wpcb-fab-icon .ico-close').style.display = '';
    document.getElementById('wpcb-fab-badge').style.display = 'none';
    document.getElementById('wpcb-fab').classList.add('fab-open');
    setTimeout(function () {
      var i = document.getElementById('wpcb-input');
      if (i) i.focus();
      scrollBottom();
    }, 200);
  }

  function closeChat() {
    chatOpen = false;
    document.getElementById('wpcb-panel').classList.remove('wpcb-panel-open');
    document.getElementById('wpcb-panel').setAttribute('aria-hidden', 'true');
    document.querySelector('#wpcb-fab-icon .ico-chat').style.display  = '';
    document.querySelector('#wpcb-fab-icon .ico-close').style.display = 'none';
    document.getElementById('wpcb-fab').classList.remove('fab-open');
  }

  function addBubble(sender, text, time, animate) {
    var list = document.getElementById('wpcb-messages');
    if (!list) return;
    var div = document.createElement('div');
    div.className = 'wpcb-msg wpcb-msg-' + sender + (animate ? ' msg-in' : '');
    var label = sender === 'agent' ? '<span class="wpcb-sender-label">Agente</span>' : '';
    var tick  = sender === 'user'  ? '<span class="wpcb-tick">✓✓</span>' : '';
    div.innerHTML =
      '<div class="wpcb-bubble">' +
        label +
        '<div class="wpcb-text">' + escHtml(text) + '</div>' +
        '<div class="wpcb-meta">' + fmtTime(time) + tick + '</div>' +
      '</div>';
    list.appendChild(div);
    if (!chatOpen && (sender === 'bot' || sender === 'agent')) {
      unread++;
      var badge = document.getElementById('wpcb-fab-badge');
      if (badge) { badge.textContent = unread > 9 ? '9+' : String(unread); badge.style.display = ''; }
      var fab = document.getElementById('wpcb-fab');
      if (fab) { fab.classList.add('fab-notify'); setTimeout(function(){ fab.classList.remove('fab-notify'); }, 900); }
    }
    if (chatOpen) scrollBottom();
  }

  function showTyping()  { var t = document.getElementById('wpcb-typing'); if (t) { t.style.display = 'flex'; scrollBottom(); } }
  function hideTyping()  { var t = document.getElementById('wpcb-typing'); if (t) t.style.display = 'none'; }
  function clearInput()  { var i = document.getElementById('wpcb-input'); if (i) { i.value = ''; i.style.height = 'auto'; } }
  function scrollBottom(){ var l = document.getElementById('wpcb-messages'); if (l) l.scrollTop = l.scrollHeight; }
  function nowStr()      { return new Date().toISOString().replace('T', ' ').substring(0, 19); }
  function fmtTime(s) {
    try { return new Date(s.replace(' ', 'T')).toLocaleTimeString('es-BO', { hour: '2-digit', minute: '2-digit' }); }
    catch(e) { return ''; }
  }
  function escHtml(s) {
    return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/\n/g,'<br>');
  }
  function apiFetch(url, opts) {
    opts = opts || {};
    return fetch(url, Object.assign({}, opts, {
      headers: Object.assign({ 'Content-Type': 'application/json', 'X-WP-Nonce': NONCE }, opts.headers || {})
    })).then(function(r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); });
  }

}());
