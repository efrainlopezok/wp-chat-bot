jQuery(function ($) {
  'use strict';

  var AJAX        = WPCBInbox.ajax_url;
  var NONCE       = WPCBInbox.nonce;
  var currentConv = parseInt( WPCBInbox.conv_id ) || 0;
  var lastMsgId   = 0;     // ID del último mensaje renderizado en el chat
  var listTimer   = null;  // timer para refrescar la lista lateral
  var chatTimer   = null;  // timer para mensajes nuevos en el chat abierto

  /* ════════════════════════════════════════════════
     INIT — arrancar timers y scroll inicial
  ════════════════════════════════════════════════ */
  init();

  function init() {
    scrollBottom();

    // Guardar el ID del último mensaje ya renderizado en el chat
    var $msgs = $( '#chat-messages .chat-bbl' );
    if ( $msgs.length ) {
      lastMsgId = parseInt( $msgs.last().attr('data-idx') ) || 0;
    }

    // Refrescar lista lateral cada 5 segundos (para ver conversaciones nuevas)
    listTimer = setInterval( refreshList, 5000 );

    // Si hay una conversación abierta, refrescar mensajes cada 3 segundos
    if ( currentConv ) {
      chatTimer = setInterval( refreshMessages, 3000 );
    }
  }

  /* ════════════════════════════════════════════════
     LISTA DE CONVERSACIONES
  ════════════════════════════════════════════════ */
  function refreshList() {
    $.post( AJAX, {
      action:   'wpcb_inbox_list',
      nonce:    NONCE,
      filter:   $( '#inbox-filter' ).val() || '',
      search:   $( '#inbox-search' ).val() || '',
      selected: currentConv,
    }, function ( res ) {
      if ( res.success ) {
        $( '#inbox-list' ).html( res.data.html );
      }
    } );
  }

  /* ════════════════════════════════════════════════
     MENSAJES NUEVOS EN EL CHAT ABIERTO
  ════════════════════════════════════════════════ */
  function refreshMessages() {
    if ( ! currentConv ) return;

    $.post( AJAX, {
      action:      'wpcb_new_messages',
      nonce:       NONCE,
      conv_id:     currentConv,
      last_msg_id: lastMsgId,
    }, function ( res ) {
      if ( ! res.success || ! res.data.html ) return;

      $( '#chat-messages' ).append( res.data.html );
      lastMsgId = res.data.last_id;
      scrollBottom();

      // Actualizar lista lateral (puede haber cambiado el badge)
      refreshList();
    } );
  }

  /* ════════════════════════════════════════════════
     ABRIR CONVERSACIÓN
  ════════════════════════════════════════════════ */
  window.wpcbOpenConv = function ( id ) {
    // Limpiar timers antes de navegar
    clearInterval( listTimer );
    clearInterval( chatTimer );
    var url = new URL( window.location.href );
    url.searchParams.set( 'conv', id );
    window.location.href = url.toString();
  };

  /* ════════════════════════════════════════════════
     RESPUESTA DEL AGENTE
  ════════════════════════════════════════════════ */
  function sendReply() {
    var $input = $( '#agent-input' );
    var $btn   = $( '#agent-send' );
    var msg    = $input.val().trim();
    var convId = $btn.data( 'conv' );

    if ( ! msg || ! convId ) return;

    $input.prop( 'disabled', true );
    $btn.prop( 'disabled', true ).text( 'Enviando…' );

    $.post( AJAX, {
      action:  'wpcb_agent_reply',
      nonce:   NONCE,
      conv_id: convId,
      message: msg,
    }, function ( res ) {
      $input.prop( 'disabled', false ).val( '' ).css( 'height', 'auto' ).focus();
      $btn.prop( 'disabled', false ).text( 'Enviar ✉️' );

      if ( res.success ) {
        var $bbl = $( res.data.html ).addClass( 'new-bbl' );
        $( '#chat-messages' ).append( $bbl );
        // Actualizar lastMsgId con el nuevo mensaje del agente
        lastMsgId = parseInt( $bbl.attr('data-idx') ) || lastMsgId;
        scrollBottom();
        refreshList();
      }
    } ).fail( function () {
      $input.prop( 'disabled', false );
      $btn.prop( 'disabled', false ).text( 'Enviar ✉️' );
      alert( 'Error al enviar. Intenta de nuevo.' );
    } );
  }

  $( '#agent-send' ).on( 'click', sendReply );

  $( document ).on( 'keydown', '#agent-input', function ( e ) {
    if ( e.key === 'Enter' && ! e.shiftKey ) {
      e.preventDefault();
      sendReply();
    }
    // Auto-resize
    this.style.height = 'auto';
    this.style.height = Math.min( this.scrollHeight, 120 ) + 'px';
  } );

  /* ════════════════════════════════════════════════
     CAMBIAR ESTADO CONVERSACIÓN
  ════════════════════════════════════════════════ */
  $( document ).on( 'change', '.conv-status-sel', function () {
    $.post( AJAX, {
      action:  'wpcb_conv_status',
      nonce:   NONCE,
      conv_id: $( this ).data( 'id' ),
      status:  $( this ).val(),
    } );
  } );

  /* ════════════════════════════════════════════════
     FILTROS Y BÚSQUEDA
  ════════════════════════════════════════════════ */
  $( '#inbox-filter' ).on( 'change', refreshList );

  var searchTimer;
  $( '#inbox-search' ).on( 'input', function () {
    clearTimeout( searchTimer );
    searchTimer = setTimeout( refreshList, 400 );
  } );

  /* ════════════════════════════════════════════════
     HELPERS
  ════════════════════════════════════════════════ */
  function scrollBottom() {
    var el = document.getElementById( 'chat-messages' );
    if ( el ) el.scrollTop = el.scrollHeight;
  }

} );
