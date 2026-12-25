<?php
require_once 'modules/admin/models/GatewayPlugin.php';
require_once 'modules/billing/models/class.gateway.plugin.php';
require_once __DIR__ . '/class.chip.api.php';

/**
 * @package Plugins
 */
class PluginChip extends GatewayPlugin
{
  const DUITNOW_GROUP = array('duitnow_qr', 'dnqr');
  const SHOPEE_GROUP = array('razer_shopeepay', 'shopee_pay');

  public function getVariables()
  {
    $variables = array(
      lang('Plugin Name') => array(
        'type' => 'hidden',
        'description' => '',
        'value' => 'CHIP'
      ),
      lang('Secret Key') => array(
        'type' => 'text',
        'description' => 'Live Key. For test mode, use the test key from your CHIP Merchant Portal, `Developer > Key`.',
        'value' => ''
      ),
      lang('Brand ID') => array(
        'type' => 'text',
        'description' => 'Use the Brand ID from your CHIP Merchant Portal, `Developer > Brands`.',
        'value' => ''
      ),
      lang('Due Strict') => array(
        'type' => 'yesno',
        'description' => 'Enforce due strict payment timeframe to block payment after due strict timing is passed.',
        'value' => ''
      ),
      lang('Due Strict Timing') => array(
        'type' => 'text',
        'description' => 'Due strict timing in minutes. Default value is: 60.',
        'value' => '60'
      ),
      lang('Purchase Send Receipt') => array(
        'type' => 'yesno',
        'description' => 'Select Yes to ask CHIP to send receipt upon successful payment. If activated, CHIP will send purchase receipt upon payment completion.',
        'value' => ''
      ),
      lang('Payment Method Whitelist') => array(
        'type' => 'text',
        'description' => 'Set payment method whitelist separated by comma. Acceptable value: fpx, fpx_b2b1, mastercard, maestro, visa, razer_atome, razer_grabpay, razer_maybankqr, shopee_pay, razer_tng, duitnow_qr, crypto_coin. Note: razer_shopeepay is legacy and will be migrated to shopee_pay automatically. Leave blank if unsure.',
        'value' => ''
      ),
      lang('Public Key') => array(
        'type' => 'textarea',
        'description' => 'CHIP Account Public Key. Will be auto populated upon save. Leave blank.',
        'value' => '',
      ),
      lang('Signup Name') => array(
        'type' => 'text',
        'description' => lang('Select the name to display in the signup process for this payment type. Example: FPX / Credit Card / E-Wallet.'),
        'value' => 'CHIP'
      ),
      lang('Auto Payment') => array(
        'type' => 'hidden',
        'description' => lang('No description'),
        'value' => '0'
      ),
    );

    return $variables;
  }

  public function singlePayment($params)
  {
    return $this->autopayment($params);
  }

