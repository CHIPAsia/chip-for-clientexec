<?php
/**
 * Standalone regression tests for the security-audit fixes.
 * Run with: php tests/security-audit-test.php
 */

$tmp = rtrim(sys_get_temp_dir(), '/') . '/clientexec-chip-tests-' . bin2hex(random_bytes(8));
if (!mkdir("$tmp/modules/admin/models", 0700, true) || !mkdir("$tmp/modules/billing/models", 0700, true)) {
    fwrite(STDERR, "could not create temporary test directory\n");
    exit(1);
}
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
register_shutdown_function('cleanup_tmp', $tmp);

file_put_contents("$tmp/modules/admin/models/PluginCallback.php", "<?php class PluginCallback { protected \$db; protected \$user; protected \$settings; }\n");
file_put_contents("$tmp/modules/admin/models/GatewayPlugin.php", "<?php class GatewayPlugin { protected \$user; }\n");
file_put_contents("$tmp/modules/billing/models/Invoice.php", "<?php class Invoice { public function __construct(\$i) {} public function isPaid() { return false; } }\n");
file_put_contents("$tmp/modules/billing/models/class.gateway.plugin.php", "<?php class Plugin { public static \$last = null; public \$accepted = null; public \$rejected = null; public \$pending = null; public function __construct(\$i, \$g, \$u) { self::\$last = \$this; } public function GetPluginVariable(\$k) { return 'x'; } public function setTransactionID(\$id) {} public \$amounts = array(); public function setAmount(\$a) { \$this->amounts[] = \$a; } public function setAction(\$a) {} public function PaymentAccepted(\$a, \$m, \$id = null) { \$this->accepted = array(\$a, \$m, \$id); } public function PaymentRejected(\$m) { \$this->rejected = \$m; } public function PaymentPending(\$m, \$id = '') { \$this->pending = array(\$m, \$id); } }\n");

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
    public function get_payment($id) { if (!empty($GLOBALS['purchase_sequence'])) { return array_shift($GLOBALS['purchase_sequence']); } return $GLOBALS['stub_purchase']; }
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
    $GLOBALS['purchase_sequence'] = array();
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

CE_Lib::$logs = array();
credit_with($p, array('result' => array('payment' => array('amount' => 100, 'fee_amount' => 0))));
check(($GLOBALS['refund_calls'][0]['amount'] ?? null) === 500, 'requested amount is still sent on a gateway amount mismatch');
check('1.00' === (Plugin::$last->accepted[0] ?? null), 'gateway-returned amount is recorded');
check('1.00' === (end(Plugin::$last->amounts) ?: null), 'recorded transaction amount matches the gateway-returned amount');
$warning = false;
foreach (CE_Lib::$logs as $log) {
    if (is_array($log) && isset($log['message']) && strpos($log['message'], 'differs') !== false) {
        $warning = true;
    }
}
check($warning, 'a refund amount mismatch is logged as a warning');

CE_Lib::$logs = array();
$GLOBALS['refund_calls'] = array();
$GLOBALS['purchase_sequence'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = array('id' => 'rf9', 'status' => 'success');
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
check(null === (Plugin::$last->accepted[0] ?? null), 'refund without a confirmed amount is not accepted');
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'refund without a confirmed amount is recorded as pending');
$warning = false;
foreach (CE_Lib::$logs as $log) {
    if (is_array($log) && isset($log['message']) && strpos($log['message'], 'could not be confirmed') !== false) {
        $warning = true;
    }
}
check($warning, 'a refund response without the refunded amount is logged as a warning');

