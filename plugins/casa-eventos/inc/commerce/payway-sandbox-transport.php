<?php
/** Read-only Payway sandbox transport. Deliberately not registered with checkout. */
namespace CasaEventos\Commerce;
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Payway_Sandbox_Transport implements Payway_Query_Transport {
	private $base;
	private const PAGE_SIZE = 50;
	private const MAX_PAGES = 20;
	private $merchant_id;
	private $site_id;
	private $private_key;
	private $http_get;
	private $last_error = null;

	/** $http_get is injectable for offline tests; production defaults to WordPress HTTP. */
	public function __construct( $merchant_id, $site_id, $private_key, $http_get = null, $api_host = null ) {
		$healthcheck_only = null === $merchant_id && null === $site_id;
		if ( ( ! $healthcheck_only && ( ! is_string( $merchant_id ) || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $merchant_id )
			|| ! is_string( $site_id ) || ! preg_match( '/^[0-9]{8}$/D', $site_id ) ) )
			|| ! is_string( $private_key ) || ! preg_match( '/^[A-Za-z0-9_-]{16,256}$/D', $private_key )
			|| ( null !== $http_get && ! is_callable( $http_get ) ) ) {
			throw new \InvalidArgumentException( 'Invalid Payway sandbox configuration.' );
		}
		$this->merchant_id = $merchant_id;
		$this->site_id = $site_id;
		$this->private_key = $private_key;
		$this->http_get = $http_get ?: 'wp_remote_get';
		$this->base = payway_sandbox_api_base( $api_host );
	}

	/** Environment-only credential source; never store the key in WordPress options. */
	public static function from_environment( $merchant_id, $site_id, $http_get = null ) {
		$key = getenv( 'LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY' );
		return new self( $merchant_id, $site_id, $key, $http_get, getenv( 'LCDA_PAYWAY_SANDBOX_API_HOST' ) );
	}

	/** Healthcheck has no payment identity; this instance cannot query payments. */
	public static function healthcheck_from_environment( $http_get = null ) {
		$key = getenv( 'LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY' );
		return new self( null, null, $key, $http_get, getenv( 'LCDA_PAYWAY_SANDBOX_API_HOST' ) );
	}

	/** Fixed classification codes; no exception text, URLs or response bodies. */
	public function last_error_code() { return $this->last_error; }

	public function healthcheck() {
		$this->last_error = null;
		$result = $this->get_json( 'healthcheck' );
		if ( null === $result ) { return false; }
		if ( ! is_array( $result ) || array_values( $result ) === $result
			|| ! is_string( $result['name'] ?? null ) || '' === $result['name']
			|| ! is_string( $result['version'] ?? null ) || '' === $result['version']
			|| ! is_string( $result['build_time'] ?? $result['buildTime'] ?? null )
			|| '' === ( $result['build_time'] ?? $result['buildTime'] ) ) {
			$this->fail( 'invalid_response' );
			return false;
		}
		return true;
	}

	/** Direct ID lookup requires the frozen attempt for identity and amount binding. */
	public function lookup_by_transaction_id( $id, array $attempt ) {
		$this->last_error = null;
		if ( null === $this->merchant_id || null === $this->site_id ) { return $this->fail( 'invalid_configuration' ); }
		$payment = $this->fetch_payment_by_id( $id );
		if ( null === $payment ) { return null; }
		if ( ! is_string( $attempt['merchant_reference'] ?? null )
			|| ! hash_equals( $attempt['merchant_reference'], $payment['site_transaction_id'] )
			|| ! is_int( $attempt['amount_minor'] ?? null ) || $attempt['amount_minor'] !== $payment['amount']
			|| 'ARS' !== ( $attempt['currency'] ?? null ) ) { return $this->fail( 'identity_mismatch' ); }
		return $payment;
	}

	private function fetch_payment_by_id( $id ) {
		$this->last_error = null;
		if ( ! ( is_int( $id ) || is_string( $id ) ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ) ) {
			return $this->fail( 'invalid_id' );
		}
		$payment = $this->get_json( 'payments/' . rawurlencode( (string) $id ) );
		if ( null === $payment ) { return null; }
		if ( is_array( $payment ) && is_string( $payment['site_id'] ?? null )
			&& ! hash_equals( $this->site_id, $payment['site_id'] ) ) { return $this->fail( 'identity_mismatch' ); }
		if ( ! $this->valid_payment( $payment ) || (string) $payment['id'] !== (string) $id ) {
			return $this->fail( 'invalid_response' );
		}
		return $payment;
	}

	/** Require exactly one matching record across the complete paginated list. */
	public function lookup( $site_transaction_id ) {
		$this->last_error = null;
		if ( null === $this->merchant_id || null === $this->site_id ) { return $this->fail( 'invalid_configuration' ); }
		if ( ! is_string( $site_transaction_id ) || ! preg_match( '/^LCDA-[A-F0-9]{32}$/D', $site_transaction_id ) ) {
			return $this->fail( 'invalid_reference' );
		}
		$matches = array();
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$offset = $page * self::PAGE_SIZE;
			$query = http_build_query( array( 'siteOperationId' => $site_transaction_id,
				'merchantId' => $this->site_id, 'offset' => $offset, 'pageSize' => self::PAGE_SIZE ), '', '&', PHP_QUERY_RFC3986 );
			$list = $this->get_json( 'payments?' . $query );
			if ( null === $list ) { return null; }
			if ( ! is_array( $list ) || ! isset( $list['results'], $list['limit'], $list['offset'], $list['has_more'] )
				|| ! is_array( $list['results'] ) || array_values( $list['results'] ) !== $list['results']
				|| ! is_int( $list['limit'] ) || $list['limit'] !== self::PAGE_SIZE
				|| ! is_int( $list['offset'] ) || $list['offset'] !== $offset
				|| ! is_bool( $list['has_more'] ) || count( $list['results'] ) > self::PAGE_SIZE
				|| ( $list['has_more'] && count( $list['results'] ) === 0 ) ) { return $this->fail( 'invalid_pagination' ); }
			foreach ( $list['results'] as $item ) {
				if ( ! is_array( $item ) || ! is_int( $item['id'] ?? null ) || $item['id'] <= 0
					|| ! is_string( $item['site_transaction_id'] ?? null ) ) { return $this->fail( 'invalid_response' ); }
				if ( ! hash_equals( $site_transaction_id, $item['site_transaction_id'] ) ) { continue; }
				if ( isset( $matches[ $item['id'] ] ) ) { return $this->fail( 'ambiguous' ); }
				$matches[ $item['id'] ] = true;
				if ( count( $matches ) > 1 ) { return $this->fail( 'ambiguous' ); }
			}
			if ( ! $list['has_more'] ) { break; }
			if ( $page === self::MAX_PAGES - 1 ) { return $this->fail( 'pagination_limit' ); }
		}
		if ( ! $matches ) { return $this->fail( 'not_found' ); }
		$id = (int) array_key_first( $matches );
		$payment = $this->fetch_payment_by_id( $id );
		if ( null === $payment ) { return null; }
		if ( ! hash_equals( $site_transaction_id, $payment['site_transaction_id'] ) ) { return $this->fail( 'identity_mismatch' ); }
		return array( 'authenticated' => true, 'http_status' => 200,
			'merchant_id' => $this->merchant_id, 'payment' => $payment );
	}

	private function valid_payment( $payment ) {
		return is_array( $payment ) && array_values( $payment ) !== $payment
			&& is_int( $payment['id'] ?? null ) && $payment['id'] > 0
			&& is_string( $payment['site_transaction_id'] ?? null )
			&& is_string( $payment['site_id'] ?? null ) && hash_equals( $this->site_id, $payment['site_id'] )
			&& is_int( $payment['amount'] ?? null ) && $payment['amount'] > 0
			&& is_string( $payment['currency'] ?? null ) && 'ARS' === strtoupper( $payment['currency'] )
			&& is_string( $payment['status'] ?? null ) && is_array( $payment['status_details'] ?? null )
			&& is_string( $payment['payment_type'] ?? null ) && is_array( $payment['sub_payments'] ?? null );
	}

	private function get_json( $path ) {
		// The immutable base is allowlisted at construction; paths are built locally.
		if ( ! preg_match( '#^(?:healthcheck|payments(?:/[1-9][0-9]{0,18}|\?.*))$#D', $path ) ) {
			return $this->fail( 'invalid_url' );
		}
		$url = $this->base . $path;
		$args = array( 'timeout' => 8, 'redirection' => 0, 'sslverify' => true,
			'reject_unsafe_urls' => true, 'blocking' => true,
			'limit_response_size' => 65536,
			'headers' => array( 'apikey' => $this->private_key, 'Accept' => 'application/json',
				'Content-Type' => 'application/json', 'Cache-Control' => 'no-cache',
				'X-Source' => base64_encode( json_encode( array( 'service' => 'LCDA', 'grouper' => '', 'developer' => '' ) ) ) ) );
		try { $response = call_user_func( $this->http_get, $url, $args ); }
		catch ( \Throwable $exception ) { return $this->fail( 'connection' ); }
		if ( is_wp_error( $response ) ) {
			return $this->fail( preg_match( '/timed? ?out|timeout/i', $response->get_error_message() ) ? 'timeout' : 'connection' );
		}
		if ( ! is_array( $response ) ) { return $this->fail( 'invalid_response' ); }
		$status = wp_remote_retrieve_response_code( $response );
		if ( ! is_int( $status ) ) { return $this->fail( 'invalid_response' ); }
		if ( $status >= 300 && $status < 400 ) { return $this->fail( 'redirect' ); }
		if ( 401 === $status ) { return $this->fail( 'unauthorized' ); }
		if ( 403 === $status ) { return $this->fail( 'forbidden' ); }
		if ( 404 === $status ) { return $this->fail( 'http_404' ); }
		if ( 429 === $status ) { return $this->fail( 'rate_limited' ); }
		if ( 200 !== $status ) { return $this->fail( $status >= 500 ? 'server_error' : 'http_error' ); }
		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || '' === $body || strlen( $body ) > 65536 ) { return $this->fail( 'invalid_response' ); }
		$decoded = json_decode( $body, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) { return $this->fail( 'invalid_json' ); }
		$this->last_error = null;
		return $decoded;
	}

	private function fail( $code ) { $this->last_error = $code; return null; }
}
