<?php
/**
 * Sandbox run of every label route the V4 label service handles.
 *
 * @package PostNLWooCommerce\Tests\Sandbox
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Sandbox;

use Brain\Monkey\Functions;
use Postnl\Sdk\Enums\Payload\Country;
use Postnl\Sdk\Enums\Payload\PickUpLocationType;
use Postnl\Sdk\Exception\Client\ValidationException;
use Postnl\Sdk\RequestData\V4\Address;
use Postnl\Sdk\Service\PickupLocations\V4\Request\PickUpNearAddressRequest;
use PostNLWooCommerce\Rest_API\V4\Label\Eligibility;
use PostNLWooCommerce\Rest_API\V4\Label\Request_Builder;
use PostNLWooCommerce\Rest_API\V4\Label\Service;
use PostNLWooCommerce\Tests\Support\Recording_Http_Client;
use PostNLWooCommerce\Tests\Support\Sandbox_Test_Case;
use PostNLWooCommerce\Tests\Support\Spy_Label_Client_Factory;

/**
 * Runs each route through the mapper, Eligibility, the service resolution and
 * Request_Builder, then labelconfirm on the sandbox. A route V4 refuses is
 * checked against its Eligibility reason and the error shown on the order.
 *
 * @coversNothing
 */
class LabelRoutesSandboxTest extends Sandbox_Test_Case {

	/**
	 * Pickup location codes looked up once per destination country.
	 *
	 * @var array<string, string>
	 */
	private static array $location_codes = array();

	/**
	 * Surface translated strings verbatim.
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( '__' )->returnArg( 1 );
	}

	/**
	 * @testdox Sandbox route: $_dataName
	 * @dataProvider route_provider
	 *
	 * @param array $route Route definition.
	 */
	public function test_route( array $route ): void {
		$route += array(
			'pickup'  => false,
			'options' => array(),
			'window'  => 'standard',
			'morning' => '10:00',
		);

		$destination = $this->zone( $route['country'] );
		$mapped      = Eligibility::resolve_mapped( $route['origin'], $destination, $route['pickup'], array_fill_keys( $route['options'], 'yes' ), $route['code'] );
		$pickup_id   = $route['pickup'] ? $this->location_code( $route['country'] ) : '';
		$signals     = array(
			'num_labels'      => 1,
			'is_delivery_day' => 'standard' !== $route['window'],
			'is_pickup'       => $route['pickup'],
			'pickup_id'       => $pickup_id,
			'delivery_window' => $route['window'],
			'has_contact'     => true,
			'origin'          => $route['origin'],
			'destination'     => $destination,
			'country'         => $route['country'],
			'options'         => array_keys( \PostNLWooCommerce\Utils::get_selected_label_features( array_fill_keys( $route['options'], 'yes' ) ) ),
			'mapped'          => $mapped,
		);
		$reason      = Eligibility::check( $signals );

		if ( isset( $route['refused'] ) ) {
			$this->assertSame( $route['refused'], $reason, 'Wrong Eligibility reason.' );

			$message = $this->refusal_message( $reason, $signals );
			fwrite( STDOUT, "\n    order error: {$message}\n" );
			$this->assertStringContainsString( $route['message'], $message );
			return;
		}

		$this->assertSame( '', $reason, 'V4 refused a route it should label.' );

		$services = Eligibility::resolve_services( $mapped['services'] ?? array(), 25.0 );

		if ( 'standard' !== $route['window'] ) {
			$services['deliveryWindow'] = $route['window'];

			if ( 'morning' === $route['window'] ) {
				$services['guaranteedBefore'] = $route['morning'];
			}
		}

		$fields   = $this->fields( $route, $mapped, $services, $pickup_id, $destination );
		$request  = Request_Builder::build( $fields );
		$recorder = new Recording_Http_Client();
		$factory  = new Spy_Label_Client_Factory( $this->credentials(), $recorder );

		$this->throttle();

		try {
			$response = $factory->build( $this->api_key, true )->shipmentDelivery()->labelConfirm( $request );
		} catch ( ValidationException $exception ) {
			$this->fail( 'labelconfirm refused: ' . json_encode( $exception->toArray() ) . ' request: ' . (string) $recorder->last_request->getBody() );
		}

		$items = $response->items()->all();
		$this->assertNotEmpty( $items, 'labelconfirm returned no items.' );
		$this->assertNotEmpty( $items[0]->barcode, 'labelconfirm returned no barcode.' );

		fwrite( STDOUT, "\n    label: product {$mapped['legacy_product_code']}, barcode {$items[0]->barcode}\n" );
	}

