<?php
/**
 * Test helper that runs a local HTTPS proxy refusing every connection.
 *
 * @package PostNLWooCommerce\Tests\Support
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Support;

/**
 * Point HTTPS_PROXY at a local process that records each CONNECT and answers 503.
 *
 * The API key check builds its own Guzzle client, so a PSR-18 double never sees
 * its request. The proxy does, and nothing reaches PostNL. It sees the target host
 * and the number of attempts, not the encrypted request.
 */
trait Refusing_Proxy {

	/**
	 * Proxy process, or null when none runs.
	 *
	 * @var resource|null
	 */
	private $proxy_process = null;

	/**
	 * File the proxy writes each CONNECT line to.
	 *
	 * @var string
	 */
	private $proxy_log = '';

	/**
	 * HTTPS_PROXY before the proxy started, or false when unset.
	 *
	 * @var string|false
	 */
	private $orig_proxy = false;

	/**
	 * Start the proxy and send HTTPS requests through it.
	 */
	protected function start_refusing_proxy(): void {
		$this->proxy_log = (string) tempnam( sys_get_temp_dir(), 'postnl-proxy' );

		$script = <<<'PHP'
$server = stream_socket_server( 'tcp://127.0.0.1:0' );
echo stream_socket_get_name( $server, false ), "\n";
while ( $connection = stream_socket_accept( $server, 120 ) ) {
	file_put_contents( $argv[1], fgets( $connection ), FILE_APPEND );
	while ( '' !== trim( (string) fgets( $connection ) ) ) {
		continue;
	}
	fwrite( $connection, "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\nConnection: close\r\n\r\n" );
	fclose( $connection );
}
PHP;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- The proxy has to answer while the test waits for it.
		$this->proxy_process = proc_open( array( PHP_BINARY, '-r', $script, $this->proxy_log ), array( 1 => array( 'pipe', 'w' ) ), $pipes );

		$address = trim( (string) fgets( $pipes[1] ) );
		$this->assertStringStartsWith( '127.0.0.1:', $address, 'The local proxy did not start.' );

		$this->orig_proxy = getenv( 'HTTPS_PROXY' );
		putenv( 'HTTPS_PROXY=http://' . $address ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
	}

	/**
	 * Stop the proxy and restore HTTPS_PROXY.
	 */
	protected function stop_refusing_proxy(): void {
		if ( null === $this->proxy_process ) {
			return;
		}

		putenv( false === $this->orig_proxy ? 'HTTPS_PROXY' : 'HTTPS_PROXY=' . $this->orig_proxy ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		proc_terminate( $this->proxy_process );
		proc_close( $this->proxy_process );
		$this->proxy_process = null;

		unlink( $this->proxy_log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Temporary test file.
	}

	/**
	 * Hosts the proxy was asked to connect to, one per attempt.
	 *
	 * @return string[]
	 */
	protected function proxied_hosts(): array {
		preg_match_all( '/^CONNECT (\S+):443 /m', (string) file_get_contents( $this->proxy_log ), $matches ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test file.

		return $matches[1];
	}
}
