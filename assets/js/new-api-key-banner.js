( function ( $ ) {
	if ( typeof window.postnlNewApiKeyBanner === 'undefined' ) {
		return;
	}

	var config = window.postnlNewApiKeyBanner;

	$( document ).on( 'click', '.postnl-new-api-key-remind', function ( e ) {
		var $banner = $( this ).closest( '.postnl-new-api-key-banner' );

		e.preventDefault();

		$.post(
			config.ajaxUrl,
			{
				action: config.action,
				nonce: $banner.data( 'nonce' )
			}
		).always( function () {
			$banner.fadeOut( 200, function () {
				$( this ).remove();
			} );
		} );
	} );
} )( jQuery );
