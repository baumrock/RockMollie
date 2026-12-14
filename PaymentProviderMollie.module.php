<?php

namespace RockCommerce\PaymentProviders;

use Mollie\Api\Http\Data\Money as MollieMoney;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\Resources\Payment as MolliePayment;
use Mollie\Api\Types\PaymentStatus;
use ProcessWire\Module;
use ProcessWire\WireData;
use ProcessWire\WireException;
use RockCommerce\Order;
use RockCommerce\Payment;
use RockCommerce\PaymentProvider;
use RockMoney\Money;

use function ProcessWire\rockcommerce;
use function ProcessWire\wire;

require_once wire()->config->paths->siteModules . 'RockCommerce/classLoader/PaymentProvider.php';

class PaymentProviderMollie
extends WireData
implements Module, PaymentProvider
{
  public static function getModuleInfo(): array
  {
    return [
      'title' => 'Payment Provider Mollie',
      'version' => '1.0.0',
      'summary' => 'Mollie Payment Provider for RockCommerce',
      'icon' => 'money',
      'autoload' => true,
    ];
  }

  /**
   * Get an existing payment from Mollie
   */
  public function getPayment(string $id): Payment|false
  {
    /** @var RockMollie $mollie */
    $mollie = wire()->modules->get('RockMollie');
    $payment = $mollie->api()->payments->get($id);
    if (!$payment instanceof MolliePayment) return false;
    return new Payment(
      id: $payment->id,
      ref: $payment,
      status: $this->status($payment),
    );
  }

  /**
   * Create a new payment for an order
   */
  public function createPayment(
    Order $order,
    array $data = [],
  ): Payment|false {
    if ($order->paymentId()) {
      throw new WireException("A payment for this order has already been created.");
    }

    // create mollie payment
    /** @var RockMollie $mollie */
    $mollie = wire()->modules->get('RockMollie');
    try {
      $total = $order->total(1);
      if (!$total instanceof Money) {
        throw new WireException("Invalid Price");
      }
      // api() loads the composer autoloader, so call it before using Mollie classes
      $api = $mollie->api();
      $webhookUrl = rockcommerce()->webhookUrl();
      $request = new CreatePaymentRequest(
        description: (string)($data['description'] ?? $order->title),
        amount: new MollieMoney(
          (string)$total->money->getCurrency(), // EUR
          $total->formatMollie(), // 39.50
        ),
        redirectUrl: rockcommerce()->url($data['redirectUrl'] ?? '', true),
        webhookUrl: $webhookUrl !== '' ? $webhookUrl : null,
        metadata: ["orderid" => $order->name],
      );
      $molliePayment = $api->send($request);

      // Create and return Payment object
      $payment = new Payment(
        id: $molliePayment->id,
        ref: $molliePayment,
        status: $this->status($molliePayment),
      );

      // Save payment to order
      $order->setPayment($payment);

      return $payment;
    } catch (\Throwable $th) {
      rockcommerce()->log($th->getMessage());
    }
    return false;
  }

  /**
   * Get payment status as plain string
   *
   * Since mollie-api-php v4 the status is a PaymentStatus enum (or a plain
   * string for unknown values). RockCommerce expects plain strings.
   */
  private function status(MolliePayment $payment): string
  {
    $status = $payment->status;
    if ($status instanceof PaymentStatus) return $status->value;
    return (string)$status;
  }
}
