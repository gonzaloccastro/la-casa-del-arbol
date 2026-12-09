<?php
/** Payway response adapter and sandbox endpoint policy. */
namespace CasaEventos\Commerce;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Transport must authenticate with a private key bound to this merchant/site,
 * filter PaymentList by siteOperationId, require one match, then read PaymentInfo
 * by its id. Return only that detail response; never expose raw payloads to logs.
 * Browser returns and creation acknowledgements are never trusted evidence.
 */
interface Payway_Query_Transport {
	public function lookup( $site_transaction_id );
}

/**
 * Public portal and SDK sandbox hosts only. Keep the existing SDK host default.
 * An explicit invalid value fails closed; never follow redirects or fail over.
 */
function payway_sandbox_api_base( $host = null ) {
	if ( null === $host || false === $host ) { $host = 'developers.decidir.com'; }
	if ( ! is_string( $host ) || ! in_array( $host, array(
		'developers.decidir.com', 'developers-ventasonline.payway.com.ar',
	), true ) ) {
		throw new \InvalidArgumentException( 'Invalid Payway sandbox configuration.' );
	}
	return 'https://' . $host . '/api/v2/';
}

const PAYWAY_LOOKUP_ERROR_CODES = array( 'timeout', 'connection', 'not_found', 'ambiguous',
	'pagination_limit', 'invalid_pagination', 'invalid_response', 'identity_mismatch',
	'http_404', 'server_error', 'rate_limited', 'unauthorized', 'forbidden', 'redirect',
	'invalid_json', 'http_error', 'invalid_url', 'invalid_reference', 'invalid_configuration', 'invalid_id' );

/** No endpoints, credentials, payment submission, or refund dispatch live in this adapter. */
final class Payway_Gateway implements Trusted_Payment_Gateway {
	private $merchant_id;
	private $site_id;
	private $transport;

	public function __construct( array $config, Payway_Query_Transport $transport ) {
		if ( ! is_string( $config['merchant_id'] ?? null ) || '' === $config['merchant_id']
			|| ! is_string( $config['site_id'] ?? null ) || '' === $config['site_id'] ) {
			throw new \InvalidArgumentException( 'Payway merchant and site identity are required.' );
		}
		$this->merchant_id = $config['merchant_id'];
		$this->site_id = $config['site_id'];
		$this->transport = $transport;
	}

	public function identity() { return array( 'merchant_id' => $this->merchant_id, 'site_id' => $this->site_id ); }
	/** Fixed transport codes only; never expose the raw response or exception message. */
	public function last_lookup_error_code() {
		try { $code = method_exists( $this->transport, 'last_error_code' ) ? $this->transport->last_error_code() : null; }
		catch ( \Throwable $exception ) { return null; }
		return in_array( $code, PAYWAY_LOOKUP_ERROR_CODES, true ) ? $code : null;
	}
	public function initiate( array $attempt, array $payment_method ) { throw new \LogicException( 'Payway submission is unavailable.' ); }
	public function query( array $attempt ) { throw new \LogicException( 'Use trusted Payway verification.' ); }
	public function refund( array $request ) { throw new \LogicException( 'Payway refund dispatch is unavailable.' ); }

	public function query_verified( array $attempt ) {
		$reference = $attempt['merchant_reference'] ?? null;
		if ( ! is_string( $reference ) || ! preg_match( '/^LCDA-[A-F0-9]{32}$/D', $reference )
			|| 'ARS' !== ( $attempt['currency'] ?? null ) || ! is_int( $attempt['amount_minor'] ?? null )
			|| $attempt['amount_minor'] <= 0
			|| ! is_string( $attempt['attempt_key'] ?? null )
			|| ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $attempt['attempt_key'] )
			|| ! is_int( $attempt['event_id'] ?? null ) || $attempt['event_id'] <= 0
			|| ! is_int( $attempt['reservation_id'] ?? null ) || $attempt['reservation_id'] <= 0
			|| ! is_int( $attempt['order_id'] ?? null ) || $attempt['order_id'] <= 0 ) { return null; }
		try { $response = $this->transport->lookup( $reference ); }
		catch ( \Throwable $exception ) { return null; }
		// merchant_id is a transport assertion bound to its private key, not a Payway response field.
		if ( ! is_array( $response ) || true !== ( $response['authenticated'] ?? null )
			|| 200 !== ( $response['http_status'] ?? null )
			|| ! is_string( $response['merchant_id'] ?? null )
			|| ! hash_equals( $this->merchant_id, $response['merchant_id'] ) ) { return null; }
		return $this->normalize_payment( $response['payment'] ?? null, $attempt );
	}

	/** Only exact documented final statuses can settle; every other status stays unresolved. */
	private function normalize_payment( $payment, array $attempt ) {
		if ( ! is_array( $payment ) || ! is_string( $payment['site_transaction_id'] ?? null )
		|| ! hash_equals( (string) ( $attempt['merchant_reference'] ?? '' ), $payment['site_transaction_id'] )
		|| ! is_string( $payment['site_id'] ?? null ) || ! hash_equals( $this->site_id, $payment['site_id'] )
		|| ! is_int( $payment['amount'] ?? null ) || $payment['amount'] !== ( $attempt['amount_minor'] ?? null )
		|| ! is_string( $payment['currency'] ?? null ) || 'ARS' !== strtoupper( $payment['currency'] )
		|| ! is_string( $payment['status'] ?? null )
		|| ! is_array( $payment['status_details'] ?? null )
		|| 'single' !== ( $payment['payment_type'] ?? null )
		|| ! is_array( $payment['sub_payments'] ?? null ) || $payment['sub_payments'] ) { return null; }
		$id = $payment['id'] ?? null;
		$transaction_id = ( is_int( $id ) && $id > 0 ) ? (string) $id : null;
		$status = array( 'approved' => 'approved', 'rejected' => 'declined' )[ $payment['status'] ] ?? 'unknown';
		if ( null === $transaction_id ) { $status = 'unknown'; }
		if ( 'approved' === $status && ( ! array_key_exists( 'error', $payment['status_details'] )
		|| null !== $payment['status_details']['error'] ) ) { $status = 'unknown'; }
		$evidence = array( 'verified' => true, 'merchant_id' => $this->merchant_id, 'site_id' => $this->site_id,
		'event_id' => (int) ( $attempt['event_id'] ?? 0 ), 'reservation_id' => (int) ( $attempt['reservation_id'] ?? 0 ),
		'order_id' => (int) ( $attempt['order_id'] ?? 0 ), 'attempt_key' => (string) ( $attempt['attempt_key'] ?? '' ),
		'merchant_reference' => $payment['site_transaction_id'], 'amount_minor' => $payment['amount'],
		'currency' => 'ARS', 'status' => $status );
		if ( null !== $transaction_id ) { $evidence['transaction_id'] = $transaction_id; }
		return $evidence;
	}
}
