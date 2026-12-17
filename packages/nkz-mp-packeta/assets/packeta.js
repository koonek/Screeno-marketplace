/* NKZ Marketplace – Zásilkovna checkout widget */
( function ( $ ) {
	'use strict';

	function isPacketaChosen() {
		var chosen = $( 'input[name^="shipping_method"]:checked' ).val()
			|| $( 'input[name^="shipping_method"]' ).val();
		return chosen && chosen.indexOf( 'nkzmp_packeta' ) === 0;
	}

	function toggleRow() {
		var $row = $( '.nkzmp-packeta-row' );
		if ( isPacketaChosen() ) {
			$row.show();
		} else {
			$row.hide();
		}
	}

	// Země doručení z pokladny (CZ / SK). Widget pak nabídne výdejny
	// jen v té zemi a ve správném jazyce.
	function destCountry() {
		var diff = $( '#ship-to-different-address-checkbox' ).is( ':checked' );
		var c = ( diff ? $( '#shipping_country' ).val() : '' ) || $( '#billing_country' ).val() || nkzmpPacketa.country || 'CZ';
		return String( c ).toLowerCase();
	}

	function clearPoint() {
		$( '#nkzmp-packeta-point-id, #nkzmp-packeta-point-name, #nkzmp-packeta-point-country' ).val( '' );
		$( '#nkzmp-packeta-name' ).text( '' );
		$( '#nkzmp-packeta-selected' ).hide();
		$.post( nkzmpPacketa.ajaxUrl, { action: 'nkzmp_packeta_set_point', nonce: nkzmpPacketa.nonce, id: '' } );
	}

	// Změna země → výdejna z jiné země už neplatí.
	$( document ).on( 'change', '#billing_country, #shipping_country, #ship-to-different-address-checkbox', function () {
		var pc = String( $( '#nkzmp-packeta-point-country' ).val() || '' ).toLowerCase();
		if ( pc && pc !== destCountry() ) {
			clearPoint();
		}
	} );

	function openWidget() {
		if ( typeof Packeta === 'undefined' || ! Packeta.Widget ) {
			window.alert( 'Packeta widget se nenačetl. Zkus obnovit stránku.' );
			return;
		}
		Packeta.Widget.pick( nkzmpPacketa.apiKey, function ( point ) {
			if ( ! point ) {
				return;
			}
			var label = point.name || point.place || ( point.street ? point.street + ', ' + point.city : point.id );
			$( '#nkzmp-packeta-point-id' ).val( point.id );
			$( '#nkzmp-packeta-point-name' ).val( label );
			$( '#nkzmp-packeta-point-country' ).val( point.country || '' );
			$( '#nkzmp-packeta-name' ).text( label );
			$( '#nkzmp-packeta-selected' ).show();

			// Ulož do session přes AJAX (přežije refresh checkoutu).
			$.post( nkzmpPacketa.ajaxUrl, {
				action: 'nkzmp_packeta_set_point',
				nonce: nkzmpPacketa.nonce,
				id: point.id,
				name: label,
				country: point.country || ''
			} );
		}, widgetOptions() );
	}

	function widgetOptions() {
		var c = destCountry();
		var supported = String( nkzmpPacketa.countries || 'cz,sk' ).split( ',' );
		return {
			country: supported.indexOf( c ) !== -1 ? c : supported.join( ',' ),
			language: c === 'sk' ? 'sk' : 'cs'
		};
	}

	$( document ).on( 'click', '#nkzmp-packeta-pick', function ( e ) {
		e.preventDefault();
		openWidget();
	} );

	// Reaguj na změnu shipping metody + re-render checkoutu.
	$( document ).on( 'change', 'input[name^="shipping_method"]', toggleRow );
	$( document.body ).on( 'updated_checkout', toggleRow );
	$( toggleRow );

} )( jQuery );