  public function credit($params)
  {
    $cPlugin = new Plugin($params['invoiceNumber'], 'chip', $this->user);
    // Pending and rejected records carry the requested amount; an accepted refund
    // overwrites it with the gateway-confirmed refunded amount before recording.
    $cPlugin->setAmount($params['invoiceTotal']);

    $cPlugin->setAction('refund');
    $transactionId = $params['invoiceRefundTransactionId'];

    $brand_id = $params['plugin_chip_Brand ID'];
    $secret_key = $params['plugin_chip_Secret Key'];

    $requested_amount = isset($params['invoiceTotal']) ? (float)$params['invoiceTotal'] : 0;
    $requested_sen = (int)round($requested_amount * 100);

    if ($requested_sen <= 0) {
      CE_Lib::log(4, array(
        'status' => 'error',
        'message' => 'Invalid refund amount',
        'transid' => $transactionId,
      ));

      $error = $this->user->lang("There was an error performing this operation.") . " Invalid refund amount.";
      $cPlugin->PaymentRejected($error);
      return $error;
    }

    $chip = ChipApi::get_instance($secret_key, $brand_id);

    $purchase = $chip->get_payment($transactionId);
    $refundable_statuses = array('paid', 'cleared', 'settled', 'refunded');
    if (!is_array($purchase) || !isset($purchase['status'])
      || !in_array($purchase['status'], $refundable_statuses, true)) {
      CE_Lib::log(4, array(
        'status' => 'error',
        'message' => 'Unable to verify a refundable CHIP purchase for the refund',
        'rawdata' => json_encode($purchase),
        'transid' => $transactionId,
      ));

      $error = $this->user->lang("There was an error performing this operation.") . " Unable to verify the payment.";
      $cPlugin->PaymentRejected($error);
      return $error;
    }

    $available_sen = 0;
    // The refundable_amount delta fallback below is only meaningful when both reads carry it.
    $had_refundable_amount = isset($purchase['refundable_amount']);
    if ($had_refundable_amount) {
      $available_sen = (int)$purchase['refundable_amount'];
    } elseif (in_array($purchase['status'], array('paid', 'cleared', 'settled'), true)
      && isset($purchase['payment']['amount'])) {
      $available_sen = (int)$purchase['payment']['amount'];
    }

    if ($available_sen <= 0 || $requested_sen > $available_sen) {
      CE_Lib::log(4, array(
        'status' => 'error',
        'message' => 'Refund amount exceeds the remaining refundable amount',
        'requested' => $requested_sen,
        'available' => $available_sen,
        'transid' => $transactionId,
      ));

      $error = $this->user->lang("There was an error performing this operation.") . " Refund amount exceeds the refundable amount.";
      $cPlugin->PaymentRejected($error);
      return $error;
    }

    $result = $chip->refund_payment($transactionId, array('amount' => $requested_sen));

    // A null result means the API call did not return a usable response (transport
    // failure, unparseable body, or an error payload). The gateway may already have
    // executed the refund, so the outcome is unknown: record it as pending rather than
    // rejected so the admin is not invited to retry and refund the customer twice.
    if (!is_array($result)) {
      $message = $this->user->lang("CHIP refund response was not received. Do not retry; check the CHIP Merchant Portal and reconcile the refund.");

      CE_Lib::log(4, array(
        'status' => 'pending',
        'rawdata' => json_encode($result),
        'transid' => $transactionId,
      ));

      $cPlugin->PaymentPending($message, $transactionId);
      return $message;
    }

    if (isset($result['status']) && $result['status'] === 'pending_refund') {
      $refund_id = isset($result['id']) ? $result['id'] : $transactionId;
      $message = $this->user->lang("CHIP refund is pending. Do not retry; check the CHIP Merchant Portal for completion.");

      CE_Lib::log(4, array(
        'status' => 'pending',
        'rawdata' => json_encode($result),
        'transid' => $refund_id,
      ));

      $cPlugin->PaymentPending($message, $refund_id);
      return $message;
    }

    if (!array_key_exists('id', $result) || !isset($result['status']) || $result['status'] != 'success') {
      $status = isset($result['status']) ? $result['status'] : 'unknown';

      CE_Lib::log(4, array(
        'status' => 'error',
        'rawdata' => json_encode($result),
        'transid' => $transactionId,
      ));

      $error = $this->user->lang("There was an error performing this operation.") . " " . $status;
      $cPlugin->PaymentRejected($error);
      return $error;
    } else {
      $refund_id = $result['id'];
      $fee_amount = isset($result['payment']['fee_amount']) ? $result['payment']['fee_amount'] : 0;

      CE_Lib::log(4, array(
        'status' => 'success',
        'rawdata' => json_encode($result),
        'transid' => $refund_id,
        'fees' => number_format($fee_amount / 100, 2, '.', ''),
      ));

      // Only record an amount the gateway actually confirms. The refund response
      // normally reports it as payment.amount; a top-level amount has unverified
      // semantics (it can be the purchase total), so it is only trusted when it cannot
      // exceed the requested refund. When nothing usable is reported, confirm the
      // refunded amount by re-reading the purchase and comparing the remaining
      // refundable_amount instead.
      $reported_raw = null;
      if (isset($result['payment']['amount'])) {
        $reported_raw = $result['payment']['amount'];
      } elseif (isset($result['amount'])) {
        if ((int)$result['amount'] > 0 && (int)$result['amount'] <= $requested_sen) {
          $reported_raw = $result['amount'];
        } else {
          CE_Lib::log(4, array(
            'status' => 'warning',
            'message' => 'CHIP refund response top-level amount ignored (not within the requested amount)',
            'reported' => $result['amount'],
            'requested' => $requested_sen,
            'transid' => $refund_id,
          ));
        }
      }

      $returned_sen = null;
      $gateway_reported_non_positive = false;
      if ($reported_raw !== null && (int)$reported_raw > 0) {
        $returned_sen = (int)$reported_raw;
      } elseif ($reported_raw !== null) {
        $gateway_reported_non_positive = true;
        CE_Lib::log(4, array(
          'status' => 'warning',
          'message' => 'CHIP refund response reported a non-positive refunded amount',
          'reported' => $reported_raw,
          'requested' => $requested_sen,
          'transid' => $refund_id,
        ));
      }

      // The re-read fallback must not contradict a non-positive gateway report, and the
      // delta is only this refund's amount when the pre-read carried refundable_amount
      // and the decrease matches the requested amount exactly; any other delta may be a
      // concurrent refund or a baseline mismatch and is left for reconciliation.
      if ($returned_sen === null && !$gateway_reported_non_positive) {
        $after = $chip->get_payment($transactionId);
        if (is_array($after) && isset($after['refundable_amount'])) {
          $decrease_sen = $available_sen - (int)$after['refundable_amount'];
          if ($had_refundable_amount && $decrease_sen === $requested_sen) {
            $returned_sen = $decrease_sen;
          }
        }
      }

      if ($returned_sen === null || $returned_sen <= 0) {
        CE_Lib::log(4, array(
          'status' => 'warning',
          'message' => 'CHIP refund succeeded but the refunded amount could not be confirmed; recording as pending',
          'rawdata' => json_encode($result),
          'requested' => $requested_sen,
          'transid' => $refund_id,
        ));

        $message = $this->user->lang("CHIP refund was processed but the refunded amount could not be confirmed. Do not retry; check the CHIP Merchant Portal and reconcile the refund.");
        $cPlugin->PaymentPending($message, $refund_id);
        return $message;
      }

      $chip_refund_amount = number_format($returned_sen / 100, 2, '.', '');

      if ($returned_sen !== $requested_sen) {
        CE_Lib::log(4, array(
          'status' => 'warning',
          'message' => 'CHIP refund amount differs from the requested amount',
          'requested' => $requested_sen,
          'returned' => $returned_sen,
          'transid' => $refund_id,
        ));
      }

      // Keep the recorded transaction amount in line with the accepted refund.
      $cPlugin->setAmount($chip_refund_amount);

      $cPlugin->PaymentAccepted($chip_refund_amount, "CHIP refund of RM {$chip_refund_amount} was successfully processed. Refund ID: {$refund_id}", $result['id']);
      return array('AMOUNT' => $chip_refund_amount);
    }
  }