	/**
	 * Every route the V4 label service handles, with its expected outcome.
	 *
	 * @return array
	 */
	public static function route_provider(): array {
		return array(
			'NL>NL standard'                      => array( array( 'origin' => 'NL', 'country' => 'NL', 'code' => '3085' ) ),
			// PostNL has no December evening slots, so the evening routes hand over in January.
			'NL>NL evening'                       => array( array( 'origin' => 'NL', 'country' => 'NL', 'code' => '3085', 'window' => 'evening', 'handover' => '2027-01-12' ) ),
			'NL>NL morning'                       => array( array( 'origin' => 'NL', 'country' => 'NL', 'code' => '3085', 'window' => 'morning' ) ),
			'NL>NL shipment and return, outbound' => array( array( 'origin' => 'NL', 'country' => 'NL', 'code' => '3085', 'options' => array( 'create_shipment_return_label' ) ) ),
			'NL>NL pickup point'                  => array( array( 'origin' => 'NL', 'country' => 'NL', 'code' => '3533', 'pickup' => true ) ),
			'NL>BE standard'                      => array( array( 'origin' => 'NL', 'country' => 'BE', 'code' => '4946' ) ),
			'NL>BE pickup point'                  => array( array( 'origin' => 'NL', 'country' => 'BE', 'code' => '4936', 'pickup' => true ) ),
			'BE>BE standard'                      => array( array( 'origin' => 'BE', 'country' => 'BE', 'code' => '4961' ) ),
			'BE>BE pickup point'                  => array( array( 'origin' => 'BE', 'country' => 'BE', 'code' => '4880', 'pickup' => true ) ),
			'BE>BE evening'                       => array( array( 'origin' => 'BE', 'country' => 'BE', 'code' => '4961', 'window' => 'evening', 'refused' => Eligibility::REASON_BE_DELIVERY_WINDOW, 'message' => 'within Belgium' ) ),
			'BE>BE morning'                       => array( array( 'origin' => 'BE', 'country' => 'BE', 'code' => '4961', 'window' => 'morning', 'refused' => Eligibility::REASON_BE_DELIVERY_WINDOW, 'message' => 'within Belgium' ) ),
			'BE>NL standard'                      => array( array( 'origin' => 'BE', 'country' => 'NL', 'code' => '4890' ) ),
			'BE>NL evening'                       => array( array( 'origin' => 'BE', 'country' => 'NL', 'code' => '4890', 'window' => 'evening', 'handover' => '2027-01-12' ) ),
			'BE>NL morning before 10:00'          => array( array( 'origin' => 'BE', 'country' => 'NL', 'code' => '4890', 'window' => 'morning', 'morning' => '10:00' ) ),
			'BE>NL morning before 12:00'          => array( array( 'origin' => 'BE', 'country' => 'NL', 'code' => '4890', 'window' => 'morning', 'morning' => '12:00' ) ),
			'BE>NL ID check (row 72)'             => array( array( 'origin' => 'BE', 'country' => 'NL', 'code' => '4895', 'options' => array( 'id_check', 'only_home_address', 'signature_on_delivery' ) ) ),
			'BE>NL pickup point'                  => array( array( 'origin' => 'BE', 'country' => 'NL', 'code' => '4898', 'pickup' => true ) ),
			'NL>EU (DE)'                          => array( array( 'origin' => 'NL', 'country' => 'DE', 'code' => '4907', 'options' => array( 'track_and_trace' ) ) ),
			'BE>EU (DE)'                          => array( array( 'origin' => 'BE', 'country' => 'DE', 'code' => '4907', 'options' => array( 'track_and_trace' ) ) ),
			'NL>ROW (US)'                         => array( array( 'origin' => 'NL', 'country' => 'US', 'code' => '4909', 'options' => array( 'track_and_trace' ) ) ),
			'BE>ROW (US)'                         => array( array( 'origin' => 'BE', 'country' => 'US', 'code' => '4909', 'options' => array( 'track_and_trace' ) ) ),
			'NL>EU pickup point'                  => array( array( 'origin' => 'NL', 'country' => 'DE', 'code' => '4907', 'pickup' => true, 'refused' => Eligibility::REASON_PICKUP_ABROAD, 'message' => 'pickup point' ) ),
			'NL>ROW pickup point'                 => array( array( 'origin' => 'NL', 'country' => 'US', 'code' => '4909', 'pickup' => true, 'refused' => Eligibility::REASON_PICKUP_ABROAD, 'message' => 'pickup point' ) ),
		);
	}

