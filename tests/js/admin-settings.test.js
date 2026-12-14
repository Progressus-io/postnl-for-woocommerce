/**
 * PostNL settings page tests (assets/js/admin-settings.js).
 *
 * The script is loaded against a real jsdom form through a small jQuery stand-in
 * that implements the calls it makes, so the visibility of the return address
 * rows is asserted on actual table rows.
 */

/**
 * Wrap a list of DOM nodes in the jQuery calls admin-settings.js uses.
 *
 * @param {Element[]} nodes Matched nodes.
 * @return {Object} jQuery-like collection.
 */
function wrap( nodes ) {
	const collection = {
		nodes,
		length: nodes.length,
		add: ( other ) =>
			wrap( [
				...nodes,
				...( other && other.nodes ? other.nodes : [] ),
			] ),
		on: ( event, selectorOrHandler, delegatedHandler ) => {
			const handler =
				'function' === typeof selectorOrHandler
					? selectorOrHandler
					: delegatedHandler;
			nodes.forEach( ( node ) => {
				node.stubHandlers = node.stubHandlers || {};
				node.stubHandlers[ event ] = (
					node.stubHandlers[ event ] || []
				).concat( handler );
			} );
			return collection;
		},
		trigger: () => collection,
		each: ( fn ) => {
			nodes.forEach( ( node, index ) => fn.call( node, index, node ) );
			return collection;
		},
		is: ( selector ) =>
			nodes.some( ( node ) =>
				':checked' === selector
					? !! node.checked
					: node.matches( selector )
			),
		closest: ( selector ) =>
			wrap(
				nodes
					.map( ( node ) => node.closest( selector ) )
					.filter( Boolean )
			),
		find: ( selector ) =>
			wrap(
				nodes.flatMap( ( node ) => [
					...node.querySelectorAll( selector ),
				] )
			),
		hide: () => {
			nodes.forEach( ( node ) => ( node.style.display = 'none' ) );
			return collection;
		},
		show: () => {
			nodes.forEach( ( node ) => ( node.style.display = '' ) );
			return collection;
		},
		val: ( value ) => {
			if ( undefined === value ) {
				return nodes[ 0 ] ? nodes[ 0 ].value : undefined;
			}
			nodes.forEach( ( node ) => ( node.value = value ) );
			return collection;
		},
		prop: ( name ) => ( nodes[ 0 ] ? nodes[ 0 ][ name ] : undefined ),
		attr: ( name, value ) => {
			if ( undefined === value ) {
				return nodes[ 0 ] ? nodes[ 0 ].getAttribute( name ) : undefined;
			}
			return collection;
		},
		data: () => undefined,
		text: () => collection,
		html: () => collection,
		css: () => collection,
		empty: () => collection,
		append: () => collection,
		remove: () => collection,
	};

	nodes.forEach( ( node, index ) => ( collection[ index ] = node ) );

	return collection;
}

/**
 * Minimal jQuery stand-in backed by the jsdom document.
 *
 * @param {*} selector Selector, node, document or ready callback.
 * @return {Object} jQuery-like collection.
 */
function jQueryStub( selector ) {
	if ( 'function' === typeof selector ) {
		selector( jQueryStub );
		return wrap( [] );
	}
	if ( 'string' === typeof selector ) {
		return wrap( [ ...document.querySelectorAll( selector ) ] );
	}
	return wrap( selector ? [ selector ] : [] );
}
jQueryStub.trim = ( value ) => String( value ).trim();
jQueryStub.posts = [];
jQueryStub.post = ( url, data ) => {
	jQueryStub.posts.push( { url, data } );
	return {
		done: () => ( {} ),
		fail: () => ( {} ),
		always: () => ( {} ),
	};
};

/**
 * Build the return settings rows of the PostNL settings form.
 *
 * @param {Object}  options             Form shape.
 * @param {boolean} options.checkbox    Whether "Return to home address" is rendered.
 * @param {boolean} options.checked     Whether it is ticked.
 * @param {boolean} options.replyNumber Whether the reply number and freepost rows are rendered.
 */
function renderForm( { checkbox, checked = false, replyNumber } ) {
	const ids = [
		'return_address_street',
		'return_address_house_no',
		'return_address_house_noext',
		'return_address_zip',
		'return_address_city',
	];
	if ( replyNumber ) {
		ids.push( 'return_replynumber', 'freepost_zip', 'freepost_city' );
	}

	const rows = ids
		.map(
			( id ) =>
				`<tr><td><input type="text" id="woocommerce_postnl_${ id }"></td></tr>`
		)
		.join( '' );
	const toggle = checkbox
		? `<tr><td><input type="checkbox" id="woocommerce_postnl_return_address_or_reply_no" ${
				checked ? 'checked' : ''
		  }></td></tr>`
		: '';

	const printerType =
		'<tr><td><select id="woocommerce_postnl_printer_type"><option value="PDF" selected>PDF</option></select></td></tr>';

	document.body.innerHTML = `<table>${ printerType }${ toggle }${ rows }</table>`;
}

/**
 * Run admin-settings.js against the current document.
 */
function loadScript() {
	jest.isolateModules( () => {
		require( '../../assets/js/admin-settings.js' );
	} );
}

/**
 * Whether the row holding a settings field is visible.
 *
 * @param {string} id Field id without the woocommerce_postnl_ prefix.
 * @return {boolean} True when the row is shown.
 */
function rowVisible( id ) {
	return (
		'none' !==
		document.querySelector( `#woocommerce_postnl_${ id }` ).closest( 'tr' )
			.style.display
	);
}

