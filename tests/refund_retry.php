<?php
// Retry safety and per-ticket finalisation of asynchronous partial refunds (#66).
require __DIR__.'/bootstrap.php';

const TOK = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function err($code, $http) { return new WP_Error($code, $http); }
function ok($ref, $payout, $amount = 100) {
    return ['amount_refunded' => $amount, 'refund_ref' => $ref, 'payout' => $payout === null ? null : ['status' => $payout, 'ref' => 'RFP_'.$ref, 'message' => '']];
}
function two_tickets() {
    fixture();
    $GLOBALS['order_ids'] = [1, 2];
    $GLOBALS['statuses'] = [1 => 'publish', 2 => 'publish'];
    foreach ([1, 2] as $id) {
        update_post_meta($id, 'tix_payment_token', TOK);
        update_post_meta($id, 'tix_transaction_id', 'mock-tid');
        update_post_meta($id, 'tix_ticket_discounted_price', 50);
    }
    return method();
}
function event($ref, $payout, $extra = []) {
    return array_merge(['event' => 'transaction.refunded', 'tid' => 'mock-tid', 'environment' => 'sandbox', 'timestamp' => gmdate('c'),
        'refund' => ['refund_ref' => $ref, 'amount' => 50], 'payout' => ['status' => $payout, 'ref' => 'RFP_'.$ref, 'message' => $payout === 'TS' ? '' : 'Payee not found']], $extra);
}
function confirm($m, $e) { return invoke($m, 'handle_refund_confirmation', $e); }
function hold() { return get_post_meta(1, '_shashura_refund_hold', true); }

// --- 1. Definitive rejection: hold released, reason kept, corrected retry sent once ---
foreach ([['INVALID_AMOUNT', 400], ['INVALID_INPUT', 400], ['NOT_FOUND', 404], ['ALREADY_REFUNDED', 409], ['REFUND_CONFLICT', 409], ['INSUFFICIENT_FUNDS', 402], ['WALLET_FROZEN', 403], ['INVALID_TRANSACTION', 400], ['MISSING_IDENTIFIER', 400]] as $case) {
    fixture(); $m = method();
    Shasmomo_API::$refundResponse = err($case[0], $case[1]);
    $r = $m->send_refund_request(TOK);
    check($r['status'] === CampTix_Plugin::PAYMENT_STATUS_REFUND_FAILED && 'rejected' === $r['outcome'], "{$case[0]} reports failure as a proven rejection");
    check(!hold(), "{$case[0]} releases the hold");
    $why = get_post_meta(1, '_shashura_refund_rejection', true);
    check(is_array($why) && $why['code'] === $case[0], "{$case[0]} keeps the reason for the site admin");
    Shasmomo_API::$refundResponse = ok('RFD_1', 'TS');
    $r = $m->send_refund_request(TOK);
    check($r['status'] === CampTix_Plugin::PAYMENT_STATUS_REFUNDED && Shasmomo_API::$refundCalls === 2, "{$case[0]}: a corrected retry reaches the gateway and succeeds once");
    check(!get_post_meta(1, '_shashura_refund_rejection', true), 'a successful refund clears the old rejection note');
}

// --- 2. Anything not proven: the hold stays and blocks a second reversal ---
foreach ([['INVALID_AMOUNT', 500], ['INVALID_AMOUNT', 200], ['UNAUTHORIZED', 401], ['FORBIDDEN', 403], ['RATE_LIMITED', 429], ['SERVER_ERROR', 500], ['SOMETHING_NEW', 400], ['', 400], ['mock', 0], ['INVALID_AMOUNT', 0]] as $case) {
    fixture(); $m = method();
    Shasmomo_API::$refundResponse = err($case[0], $case[1]);
    $r = $m->send_refund_request(TOK);
    check('ambiguous' === $r['outcome'] && hold()['outcome'] === 'ambiguous', "{$case[1]} {$case[0]} is ambiguous, hold kept");
    $m->send_refund_request(TOK);
    $m->payment_refund_partial(TOK, 10, false);
    check(Shasmomo_API::$refundCalls === 2 && count(array_unique(Shasmomo_API::$refundKeys)) === 1 && Shasmomo_API::$refundKeys[0] === hold()['op_id'], "{$case[1]} {$case[0]}: one same-key repeat, then blocked while unverified");
}
fixture(); $m = method(); Shasmomo_API::$refundResponse = ok('', null, 0);
check('ambiguous' === $m->send_refund_request(TOK)['outcome'], 'a success body without a reversal reference is unknown, not rejected');

