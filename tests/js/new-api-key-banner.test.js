/**
 * New API key banner (new-api-key-banner.js) tests.
 */

describe( 'New API key banner', () => {
	let handlers;
	let banner;
	let closest;
	let post;

	/**
	 * Load the script against a minimal jQuery stand-in.
	 */
	function loadScript() {
		jest.isolateModules( () => {
			require( '../../assets/js/new-api-key-banner.js' );
		} );
	}

	beforeEach( () => {
		handlers = {};
		banner = {
			data: jest.fn( ( key ) => ( key === 'nonce' ? 'nonce-123' : undefined ) ),
			fadeOut: jest.fn( ( duration, done ) => done.call( banner ) ),
			remove: jest.fn(),
		};
		closest = jest.fn( () => banner );
		post = jest.fn( () => ( { always: ( done ) => done() } ) );

		const $ = jest.fn( ( target ) => {
			if ( target === document ) {
				return {
					on: ( event, selector, handler ) => {
						handlers[ `${ event } ${ selector }` ] = handler;
					},
				};
			}
			if ( target === banner ) {
				return banner;
			}
			return { closest };
		} );
		$.post = post;

		window.jQuery = $;
		window.postnlNewApiKeyBanner = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			action: 'postnl_api_key_banner_remind_later',
		};
	} );

	afterEach( () => {
		delete window.jQuery;
		delete window.postnlNewApiKeyBanner;
	} );

	it( 'only handles Remind me later, with no dismiss button', () => {
		loadScript();

		expect( Object.keys( handlers ) ).toEqual( [
			'click .postnl-new-api-key-remind',
		] );
	} );

	it( 'posts the remind-later action with the banner nonce and removes the banner', () => {
		loadScript();

		const preventDefault = jest.fn();
		handlers[ 'click .postnl-new-api-key-remind' ].call( {}, {
			preventDefault,
		} );

		expect( preventDefault ).toHaveBeenCalled();
		expect( closest ).toHaveBeenCalledWith( '.postnl-new-api-key-banner' );
		expect( banner.data ).toHaveBeenCalledWith( 'nonce' );
		expect( post ).toHaveBeenCalledWith( '/wp-admin/admin-ajax.php', {
			action: 'postnl_api_key_banner_remind_later',
			nonce: 'nonce-123',
		} );
		expect( banner.fadeOut ).toHaveBeenCalled();
		expect( banner.remove ).toHaveBeenCalled();
	} );

	it( 'does nothing without its settings', () => {
		delete window.postnlNewApiKeyBanner;

		loadScript();

		expect( handlers ).toEqual( {} );
	} );
} );
