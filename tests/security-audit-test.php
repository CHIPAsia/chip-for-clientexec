<?php
/**
 * Standalone regression tests for the security-audit fixes.
 * Run with: php tests/security-audit-test.php
 */

$tmp = sys_get_temp_dir() . '/clientexec-chip-tests-' . getmypid();
@mkdir("$tmp/modules/admin/models", 0777, true);
@mkdir("$tmp/modules/billing/models", 0777, true);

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

class CE_Lib { public static function log($l, $m) {} public static function getSoftwareURL() { return 'https://ce.test'; } }
class Stub_User { public function lang($s) { return $s; } }
class ChipApi {
    public static function get_instance($k, $b) { return new self(); }
    public function get_payment($id) { return $GLOBALS['stub_purchase']; }
    public function refund_payment($id, $params) { $GLOBALS['refund_calls'][] = $params; return $GLOBALS['stub_refund_result']; }
}

set_include_path($tmp . PATH_SEPARATOR . get_include_path());
require $tmpPlugin;
require $tmpCb;

function check($c, $l) {
    echo ($c ? 'ok - ' : 'FAIL - ') . $l . "\n";
    if (!$c) {
        exit(1);
    }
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

credit_with($p);
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'refund sends requested amount in minor units');

credit_with($p, array('purchase' => array('refundable_amount' => 100)));
check(array() === $GLOBALS['refund_calls'], 'over-refund is rejected before the gateway call');

credit_with($p, array('purchase' => array('status' => 'cleared')));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'cleared purchase is refundable');

credit_with($p, array('purchase' => array('status' => 'settled')));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'settled purchase is refundable');

credit_with($p, array('purchase' => array('status' => 'refunded', 'refundable_amount' => 500)));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'refunded purchase with remaining amount is refundable');

$GLOBALS['refund_calls'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = array('id' => 'rf2', 'status' => 'pending_refund');
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'pending_refund is recorded as pending, not rejected');

credit_with($p, array('purchase' => array('status' => 'cancelled')));
check(array() === $GLOBALS['refund_calls'], 'cancelled purchase is rejected');

echo "All clientexec security audit tests passed\n";