	/**
	 * Shipping zone for a destination country.
	 *
	 * @param string $country Country code.
	 * @return string
	 */
	private function zone( string $country ): string {
		if ( in_array( $country, array( 'NL', 'BE' ), true ) ) {
			return $country;
		}

		return 'DE' === $country ? 'EU' : 'ROW';
	}

	/**
	 * Builder input for a route, in the shape Service::extract_fields() produces.
	 *
	 * @param array  $route       Route definition.
	 * @param array  $mapped      Mapper result.
	 * @param array  $services    Resolved services.
	 * @param string $pickup_id   Pickup location code, or ''.
	 * @param string $destination Shipping zone.
	 * @return array
	 */
	private function fields( array $route, array $mapped, array $services, string $pickup_id, string $destination ): array {
		$international = array();

		if ( ! empty( $mapped['internationalShipmentData'] ) ) {
			$international = array( 'bundle' => (string) $mapped['internationalShipmentData']['bundle'] );

			if ( 'ROW' === $destination ) {
				$international['customs'] = array(
					'currency'            => 'EUR',
					'transaction_code'    => '11',
					'associated_document' => array(
						'type'   => 'invoice',
						'number' => '1001',
					),
					'content'             => array(
						array(
							'description'       => 'T-shirt',
							'quantity'          => 1,
							'weight'            => 500,
							'value'             => 25.0,
							'country_of_origin' => 'NL',
							'hs_code'           => '6109100010',
						),
					),
				);
			}
		}

		return array(
			'sender'        => $this->sender( $route['origin'] ),
			'receiver'      => $this->receiver( $route['country'] ),
			'receiver_type' => '4907' === (string) ( $mapped['legacy_product_code'] ?? '' ) ? 'consumer' : '',
			'shipment_type' => $mapped['shipmentType'] ?? 'parcel',
			'weight_gr'     => 1000,
			'reference'     => 'SANDBOX-' . $route['origin'] . '-' . $route['country'],
			'barcode'       => '',
			'num_labels'    => 1,
			'services'      => $services,
			'handover_date' => isset( $route['handover'] ) ? new \DateTimeImmutable( $route['handover'], new \DateTimeZone( 'Europe/Amsterdam' ) ) : $this->next_business_day(),
			'pickup_id'     => $pickup_id,
			'international' => $international,
			'label'         => array(
				'output_type' => 'pdf',
				'resolution'  => 200,
			),
		);
	}

	/**
	 * Next Monday to Thursday after today, so delivery lands on a weekday with morning and evening slots.
	 *
	 * @return \DateTimeImmutable
	 */
	private function next_business_day(): \DateTimeImmutable {
		$day = new \DateTimeImmutable( 'tomorrow', new \DateTimeZone( 'Europe/Amsterdam' ) );

		while ( (int) $day->format( 'N' ) > 4 ) {
			$day = $day->modify( '+1 day' );
		}

		return $day;
	}

	/**
	 * Sender address for a store country.
	 *
	 * @param string $origin NL or BE.
	 * @return array
	 */
	private function sender( string $origin ): array {
		if ( 'BE' === $origin ) {
			return array(
				'company'      => 'PostNL sandbox test BE',
				'street'       => 'Rue de la Loi',
				'house_number' => '16',
				'postcode'     => '1000',
				'city'         => 'Brussel',
				'country'      => 'BE',
			);
		}

		return array(
			'company'      => 'PostNL sandbox test',
			'street'       => 'Siriusdreef',
			'house_number' => '42',
			'postcode'     => '2132WT',
			'city'         => 'Hoofddorp',
			'country'      => 'NL',
		);
	}

