<?php
/**
 * Copyright © Lyra Network.
 * This file is part of Hyvä Compatibility module for PayZen. See COPYING.md for license details.
 *
 * @author    Lyra Network (https://www.lyra.com/)
 * @copyright Lyra Network
 * @license   https://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Lyranetwork\PayzenHyva\Magewire\Payment\Method;

use Magento\Checkout\Model\Session;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magewirephp\Magewire\Component;
use \Lyranetwork\Payzen\Model\StandardConfigProvider as ConfigProvider;
use \Lyranetwork\Payzen\Helper\Data as Data;

class Standard extends Payzen
{
    const RESTORED_ORDER_ID = 'payzen_restored_order_id';
    const RESTORED_CART_DATA = 'payzen_restored_cart_data';

    public $cartRestored = false;
    public $orderReused = false;

    private $dataHelper;
    private $method;

    protected $eventManager;

    public function __construct(
        Session $checkoutSession,
        CartRepositoryInterface $cartRepository,
        ConfigProvider $configProvider,
        Data $dataHelper,
        \Lyranetwork\Payzen\Model\Method\Standard $method,
        \Magento\Framework\Event\ManagerInterface $eventManager
    ) {
        parent::__construct($checkoutSession, $cartRepository, $configProvider, Data::METHOD_STANDARD);

        $this->dataHelper = $dataHelper;
        $this->method = $method;
        $this->eventManager = $eventManager;
    }

    public function setOrderToken(): array
    {
        $checkout = $this->dataHelper->getCheckout();

        // Create token from order data.
        $lastIncrementId = $checkout->getData(Data::LAST_REAL_ID);
        if ($lastIncrementId) {
            $order = $this->dataHelper->getOrderByIncrementId($lastIncrementId);
        } else {
            $orderId = $this->dataHelper->getCheckout()->getLastOrderId();
            $order = $orderId ? $this->dataHelper->getOrderById($orderId) : null;
        }

        if (! $order) {
            return $this->paymentData;
        }

        $this->paymentData['restFormToken'] = $this->method->getTokenForOrder($order);

        return $this->paymentData;
    }

    public function restoreCart(): void
    {
        $this->cartRestored = false;
        $checkout = $this->dataHelper->getCheckout();
        $lastIncrementId = $checkout->getData(Data::LAST_REAL_ID);
        if (! $lastIncrementId) {
            return;
        }

        $order = $this->dataHelper->getOrderByIncrementId($lastIncrementId);
        $quote = $this->cartRepository->get($order->getQuoteId());

        if ($quote->getId() && ! $quote->getIsActive() && ($this->method->getConfigData('rest_attempts') !== '0')) {
            $checkout->setData(Data::LAST_REAL_ID, null);

            // Snapshot cart before any change, its stored totals are still those of the placed order.
            $cartData = $this->getCartData($quote);

            $this->dataHelper->log("Restore cart for order #{$order->getIncrementId()} to allow more payment attempts.");
            $quote->setIsActive(true)->setReservedOrderId(null);
            $this->cartRepository->save($quote);

            // To comply with Magento\Checkout\Model\Session::restoreQuote() method.
            $checkout->replaceQuote($quote)->unsLastRealOrderId();
            $this->eventManager->dispatch('restore_quote', ['order' => $order, 'quote' => $quote]);
            $checkout->setData(self::RESTORED_ORDER_ID, $order->getIncrementId());
            $checkout->setData(self::RESTORED_CART_DATA, $cartData);
            $this->cartRestored = true;
        }
    }

    /**
     * Reuse the order of the restored cart instead of creating a new one if the cart did not change.
     */
    public function reuseRestoredOrder(): void
    {
        $this->orderReused = false;
        $checkout = $this->dataHelper->getCheckout();
        $incrementId = $checkout->getData(self::RESTORED_ORDER_ID);
        $cartData = $checkout->getData(self::RESTORED_CART_DATA);
        $checkout->setData(self::RESTORED_ORDER_ID, null);
        $checkout->setData(self::RESTORED_CART_DATA, null);
        if (! $incrementId || ! $cartData) {
            return;
        }

        $order = $this->dataHelper->getOrderByIncrementId($incrementId);
        $quote = $this->checkoutSession->getQuote();
        if (! $order || ! $order->getId() || ! $this->canReuseOrder($order)
            || ! $quote->getId() || ((int) $order->getQuoteId() !== (int) $quote->getId())) {
            return;
        }

        $quote->collectTotals();
        if ($this->getCartData($quote) !== $cartData) {
            $this->dataHelper->log("Cart changed since order #{$incrementId} was placed, a new order will be created.");
            return;
        }

        $quote->setIsActive(false)->setReservedOrderId($order->getIncrementId());
        $this->cartRepository->save($quote);

        // Same session data as Magento\Quote\Model\QuoteManagement::placeOrder().
        $checkout->setData(Data::LAST_REAL_ID, $order->getIncrementId());
        $checkout->setLastQuoteId($quote->getId())
            ->setLastSuccessQuoteId($quote->getId())
            ->setLastOrderId($order->getId())
            ->setLastRealOrderId($order->getIncrementId())
            ->setLastOrderStatus($order->getStatus());

        $this->dataHelper->log("Cart unchanged, reuse order #{$incrementId} for new payment attempt.");
        $this->orderReused = true;
    }

    private function canReuseOrder(Order $order): bool
    {
        if ($order->getState() === Order::STATE_PENDING_PAYMENT) {
            return true;
        }

        // An accepted payment on a cancelled order un-cancels it only if "update order" option is enabled.
        return ($order->getState() === Order::STATE_CANCELED)
            && ($this->method->getConfigData('rest_update_order') == '1');
    }

    /**
     * Payment token data of the cart, encoded to be compared between two payment attempts.
     */
    private function getCartData(Quote $quote): string
    {
        return base64_encode(serialize($this->method->getRestApiFormTokenData($quote)));
    }

    public function setLogSrc($src)
    {
        $this->dataHelper->log("PlaceOrderClick() function has been called from source [{$src}].");
    }

    public function getPaymentData(string $method): array
    {
        $this->paymentData = parent::getPaymentData($method);
        $restModes = [Data::MODE_SMARTFORM, Data::MODE_SMARTFORM_EXT_WITH_LOGOS, Data::MODE_SMARTFORM_EXT_WITHOUT_LOGOS];
        if (! in_array($this->paymentData['entryMode'], $restModes)) {
            return $this->paymentData;
        }

        $this->paymentData['customerWallet'] = '0';
        $quote = $this->dataHelper->getCheckoutQuote();

        if (! isset($this->paymentData['restFormToken'])) {
            $isTest = $this->dataHelper->getCommonConfigData('ctx_mode') === 'TEST';

            if ($isTest && ($msg = $quote->getPayment()->getAdditionalInformation(\Lyranetwork\Payzen\Helper\Payment::REST_ERROR_MESSAGE))) {
                $errorMessage = $msg . __(' Please consult the documentation for more details.');
            } else {
                $errorMessage = __('Something went wrong while processing your payment request. Please try again later.');
            }

            $this->paymentData['errorMessage'] = $errorMessage;
        } else {
            if ($this->method->isOneClickActive() && $quote->getCustomerId()) {
                $this->paymentData['customerWallet'] = '1';
            }
        }

        return $this->paymentData;
    }
}