  public function autopayment($params)
  {
    CE_Lib::log(4, 'AutoPayment() initiated');

    if ($params['currencytype'] != 'MYR') {
      return $this->user->lang('Currency ' . $params['currencytype'] . 'is not supported.');
    }

    // Set the credentials
    $brand_id = $params['plugin_chip_Brand ID'];
    $secret_key = $params['plugin_chip_Secret Key'];

    if (empty($secret_key) or empty($brand_id)) {
      return $this->user->lang('Secret Key or Brand ID not set.');
    }

    $this->maybe_save_public_key($secret_key, $brand_id);

    $baseURL = rtrim(CE_Lib::getSoftwareURL(), '/') . '/';

    $purchase_params = array(
      'client' => array(
        'full_name' => substr(preg_replace('/[^A-Za-z0-9\@\/\\\(\)\.\-\_\,\&\']\ /', '', str_replace('’', '\'', $params['userFirstName'] . ' ' . $params['userLastName'])), 0, 128),
        'email' => $params['userEmail'],
        'street_address' => $params['userAddress'],
        'city' => $params['userCity'],
        'zip_code' => $params['userZipcode'],
        'country' => $params['userCountry'],
        'state' => $params['userState'], // this is in number. need to convert
        'personal_code' => $params['CustomerID'],
      ),
      'success_redirect' => "{$baseURL}plugins/gateways/chip/callback.php?invoice_number=" . $params['invoiceNumber'],
      'failure_redirect' => $params['invoiceviewURLCancel'],
      'cancel_redirect' => $params['invoiceviewURLCancel'],
      'success_callback' => "{$baseURL}plugins/gateways/chip/callback.php",
      'creator_agent' => 'Clientexec 1.0.0',
      'reference' => $params['invoiceNumber'],
      'platform' => 'api', // 'clientexec'
      'send_receipt' => $params['plugin_chip_Purchase Send Receipt'] == '1',
      'brand_id' => $brand_id,
      'purchase' => array(
        'timezone' => 'Asia/Kuala_Lumpur',
        'currency' => $params['currencytype'],
        'due_strict' => $params['plugin_chip_Due Strict'] == '1',
        'products' => array(
          [
            'name' => substr($params['invoiceDescription'], 0, 256),
            'price' => round($params['invoiceTotal'] * 100),
          ]
        ),
      ),
    );

    if (!empty($params['plugin_chip_Due Strict Timing'])) {
      $purchase_params['due'] = time() + abs((int)$params['plugin_chip_Due Strict Timing']) * 60;
    }

    foreach ($purchase_params['client'] as $key => $value) {
      if (empty($value)) {
        unset($purchase_params['client'][$key]);
      }
    }

    if (!empty($payment_method_whitelist = str_replace(' ', '', strtolower($params['plugin_chip_Payment Method Whitelist'])))) {
      $payment_method_whitelist = explode(',', $payment_method_whitelist);
      $diff = array_diff($payment_method_whitelist, ['fpx', 'fpx_b2b1', 'mastercard', 'maestro', 'visa', 'razer_atome', 'razer_grabpay', 'razer_maybankqr', 'razer_shopeepay', 'shopee_pay', 'razer_tng', 'duitnow_qr', 'crypto_coin']);
      if (empty($diff)) {
        // In-memory migration: legacy razer_shopeepay → modern shopee_pay.
        if (in_array('razer_shopeepay', $payment_method_whitelist, true) && !in_array('shopee_pay', $payment_method_whitelist, true)) {
          $payment_method_whitelist = array_map(function ($method) {
            return $method === 'razer_shopeepay' ? 'shopee_pay' : $method;
          }, $payment_method_whitelist);
        }
        $purchase_params['payment_method_whitelist'] = $this->resolve_payment_method_groups(
          $payment_method_whitelist,
          $params['currencytype'],
          (int) round($params['invoiceTotal'] * 100),
          $brand_id,
          $secret_key
        );
      }
    }

    // Call API Create Purchase
    $chip = ChipApi::get_instance($secret_key, $brand_id);
    $create_payment = $chip->create_payment($purchase_params);

    $cPlugin = new Plugin($params['invoiceNumber'], 'chip', $this->user);
    $cPlugin->setTransactionID($create_payment['id']);
    $cPlugin->setAmount($params['invoiceTotal']);

    $transaction = 'CHIP payment of ' . number_format($params['invoiceTotal'], 2) . " was marked 'pending'. Original Signup Invoice: " . $params['invoiceNumber'] . " (Purchase ID: " . $create_payment['id'] . ")";
    $cPlugin->PaymentPending($transaction, $create_payment['id']);

    header('Location:' . $create_payment['checkout_url'], true, 303);
    exit();
  }

