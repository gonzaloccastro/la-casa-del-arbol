<?php
/** Isolated Payway sandbox payment creation. No checkout or settlement registration. */
namespace CasaEventos\Commerce;
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Payway_Sandbox_Create {
	private $url;
	private $merchant_id;
	private $site_id;
	private $private_key;
	private $http_post;
	private $last_error = null;

	public function __construct( $merchant_id, $site_id, $private_key, $http_post = null, $api_host = null ) {
		if ( ! is_string( $merchant_id ) || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $merchant_id )
			|| ! is_string( $site_id ) || ! preg_match( '/^[0-9]{8}$/D', $site_id )
			|| ! is_string( $private_key ) || ! preg_match( '/^[A-Za-z0-9_-]{16,256}$/D', $private_key )
			|| ( null !== $http_post && ! is_callable( $http_post ) ) ) {
			throw new \InvalidArgumentException( 'Invalid Payway sandbox configuration.' );
		}
		$this->merchant_id = $merchant_id;
		$this->site_id = $site_id;
		$this->private_key = $private_key;
		$this->http_post = $http_post ?: 'wp_remote_request';
		$this->url = payway_sandbox_api_base( $api_host ) . 'payments';
	}

	public static function from_environment( $merchant_id, $site_id, $http_post = null ) {
		return new self( $merchant_id, $site_id, getenv( 'LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY' ), $http_post,
			getenv( 'LCDA_PAYWAY_SANDBOX_API_HOST' ) );
	}

	/** Fixed diagnostic codes only. An acknowledgement is never financial evidence. */
	public function last_error_code() { return $this->last_error; }

	public function create( array $attempt, array $payment_method, $dispatch_secret = null ) {
		$this->last_error = null;
		if ( ! $this->valid_claim( $attempt ) ) { return $this->fail( 'invalid_attempt' ); }
		if ( ! is_string( $payment_method['token'] ?? null )
			|| ! preg_match( '/^[a-fA-F0-9]{8}-(?:[a-fA-F0-9]{4}-){3}[a-fA-F0-9]{12}$/D', $payment_method['token'] )
			|| ! is_int( $payment_method['payment_method_id'] ?? null ) || $payment_method['payment_method_id'] <= 0
			|| ! is_string( $payment_method['bin'] ?? null ) || ! preg_match( '/^[0-9]{6}$/D', $payment_method['bin'] ) ) {
			return $this->fail( 'invalid_payment_method' );
		}
		$body = wp_json_encode( array(
			'site_transaction_id' => $attempt['merchant_reference'],
			'token' => $payment_method['token'],
			'payment_method_id' => $payment_method['payment_method_id'],
			'bin' => $payment_method['bin'],
			'amount' => $attempt['amount_minor'],
			'currency' => $attempt['currency'],
			'installments' => 1,
			'payment_type' => 'single',
			'sub_payments' => array(),
		) );
		if ( ! is_string( $body ) ) { return $this->fail( 'invalid_request' ); }
		// Consume the claim in the database immediately before the sole HTTP call.
		// Unknown status, even with a matching row, is never dispatch authority.
		if ( ! consume_payment_dispatch( $attempt, $dispatch_secret ) ) { return $this->fail( 'dispatch_not_authorized' ); }
		$args = array( 'method' => 'POST', 'timeout' => 8, 'redirection' => 0, 'sslverify' => true,
			'reject_unsafe_urls' => true, 'blocking' => true, 'limit_response_size' => 65536,
			'headers' => array( 'apikey' => $this->private_key, 'Accept' => 'application/json',
				'Content-Type' => 'application/json', 'Cache-Control' => 'no-cache',
				'X-Source' => base64_encode( wp_json_encode( array( 'service' => 'LCDA', 'grouper' => '', 'developer' => '' ) ) ) ),
			'body' => $body );
		// Exactly one call per invocation. A lost response must be resolved by querying the reference.
		try { $response = call_user_func( $this->http_post, $this->url, $args ); }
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
		if ( 429 === $status ) { return $this->fail( 'rate_limited' ); }
		if ( $status >= 500 ) { return $this->fail( 'server_error' ); }
		if ( 201 !== $status ) { return $this->fail( 'http_error' ); }
		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || '' === $body || strlen( $body ) > 65536 ) { return $this->fail( 'invalid_response' ); }
		$payment = json_decode( $body, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payment ) ) { return $this->fail( 'invalid_json' ); }
		if ( ! is_int( $payment['id'] ?? null ) || $payment['id'] <= 0
			|| ! is_string( $payment['site_transaction_id'] ?? null )
			|| ! hash_equals( $attempt['merchant_reference'], $payment['site_transaction_id'] )
			|| ! is_string( $payment['site_id'] ?? null ) || ! hash_equals( $this->site_id, $payment['site_id'] )
			|| ! is_int( $payment['amount'] ?? null ) || $attempt['amount_minor'] !== $payment['amount']
			|| ! is_string( $payment['currency'] ?? null ) || 'ARS' !== strtoupper( $payment['currency'] ) ) {
			return $this->fail( 'identity_mismatch' );
		}
		if ( 'single' !== ( $payment['payment_type'] ?? null )
			|| ! is_array( $payment['sub_payments'] ?? null ) || $payment['sub_payments']
			|| ! is_string( $payment['status'] ?? null )
			|| ! is_array( $payment['status_details'] ?? null ) ) { return $this->fail( 'invalid_response' ); }
		if ( 'approved' === $payment['status'] && ( ! array_key_exists( 'error', $payment['status_details'] )
			|| null !== $payment['status_details']['error'] ) ) { return $this->fail( 'invalid_response' ); }
		if ( ! in_array( $payment['status'], array( 'approved', 'rejected' ), true ) ) { return $this->fail( 'unresolved_status' ); }
		return array( 'classification' => 'rejected' === $payment['status'] ? 'reported_rejection' : 'acknowledged',
			'transaction_id' => (string) $payment['id'] );
	}

	/** Re-read the durable claim; caller-supplied status alone does not authorize a POST. */
	private function valid_claim( array $attempt ) {
		if ( ! is_int( $attempt['id'] ?? null ) || $attempt['id'] <= 0
			|| ! is_int( $attempt['event_id'] ?? null ) || $attempt['event_id'] <= 0
			|| ! is_int( $attempt['reservation_id'] ?? null ) || $attempt['reservation_id'] <= 0
			|| ! is_int( $attempt['order_id'] ?? null ) || $attempt['order_id'] <= 0
			|| ! is_string( $attempt['attempt_key'] ?? null )
			|| ! preg_match( '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $attempt['attempt_key'] )
			|| ! is_string( $attempt['merchant_reference'] ?? null )
			|| ! preg_match( '/^LCDA-[A-F0-9]{32}$/D', $attempt['merchant_reference'] )
			|| ! is_int( $attempt['amount_minor'] ?? null ) || $attempt['amount_minor'] <= 0
			|| 'ARS' !== ( $attempt['currency'] ?? null ) || 'unknown' !== ( $attempt['status'] ?? null )
			|| ! empty( $attempt['replayed'] ) ) { return false; }
		$row = payment_attempt_row( $attempt['attempt_key'] );
		if ( is_wp_error( $row ) || ! $row || 'unknown' !== $row->status || 1 !== (int) $row->active_slot ) { return false; }
		foreach ( array( 'id', 'event_id', 'reservation_id', 'order_id', 'amount_minor' ) as $field ) {
			if ( $attempt[ $field ] !== (int) $row->$field ) { return false; }
		}
		return hash_equals( (string) $row->merchant_reference, $attempt['merchant_reference'] )
			&& 'ARS' === $row->currency;
	}

	private function fail( $code ) { $this->last_error = $code; return null; }
}