// --- 3. Ledger reversal plus failed payout never triggers a second reversal ---
foreach (['FAILED', 'PENDING', 'WHATEVER'] as $st) {
    fixture(); $m = method(); Shasmomo_API::$refundResponse = ok('RFD_X', $st);
    $r = $m->send_refund_request(TOK);
    check('reversed_unconfirmed' === $r['outcome'] && hold()['refund_ref'] === 'RFD_X', "payout $st keeps the reversal reference");
    $m->send_refund_request(TOK); $m->send_refund_request(TOK, null, 'partial', 50);
    check(Shasmomo_API::$refundCalls === 1, "payout $st: second reversal blocked");
}

// --- 4. Partial refund persists tickets and the exact split before contacting the gateway ---
$m = two_tickets(); $_POST['tix_refund_attendee_ids'] = ['2'];
Shasmomo_API::$refundResponse = ok('RFD_A', 'PENDING', 50);
$r = $m->payment_refund_partial(TOK, 50, false);
$h = hold();
check($h['attendee_ids'] === [2] && $h['allocation'] === [2 => 50.0] && $h['expected_amount'] == 50 && !empty($h['op_id']) && $h['tid'] === 'mock-tid', 'hold records tickets, split, amount, transaction and operation id');
check($h['refund_ref'] === 'RFD_A', 'hold records the gateway refund reference');

// A payout confirmation changes only the selected attendee, once.
$res = confirm($m, event('RFD_A', 'TS'));
check(($res->data['state'] ?? '') === 'refunded_partial', 'verified TS applies the partial refund');
check($GLOBALS['camptix']->partials === [['ids' => [2], 'ref' => 'RFD_A', 'amount' => 50.0]], 'only ticket 2 was refunded');
check($GLOBALS['statuses'][1] === 'publish' && $GLOBALS['statuses'][2] === 'refund', 'the other ticket stays active');
check(!hold(), 'hold released after applying');

// Replay: no duplicate effect.
$res = confirm($m, event('RFD_A', 'TS'));
check(!empty($res->data['ignored']) && count($GLOBALS['camptix']->partials) === 1, 'replayed confirmation has no effect');

// --- 5. Two identical-value refunds do not cross-apply ---
$_POST['tix_refund_attendee_ids'] = ['1'];
Shasmomo_API::$refundResponse = ok('RFD_B', 'PENDING', 50);
$m->payment_refund_partial(TOK, 50, false);
check(hold()['attendee_ids'] === [1], 'second refund targets ticket 1');
$res = confirm($m, event('RFD_A', 'TS'));
check(!empty($res->data['ignored']) && hold()['refund_ref'] === 'RFD_B' && $GLOBALS['statuses'][1] === 'publish', 'the first refund replayed (same amount) does not release or apply the second');
$res = confirm($m, event('RFD_C', 'TS'));
check(!empty($res->data['ignored']) && hold() && $GLOBALS['statuses'][1] === 'publish', 'an unrelated reference is ignored');
$res = confirm($m, event('RFD_B', 'TS'));
check($GLOBALS['camptix']->partials[1]['ids'] === [1] && $GLOBALS['statuses'][1] === 'refund' && count($GLOBALS['camptix']->partials) === 2, 'the second refund applies to its own ticket only');

// --- 6. Failed or unknown payout leaves tickets recoverable ---
$m = two_tickets(); $_POST['tix_refund_attendee_ids'] = ['2'];
Shasmomo_API::$refundResponse = ok('RFD_F', 'PENDING', 50);
$m->payment_refund_partial(TOK, 50, false);
$res = confirm($m, event('RFD_F', 'FAILED'));
check(($res->data['state'] ?? '') === 'still_held' && $GLOBALS['statuses'][2] === 'publish' && !$GLOBALS['camptix']->partials, 'failed payout: ticket stays active, nothing applied');
check(hold()['attendee_ids'] === [2] && hold()['refund_ref'] === 'RFD_F', 'failed payout: hold keeps tickets and reference for recovery');
$res = confirm($m, event('RFD_F', 'TS'));
check(($res->data['state'] ?? '') === 'refunded_partial' && $GLOBALS['statuses'][2] === 'refund', 'payout retried at the gateway later applies the refund');

