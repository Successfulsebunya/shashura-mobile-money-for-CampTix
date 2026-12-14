<?php
// CampTix payment lookup: reconcile_payment() and the legacy timeout hook (#64).
require __DIR__.'/bootstrap.php';

const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
function lookup_fixture() {
    $ctx = fixture();
    update_post_meta(1, 'tix_payment_token', TOKEN);
    $GLOBALS['statuses'] = [1 => 'draft'];
    return method();
}
function settled_count() { return count(array_filter($GLOBALS['camptix']->reports, function ($r) { return $r[1] === CampTix_Plugin::PAYMENT_STATUS_COMPLETED; })); }
function attempt_status() { $a = get_post_meta(1, '_shashura_attempts', true); return end($a)['status']; }

// 1. Paid before the timeout: settled exactly once and the order stays.
$m = lookup_fixture();
$r = $m->reconcile_payment(TOKEN);
check($r['status'] === 'settled' && settled_count() === 1, 'a payment found before the timeout settles the order');
$GLOBALS['statuses'][1] = 'publish'; // what CampTix does; the sweep then no longer selects it
$m->pre_attendee_timeout(1);
check(settled_count() === 1 && Shasmomo_API::$enquiries === 1, 'the legacy timeout hook does not process the order again');

// 2. Legacy hook after an unsettled lookup does not ask Shashura a second time.
$m = lookup_fixture(); Shasmomo_API::$response = ['state' => 'pending', 'raw_state' => 'PENDING', 'amount' => 100, 'external_ref' => '', 'tid' => 'mock-tid', 'network_ref' => ''];
$m->reconcile_payment(TOKEN); $m->pre_attendee_timeout(1);
check(Shasmomo_API::$enquiries === 1, 'lookup then legacy hook: one enquiry, no duplicate processing');
$m->reset_sweep(); $m->pre_attendee_timeout(1);
check(Shasmomo_API::$enquiries === 2, 'the legacy hook still works on its own for CampTix without payment lookup');

// 3. Pending keeps the reservation while the prompt can still be approved.
$m = lookup_fixture(); Shasmomo_API::$response = ['state' => 'pending', 'raw_state' => 'PENDING', 'amount' => 100, 'external_ref' => '', 'tid' => 'mock-tid', 'network_ref' => ''];
$r = $m->reconcile_payment(TOKEN);
check($r['status'] === 'open' && $r['expires_at'] > time() && !settled_count(), 'a pending prompt keeps the seats until its session ends');

// 4. Transport errors are never failed payments.
foreach ([['shashura_transport', 0], ['shashura_http', 500], ['shashura_http', 503], ['shashura_http', 429]] as $e) {
    $m = lookup_fixture(); Shasmomo_API::$response = new WP_Error($e[0], $e[1]);
    $r = $m->reconcile_payment(TOKEN);
    check($r['status'] === 'unreachable' && 'sent' === attempt_status() && !settled_count(), "enquiry error {$e[1]} reports unreachable, attempt not failed");
}
$m = lookup_fixture(); Shasmomo_API::$response = new WP_Error('shashura_http', 401);
check($m->reconcile_payment(TOKEN)['status'] === 'unknown' && 'sent' === attempt_status(), 'an authentication error is unknown, not a failure');
$m = lookup_fixture(); Shasmomo_API::$response = new WP_Error('shashura_http', 404);
check($m->reconcile_payment(TOKEN)['status'] === 'unknown', 'a reference Shashura does not know yet is unknown');
$m = lookup_fixture(); $a = get_post_meta(1, '_shashura_attempts', true); $a[0]['created'] = time() - 3600; update_post_meta(1, '_shashura_attempts', $a);
Shasmomo_API::$response = new WP_Error('shashura_http', 404);
$r = $m->reconcile_payment(TOKEN);
check($r['status'] === 'unknown' && 'lost' === attempt_status(), 'a long-unknown reference is kept (lost), never expired');