	/**
	 * Receiver address for a destination country.
	 *
	 * @param string $country Country code.
	 * @return array
	 */
	private function receiver( string $country ): array {
		$addresses = array(
			'NL' => array( 'Prinses Beatrixlaan', '23', '2595AA', 'Den Haag' ),
			'BE' => array( 'Meir', '50', '2000', 'Antwerpen' ),
			'DE' => array( 'Unter den Linden', '77', '10117', 'Berlin' ),
			'US' => array( 'Broadway', '1', '10004', 'New York' ),
		);

		list( $street, $number, $postcode, $city ) = $addresses[ $country ];

		return array(
			'first_name'   => 'Jan',
			'last_name'    => 'Jansen',
			'street'       => $street,
			'house_number' => $number,
			'postcode'     => $postcode,
			'city'         => $city,
			'country'      => $country,
			'email'        => 'test@example.com',
			'phone'        => '0612345678',
		);
	}

	/**
	 * A pickup location code near the receiver address, looked up on the sandbox.
	 *
	 * @param string $country Destination country.
	 * @return string
	 */
	private function location_code( string $country ): string {
		if ( ! in_array( $country, array( 'NL', 'BE' ), true ) ) {
			return '176227';
		}

		if ( isset( self::$location_codes[ $country ] ) ) {
			return self::$location_codes[ $country ];
		}

		$receiver = $this->receiver( $country );
		$address  = 'NL' === $country
			? new Address( countryIso: Country::fromValue( $country ), postalCode: $receiver['postcode'] )
			: new Address( countryIso: Country::fromValue( $country ), postalCode: $receiver['postcode'], street: $receiver['street'], city: $receiver['city'] );

		$this->throttle();

		$response = ( new Spy_Label_Client_Factory( $this->credentials(), new Recording_Http_Client() ) )
			->build( $this->api_key, true )
			->pickupLocations()
			->nearAddress(
				new PickUpNearAddressRequest(
					numberOfLocations: 1,
					receiverAddress: $address,
					locationTypes: array( PickUpLocationType::Retail ),
					pickupDate: $this->next_business_day()->modify( '+1 day' )->format( 'Y-m-d' ),
					customerCode: $this->customer_code,
					customerNumber: $this->customer_number
				)
			);

		$locations = $response->locations()->all();
		$this->assertNotEmpty( $locations, "No sandbox pickup location found in {$country}." );

		self::$location_codes[ $country ] = (string) $locations[0]->pickupLocationId;

		return self::$location_codes[ $country ];
	}

	/**
	 * The error Service shows on the order for a refusal.
	 *
	 * @param string $reason  Eligibility reason.
	 * @param array  $signals Signals the reason was decided on.
	 * @return string
	 */
	private function refusal_message( string $reason, array $signals ): string {
		$service = ( new \ReflectionClass( Service::class ) )->newInstanceWithoutConstructor();
		$method  = new \ReflectionMethod( Service::class, 'refusal_message' );
		$method->setAccessible( true );

		return (string) $method->invoke( $service, $reason, $signals );
	}

	/**
	 * Settings stub exposing the sandbox customer credentials.
	 *
	 * @return object
	 */
	private function credentials(): object {
		return new class( $this->customer_number, $this->customer_code ) {

			/**
			 * Store the credentials.
			 *
			 * @param string $customer_number Sandbox customer number.
			 * @param string $customer_code   Sandbox customer code.
			 */
			public function __construct(
				private string $customer_number,
				private string $customer_code
			) {}

			/**
			 * Sandbox customer number.
			 *
			 * @return string
			 */
			public function get_customer_num() {
				return $this->customer_number;
			}

			/**
			 * Sandbox customer code.
			 *
			 * @return string
			 */
			public function get_customer_code() {
				return $this->customer_code;
			}
		};
	}
}
