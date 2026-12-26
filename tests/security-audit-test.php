<?php
/**
 * Standalone regression tests for the security-audit fixes.
 * Run with: php tests/security-audit-test.php
 */

$tmp = rtrim(sys_get_temp_dir(), '/') . '/clientexec-chip-tests-' . bin2hex(random_bytes(8));
function cleanup_tmp($dir) {
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}
// Registered before the mkdir calls so a partially created tree is still removed
// when the temporary directory cannot be created.
register_shutdown_function('cleanup_tmp', $tmp);
if (!mkdir("$tmp/modules/admin/models", 0700, true) || !mkdir("$tmp/modules/billing/models", 0700, true)) {
    fwrite(STDERR, "could not create temporary test directory\n");
    exit(1);
}

file_put_contents("$tmp/modules/admin/models/PluginCallback.php", "<?php class PluginCallback { protected \$db; protected \$user; protected \$settings; }\n");
file_put_contents("$tmp/modules/admin/models/GatewayPlugin.php", "<?php class GatewayPlugin { protected \$user; }\n");
file_put_contents("$tmp/modules/billing/models/Invoice.php", "<?php class Invoice { public function __construct(\$i) {} public function isPaid() { return false; } }\n");
file_put_contents("$tmp/modules/billing/models/class.gateway.plugin.php", "<?php class Plugin { public static \$last = null; public \$accepted = null; public \$rejected = null; public \$pending = null; public function __construct(\$i, \$g, \$u) { self::\$last = \$this; } public function GetPluginVariable(\$k) { return 'x'; } public function setTransactionID(\$id) {} public function setAmount(\$a) {} public function setAction(\$a) {} public function PaymentAccepted(\$a, \$m, \$id = null) { \$this->accepted = array(\$a, \$m, \$id); } public function PaymentRejected(\$m) { \$this->rejected = \$m; } public function PaymentPending(\$m, \$id = '') { \$this->pending = array(\$m, \$id); } }\n");

$tmpPlugin = "$tmp/PluginChip-test.php";
$src = file_get_contents(dirname(__DIR__) . '/PluginChip.php');
file_put_contents($tmpPlugin, str_replace("require_once __DIR__ . '/class.chip.api.php';", '', $src));

$tmpCb = "$tmp/PluginChipCallback-test.php";
$cbSrc = file_get_contents(dirname(__DIR__) . '/PluginChipCallback.php');
file_put_contents($tmpCb, str_replace("require_once __DIR__ . '/class.chip.api.php';", '', $cbSrc));

