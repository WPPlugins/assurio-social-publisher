/* Assurio Social Publisher - admin */
( function ( $ ) {
	'use strict';

	var cfg = window.assurioSP || {};
	var t = cfg.i18n || {};

	function box() {
		return $( '.assurio-sp' );
	}

	function formData( $box, extra ) {
		var data = {
			nonce: cfg.nonce,
			post_id: $box.data( 'post' ),
			assurio_sp_targets: [],
			assurio_sp_when: $box.find( 'input[name="assurio_sp_when"]:checked' ).val() || 'publish',
			assurio_sp_at: $box.find( 'input[name="assurio_sp_at"]' ).val() || '',
			assurio_sp_image: $box.find( 'input[name="assurio_sp_image"]' ).val() || ''
		};
		$box.find( 'input[name="assurio_sp_targets[]"]:checked:not(:disabled)' ).each( function () {
			data.assurio_sp_targets.push( this.value );
		} );
		$box.find( '.assurio-sp__text' ).each( function () {
			data[ 'assurio_sp_text_' + $( this ).data( 'network' ) ] = this.value;
		} );
		return $.extend( data, extra || {} );
	}

	// Show/hide the date field.
	$( document ).on( 'change', 'input[name="assurio_sp_when"]', function () {
		var $at = box().find( '.assurio-sp__at' );
		if ( this.value === 'schedule' ) {
			$at.prop( 'hidden', false ).trigger( 'focus' );
		} else {
			$at.prop( 'hidden', true );
		}
	} );

	// Character counter for Instagram.
	$( document ).on( 'input', '.assurio-sp__text', function () {
		$( this ).next( '.assurio-sp__count' ).find( 'span' ).text( this.value.length );
	} );

	// Image picker.
	var frame;
	$( document ).on( 'click', '.assurio-sp__pick', function ( e ) {
		e.preventDefault();
		var $box = box();
		if ( ! window.wp || ! wp.media ) {
			return;
		}
		if ( ! frame ) {
			frame = wp.media( {
				title: t.pickImage,
				button: { text: t.useImage },
				library: { type: 'image' },
				multiple: false
			} );
			frame.on( 'select', function () {
				var a = frame.state().get( 'selection' ).first().toJSON();
				var url = ( a.sizes && a.sizes.medium ) ? a.sizes.medium.url : a.url;
				$box.find( 'input[name="assurio_sp_image"]' ).val( a.id );
				$box.find( '.assurio-sp__thumb' ).attr( 'src', url ).prop( 'hidden', false );
				$box.find( '.assurio-sp__image-hint' ).prop( 'hidden', true );
				$box.find( '.assurio-sp__unpick' ).prop( 'hidden', false );
			} );
		}
		frame.open();
	} );

	$( document ).on( 'click', '.assurio-sp__unpick', function ( e ) {
		e.preventDefault();
		var $box = box();
		$box.find( 'input[name="assurio_sp_image"]' ).val( '' );
		$box.find( '.assurio-sp__thumb' ).attr( 'src', '' ).prop( 'hidden', true );
		$box.find( '.assurio-sp__image-hint' ).prop( 'hidden', false );
		$( this ).prop( 'hidden', true );
	} );

	// Preview.
	$( document ).on( 'click', '.assurio-sp__preview-btn', function ( e ) {
		e.preventDefault();
		var $box = box();
		var $out = $box.find( '.assurio-sp__preview' );
		var data = { action: 'assurio_sp_preview', nonce: cfg.nonce, post_id: $box.data( 'post' ) };
		$box.find( '.assurio-sp__text' ).each( function () {
			data[ 'text_' + $( this ).data( 'network' ) ] = this.value;
		} );
		$.post( cfg.ajax, data ).done( function ( res ) {
			if ( ! res || ! res.success ) {
				return;
			}
			$out.empty();
			$.each( res.data, function ( network, text ) {
				if ( ! $box.find( '.assurio-sp__text[data-network="' + network + '"]' ).length ) {
					return;
				}
				var names = cfg.networks || {};
				$out.append( $( '<h4>' ).text( names[ network ] || network ) );
				$out.append( $( '<div>' ).text( text ) );
			} );
			$out.prop( 'hidden', false );
		} );
	} );

	// Share now.
	$( document ).on( 'click', '.assurio-sp__share-now', function ( e ) {
		e.preventDefault();
		var $btn = $( this );
		var $box = box();
		var $res = $box.find( '.assurio-sp__result' );
		var data = formData( $box, { action: 'assurio_sp_share_now' } );

		if ( ! data.assurio_sp_targets.length ) {
			$res.addClass( 'is-error' ).text( t.noTarget );
			return;
		}
		if ( ! window.confirm( t.confirmShare ) ) {
			return;
		}

		$btn.prop( 'disabled', true ).text( t.sharing );
		$res.removeClass( 'is-error' ).text( '' );

		$.post( cfg.ajax, data ).done( function ( res ) {
			if ( ! res || ! res.success ) {
				$res.addClass( 'is-error' ).text( res && res.data && res.data.message ? res.data.message : t.error );
				return;
			}
			$.each( res.data.statuses, function ( dest, html ) {
				var $li = $box.find( 'input[value="' + dest + '"]' ).closest( 'li' );
				$li.find( '.assurio-sp__status' ).remove();
				$li.append( html );
				if ( $li.find( '.assurio-sp__status--done' ).length ) {
					$li.find( 'input' ).prop( 'disabled', true );
				}
			} );
		} ).fail( function ( xhr ) {
			var msg = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ? xhr.responseJSON.data.message : t.error;
			$res.addClass( 'is-error' ).text( msg );
		} ).always( function () {
			$btn.prop( 'disabled', false ).text( t.shareNow );
		} );
	} );

	// Share again (forget status).
	$( document ).on( 'click', '.assurio-sp__reset', function ( e ) {
		e.preventDefault();
		if ( ! window.confirm( t.confirmReset ) ) {
			return;
		}
		var $link = $( this );
		var $box = box();
		$.post( cfg.ajax, {
			action: 'assurio_sp_reset',
			nonce: cfg.nonce,
			post_id: $box.data( 'post' ),
			dest: $link.data( 'dest' )
		} ).done( function ( res ) {
			if ( res && res.success ) {
				var $li = $link.closest( 'li' );
				$li.find( '.assurio-sp__status' ).remove();
				$li.find( 'input' ).prop( 'disabled', false ).prop( 'checked', true );
			}
		} );
	} );

	// Settings page: show / hide the App Secret while typing.
	$( document ).on( 'click', '.assurio-sp-toggle-secret', function () {
		var $input = $( '#' + $( this ).attr( 'aria-controls' ) );
		var show = $input.attr( 'type' ) === 'password';
		$input.attr( 'type', show ? 'text' : 'password' );
		$( this ).text( show ? t.hide : t.show );
	} );

	// Settings page: copy a value (clipboard API needs https, so fall back to a hidden textarea).
	$( document ).on( 'click', '.assurio-sp-copy', function () {
		var $btn = $( this );
		var text = $btn.siblings( '.assurio-sp-copy-source' ).text();
		var done = function () {
			var old = $btn.text();
			$btn.text( t.copied );
			setTimeout( function () {
				$btn.text( old );
			}, 1500 );
		};
		var fallback = function () {
			var $tmp = $( '<textarea readonly>' ).val( text ).css( { position: 'absolute', left: '-9999px' } ).appendTo( 'body' );
			$tmp[ 0 ].select();
			try {
				document.execCommand( 'copy' );
				done();
			} catch ( e ) {}
			$tmp.remove();
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( done, fallback );
		} else {
			fallback();
		}
	} );
}( jQuery ) );
