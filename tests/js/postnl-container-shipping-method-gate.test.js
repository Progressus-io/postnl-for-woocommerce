/**
 * PostNL Container Block: shipping method gate
 *
 * Renders the container with a mocked cart store to check what happens when the
 * shopper picks a shipping method PostNL is or isn't linked to.
 */

import { render, act } from '@testing-library/react';
import axios from 'axios';
import { getSetting } from '@woocommerce/settings';
import { useSelect, useDispatch } from '@wordpress/data';
import { Block } from '../../client/checkout/postnl-container/block';

jest.mock( 'axios' );
jest.mock( '@wordpress/components', () => ( { Spinner: () => null } ) );
jest.mock( '../../client/checkout/postnl-delivery-day/block', () => ( {
	Block: () => null,
} ) );
jest.mock( '../../client/checkout/postnl-dropoff-points/block', () => ( {
	Block: () => null,
} ) );
jest.mock( '../../client/utils/session-manager', () => ( {
	clearSessionData: jest.fn(),
} ) );

const LINKED = 'flat_rate:1';
const UNLINKED = 'free_shipping:2';
const OTHER_LINKED = 'postnl:4';

const postnlData = {
	letterbox: false,
	delivery_day_fee: 0,
	pickup_fee: 0,
	is_pickup_points_enabled: true,
	is_nl_address_enabled: true,
	ajax_url: '/wp-admin/admin-ajax.php',
	nonce: 'test-nonce',
	supported_countries: [ 'NL', 'BE' ],
	supported_shipping_methods: [ 'flat_rate', 'postnl' ],
};

const cart = {
	rateId: LINKED,
	extraPackageRateIds: [],
	address: null,
	rateSaving: false,
};

/**
 * Build a shipping address object, a new object on every call like a cart store refresh.
 *
 * @return {Object} Shipping address.
 */
function makeAddress() {
	return {
		country: 'NL',
		postcode: '6591 BA',
		address_1: 'Hoofdstraat',
		city: 'Teststad',
		'postnl/house_number': '1',
	};
}

/**
 * Mocked cart and checkout store selectors reading the shared cart state.
 *
 * @return {Object} Selectors.
 */
function mockSelect() {
	const packageRates = ( selectedId ) => ( {
		shipping_rates: [ LINKED, UNLINKED, OTHER_LINKED ].map( ( id ) => ( {
			rate_id: id,
			selected: id === selectedId,
			price: '500',
			currency_minor_unit: 2,
		} ) ),
	} );
	return {
		getCartData: () => ( {
			shippingRates: [ cart.rateId, ...cart.extraPackageRateIds ].map(
				packageRates
			),
		} ),
		getCartTotals: () => ( { shipping_total: '500' } ),
		getCustomerData: () => ( { shippingAddress: cart.address } ),
		isShippingRateBeingSelected: () => cart.rateSaving,
		isComplete: () => false,
	};
}

/**
 * Let the 1500 ms lookup debounce run and settle the lookup promise.
 */
async function runLookupDebounce() {
	await act( async () => {
		jest.advanceTimersByTime( 1600 );
	} );
	await act( async () => {
		await Promise.resolve();
	} );
}

