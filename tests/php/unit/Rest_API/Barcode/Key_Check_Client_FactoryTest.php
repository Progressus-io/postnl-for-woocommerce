<?php
/**
 * Unit tests for Rest_API\Barcode\Key_Check_Client_Factory.
 *
 * @package PostNLWooCommerce\Tests\Rest_API\Barcode
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Rest_API\Barcode;

use GuzzleHttp\Client as GuzzleClient;
use Postnl\Sdk\Client\ClientBuilder;
use Postnl\Sdk\Transport\Retry\NoRetryPolicy;
use PostNLWooCommerce\Rest_API\Barcode\Key_Check_Client_Factory;
use PostNLWooCommerce\Tests\UnitTestCase;
use ReflectionProperty;

/**
 * @covers \PostNLWooCommerce\Rest_API\Barcode\Key_Check_Client_Factory
 */
class Key_Check_Client_FactoryTest extends UnitTestCase {

	/**
	 * Build the key check client and return the configured builder.
	 *
	 * @return ClientBuilder
	 */
	private function builder(): ClientBuilder {
		$settings = new class() {
			/**
			 * Customer number.
			 *
			 * @return string
			 */
			public function get_customer_num() {
				return '11223344';
			}

			/**
			 * Customer code.
			 *
			 * @return string
			 */
			public function get_customer_code() {
				return 'DEVC';
			}
		};

		$sut = new Spy_Key_Check_Client_Factory( $settings );
		$sut->build( 'NEWKEY-123', true );

		return $sut->captured_builder;
	}

	/**
	 * Read a private ClientBuilder property.
	 *
	 * @param ClientBuilder $builder  Builder to inspect.
	 * @param string        $property Property name.
	 * @return mixed
	 */
	private function builder_prop( ClientBuilder $builder, string $property ): mixed {
		return ( new ReflectionProperty( ClientBuilder::class, $property ) )->getValue( $builder );
	}

	/**
	 * @testdox The key check makes a single attempt
	 */
	public function test_key_check_does_not_retry(): void {
		$this->assertInstanceOf( NoRetryPolicy::class, $this->builder_prop( $this->builder(), 'retryPolicy' ) );
	}

	/**
	 * @testdox The key check sends through a Guzzle client with the short timeouts
	 */
	public function test_key_check_uses_short_timeouts(): void {
		$http = $this->builder_prop( $this->builder(), 'httpClient' );

		$this->assertInstanceOf( GuzzleClient::class, $http );

		$this->assertSame( Key_Check_Client_Factory::TIMEOUT, (float) $http->getConfig( 'timeout' ) );
		$this->assertSame( Key_Check_Client_Factory::CONNECT_TIMEOUT, (float) $http->getConfig( 'connect_timeout' ) );
	}
}

/**
 * Captures the builder the key check factory configures.
 */
class Spy_Key_Check_Client_Factory extends Key_Check_Client_Factory {

	/**
	 * The last configured builder.
	 *
	 * @var ClientBuilder|null
	 */
	public ?ClientBuilder $captured_builder = null;

	/**
	 * Capture the builder after the key check configuration.
	 *
	 * @param string $v4_key          V4 API key.
	 * @param bool   $is_sandbox      Sandbox flag.
	 * @param string $customer_number Customer number.
	 * @param string $customer_code   Customer code.
	 * @return ClientBuilder
	 */
	protected function make_builder( string $v4_key, bool $is_sandbox, string $customer_number, string $customer_code ): ClientBuilder {
		$this->captured_builder = parent::make_builder( $v4_key, $is_sandbox, $customer_number, $customer_code );

		return $this->captured_builder;
	}
}
