/**
 * PostNL Container Block: shipping methods PostNL is not linked to.
 *
 * Renders the container against stubbed cart and checkout stores and checks
 * that a switch to an unlinked method hides the options and clears the PostNL
 * fee once, and that switching back loads the options again.
 */

import { render, act } from '@testing-library/react';
import axios from 'axios';
import { useSelect } from '@wordpress/data';
import { getSetting } from '@woocommerce/settings';
import { Block } from '../../client/checkout/postnl-container/block';
import { clearBackendDeliveryFee } from '../../client/utils/extension-data-helper';

jest.mock( 'axios' );

jest.mock( '../../client/checkout/postnl-delivery-day/block', () => ( {
	Block: () =>
		require( 'react' ).createElement( 'div', {
			'data-testid': 'delivery-day',
		} ),
} ) );

jest.mock( '../../client/checkout/postnl-dropoff-points/block', () => ( {
	Block: () =>
		require( 'react' ).createElement( 'div', {
			'data-testid': 'dropoff-points',
		} ),
} ) );

jest.mock( '../../client/utils/session-manager', () => ( {
	clearSessionData: jest.fn(),
} ) );

jest.mock( '../../client/utils/extension-data-helper', () => ( {
	...jest.requireActual( '../../client/utils/extension-data-helper' ),
	batchSetExtensionData: jest.fn(),
	clearAllExtensionData: jest.fn(),
	clearBackendDeliveryFee: jest.fn(),
	clearDropoffPointExtensionData: jest.fn(),
} ) );

/**
 * Checkout state the stubbed stores answer with.
 */
const state = {
	method: 'flat_rate',
	rateBeingSelected: false,
};

/**
 * Store API shipping rates with the method in `state` selected.
 *
 * @return {Array} Cart shippingRates.
 */
function shippingRates() {
	return [
		{
			shipping_rates: [
				{
					rate_id: 'flat_rate:1',
					method_id: 'flat_rate',
					selected: 'flat_rate' === state.method,
					price: '595',
					currency_minor_unit: 2,
				},
				{
					rate_id: 'free_shipping:2',
					method_id: 'free_shipping',
					selected: 'free_shipping' === state.method,
					price: '0',
					currency_minor_unit: 2,
				},
			],
		},
	];
}

// getCustomerData() returns a new address object on every render, as a cart refresh does.
const stores = {
	'wc/store/cart': {
		getCartData: () => ( { shippingRates: shippingRates() } ),
		getCartTotals: () => ( { shipping_total: 0 } ),
		isShippingRateBeingSelected: () => state.rateBeingSelected,
		getCustomerData: () => ( {
			shippingAddress: {
				country: 'NL',
				postcode: '6591BA',
				address_1: 'Hoofdstraat',
				'postnl/house_number': '1',
			},
		} ),
	},
	'wc/store/checkout': {
		isComplete: () => false,
		prefersCollection: () => false,
	},
};

const props = { checkoutExtensionData: { setExtensionData: jest.fn() } };

const lookupResponse = {
	data: {
		success: true,
		data: {
			show_container: true,
			is_delivery_days_enabled: true,
			delivery_options: testUtils.createMockDeliveryOptions( 2 ),
			dropoff_options: testUtils.createMockDropoffOptions( 2 ),
		},
	},
};

/**
 * Let the container's debounced address lookup run and settle.
 */
async function flushLookup() {
	await act( async () => {
		jest.advanceTimersByTime( 1600 );
	} );
	await act( async () => {
		await Promise.resolve();
	} );
}

describe( 'PostNL Container Block: unlinked shipping method', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		state.method = 'flat_rate';
		state.rateBeingSelected = false;

		useSelect.mockImplementation( ( callback ) =>
			callback( ( key ) => stores[ key ] )
		);
		getSetting.mockImplementation( ( key, fallback = {} ) =>
			'postnl-for-woocommerce-blocks_data' === key
				? {
						letterbox: false,
						is_pickup_points_enabled: true,
						is_nl_address_enabled: true,
						supported_countries: [ 'NL', 'BE' ],
						supported_shipping_methods: [ 'flat_rate', 'postnl' ],
						ajax_url: '/wp-admin/admin-ajax.php',
						nonce: 'test-nonce',
				  }
				: fallback
		);
		axios.post.mockResolvedValue( lookupResponse );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'clears the PostNL fee once on a switch to an unlinked method, however often the cart refreshes', async () => {
		const { queryByTestId, rerender } = render( <Block { ...props } /> );
		await flushLookup();
		expect( queryByTestId( 'delivery-day' ) ).not.toBeNull();

		clearBackendDeliveryFee.mockClear();
		state.method = 'free_shipping';
		rerender( <Block { ...props } /> );
		await flushLookup();

		for ( let i = 0; i < 3; i++ ) {
			rerender( <Block { ...props } /> );
			await flushLookup();
		}

		expect( clearBackendDeliveryFee ).toHaveBeenCalledTimes( 1 );
		expect( axios.post ).toHaveBeenCalledTimes( 1 );
		expect( queryByTestId( 'delivery-day' ) ).toBeNull();
	} );

	it( 'keeps the options hidden when a lookup answers after the switch to an unlinked method', async () => {
		let resolveLookup;
		axios.post.mockReturnValueOnce(
			new Promise( ( resolve ) => {
				resolveLookup = resolve;
			} )
		);

		const { queryByTestId, rerender } = render( <Block { ...props } /> );
		await act( async () => {
			jest.advanceTimersByTime( 1600 );
		} );

		state.method = 'free_shipping';
		rerender( <Block { ...props } /> );

		await act( async () => {
			resolveLookup( lookupResponse );
			await Promise.resolve();
		} );
		rerender( <Block { ...props } /> );
		await flushLookup();

		expect( queryByTestId( 'delivery-day' ) ).toBeNull();
	} );

	it( 'loads the options again on a switch back to a linked method', async () => {
		const { queryByTestId, rerender } = render( <Block { ...props } /> );
		await flushLookup();

		state.method = 'free_shipping';
		rerender( <Block { ...props } /> );
		await flushLookup();
		expect( queryByTestId( 'delivery-day' ) ).toBeNull();

		state.method = 'flat_rate';
		rerender( <Block { ...props } /> );
		await flushLookup();

		expect( axios.post ).toHaveBeenCalledTimes( 2 );
		expect( queryByTestId( 'delivery-day' ) ).not.toBeNull();
	} );

	it( 'waits for the rate save on a switch back, then looks up once with the new method', async () => {
		const lookups = [];
		axios.post.mockImplementation( () => {
			lookups.push( {
				method: state.method,
				rateBeingSelected: state.rateBeingSelected,
			} );
			return Promise.resolve( lookupResponse );
		} );

		const { queryByTestId, rerender } = render( <Block { ...props } /> );
		await flushLookup();

		state.method = 'free_shipping';
		rerender( <Block { ...props } /> );
		await flushLookup();

		state.method = 'flat_rate';
		state.rateBeingSelected = true;
		rerender( <Block { ...props } /> );
		await flushLookup();
		await flushLookup();

		expect( lookups ).toHaveLength( 1 );

		state.rateBeingSelected = false;
		rerender( <Block { ...props } /> );
		await flushLookup();
		await flushLookup();

		expect( lookups ).toEqual( [
			{ method: 'flat_rate', rateBeingSelected: false },
			{ method: 'flat_rate', rateBeingSelected: false },
		] );
		expect( queryByTestId( 'delivery-day' ) ).not.toBeNull();
	} );
} );