$GLOBALS['refund_calls'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = array('id' => 'rf1', 'status' => 'success', 'payment' => array('amount' => 500, 'fee_amount' => 0));

class CE_Lib {
    public static $logs = array();
    public static function log($l, $m) { self::$logs[] = $m; }
    public static function getSoftwareURL() { return 'https://ce.test'; }
}
class Stub_User { public function lang($s) { return $s; } }
class ChipApi {
    public static function get_instance($k, $b) { return new self(); }
    public function get_payment($id) { return $GLOBALS['stub_purchase']; }
    public function refund_payment($id, $params) { $GLOBALS['refund_calls'][] = $params; return $GLOBALS['stub_refund_result']; }
}

set_include_path($tmp . PATH_SEPARATOR . get_include_path());
require $tmpPlugin;
require $tmpCb;

$GLOBALS['known_gaps_open'] = 0;

function check($c, $l) {
    echo ($c ? 'ok - ' : 'FAIL - ') . $l . "\n";
    if (!$c) {
        exit(1);
    }
}

// Records behaviour that is a documented residual risk rather than a desired
// outcome (THREAT-MODEL S5 I2/I3, A4/W5). While the pinned gap is still open it
// prints a ::warning:: marker so the CI log states the risk; any other behaviour
// fails the run, so closing or regressing a gap needs both this assertion and
// THREAT-MODEL.md to be updated in the same change. Nothing is a silent pass.
function known_gap($c, $l) {
    if ($c) {
        $GLOBALS['known_gaps_open']++;
        echo "known-gap - {$l}\n";
        echo "::warning::known gap still open: {$l} (see THREAT-MODEL.md S5 I2/I3)\n";
        return;
    }
    echo "FAIL - known gap changed: {$l} - update this assertion and THREAT-MODEL.md S5 I2/I3\n";
    echo "::error::known gap assertion changed: {$l} - update tests/security-audit-test.php and THREAT-MODEL.md S5 I2/I3\n";
    exit(1);
}

$r = new ReflectionClass(PluginChipCallback::class);
$cb = $r->newInstanceWithoutConstructor();
$db = new class() {
    public $lock_row = array('GET_LOCK' => '1');
    public $released = false;
    public function query($sql, $param = null) {
        if (strpos($sql, 'RELEASE_LOCK') !== false) { $this->released = true; return true; }
        return new class($this->lock_row) { private $row; public function __construct($r) { $this->row = $r; } public function fetch() { return $this->row; } };
    }
};
$ref = new ReflectionProperty(PluginChipCallback::class, 'db');
$ref->setAccessible(true);
$ref->setValue($cb, $db);
$lock = $r->getMethod('lock'); $lock->setAccessible(true);
$unlock = $r->getMethod('unlock'); $unlock->setAccessible(true);
check(true === $lock->invoke($cb, 7), 'lock acquired when GET_LOCK returns 1');
$db->lock_row = array('GET_LOCK' => '0');
check(false === $lock->invoke($cb, 7), 'lock rejected when GET_LOCK returns 0');
$unlock->invoke($cb, 7);
check($db->released, 'unlock issues RELEASE_LOCK');

$r2 = new ReflectionClass(PluginChip::class);
$p = $r2->newInstanceWithoutConstructor();
$u = new ReflectionProperty(PluginChip::class, 'user');
$u->setAccessible(true);
$u->setValue($p, new Stub_User());

function credit_with(PluginChip $p, array $overrides = array()) {
    $GLOBALS['refund_calls'] = array();
    $GLOBALS['stub_purchase'] = array_merge(array('status' => 'paid', 'refundable_amount' => 1500), $overrides['purchase'] ?? array());
    $GLOBALS['stub_refund_result'] = array_merge(array('id' => 'rf1', 'status' => 'success', 'payment' => array('amount' => 500, 'fee_amount' => 0)), $overrides['result'] ?? array());
    return $p->credit(array(
        'invoiceNumber' => 1,
        'invoiceTotal' => '5.00',
        'invoiceRefundTransactionId' => 'p1',
        'plugin_chip_Brand ID' => 'b',
        'plugin_chip_Secret Key' => 's',
    ));
}

function mismatch_warning_logged() {
    foreach (CE_Lib::$logs as $log) {
        if (is_array($log) && isset($log['message']) && strpos($log['message'], 'differs') !== false) {
            return true;
        }
    }
    return false;
}

credit_with($p);
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'refund sends requested amount in minor units');
check(1 === count($GLOBALS['refund_calls']), 'exactly one refund request is sent to the gateway');

credit_with($p, array('purchase' => array('refundable_amount' => 100)));
check(array() === $GLOBALS['refund_calls'], 'over-refund is rejected before the gateway call');

credit_with($p, array('purchase' => array('status' => 'cleared')));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'cleared purchase is refundable');

credit_with($p, array('purchase' => array('status' => 'settled')));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'settled purchase is refundable');

credit_with($p, array('purchase' => array('status' => 'refunded', 'refundable_amount' => 500)));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'refunded purchase with remaining amount is refundable');

credit_with($p, array('purchase' => array('status' => 'refunded', 'refundable_amount' => 0)));
check(array() === $GLOBALS['refund_calls'], 'a repeated refund is refused before the gateway call once the gateway reports no refundable amount');
check(null !== Plugin::$last->rejected && null === Plugin::$last->accepted, 'a repeated refund is recorded as rejected');

CE_Lib::$logs = array();
credit_with($p, array('result' => array('payment' => array('amount' => 100, 'fee_amount' => 0))));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'requested amount is still sent on a gateway amount mismatch');
check(1 === count($GLOBALS['refund_calls']), 'under-refund mismatch sends exactly one gateway request');
// Known gap (THREAT-MODEL S5 I3): the recorded amount is the gateway-returned
// amount, so an under-refund records less than the admin requested.
known_gap('1.00' === (Plugin::$last->accepted[0] ?? null), 'gateway-returned under-refund amount is recorded instead of the requested amount');
check(mismatch_warning_logged(), 'a refund amount mismatch is logged as a warning');

