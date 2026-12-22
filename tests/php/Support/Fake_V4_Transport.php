<?php
/**
 * Test helper that answers the SDK's HTTP calls with a fake PSR-18 client.
 *
 * @package PostNLWooCommerce\Tests\Support
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Support;

use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;

/**
 * Route every V4 request a test triggers to a fake PSR-18 client.
 *
 * The checkout and order screens build their own Service_Factory and SDK client,
 * so a test cannot pass a client in. The SDK falls back to PSR-18 discovery when
 * it is given none, which is where Recording_Http_Client_Strategy answers.
 */
trait Fake_V4_Transport {

	/**
	 * Discovery strategies in place before the fake was installed, or null when none is installed.
	 *
	 * @var array|null
	 */
	private $orig_http_strategies = null;

	/**
	 * Answer the SDK's requests with the given client.
	 *
	 * @param ClientInterface $client Fake PSR-18 client.
	 */
	protected function fake_v4_transport( ClientInterface $client ): void {
		Recording_Http_Client_Strategy::$client = $client;

		if ( null === $this->orig_http_strategies ) {
			$this->orig_http_strategies = (array) Psr18ClientDiscovery::getStrategies();
			Psr18ClientDiscovery::prependStrategy( Recording_Http_Client_Strategy::class );
		}
	}

	/**
	 * Remove the fake and restore the discovery strategies.
	 */
	protected function restore_v4_transport(): void {
		if ( null !== $this->orig_http_strategies ) {
			Psr18ClientDiscovery::setStrategies( $this->orig_http_strategies );
			$this->orig_http_strategies = null;
		}

		Recording_Http_Client_Strategy::$client = null;
	}

	/**
	 * A fake client answering both checkout lookups with no options.
	 *
	 * @return Recording_Http_Client
	 */
	protected function empty_checkout_lookups(): Recording_Http_Client {
		return new Recording_Http_Client( '{"locations":[]}', array( '/timeframe/' => '{"deliveryDates":[]}' ) );
	}
}
