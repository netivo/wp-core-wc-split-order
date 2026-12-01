jQuery( function ( $ ) {
  var params = window.nt_split_order_admin || {};
  var i18n = params.i18n || {};

  function showMessage( $box, text, type ) {
    $box.find( '.nt-split-order-message' ).html(
      $( '<div class="notice inline"><p></p></div>' ).addClass( 'notice-' + type ).find( 'p' ).text( text ).end()
    );
  }

  $( document ).on( 'click', '#nt-split-order-submit', function ( e ) {
    e.preventDefault();

    var $button = $( this );
    // Not "#nt-split-order" - that ID belongs to the meta box wrapper rendered by WordPress (add_meta_box ID).
    var $box = $button.closest( '.nt-split-order-form' );
    var $spinner = $box.find( '.spinner' );
    var quantities = {};

    $box.find( '.nt-split-qty' ).each( function () {
      var qty = parseInt( $( this ).val(), 10 ) || 0;
      if ( qty > 0 ) {
        quantities[ $( this ).data( 'item-id' ) ] = qty;
      }
    } );

    if ( $.isEmptyObject( quantities ) ) {
      showMessage( $box, i18n.empty, 'error' );
      return;
    }

    if ( ! window.confirm( i18n.confirm ) ) {
      return;
    }

    $button.prop( 'disabled', true );
    $spinner.addClass( 'is-active' );

    $.post( params.ajax_url, {
      action:        params.action,
      nonce:         $box.data( 'nonce' ),
      order_id:      $box.data( 'order-id' ),
      quantities:    quantities,
      shipping_cost: $( '#nt-split-shipping-cost' ).val(),
      status:        $( '#nt-split-status' ).val(),
      note:          $( '#nt-split-note' ).val()
    } ).done( function ( response ) {
      if ( response && response.success ) {
        showMessage( $box, response.data.message, 'success' );
        // The order was changed on the server - drop "unsaved changes" warnings and reload it.
        $( window ).off( 'beforeunload' );
        window.onbeforeunload = null;
        window.location.href = response.data.reload_url;
        return;
      }
      showMessage( $box, ( response && response.data && response.data.message ) || i18n.error, 'error' );
      $button.prop( 'disabled', false );
    } ).fail( function ( xhr ) {
      var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
      showMessage( $box, message || i18n.error, 'error' );
      $button.prop( 'disabled', false );
    } ).always( function () {
      $spinner.removeClass( 'is-active' );
    } );
  } );
} );
