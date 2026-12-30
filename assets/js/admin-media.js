/* global wp, jQuery */
( function ( $ ) {
	'use strict';

	$( function () {
		$( '.gstlayer-image-field' ).each( function () {
			var wrap    = $( this );
			var input   = wrap.find( 'input[type="hidden"]' );
			var preview = wrap.find( '.gstlayer-image-preview' );
			var remove  = wrap.find( '.gstlayer-image-remove' );
			var frame;

			wrap.find( '.gstlayer-image-select' ).on( 'click', function ( e ) {
				e.preventDefault();
				if ( ! frame ) {
					frame = wp.media( {
						title: wrap.data( 'title' ),
						button: { text: wrap.data( 'button' ) },
						library: { type: [ 'image/png', 'image/jpeg', 'image/gif' ] },
						multiple: false
					} );
					frame.on( 'select', function () {
						var att = frame.state().get( 'selection' ).first().toJSON();
						var url = att.sizes && att.sizes.medium ? att.sizes.medium.url : att.url;
						input.val( att.id ).trigger( 'change' );
						preview.empty().append(
							$( '<img />', { src: url, alt: wrap.data( 'alt' ) } ).css( { maxHeight: '80px', maxWidth: '240px', display: 'block', marginBottom: '6px' } )
						);
						remove.show();
						if ( wp.a11y && wp.a11y.speak ) {
							wp.a11y.speak( wrap.data( 'selected' ) );
						}
					} );
				}
				frame.open();
			} );

			remove.on( 'click', function ( e ) {
				e.preventDefault();
				input.val( '' ).trigger( 'change' );
				preview.empty();
				// The Remove button is about to disappear: move focus to the Select button so it is not lost.
				wrap.find( '.gstlayer-image-select' ).trigger( 'focus' );
				remove.hide();
				if ( wp.a11y && wp.a11y.speak ) {
					wp.a11y.speak( wrap.data( 'removed' ) );
				}
			} );
		} );
	} );
}( jQuery ) );
