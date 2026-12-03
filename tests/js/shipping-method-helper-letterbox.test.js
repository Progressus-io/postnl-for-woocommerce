/**
 * Shipping Method Helper: letterbox rates
 *
 * Letterbox rates reuse a base rate id with a ':letterbox' suffix, so they must
 * follow the base method's link.
 */

import { isSupportedShippingMethod } from '../../client/utils/shipping-method-helper';

describe( 'Shipping Method Helper - letterbox rates', () => {
	const supported = [ 'flat_rate', 'postnl' ];

	it( 'treats a letterbox rate on a linked method as linked', () => {
		expect(
			isSupportedShippingMethod( 'flat_rate:1:letterbox', supported )
		).toBe( true );
		expect(
			isSupportedShippingMethod( 'postnl:4:letterbox', supported )
		).toBe( true );
		expect(
			isSupportedShippingMethod( 'flat_rate:1:letterbox_48', supported )
		).toBe( true );
	} );

	it( 'treats a letterbox rate on an unlinked method as unlinked', () => {
		expect(
			isSupportedShippingMethod( 'free_shipping:2:letterbox', supported )
		).toBe( false );
	} );
} );