  private function resolve_payment_method_groups($whitelist, $currency, $amount, $brand_id, $secret_key)
  {
    $groups = array(
      'dnqr' => self::DUITNOW_GROUP,
      'shopee_pay' => self::SHOPEE_GROUP,
    );

    // 1. Short-circuit: no group member configured → return unchanged (no API call).
    $all_group_members = array_merge(self::DUITNOW_GROUP, self::SHOPEE_GROUP);
    $has_group_member = count(array_intersect($whitelist, $all_group_members)) > 0;
    if (!$has_group_member) {
      return $whitelist;
    }

    // 2. Expand the configured groups in-memory.
    $expanded = array_values(array_unique(array_merge($whitelist, $all_group_members)));

    // 3. Static cache keyed by brand + currency + amount-bucket (round to 100-sen steps).
    static $cache = array();
    $cache_key = md5($brand_id . '|' . $currency . '|' . intval($amount / 100));

    if (!array_key_exists($cache_key, $cache)) {
      $chip = ChipApi::get_instance($secret_key, $brand_id);
      $response = $chip->payment_methods($currency, $amount);
      if (!is_array($response) || !isset($response['available_payment_methods'])) {
        // 4. API fail → fallback to expanded whitelist.
        return $expanded;
      }
      $cache[$cache_key] = $response['available_payment_methods'];
    }
    $available = $cache[$cache_key];

    // 5. Resolve each configured group against what the merchant actually has.
    $resolved = array();
    foreach ($groups as $preferred => $group) {
      $resolved_group = array_values(array_intersect($group, $available));
      if (empty($resolved_group)) {
        continue;
      }
      // 6. Priority: preferred member wins when both are present.
      if (in_array($preferred, $resolved_group, true)) {
        $resolved_group = array_values(array_diff($resolved_group, array_diff($group, array($preferred))));
      }
      $resolved = array_merge($resolved, $resolved_group);
    }

    // 7. Final: original non-group entries + resolved groups.
    $final = array_values(array_diff($expanded, $all_group_members));
    $final = array_merge($final, $resolved);

    return $final;
  }

  private function maybe_save_public_key($secret_key, $brand_id)
  {
    $public_key = $this->settings->get('plugin_chip_Public Key');
    if (!str_contains($public_key, $brand_id)) {

      $chip = ChipApi::get_instance($secret_key, $brand_id);
      $chip_public_key = $chip->public_key();

      $new_public_key = $chip_public_key . $brand_id;
      $this->settings->updateValue('plugin_chip_Public Key', $new_public_key);
    }
  }
}