describe( 'PostNL Container Block - shipping method gate', () => {
	const checkoutExtensionData = { setExtensionData: jest.fn() };
	const dispatchers = {
		setShippingAddress: jest.fn(),
		updateCustomerData: jest.fn(),
	};

	beforeEach( () => {
		jest.useFakeTimers();
		cart.rateId = LINKED;
		cart.extraPackageRateIds = [];
		cart.address = makeAddress();
		cart.rateSaving = false;

		getSetting.mockImplementation( ( key, fallback ) =>
			'postnl-for-woocommerce-blocks_data' === key ? postnlData : fallback
		);
		useSelect.mockImplementation( ( callback ) => callback( mockSelect ) );
		useDispatch.mockReturnValue( dispatchers );
		axios.post.mockResolvedValue( {
			data: {
				success: true,
				data: {
					show_container: true,
					delivery_options: testUtils.createMockDeliveryOptions( 1 ),
					dropoff_options: [],
					is_delivery_days_enabled: true,
					validated_address: null,
				},
			},
		} );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	/**
	 * Render the container block.
	 *
	 * @return {Object} Render result.
	 */
	function renderBlock() {
		return render(
			<Block checkoutExtensionData={ checkoutExtensionData } />
		);
	}

	it( 'looks up and shows the options for a linked method', async () => {
		const { container } = renderBlock();
		await runLookupDebounce();

		expect( axios.post ).toHaveBeenCalledTimes( 1 );
		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).not.toBeNull();
	} );

	it( 'skips the lookup and shows nothing for an unlinked method', async () => {
		cart.rateId = UNLINKED;

		const { container } = renderBlock();
		await runLookupDebounce();

		expect( axios.post ).not.toHaveBeenCalled();
		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).toBeNull();
		expect(
			window.wc.blocksCheckout.extensionCartUpdate
		).toHaveBeenCalledWith( {
			namespace: 'postnl',
			data: { action: 'clear_delivery_fee' },
		} );
	} );

	it( 'hides the options when the shopper switches to an unlinked method', async () => {
		const { container, rerender } = renderBlock();
		await runLookupDebounce();
		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).not.toBeNull();

		cart.rateId = UNLINKED;
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );
		await runLookupDebounce();

		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).toBeNull();
		expect( axios.post ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'looks up again when the shopper switches back to a linked method', async () => {
		cart.rateId = UNLINKED;
		const { container, rerender } = renderBlock();
		await runLookupDebounce();
		expect( axios.post ).not.toHaveBeenCalled();

		cart.rateId = LINKED;
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );
		await runLookupDebounce();

		expect( axios.post ).toHaveBeenCalledTimes( 1 );
		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).not.toBeNull();
	} );

	it( 'clears the PostNL cart fee once while an unlinked method stays selected', async () => {
		cart.rateId = UNLINKED;
		const { rerender } = renderBlock();
		await runLookupDebounce();

		// Each cart refresh hands the block a new address object with the same values.
		for ( let refresh = 0; refresh < 3; refresh++ ) {
			cart.address = makeAddress();
			rerender(
				<Block checkoutExtensionData={ checkoutExtensionData } />
			);
			await runLookupDebounce();
		}

		expect(
			window.wc.blocksCheckout.extensionCartUpdate
		).toHaveBeenCalledTimes( 1 );
	} );

	it( 'looks up again when the shopper switches between two linked methods at the same address', async () => {
		const { container, rerender } = renderBlock();
		await runLookupDebounce();
		expect( axios.post ).toHaveBeenCalledTimes( 1 );

		// Same address object: only the rate changes, so the base cost must be refetched.
		cart.rateId = OTHER_LINKED;
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );
		await runLookupDebounce();

		expect( axios.post ).toHaveBeenCalledTimes( 2 );
		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).not.toBeNull();
	} );

	it( 'clears the PostNL cart fee once when the shopper switches to an unlinked method', async () => {
		const { rerender } = renderBlock();
		await runLookupDebounce();
		window.wc.blocksCheckout.extensionCartUpdate.mockClear();

		// Same address object, so no cart refresh is simulated: only the switch itself.
		cart.rateId = UNLINKED;
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );
		await runLookupDebounce();

		expect(
			window.wc.blocksCheckout.extensionCartUpdate
		).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps the options hidden when a lookup answers after the switch to an unlinked method', async () => {
		let answerLookup;
		axios.post.mockReturnValue(
			new Promise( ( resolve ) => {
				answerLookup = resolve;
			} )
		);

		const { container, rerender } = renderBlock();
		await act( async () => {
			jest.advanceTimersByTime( 1600 );
		} );
		expect( axios.post ).toHaveBeenCalledTimes( 1 );

		// The lookup for Flat rate is still in flight when the shopper switches.
		cart.rateId = UNLINKED;
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );
		await act( async () => {
			answerLookup( {
				data: {
					success: true,
					data: {
						show_container: true,
						delivery_options: testUtils.createMockDeliveryOptions( 1 ),
						dropoff_options: [],
						is_delivery_days_enabled: true,
						validated_address: null,
					},
				},
			} );
			await Promise.resolve();
		} );

		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).toBeNull();
	} );

	it( 'stays hidden without a lookup when the country changes while an unlinked method is selected', async () => {
		cart.rateId = UNLINKED;
		const { container, rerender } = renderBlock();
		await runLookupDebounce();

		cart.address = { ...makeAddress(), country: 'BE', postcode: '1000' };
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );
		await runLookupDebounce();

		expect( axios.post ).not.toHaveBeenCalled();
		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).toBeNull();
	} );

	it( 'looks up once when the first rate is chosen during the debounce', async () => {
		cart.rateId = '';
		const { container, rerender } = renderBlock();
		await act( async () => {
			jest.advanceTimersByTime( 500 );
		} );

		cart.rateId = LINKED;
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );
		await runLookupDebounce();

		expect( axios.post ).toHaveBeenCalledTimes( 1 );
		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).not.toBeNull();
	} );

	it( 'looks up once the rate save finishes, with the same address object', async () => {
		cart.rateId = UNLINKED;
		const { container, rerender } = renderBlock();
		await runLookupDebounce();

		cart.rateId = LINKED;
		cart.rateSaving = true;
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );
		await runLookupDebounce();
		expect( axios.post ).not.toHaveBeenCalled();

		// Only the saving flag changes: no cart refresh hands over a new address.
		cart.rateSaving = false;
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );
		await runLookupDebounce();

		expect( axios.post ).toHaveBeenCalledTimes( 1 );
		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).not.toBeNull();
	} );

	it( 'hides the options and clears the fee while the switch to an unlinked method is saving', async () => {
		const { container, rerender } = renderBlock();
		await runLookupDebounce();
		window.wc.blocksCheckout.extensionCartUpdate.mockClear();

		cart.rateId = UNLINKED;
		cart.rateSaving = true;
		rerender( <Block checkoutExtensionData={ checkoutExtensionData } /> );

		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).toBeNull();
		expect(
			window.wc.blocksCheckout.extensionCartUpdate
		).toHaveBeenCalledTimes( 1 );
	} );

	it( 'follows the first package when a second package ships with a linked method', async () => {
		// Same as the classic checkout, which reads shipping_method[0].
		cart.rateId = UNLINKED;
		cart.extraPackageRateIds = [ LINKED ];
		const { container } = renderBlock();
		await runLookupDebounce();

		expect( axios.post ).not.toHaveBeenCalled();
		expect(
			container.querySelector( '.postnl_checkout_tab_list' )
		).toBeNull();
	} );

	describe( 'with no method linked in the settings', () => {
		// Settings::get_supported_shipping_methods() casts the empty option to array( '' ) and adds postnl.
		const emptySetting = [ '', 'postnl' ];

		beforeEach( () => {
			getSetting.mockImplementation( ( key, fallback ) =>
				'postnl-for-woocommerce-blocks_data' === key
					? { ...postnlData, supported_shipping_methods: emptySetting }
					: fallback
			);
		} );

		it( 'hides the options for Flat rate, the same as the classic checkout', async () => {
			const { container } = renderBlock();
			await runLookupDebounce();

			expect( axios.post ).not.toHaveBeenCalled();
			expect(
				container.querySelector( '.postnl_checkout_tab_list' )
			).toBeNull();
		} );

		it( 'shows the options for the PostNL shipping method', async () => {
			cart.rateId = OTHER_LINKED;
			const { container } = renderBlock();
			await runLookupDebounce();

			expect( axios.post ).toHaveBeenCalledTimes( 1 );
			expect(
				container.querySelector( '.postnl_checkout_tab_list' )
			).not.toBeNull();
		} );
	} );
} );