// --- 7. Lost acknowledgement: a webhook proves it, adopted once ---
$m = two_tickets(); $_POST['tix_refund_attendee_ids'] = ['2'];
Shasmomo_API::$refundResponse = err('SERVER_ERROR', 500);
$m->payment_refund_partial(TOK, 50, false);
check(hold()['outcome'] === 'ambiguous' && hold()['attendee_ids'] === [2], 'lost acknowledgement keeps the tickets');
$res = confirm($m, event('RFD_L', 'TS'));
check(($res->data['state'] ?? '') === 'refunded_partial' && $GLOBALS['camptix']->partials[0]['ref'] === 'RFD_L', 'a verified delivery adopts the reference and applies once');
$res = confirm($m, event('RFD_L', 'TS'));
check(count($GLOBALS['camptix']->partials) === 1, 'the adopted reference cannot apply twice');

// --- 8. Selection must belong to the order ---
$m = two_tickets(); $_POST['tix_refund_attendee_ids'] = ['99'];
Shasmomo_API::$refundResponse = ok('RFD_Z', 'TS', 50);
$r = $m->payment_refund_partial(TOK, 50, false);
check(Shasmomo_API::$refundCalls === 0 && 'rejected' === $r['outcome'] && !hold(), 'a ticket outside the order is rejected before the gateway is contacted');

// --- 9. Refund of the remainder sends no amount but keeps the CampTix accounting ---
$m = two_tickets(); $_POST['tix_refund_attendee_ids'] = ['1', '2'];
Shasmomo_API::$refundResponse = ok('RFD_R', 'PENDING', 100);
$m->payment_refund_partial(TOK, 100, true);
check(hold()['allocation'] === [1 => 50.0, 2 => 50.0], 'remainder split is recorded per ticket');

// --- 10. Admin recovery ---
$m = two_tickets(); Shasmomo_API::$refundResponse = err('SERVER_ERROR', 500);
$m->send_refund_request(TOK);
check(!$m->recover(1, 'release', '', false)['ok'], 'recovery needs the explicit confirmation');
check(!$m->recover(1, 'complete', 'bad ref!', true)['ok'], 'completion needs a valid reference');
check($m->recover(1, 'release', '', true)['ok'] && !hold(), 'an ambiguous hold with no reversal reference can be released');
$m = two_tickets(); Shasmomo_API::$refundResponse = ok('RFD_K', 'FAILED');
$m->send_refund_request(TOK);
check(!$m->recover(1, 'release', '', true)['ok'] && hold(), 'a hold with a known reversal can never be released');
check(!$m->recover(1, 'complete', 'RFD_OTHER', true)['ok'], 'completion must match the held reference');
check($m->recover(1, 'complete', '', true)['ok'] && !hold() && count($GLOBALS['camptix']->reports) === 1, 'completion applies the whole-order refund once');
check($m->recover(1, 'complete', 'RFD_K', true)['ok'] === false, 'nothing left to complete afterwards');

$m = two_tickets(); $_POST['tix_refund_attendee_ids'] = ['2']; Shasmomo_API::$refundResponse = err('SERVER_ERROR', 500);
$m->payment_refund_partial(TOK, 50, false);
$m->recover(1, 'complete', 'RFD_M', true);
check($GLOBALS['camptix']->partials === [['ids' => [2], 'ref' => 'RFD_M', 'amount' => 50.0]] && !hold(), 'manual completion applies the persisted tickets once');

$m = two_tickets(); update_post_meta(1, '_shashura_refund_hold', ['phase' => 'request_started', 'at' => time()]);
check(!$m->recover(1, 'release', '', true)['ok'], 'a request that may still be running is not released');
update_post_meta(1, '_shashura_refund_hold', ['phase' => 'request_started', 'at' => time() - 3600]);
check($m->recover(1, 'release', '', true)['ok'], 'a crashed request marker can be released after the lock window');

// --- 11. Confirmation during a request is deferred, never raced ---
$m = two_tickets(); $_POST['tix_refund_attendee_ids'] = ['2'];
Shasmomo_API::$refundResponse = ok('RFD_Q', 'PENDING', 50);
$m->payment_refund_partial(TOK, 50, false);
$lock = invoke($m, 'lock', TOK);
$res = confirm($m, event('RFD_Q', 'TS'));
check(503 === $res->status && !$GLOBALS['camptix']->partials, 'webhook racing the order lock is retried later');
$m->unlock($lock);
check(!$GLOBALS['wpdb']->locks, 'no lock leaks');