describe( 'PostNL settings: return address rows', () => {
	beforeEach( () => {
		global.jQuery = jQueryStub;
	} );

	afterEach( () => {
		delete global.jQuery;
		document.body.innerHTML = '';
	} );

	it( 'shows the home return address when the "Return to home address" choice is not rendered (BE store on V4)', () => {
		renderForm( { checkbox: false, replyNumber: false } );

		loadScript();

		[
			'return_address_street',
			'return_address_house_no',
			'return_address_house_noext',
			'return_address_zip',
			'return_address_city',
		].forEach( ( id ) => expect( rowVisible( id ) ).toBe( true ) );
	} );

	it( 'shows the reply number and hides the home address when the box is unticked', () => {
		renderForm( { checkbox: true, checked: false, replyNumber: true } );

		loadScript();

		expect( rowVisible( 'return_replynumber' ) ).toBe( true );
		expect( rowVisible( 'freepost_zip' ) ).toBe( true );
		expect( rowVisible( 'return_address_street' ) ).toBe( false );
		expect( rowVisible( 'return_address_zip' ) ).toBe( false );
	} );

	it( 'shows the home address and hides the reply number when the box is ticked', () => {
		renderForm( { checkbox: true, checked: true, replyNumber: true } );

		loadScript();

		expect( rowVisible( 'return_address_street' ) ).toBe( true );
		expect( rowVisible( 'return_address_city' ) ).toBe( true );
		expect( rowVisible( 'return_replynumber' ) ).toBe( false );
		expect( rowVisible( 'freepost_city' ) ).toBe( false );
	} );
} );

/**
 * Build the API key rows of the PostNL settings form.
 *
 * @param {Object} options               Form shape.
 * @param {string} options.environment   Selected environment mode.
 * @param {string} options.productionKey Saved production API key.
 */
function renderKeyForm( { environment, productionKey = '' } ) {
	const statusRow = ( env ) =>
		`<tr class="postnl-new-key-status-row" data-postnl-env="${ env }"><td></td></tr>`;

	document.body.innerHTML = `<table>
		<tr><td><select id="woocommerce_postnl_printer_type"><option value="PDF" selected>PDF</option></select></td></tr>
		<tr><td><select id="woocommerce_postnl_environment_mode"><option value="${ environment }" selected>${ environment }</option></select></td></tr>
		<tr><td><input type="text" id="woocommerce_postnl_api_keys_new" value="${ productionKey }"></td></tr>
		${ statusRow( 'production' ) }
		<tr><td><input type="text" id="woocommerce_postnl_api_keys_sandbox_new" value=""></td></tr>
		${ statusRow( 'sandbox' ) }
		<tr><td><input type="text" id="woocommerce_postnl_customer_code" value="DEVC"></td></tr>
		<tr><td><input type="text" id="woocommerce_postnl_customer_num" value="11223344"></td></tr>
	</table>`;
}

/**
 * Whether the key status row for an environment is visible.
 *
 * @param {string} env Environment.
 * @return {boolean} True when the row is shown.
 */
function statusRowVisible( env ) {
	return (
		'none' !==
		document.querySelector(
			`.postnl-new-key-status-row[data-postnl-env="${ env }"]`
		).style.display
	);
}

/**
 * Type a value into the production key field and leave it.
 *
 * @param {string} value Typed value.
 */
function blurProductionKey( value ) {
	const field = document.querySelector( '#woocommerce_postnl_api_keys_new' );
	field.value = value;
	( field.stubHandlers.blur || [] ).forEach( ( handler ) =>
		handler.call( field )
	);
}

describe( 'PostNL settings: API key rows', () => {
	beforeEach( () => {
		global.jQuery = jQueryStub;
		global.postnlApiKeyCheck = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			action: 'postnl_check_new_api_key',
			nonce: 'nonce-123',
		};
		jQueryStub.posts = [];
	} );

	afterEach( () => {
		delete global.jQuery;
		delete global.postnlApiKeyCheck;
		document.body.innerHTML = '';
	} );

	it( 'shows only the production key and status rows in production', () => {
		renderKeyForm( { environment: 'production' } );

		loadScript();

		expect( rowVisible( 'api_keys_new' ) ).toBe( true );
		expect( statusRowVisible( 'production' ) ).toBe( true );
		expect( rowVisible( 'api_keys_sandbox_new' ) ).toBe( false );
		expect( statusRowVisible( 'sandbox' ) ).toBe( false );
	} );

	it( 'shows only the sandbox key and status rows in sandbox', () => {
		renderKeyForm( { environment: 'sandbox' } );

		loadScript();

		expect( rowVisible( 'api_keys_sandbox_new' ) ).toBe( true );
		expect( statusRowVisible( 'sandbox' ) ).toBe( true );
		expect( rowVisible( 'api_keys_new' ) ).toBe( false );
		expect( statusRowVisible( 'production' ) ).toBe( false );
	} );

	it( 'does not check a saved key that was left unchanged, or an empty key', () => {
		renderKeyForm( {
			environment: 'production',
			productionKey: 'SAVEDKEY-1',
		} );

		loadScript();
		blurProductionKey( ' SAVEDKEY-1 ' );
		blurProductionKey( '' );

		expect( jQueryStub.posts ).toHaveLength( 0 );
	} );

	it( 'checks a changed key once with the environment and customer details', () => {
		renderKeyForm( {
			environment: 'production',
			productionKey: 'SAVEDKEY-1',
		} );

		loadScript();
		blurProductionKey( 'NEWKEY-2' );

		expect( jQueryStub.posts ).toEqual( [
			{
				url: '/wp-admin/admin-ajax.php',
				data: {
					action: 'postnl_check_new_api_key',
					nonce: 'nonce-123',
					environment: 'production',
					api_key: 'NEWKEY-2',
					customer_code: 'DEVC',
					customer_num: '11223344',
				},
			},
		] );
	} );
} );