CE_Lib::$logs = array();
credit_with($p, array('result' => array('payment' => array('amount' => 700, 'fee_amount' => 0))));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'requested amount is still sent when the gateway reports more');
check(1 === count($GLOBALS['refund_calls']), 'over-credit mismatch sends exactly one gateway request');
// Known gap (THREAT-MODEL S5 I3): the recorded amount is not bounded by the
// request, so an over-reported amount is credited verbatim. A warning is logged
// but nothing caps the credit. Update this assertion when PluginChip::credit
// clamps the recorded amount to the requested refund.
known_gap('7.00' === (Plugin::$last->accepted[0] ?? null), 'over-reported gateway amount is credited verbatim');
check(mismatch_warning_logged(), 'a gateway amount above the requested amount is logged as a warning');

CE_Lib::$logs = array();
credit_with($p, array('result' => array('payment' => array())));
// Known gap (THREAT-MODEL S5 I3): a success response that omits payment.amount
// records RM0.00 against the invoice. Update this assertion when PluginChip::credit
// falls back to the requested refund amount.
known_gap('0.00' === (Plugin::$last->accepted[0] ?? null), 'success response without payment.amount records RM0.00');
check(mismatch_warning_logged(), 'a success response without payment.amount is logged as a warning');

// THREAT-MODEL S5 I2: when the gateway omits refundable_amount the bound falls
// back to payment.amount for a paid/cleared/settled purchase, i.e. the full
// charge rather than the remaining refundable amount, and there is no fallback
// for a refunded purchase.
credit_with($p, array('purchase' => array('refundable_amount' => null, 'payment' => array('amount' => 300))));
check(array() === $GLOBALS['refund_calls'], 'without refundable_amount an over-refund is rejected against payment.amount');
credit_with($p, array('purchase' => array('refundable_amount' => null, 'payment' => array('amount' => 1500))));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'without refundable_amount a refund within payment.amount is sent');
credit_with($p, array('purchase' => array('status' => 'refunded', 'refundable_amount' => null, 'payment' => array('amount' => 1500))));
check(array() === $GLOBALS['refund_calls'], 'a refunded purchase without refundable_amount is rejected');

// Known gap (THREAT-MODEL S5 I3): acceptance only requires the 'id' key to be
// present, so a success response carrying a null id is recorded as accepted with
// no gateway refund id to reconcile against. Update this assertion when
// PluginChip::credit requires a non-empty id.
credit_with($p, array('result' => array('id' => null)));
known_gap(null !== Plugin::$last->accepted && null === Plugin::$last->accepted[2], 'a success response with a null id is recorded as accepted without a gateway refund id');

$GLOBALS['refund_calls'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = array('id' => 'rf2', 'status' => 'pending_refund');
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'pending_refund is recorded as pending, not rejected');

// Known gap (THREAT-MODEL S5 I2): credit() is read-then-act with no per-transaction
// lock, no local duplicate check and no idempotency key, so two submissions for the
// same transaction both reach the gateway whenever it still reports a refundable
// amount (the stub here never decrements it, like a concurrent retry). This case
// pins the current behaviour so the double-refund risk stays tracked in CI; when a
// client-side dedupe lands, flip it to assert a single gateway request.
$GLOBALS['refund_calls'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = array('id' => 'rf1', 'status' => 'success', 'payment' => array('amount' => 500, 'fee_amount' => 0));
$duplicate_params = array(
    'invoiceNumber' => 1,
    'invoiceTotal' => '5.00',
    'invoiceRefundTransactionId' => 'p1',
    'plugin_chip_Brand ID' => 'b',
    'plugin_chip_Secret Key' => 's',
);
$p->credit($duplicate_params);
$p->credit($duplicate_params);
known_gap(2 === count($GLOBALS['refund_calls']), 'a repeated refund submission for the same transaction reaches the gateway twice');

credit_with($p, array('result' => array('status' => 'failed')));
check(1 === count($GLOBALS['refund_calls']), 'failed gateway refund is attempted once');
check(null !== Plugin::$last->rejected && null === Plugin::$last->accepted && null === Plugin::$last->pending, 'failed gateway refund is recorded as rejected, not accepted');

credit_with($p, array('purchase' => array('status' => 'cancelled')));
check(array() === $GLOBALS['refund_calls'], 'cancelled purchase is rejected');

if ($GLOBALS['known_gaps_open'] > 0) {
    echo "::warning::{$GLOBALS['known_gaps_open']} known refund-integrity gap(s) still open (THREAT-MODEL.md S5 I2/I3)\n";
    echo "All clientexec security audit checks passed, with {$GLOBALS['known_gaps_open']} known gap(s) still open\n";
} else {
    echo "All clientexec security audit tests passed\n";
}