// --- 12. Unknown outcome is resolved by repeating with the same key ---
fixture(); $m = method();
Shasmomo_API::$refundQueue = [err('SERVER_ERROR', 500), ok('RFD_S', 'TS')];
$r = $m->send_refund_request(TOK);
check($r['status'] === CampTix_Plugin::PAYMENT_STATUS_REFUNDED && !hold() && Shasmomo_API::$refundCalls === 2 && Shasmomo_API::$refundKeys[0] === Shasmomo_API::$refundKeys[1], 'a lost answer is recovered by the gateway replaying the same key');
fixture(); $m = method();
Shasmomo_API::$refundQueue = [err('SERVER_ERROR', 500), err('INVALID_AMOUNT', 400)];
$r = $m->send_refund_request(TOK);
check('rejected' === $r['outcome'] && !hold(), 'a proven rejection on the repeat releases the hold');

// --- 13. Reconciling a hold from the gateway ---
function pending_partial($ref) {
    $m = two_tickets(); $_POST['tix_refund_attendee_ids'] = ['2'];
    Shasmomo_API::$refundResponse = $ref === null ? err('SERVER_ERROR', 500) : ok($ref, 'PENDING', 50);
    $m->payment_refund_partial(TOK, 50, false);
    Shasmomo_API::$refundCalls = 0; Shasmomo_API::$refundKeys = [];
    return $m;
}
$m = pending_partial('RFD_P');
Shasmomo_API::$statusResponse = ok('RFD_P', 'TS', 50);
$res = $m->reconcile_hold(1);
check($res['ok'] && !hold() && $GLOBALS['camptix']->partials === [['ids' => [2], 'ref' => 'RFD_P', 'amount' => 50.0]] && Shasmomo_API::$statusCalls === ['RFD_P'], 'a delivered payout found at the gateway finishes the refund on its ticket');
check(Shasmomo_API::$refundCalls === 0, 'checking never sends a refund');

$m = pending_partial('RFD_P');
Shasmomo_API::$statusResponse = ok('RFD_P', 'FAILED', 50);
$res = $m->reconcile_hold(1);
check($res['ok'] && hold() && hold()['last_payout_status'] === 'FAILED' && $GLOBALS['statuses'][2] === 'publish', 'a failed payout keeps the hold and the ticket');

$m = pending_partial(null);
Shasmomo_API::$statusResponse = err('NOT_FOUND', 404);
$res = $m->reconcile_hold(1, false);
check($res['ok'] && hold() && Shasmomo_API::$refundCalls === 0, 'no reversal found and no replay requested: nothing is sent');
$op = hold()['op_id'];
Shasmomo_API::$refundResponse = ok('RFD_N', 'TS', 50);
$res = $m->reconcile_hold(1, true);
check($res['ok'] && !hold() && Shasmomo_API::$refundCalls === 1 && Shasmomo_API::$refundKeys === [$op] && $GLOBALS['statuses'][2] === 'refund', 'no reversal exists: the refund is sent once with the held operation id and applied');

$m = pending_partial(null);
Shasmomo_API::$statusResponse = err('SERVER_ERROR', 500);
$res = $m->reconcile_hold(1, true);
check(!$res['ok'] && hold() && Shasmomo_API::$refundCalls === 0, 'gateway unreachable: nothing changes and nothing is replayed');

$m = pending_partial(null);
Shasmomo_API::$statusResponse = err('NOT_FOUND', 404); Shasmomo_API::$refundResponse = err('INVALID_AMOUNT', 400);
$res = $m->reconcile_hold(1, true);
check($res['ok'] && !hold() && get_post_meta(1, '_shashura_refund_rejection', true)['code'] === 'INVALID_AMOUNT', 'a replay the gateway proves rejected releases the hold with the reason');

$m = pending_partial('RFD_P');
Shasmomo_API::$statusResponse = ok('RFD_P', 'TS', 50);
$h = hold(); $h['at'] = time() - 3600; update_post_meta(1, '_shashura_refund_hold', $h);
$m->reconcile_all_holds();
check(!hold() && count($GLOBALS['camptix']->partials) === 1, 'the scheduled sweep finishes a delivered refund');
$m->reconcile_all_holds();
check(count($GLOBALS['camptix']->partials) === 1, 'running the sweep again changes nothing');
check($m->recover(1, 'check', '', false)['ok'] === false, 'the recovery check action works without a hold');
