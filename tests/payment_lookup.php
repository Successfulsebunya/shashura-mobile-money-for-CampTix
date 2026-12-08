<?php
/**
 * CampTix payment-lookup regression: WordCamp.org timeout sweep contract.
 *
 * Pure doubles, no credentials, money, or remote requests.
 */
require __DIR__ . '/bootstrap.php';

$token = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

// Paid via gateway before timeout: report to CampTix exactly once.
fixture();
$m = method();
$result = $m->reconcile_payment( $token );
check( CampTix_Payment_Method::LOOKUP_SETTLED === $result['status'], 'settled payment returns LOOKUP_SETTLED' );
check( 1 === count( $GLOBALS['camptix']->reports ), 'payment result recorded by CampTix' );
check( 1 === Shasmomo_API::$enquiries, 'lookup enquires about the payment' );
$m->pre_attendee_timeout( 1 );
check( 1 === Shasmomo_API::$enquiries, 'legacy timeout hook does not repeat lookup' );
check( ! $GLOBALS['wpdb']->locks, 'lookup releases order lock' );

// Outstanding PIN prompt must not be treated as an expired payment.
fixture();
$m = method();
Shasmomo_API::$response = array(
	'state' => 'pending', 'raw_state' => 'PENDING', 'amount' => 100,
	'tid' => 'mock-tid', 'network_ref' => '', 'external_ref' => '',
);
$result = $m->reconcile_payment( $token );
check( CampTix_Payment_Method::LOOKUP_OPEN === $result['status'], 'outstanding prompt stays open' );
check( $result['expires_at'] > time(), 'open result includes future expiry' );
check( ! $GLOBALS['camptix']->reports, 'open prompt does not complete an order' );

// Transport failures do not mean the customer did not pay.
fixture();
$m = method();
Shasmomo_API::$response = new WP_Error();
$result = $m->reconcile_payment( $token );
check( CampTix_Payment_Method::LOOKUP_UNREACHABLE === $result['status'], 'gateway outage returns LOOKUP_UNREACHABLE' );
check( ! $GLOBALS['camptix']->reports, 'outage never reports payment success' );

// Fully declined attempts can release the draft seat.
fixture();
$m = method();
Shasmomo_API::$response = array(
	'state' => 'failed', 'raw_state' => 'TF', 'amount' => 100,
	'tid' => 'mock-tid', 'network_ref' => '', 'external_ref' => '',
	'failure_code' => 'INSUFFICIENT_FUNDS', 'failure_text' => 'Declined',
);
$result = $m->reconcile_payment( $token );
check( CampTix_Payment_Method::LOOKUP_EXPIRED === $result['status'], 'confirmed decline returns LOOKUP_EXPIRED' );
check( ! $GLOBALS['camptix']->reports, 'decline is not counted as paid' );

// A collected amount mismatch must not be released as an unpaid order.
fixture( 90 );
$m = method();
$result = $m->reconcile_payment( $token );
check( CampTix_Payment_Method::LOOKUP_UNKNOWN === $result['status'], 'amount mismatch stays in reconciliation' );
check( 1 === count( $GLOBALS['mail'] ), 'amount mismatch warns the organiser' );

// No payment attempt was made.
fixture();
$GLOBALS['meta'][1]['_shashura_attempts'] = array();
$m = method();
$result = $m->reconcile_payment( $token );
check( CampTix_Payment_Method::LOOKUP_EXPIRED === $result['status'], 'never-sent payment request may time out' );

// A locally expired prompt is NOT definitive gateway failure.
fixture();
$GLOBALS['meta'][1]['_shashura_attempts'][0]['created'] = time() - Shasmomo_Payment_Method::SESSION_HOLD - 120;
$m = method();
Shasmomo_API::$response = array(
	'state' => 'pending', 'raw_state' => 'PENDING', 'amount' => 100,
	'tid' => 'mock-tid', 'network_ref' => '', 'external_ref' => '',
);
$result = $m->reconcile_payment( $token );
check( CampTix_Payment_Method::LOOKUP_UNKNOWN === $result['status'], 'old pending prompt needs CampTix retry, not forced expiry' );

// A concurrent webhook/checkout holds the order lock.
fixture();
$m = method();
$lock = invoke( $m, 'lock', $token );
$result = $m->reconcile_payment( $token );
check( CampTix_Payment_Method::LOOKUP_UNKNOWN === $result['status'], 'concurrent settlement returns LOOKUP_UNKNOWN' );
$m->unlock( $lock );