// 5. Definitively failed: the reservation may be released.
$m = lookup_fixture(); Shasmomo_API::$response = ['state' => 'failed', 'raw_state' => 'TF', 'amount' => 100, 'external_ref' => '', 'tid' => 'mock-tid', 'network_ref' => '', 'failure_code' => 'INSUFFICIENT_FUNDS', 'failure_text' => ''];
$r = $m->reconcile_payment(TOKEN);
check($r['status'] === 'expired' && !settled_count(), 'a definitively failed payment lets the sweep release the order');
$m = lookup_fixture(); $a = get_post_meta(1, '_shashura_attempts', true); $a[] = array_merge($a[0], ['ref' => 'CTXSECOND', 'status' => 'sent']); update_post_meta(1, '_shashura_attempts', $a);
Shasmomo_API::$response = ['state' => 'pending', 'raw_state' => 'PENDING', 'amount' => 100, 'external_ref' => '', 'tid' => 'mock-tid', 'network_ref' => ''];
check($m->reconcile_payment(TOKEN)['status'] === 'open', 'one failed attempt does not release an order with another prompt pending');

// 6. Amount mismatch and paid-but-unfulfilled enter reconciliation.
$m = lookup_fixture(); Shasmomo_API::$response = ['state' => 'paid', 'raw_state' => 'TS', 'amount' => 90, 'external_ref' => '', 'tid' => 'mock-tid', 'network_ref' => ''];
$r = $m->reconcile_payment(TOKEN);
check($r['status'] === 'unknown' && !settled_count() && count($GLOBALS['mail']) === 1, 'an amount mismatch is held for reconciliation with one alert');
$m->reconcile_payment(TOKEN);
check(count($GLOBALS['mail']) === 1, 'the alert is not repeated by the next sweep');
$m = lookup_fixture(); $GLOBALS['statuses'][1] = 'cancel';
$r = $m->reconcile_payment(TOKEN);
check($r['status'] === 'unknown' && !settled_count() && count($GLOBALS['mail']) === 1, 'paid after the seat was lost: no tickets, reconciliation alert');

// 7. A draft past its release time is still settled by the sweep lookup.
$m = lookup_fixture(); update_post_meta(1, 'tix_timestamp', time() - 3 * DAY_IN_SECONDS);
$r = $m->reconcile_payment(TOKEN);
check($r['status'] === 'settled' && settled_count() === 1, 'the sweep settles a paid draft that is past its release time');
$m = lookup_fixture(); update_post_meta(1, 'tix_timestamp', time() - 3 * DAY_IN_SECONDS);
$out = invoke($m, 'settle', invoke($m, 'load', TOKEN), false, true);
check($out === 'reconciliation', 'the webhook path stays strict about a draft past its release time');

// 8. Multi-attendee orders settle once, for the whole order.
$m = lookup_fixture(); $GLOBALS['order_ids'] = [1, 2]; $GLOBALS['statuses'] = [1 => 'draft', 2 => 'draft']; update_post_meta(2, 'tix_payment_token', TOKEN);
$r = $m->reconcile_payment(TOKEN);
check($r['status'] === 'settled' && settled_count() === 1, 'a two-ticket order settles once');

// 9. A webhook (or another sweep) holding the order lock: wait, never double-settle.
$m = lookup_fixture(); $lock = invoke($m, 'lock', TOKEN);
$r = $m->reconcile_payment(TOKEN);
check($r['status'] === 'unknown' && !settled_count() && Shasmomo_API::$enquiries === 0, 'lookup racing a settlement waits for the next sweep');
$m->unlock($lock);
check(!$GLOBALS['wpdb']->locks, 'no lock leaks');

// 10. No prompt was ever sent.
$m = lookup_fixture(); update_post_meta(1, '_shashura_attempts', array());
check($m->reconcile_payment(TOKEN)['status'] === 'expired', 'an order with no payment started can be released');

// 11. Declared and recorded.
check(!empty($m->supported_features['payment-lookup']), 'payment-lookup feature is declared');