$GLOBALS['refund_calls'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = array('id' => 'rf10', 'status' => 'success', 'amount' => 400);
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
check('4.00' === (Plugin::$last->accepted[0] ?? null), 'a top-level refund amount is recorded');

$GLOBALS['refund_calls'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = array('id' => 'rf13', 'status' => 'success', 'amount' => 1500);
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
check(null === (Plugin::$last->accepted[0] ?? null), 'a top-level amount above the requested refund is not trusted');
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'a top-level amount above the requested refund is recorded as pending');

$GLOBALS['refund_calls'] = array();
$GLOBALS['purchase_sequence'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = null;
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
check(null === (Plugin::$last->accepted[0] ?? null), 'a missing refund response is not accepted');
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'a missing refund response is recorded as pending, not rejected');

CE_Lib::$logs = array();
$GLOBALS['refund_calls'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = array('id' => 'rf11', 'status' => 'success', 'payment' => array('amount' => 0, 'fee_amount' => 0));
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
check(null === (Plugin::$last->accepted[0] ?? null), 'a non-positive gateway refund amount is not accepted');
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'a non-positive gateway refund amount is recorded as pending');
$warning = false;
foreach (CE_Lib::$logs as $log) {
    if (is_array($log) && isset($log['message']) && strpos($log['message'], 'non-positive') !== false && array_key_exists('reported', $log)) {
        $warning = true;
    }
}
check($warning, 'a non-positive gateway refund amount is logged with the raw value');

$GLOBALS['refund_calls'] = array();
$GLOBALS['purchase_sequence'] = array(
    array('status' => 'paid', 'refundable_amount' => 1500),
    array('status' => 'refunded', 'refundable_amount' => 1000),
);
$GLOBALS['stub_refund_result'] = array('id' => 'rf14', 'status' => 'success', 'payment' => array('amount' => 0, 'fee_amount' => 0));
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
$GLOBALS['purchase_sequence'] = array();
check(null === (Plugin::$last->accepted[0] ?? null), 'a non-positive gateway report is not overridden by the re-read delta');
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'a non-positive gateway report with a purchase delta is still recorded as pending');

$GLOBALS['refund_calls'] = array();
$GLOBALS['purchase_sequence'] = array(
    array('status' => 'paid', 'refundable_amount' => 1500),
    array('status' => 'refunded', 'refundable_amount' => 1000),
);
$GLOBALS['stub_refund_result'] = array('id' => 'rf12', 'status' => 'success');
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
$GLOBALS['purchase_sequence'] = array();
check('5.00' === (Plugin::$last->accepted[0] ?? null), 'a refund amount missing from the response is confirmed by re-reading refundable_amount');

$GLOBALS['refund_calls'] = array();
$GLOBALS['purchase_sequence'] = array(
    array('status' => 'paid', 'refundable_amount' => 1500),
    array('status' => 'refunded', 'refundable_amount' => 400),
);
$GLOBALS['stub_refund_result'] = array('id' => 'rf15', 'status' => 'success');
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
$GLOBALS['purchase_sequence'] = array();
check(null === (Plugin::$last->accepted[0] ?? null), 'a re-read delta larger than the requested refund is not accepted');
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'a re-read delta larger than the requested refund is recorded as pending');

$GLOBALS['refund_calls'] = array();
$GLOBALS['purchase_sequence'] = array(
    array('status' => 'paid', 'payment' => array('amount' => 1500)),
    array('status' => 'refunded', 'refundable_amount' => 1000),
);
$GLOBALS['stub_refund_result'] = array('id' => 'rf16', 'status' => 'success');
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
$GLOBALS['purchase_sequence'] = array();
check(null === (Plugin::$last->accepted[0] ?? null), 'a re-read delta without a refundable_amount baseline is not accepted');
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'a re-read delta without a refundable_amount baseline is recorded as pending');

$GLOBALS['refund_calls'] = array();
$GLOBALS['stub_purchase'] = array('status' => 'paid', 'refundable_amount' => 1500);
$GLOBALS['stub_refund_result'] = array('id' => 'rf2', 'status' => 'pending_refund');
$p->credit(array('invoiceNumber' => 1, 'invoiceTotal' => '5.00', 'invoiceRefundTransactionId' => 'p1', 'plugin_chip_Brand ID' => 'b', 'plugin_chip_Secret Key' => 's'));
check(null !== Plugin::$last->pending && null === Plugin::$last->rejected, 'pending_refund is recorded as pending, not rejected');

credit_with($p, array('purchase' => array('status' => 'cancelled')));
check(array() === $GLOBALS['refund_calls'], 'cancelled purchase is rejected');

echo "All clientexec security audit tests passed\n";
