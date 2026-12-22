<?php
namespace Opencart\Catalog\Controller\Extension\Razorpay\Payment;

use Opencart\Admin\Controller\Extension\Razorpay\Payment\CreateWebhook;

require_once __DIR__.'../../../../system/library/razorpay/razorpay-sdk/Razorpay.php';
require_once __DIR__.'../../../../system/library/razorpay/razorpay-lib/createwebhook.php';

use Razorpay\Api\Api;
class Razorpay extends \Opencart\System\Engine\Controller {
	/**
     * Event constants
     */
    const PAYMENT_AUTHORIZED        = 'payment.authorized';
    const PAYMENT_FAILED            = 'payment.failed';
    const ORDER_PAID                = 'order.paid';
    const WEBHOOK_URL               = HTTP_SERVER . 'index.php?route=extension/razorpay/payment/razorpay.webhook';
    const SUBSCRIPTION_PAUSED       = 'subscription.paused';
    const SUBSCRIPTION_RESUMED      = 'subscription.resumed';
    const SUBSCRIPTION_CANCELLED    = 'subscription.cancelled';
    const SUBSCRIPTION_CHARGED      = 'subscription.charged';
    const WEBHOOK_WAIT_TIME         = 30;
    const HTTP_CONFLICT_STATUS      = 409;
    const PLAN_CURRENCY_CACHE_TTL   = 86400;
    const PLAN_CURRENCY_FAILURE_CACHE_TTL = 300;
    const CURRENCY_NOT_ALLOWED  = [
        'KWD',
        'OMR',
        'BHD',
    ];

    // Set RZP plugin version
    private $version = '7.1.0';

    private $api;

	private $separator = '';

	public function __construct($registry)
    {
        parent::__construct($registry);
        $this->api = $this->getApiIntance();

		if (VERSION >= '4.0.2.0') {
			$this->separator = '.';
		} else {
			$this->separator = '|';
		}
    }

	public function index(): string {
		$this->load->language('extension/razorpay/payment/razorpay');

        $this->load->model('checkout/order');
        $this->load->model('checkout/subscription');

        $order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);

        if (in_array($order_info['currency_code'],  self::CURRENCY_NOT_ALLOWED) === true)
        {
            $this->log->write("Order creation failed, because currency (" . $order_info['currency_code'] . ") not supported");
            echo "<div class='alert alert-danger alert-dismissible'>Order creation failed, because currency (" . $order_info['currency_code'] . ") not supported.</div>";
            exit ;
        }

        $data['button_confirm'] = $this->language->get('button_confirm');
        try
        {
            if ($this->cart->hasSubscription() and
            	$this->config->get('payment_razorpay_subscription_status'))
            {
                //validate for non-subscription product and if recurring is product for more than 1
                $this->validate_non_subscription_products();

                if (count($this->cart->getSubscriptions()) > 1)
                {
                    $this->log->write("Cart has more than 1 subscription product");
                    echo "<div class='alert alert-danger alert-dismissible'>We do not support payment of two different subscription products at once. Please remove one of the products from your cart to proceed.</div>";
                    exit ;
                }

                // Guard on the same session key that is written below, so a
                // re-render of the payment page reuses the subscription that was
                // already created for this order instead of creating another one.
                $subscriptionSessionKey = "razorpay_subscription_order_id_" . $this->session->data['order_id'];

                if(empty($this->session->data[$subscriptionSessionKey]) === true)
                {
                    // Building the creation data (and any blocking plan lookup it
                    // needs) happens only here, inside the create guard: orders
                    // that already have a Razorpay subscription id never call it,
                    // so a plan-API outage cannot lock them out of the payment page.
                    $subscriptionData = $this->get_subscription_order_creation_data($this->session->data['order_id']);

                    $subscription_order = $this->api->subscription->create($subscriptionData['subscriptionData'])->toArray();

                    // Save subscription details to DB
                    $this->model_extension_razorpay_payment_razorpay->saveSubscriptionDetails($subscription_order, $subscriptionData["planData"], $subscriptionData['subscriptionData']['customer_id'], $this->session->data['order_id']);

                    $cartDetails = $this->cart->getProducts();

                    $cart_id = array_key_first($cartDetails);

                    $orderProductId = $this->model_extension_razorpay_payment_razorpay->getOrderProductId($this->session->data['order_id'], $cartDetails[$cart_id]["product_id"]);

                    $order_subscription_info = $this->model_checkout_order->getSubscription($this->session->data['order_id'], $orderProductId['order_product_id']);

                    $subscription_product_data = [];

                    $products = $this->cart->getSubscriptions();

                    foreach ($products as $product) {
                        $subscription_product_data[] = [
                            'order_product_id' => $orderProductId,
                            'order_id'         => $this->session->data['order_id'],
                            'product_id'       => $product['product_id'],
                            'name'             => $product['name'],
                            'model'            => $product['model'],
                            'quantity'         => $product['quantity'],
                            'trial_price'      => $product['subscription']['trial_price'],
                            'price'            => $product['subscription']['price'],
                            'option'           => $product['option']
                        ];
                    }

                    $subscription_data = [
                        'subscription_product' => $subscription_product_data,
                        'trial_price'          => array_sum(array_column($subscription_product_data, 'trial_price')),
                        'price'                => array_sum(array_column($subscription_product_data, 'price')),
                        'store_id'             => $this->config->get('config_store_id'),
                        'language'             => $this->config->get('config_language'),
                        // Matches the store-currency price and trial_price stored
                        // alongside it; the add-on is billed separately in the
                        // plan currency.
                        'currency'             => $order_info['currency_code']
                    ];

                    // Add subscription
                    $subscription_id = $this->model_checkout_subscription->addSubscription(array_merge($order_subscription_info, $cartDetails[$cart_id], $order_info, $subscription_data));

                    // Only remember the subscription once it is also stored locally,
                    // so a re-render cannot skip the local insert for a paid order.
                    $this->session->data[$subscriptionSessionKey] = $subscription_order['id'];

                    $this->log->write("RZP subscriptionID (:" . $subscription_order['id'] . ") created for Opencart OrderID (:" . $this->session->data['order_id'] . ")");
                }

                $data['razorpay_order_id'] = $this->session->data[$subscriptionSessionKey];
                $data['is_subscription'] = "true";

            }
            else
            {
                $data['is_subscription'] = "false";
                // Orders API with payment autocapture
                $order_data = $this->get_order_creation_data($this->session->data['order_id']);

                if ($order_info['order_status_id'] and
                    isset($this->session->data["razorpay_order_id_" . $this->session->data['order_id']]) === true)
                {
                    $rzpOrder = $this->api->order->fetch($this->session->data["razorpay_order_id_" . $this->session->data['order_id']]);

                    if ($rzpOrder['status'] === 'paid')
                    {
                        $this->response->redirect($this->url->link('checkout/success', 'language=' . $this->config->get('config_language'), true));
                    }
                }

                if (isset($this->session->data["razorpay_order_amount"]) === false)
                {
                    $this->session->data["razorpay_order_amount"] = 0;
                }

                if (
                    (isset($this->session->data["razorpay_order_id_" . $this->session->data['order_id']]) === false) or
                    (
                        (isset($this->session->data["razorpay_order_id_" . $this->session->data['order_id']]) === true) and
                        (
                            ($this->session->data["razorpay_order_amount"] === 0) or
                            ($this->session->data["razorpay_order_amount"] !== $order_data["amount"] or 
                            ($this->session->data["razorpay_order_amount"] === $order_data["amount"])
                            )
                        )
                    )
                )
                {
                    $razorpay_order = $this->api->order->create($order_data);

                    $this->session->data["razorpay_order_amount"] = $order_data["amount"];
                    $this->session->data["razorpay_order_id_" . $this->session->data['order_id']] = $razorpay_order['id'];
                    $data['razorpay_order_id'] = $this->session->data["razorpay_order_id_" . $this->session->data['order_id']];

                    $this->log->write("RZP orderID (:" . $razorpay_order['id'] . ") created for Opencart OrderID (:" . $this->session->data['order_id'] . ")");
                }
            }

        }
        catch (\Razorpay\Api\Errors\Error $e)
        {
            $this->log->write($e->getMessage());
            $this->session->data['error'] = $e->getMessage();
            echo "<div class='alert alert-danger alert-dismissible'> Something went wrong. Unable to create Razorpay Order Id.</div>";
            exit;
        }

        try
        {
            $webhookUpdatedAt = ($this->config->get('payment_razorpay_webhook_updated_at') >= 0 ? 
                                $this->config->get('payment_razorpay_webhook_updated_at') : null);

            if ($webhookUpdatedAt != null && $webhookUpdatedAt + 86400 < time())
            {
                $createWebhook = new CreateWebhook(
                    $this->config->get('payment_razorpay_key_id'),
                    $this->config->get('payment_razorpay_key_secret'),
                    $this->config->get('payment_razorpay_webhook_secret'),
                    self::WEBHOOK_URL,
                    $this->config->get('payment_razorpay_subscription_status')
                );

                $webhookConfigData = $createWebhook->autoCreateWebhook();

                $setting = $this->model_setting_setting->getSetting('payment_razorpay');
			
			    $setting = array_replace_recursive($setting, $webhookConfigData);

                $this->load->model('extension/razorpay/payment/razorpay');
                $this->model_extension_razorpay_payment_razorpay->editSetting('payment_razorpay', $setting);
            }
        }
        catch(\Razorpay\Api\Errors\Error $e)
        {
            $this->log->write('Unable to update webhook status');
            $this->log->write($e->getMessage());
        }

        $data['key_id'] = $this->config->get('payment_razorpay_key_id');
        $data['currency_code'] = $order_info['currency_code'];
        $data['total'] = $this->currency->format($order_info['total'], $order_info['currency_code'], $order_info['currency_value'], false) * 100;
        $data['merchant_order_id'] = $this->session->data['order_id'];
        $data['card_holder_name'] = $order_info['payment_firstname'] . ' ' . $order_info['payment_lastname'];
        $data['email'] = $order_info['email'];
        $data['phone'] = $order_info['telephone'];
        $data['name'] = $this->config->get('config_name');
        $data['lang'] = $this->config->get('language_code');
        $data['return_url'] = $this->url->link('extension/razorpay/payment/razorpay' . $this->separator . 'callback', '', 'true');
        $data['version'] = $this->version;
        $data['oc_version'] = VERSION;

        //verify if 'hosted' checkout required and set related data
        $this->getMerchantPreferences($data);

        $data['api_url']    = $this->api->getBaseUrl();
        $data['cancel_url'] =  $this->url->link('checkout/checkout', '', 'true');

        return $this->load->view('extension/razorpay/payment/razorpay', $data);
	}

	private function get_order_creation_data($order_id)
    {
        $order = $this->model_checkout_order->getOrder($this->session->data['order_id']);

        $data = [
            'receipt'           => $order_id,
            'amount'            => $this->currency->format($order['total'], $order['currency_code'], $order['currency_value'], false) * 100,
            'currency'          => $order['currency_code'],
            'payment_capture'   => ($this->config->get('payment_razorpay_payment_action') === 'authorize') ? 0 : 1,
            // Bind the OpenCart order to the Razorpay order server-side so the
            // webhook handler never has to trust a client-supplied note.
            'notes'             => [
                'opencart_order_id' => $order_id
            ]
        ];

        return $data;
    }

    public function validate_non_subscription_products()
    {
        $nonSubscriptionProduct = array_filter($this->cart->getProducts(), function ($product)
        {
            return array_filter($product, function ($value, $key) {
                return $key == "subscription" and empty($value);
            }, ARRAY_FILTER_USE_BOTH);
        });
        if (empty($nonSubscriptionProduct) === false)
        {
            $this->log->write("Cart has subscription product and non subscription product");
            echo "<div class='alert alert-danger alert-dismissible'>You have a one-time payment product and a subscription payment product in your cart. Please remove one of the products from the cart to proceed.</div>";
            exit;
        }
    }

    private function get_subscription_order_creation_data($order_id)
    {
        $this->load->model('extension/razorpay/payment/razorpay');

        $order = $this->model_checkout_order->getOrder($order_id);
        $cartProducts = $this->cart->getProducts();

        $cart_id = array_key_first($cartProducts);
        $subscriptionPlanData = $cartProducts[$cart_id]["subscription"];
        $productId = $cartProducts[$cart_id]['product_id'];

        $planData = $this->model_extension_razorpay_payment_razorpay->getPlanBySubscriptionIdAndFrequencyAndProductId($subscriptionPlanData['subscription_plan_id'], $subscriptionPlanData['frequency'], $productId);

        $subscriptionData = [
            "customer_id"       => $this->getRazorpayCustomerData($order),
            "plan_id"           => $planData['plan_id'],
            "total_count"       => $planData['plan_bill_cycle'],
            "quantity"          => $cartProducts[$cart_id]['quantity'],
            "customer_notify"   => 0,
            "source"            => "opencart-subscription",
            "notes"             => [
                "source"            => "opencart-subscription",
                "merchant_order_id" => $order_id,
            ]
        ];

        if ($planData['plan_trial'])
        {
            $subscriptionData["start_at"] = strtotime("+{$planData['plan_trial']} days");
        }

        if ($planData['plan_addons'])
        {
            // The add-on currency is trusted only from the locally stored plan
            // or a validated Razorpay plan response, never storefront state.
            $planCurrency = $this->resolvePlanCurrency($planData);

            if (!$this->currency->has($planCurrency))
            {
                $this->log->write("Order creation failed: unsupported plan currency " . $planCurrency);
                echo "<div class='alert alert-danger alert-dismissible'>" . $this->language->get('text_plan_currency_error') . "</div>";
                exit;
            }

            $decimalPlace = $this->currency->getDecimalPlace($planCurrency);

            $item["item"] = [
                "name" => "Addon amount",
                "amount" => (int)round((float)$planData["plan_addons"] * pow(10, $decimalPlace)),
                "currency" => $planCurrency,
                "description" => "Addon amount"
            ];
            $subscriptionData["addons"][] = $item;
        }

        return ["subscriptionData" => $subscriptionData, "planData" => $planData];
    }

    private function resolvePlanCurrency($planData)
    {
        $planCurrency = strtoupper(trim((string)($planData['plan_currency'] ?? '')));

        if (preg_match('/^[A-Z]{3}$/', $planCurrency) === 1)
        {
            return $planCurrency;
        }

        // Plans created before plan_currency existed have no stored currency.
        // Ask Razorpay for the plan's own currency and cache the answer; the
        // storefront session currency is customer-controlled and never used.
        $planCurrencyCacheKey = 'razorpay.plan.currency.' . $planData['plan_id'];
        $cachedPlanCurrency = $this->cache->get($planCurrencyCacheKey);
        $cachedPlanCurrency = is_string($cachedPlanCurrency) ? strtoupper(trim($cachedPlanCurrency)) : '';

        if (preg_match('/^[A-Z]{3}$/', $cachedPlanCurrency) === 1)
        {
            return $cachedPlanCurrency;
        }

        // A plan that just failed is not looked up again on every attempt, so a
        // deleted plan or an API outage cannot turn the payment page into a
        // request amplifier against the merchant's Razorpay account. The time is
        // stored in the value because OpenCart 4.0's file cache ignores the TTL.
        $failureCacheKey = 'razorpay.plan.currency.miss.' . $planData['plan_id'];
        $failedAt = $this->cache->get($failureCacheKey);

        if (is_numeric($failedAt) and (time() - (int)$failedAt) < self::PLAN_CURRENCY_FAILURE_CACHE_TTL)
        {
            $this->planCurrencyUnavailable($planData['plan_id']);
        }

        try
        {
            $rzpPlan = $this->api->plan->fetch($planData['plan_id'])->toArray();
            $planCurrency = strtoupper(trim((string)($rzpPlan['item']['currency'] ?? '')));

            if (preg_match('/^[A-Z]{3}$/', $planCurrency) === 1)
            {
                $this->cache->set($planCurrencyCacheKey, $planCurrency, self::PLAN_CURRENCY_CACHE_TTL);

                return $planCurrency;
            }
        }
        catch (\Exception $e)
        {
            $this->log->write("Razorpay: could not fetch plan " . $planData['plan_id'] . " for addon currency: {$e->getMessage()}");
        }

        $this->cache->set($failureCacheKey, (string)time(), self::PLAN_CURRENCY_FAILURE_CACHE_TTL);

        $this->planCurrencyUnavailable($planData['plan_id']);
    }

    /**
     * Stops the checkout when the plan's currency cannot be established, so an
     * add-on is never billed in a currency the shopper can influence.
     */
    private function planCurrencyUnavailable($planId)
    {
        $this->log->write("Order creation failed: could not confirm currency of Razorpay plan " . $planId);
        echo "<div class='alert alert-danger alert-dismissible'>" . $this->language->get('text_plan_currency_error') . "</div>";
        exit;
    }

    public function callback()
    {
        $this->load->model('checkout/order');
        $this->load->model('extension/razorpay/payment/razorpay');

        $postData = $this->getKeyValueArray(file_get_contents('php://input'));

        if (isset($postData['razorpay_payment_id']) === true)
        {
            $razorpay_payment_id = preg_replace('/[^A-Za-z0-9_]/', '', (string)$postData['razorpay_payment_id']);
            $razorpay_signature = preg_replace('/[^a-f0-9]/i', '', (string)($postData['razorpay_signature'] ?? ''));
            $merchant_order_id = $this->session->data['order_id'];
            $isSubscriptionCallBack = false;

            if (array_key_exists("razorpay_subscription_order_id_" . $this->session->data['order_id'], $this->session->data))
            {
                $razorpay_subscription_id = $this->session->data["razorpay_subscription_order_id_" . $this->session->data['order_id']];
                $isSubscriptionCallBack = true;

                $attributes = array(
                    'razorpay_subscription_id'  => $razorpay_subscription_id,
                    'razorpay_payment_id'       => $razorpay_payment_id,
                    'razorpay_signature'        => $razorpay_signature
                );
            }
            else
            {
                $razorpay_order_id = $this->session->data["razorpay_order_id_" . $this->session->data['order_id']];
                $attributes = array(
                    'razorpay_order_id'     => $razorpay_order_id,
                    'razorpay_payment_id'   => $razorpay_payment_id,
                    'razorpay_signature'    => $razorpay_signature
                );
            }

            $order_info = $this->model_checkout_order->getOrder($merchant_order_id);
            $amount = $this->currency->format($order_info['total'], $order_info['currency_code'], $order_info['currency_value'], false) * 100;

            //validate Rzp signature
            try
            {
                $this->api->utility->verifyPaymentSignature($attributes);
                if ($isSubscriptionCallBack)
                {
                    $subscriptionData = $this->api->subscription->fetch($razorpay_subscription_id)->toArray();

                    $planData = $this->model_extension_razorpay_payment_razorpay->fetchRZPPlanById($subscriptionData['plan_id']);
                    $this->model_extension_razorpay_payment_razorpay->updateSubscription($subscriptionData, $razorpay_subscription_id);
                }

				if (VERSION >= '4.0.2.0') {
					if ($order_info['payment_method']['code'] === 'razorpay.razorpay' and
						$order_info['order_status_id'] === '0')
					{
						$this->model_checkout_order->addHistory($merchant_order_id, $this->config->get('payment_razorpay_order_status_id'), 'Payment Successful. Razorpay Payment Id:' . $razorpay_payment_id, true);
					}
				} else {
					if ($order_info['payment_code'] === 'razorpay' and
						$order_info['order_status_id'] === '0')
					{
						$this->model_checkout_order->addHistory($merchant_order_id, $this->config->get('payment_razorpay_order_status_id'), 'Payment Successful. Razorpay Payment Id:' . $razorpay_payment_id, true);
					}
				}
                $this->response->redirect($this->url->link('checkout/success', 'language=' . $this->config->get('config_language'), true));
            }
            catch (\Razorpay\Api\Errors\SignatureVerificationError $e)
            {
                // The payment id is unverified here. Keep it in the server log for merchant
                // debugging, but never write it to the order history or session, which are
                // rendered in the admin panel. Failure text stays fixed.
                $this->log->write('Razorpay payment callback failed for order ' . $merchant_order_id
                    . ' (payment id ' . $razorpay_payment_id . '): ' . $e->getMessage());

                $this->model_checkout_order->addHistory($merchant_order_id, 10, 'Payment Failed! Check Razorpay dashboard for details.');

                $this->session->data['error'] = 'Payment Failed! Check Razorpay dashboard for details.';
                $this->response->redirect($this->url->link('checkout/failure','language=' . $this->config->get('config_language'), true));
            }
        }
        else
        {
            if (isset($_POST['error']) === true)
            {
                $error = $_POST['error'];

                $message = 'An error occured. Description : ' . htmlspecialchars($error['description'], ENT_QUOTES, 'UTF-8') . '. Code : ' . htmlspecialchars($error['code'], ENT_QUOTES, 'UTF-8');

                if (isset($error['field']) === true) {
                    $message .= 'Field : ' . htmlspecialchars($error['field'], ENT_QUOTES, 'UTF-8');
                }
            }
            else
            {
                $message = 'An error occured. Please contact administrator for assistance';
            }

            $this->session->data['error'] = $message;
            $this->response->redirect($this->url->link('checkout/failure', 'language=' . $this->config->get('config_language'), true));
        }
    }


    public function webhook()
    {
        $post = file_get_contents('php://input');
        $data = json_decode($post, true);

        if (json_last_error() !== 0)
        {
            return;
        }

        $this->load->model('checkout/order');
        $enabled = $this->config->get('payment_razorpay_webhook_status');

        if (($enabled === '1') and
            (empty($data['event']) === false))
        {
            // Fail closed: a webhook is only trustworthy when its signature can be
            // verified. Without a stored secret no verification is possible, so the
            // event must not be processed at all.
            if (empty($this->config->get('payment_razorpay_webhook_secret')) === true)
            {
                $this->log->write('Razorpay webhook ignored: no webhook secret is configured, cannot verify signature');

                return;
            }

            if (isset($_SERVER['HTTP_X_RAZORPAY_SIGNATURE']) === true)
            {
                try
                {
                    $this->validateSignature($post, $_SERVER['HTTP_X_RAZORPAY_SIGNATURE']);
                }
                catch (\Razorpay\Api\Errors\SignatureVerificationError $e)
                {
                    $this->log->write($e->getMessage());
                    return;
                }

                switch ($data['event'])
                {
                    case self::PAYMENT_AUTHORIZED:
                        return $this->paymentAuthorized($data);

                    case self::PAYMENT_FAILED:
                        return $this->paymentFailed($data);

                    case self::ORDER_PAID:
                        return $this->orderPaid($data);

                    case self::SUBSCRIPTION_PAUSED:
                    case self::SUBSCRIPTION_RESUMED:
                    case self::SUBSCRIPTION_CANCELLED:
                        return $this->updateOcSubscriptionStatus($data);

                    case self::SUBSCRIPTION_CHARGED:
                        return $this->processSubscriptionCharged($data);

                    default:
                        return;
                }
            }
        }
    }

    /**
     * Handling order.paid event
     * @param array $data Webook Data
     */
    protected function orderPaid(array $data)
    {
        $merchant_order_id = 0;
        if (isset($data['payload']['payment']['entity']['notes']['opencart_order_id'])) {
            // reference_no (opencart_order_id) should be passed in payload
            $merchant_order_id = $data['payload']['payment']['entity']['notes']['opencart_order_id'];
        }
        $this->log->write('Order Paid Webhook received for order id : ' . $merchant_order_id);

        $payment_created_time = $data['payload']['payment']['entity']['created_at'];

        if (time() < ($payment_created_time + self::WEBHOOK_WAIT_TIME))
        {
            header('Status: 409 Webhook conflicts due to early execution.', true, self::HTTP_CONFLICT_STATUS);
            return;
        }

        // Do not process if order is subscription type
        if (isset($data['payload']['payment']['entity']['invoice_id']) === true)
        {
            $rzpInvoiceId   = $data['payload']['payment']['entity']['invoice_id'];
            $invoice        = $this->api->invoice->fetch($rzpInvoiceId);
            if (isset($invoice->subscription_id))
            {
                return;
            }
        }

        $razorpay_payment_id = $data['payload']['payment']['entity']['id'];

        if (isset($merchant_order_id) === true)
        {
            $order_info = $this->model_checkout_order->getOrder($merchant_order_id);
            if ($order_info['payment_method']['code'] === 'razorpay.razorpay' and
                ($order_info['order_status_id'] === '0') and
                $this->isPaymentForOrder($data, $order_info, $merchant_order_id, true))
            {
                $this->model_checkout_order->addHistory($merchant_order_id, $this->config->get('payment_razorpay_order_status_id'), 'Payment Successful. Razorpay Payment Id:' . $razorpay_payment_id);
                $this->log->write("order:$merchant_order_id updated by razorpay order.paid event");
            }
        }
    }

    /**
     * Handling payment.failed event
     * @param array $data Webook Data
     */
    protected function paymentFailed(array $data)
    {
        exit;
    }

    protected function paymentAuthorized(array $data)
    {
        if ($this->config->get('payment_razorpay_payment_action') === "capture")
        {
            return;
        }

        $merchant_order_id = 0;
        if (isset($data['payload']['payment']['entity']['notes']['opencart_order_id'])) {
            // reference_no (opencart_order_id) should be passed in payload
            $merchant_order_id = $data['payload']['payment']['entity']['notes']['opencart_order_id'];
        }
        $this->log->write('Payment Authorized Webhook received for order id : ' . $merchant_order_id);
        
        //verify if we need to consume it as late authorized
        $payment_created_time = $data['payload']['payment']['entity']['created_at'];

        if (time() < ($payment_created_time + self::WEBHOOK_WAIT_TIME))
        {
            header('Status: 409 Webhook conflicts due to early execution.', true, self::HTTP_CONFLICT_STATUS);
            return;
        }

        $razorpay_payment_id = $data['payload']['payment']['entity']['id'];

        //update the order
        if (isset($merchant_order_id) === true)
        {
            $order_info = $this->model_checkout_order->getOrder($merchant_order_id);
            
            if ($order_info['payment_method']['code'] === 'razorpay.razorpay' and
                $order_info['order_status_id'] === '0' and
                $this->isPaymentForOrder($data, $order_info, $merchant_order_id))
            {
                try {
                    $capture_amount = $this->currency->format($order_info['total'], $order_info['currency_code'], $order_info['currency_value'], false) * 100;
                    //fetch the payment
                    $payment = $this->api->payment->fetch($razorpay_payment_id);
                    //capture only if payment status is 'authorized'
                    if ($payment->status === 'authorized'
                        and $this->config->get('payment_razorpay_payment_action') === 'capture')
                    {
                        $payment->capture(
                            array(
                                'amount'    => $capture_amount,
                                'currency'  => $order_info['currency_code']
                            ));
                    }

                    //update the order status in store
                    $this->model_checkout_order->addHistory($merchant_order_id, $this->config->get('payment_razorpay_order_status_id'), 'Payment Successful. Razorpay Payment Id:' . $razorpay_payment_id);
                    $this->log->write("order:$merchant_order_id updated by razorpay payment.authorized event");
                }
                catch (\Razorpay\Api\Errors\Error $e)
                {
                    $this->log->write($e->getMessage());
                    return;
                }
            }
        }
    }

    /**
     * Verify that a signed webhook actually refers to the OpenCart order it claims.
     *
     * The order id is client-influenced (it travels through Razorpay checkout notes),
     * so before any order state change we bind the payment to the Razorpay order the
     * server created for this OpenCart order, and require that order to:
     *  - carry a receipt equal to this OpenCart order id, and
     *  - have been created for the expected amount and currency.
     *
     * We compare the Razorpay *order* amount rather than the payment amount, because
     * a single payment may legitimately differ from the order total once Razorpay
     * offers, partial payments or multiple attempts are involved. The Razorpay order
     * is the thing the server created from the OpenCart total, so it is the durable
     * binding.
     *
     * @param array<string, mixed> $data             decoded webhook payload
     * @param array<string, mixed> $order_info       OpenCart order
     * @param int|string           $merchant_order_id order id taken from the payload
     * @param bool                 $require_captured  also require the payment to be
     *                                                 captured and the Razorpay order paid
     *
     * @return bool true when the payment may be applied to the order
     */
    protected function isPaymentForOrder(array $data, array $order_info, $merchant_order_id, bool $require_captured = false): bool
    {
        $payment = $data['payload']['payment']['entity'] ?? [];

        // The order total is the source of truth; compute the expected Razorpay
        // amount exactly the way get_order_creation_data() does.
        $expected_amount = (int)round($this->currency->format(
            (float)$order_info['total'],
            $order_info['currency_code'],
            (float)$order_info['currency_value'],
            false
        ) * 100);

        // Without an order id there is nothing to bind the payment to, so we cannot
        // prove it belongs to this OpenCart order. Fail closed.
        if (isset($payment['order_id']) === false)
        {
            $this->log->write("order:$merchant_order_id not updated: webhook carries no Razorpay order id to verify");

            return false;
        }

        // order.paid must be backed by a payment that actually captured; otherwise a
        // webhook naming the shopper's own unpaid order would mark it paid.
        if ($require_captured === true and ($payment['status'] ?? '') !== 'captured')
        {
            $this->log->write("order:$merchant_order_id not updated: payment "
                . ($payment['id'] ?? '(no id)') . ' is ' . ($payment['status'] ?? 'missing status')
                . ', not captured');

            return false;
        }

        $razorpay_order_id = (string)$payment['order_id'];

        try
        {
            $rzp_order = $this->api->order->fetch($razorpay_order_id);
        }
        catch (\Razorpay\Api\Errors\Error $e)
        {
            // Fail closed: if the binding cannot be verified, do not credit the order.
            $this->log->write("order:$merchant_order_id not updated: could not verify Razorpay order $razorpay_order_id - " . $e->getMessage());

            return false;
        }

        // receipt is set server-side in get_order_creation_data(); a payment
        // belonging to a different OpenCart order cannot pass this.
        if ((string)$rzp_order['receipt'] !== (string)$merchant_order_id)
        {
            $this->log->write("order:$merchant_order_id not updated: Razorpay order $razorpay_order_id carries receipt "
                . $rzp_order['receipt'] . ', not this order');

            return false;
        }

        // The Razorpay order must have been created for the expected amount and
        // currency. This is the check that stops a small payment being applied to a
        // large order, and it survives offers because it reads the order, not the
        // payment.
        if ((int)$rzp_order['amount'] !== $expected_amount or
            (string)$rzp_order['currency'] !== $order_info['currency_code'])
        {
            $this->log->write("order:$merchant_order_id not updated: Razorpay order $razorpay_order_id is "
                . $rzp_order['amount'] . ' ' . $rzp_order['currency'] . ', order total is '
                . $expected_amount . ' ' . $order_info['currency_code']);

            return false;
        }

        // The Razorpay order itself must be paid, not merely created for the right
        // amount, before the OpenCart order is credited.
        if ($require_captured === true and (string)$rzp_order['status'] !== 'paid')
        {
            $this->log->write("order:$merchant_order_id not updated: Razorpay order $razorpay_order_id is "
                . $rzp_order['status'] . ', not paid');

            return false;
        }

        return true;
    }

    /**
     * @param $payloadRawData
     * @param $actualSignature
     */
    public function validateSignature($payloadRawData, $actualSignature)
    {
        $webhookSecret = $this->config->get('payment_razorpay_webhook_secret');

        // Fail closed: with no secret every payload can be forged, so an unverified
        // webhook is treated as a verification failure rather than trusted.
        if (empty($webhookSecret) === true)
        {
            throw new \Razorpay\Api\Errors\SignatureVerificationError('Webhook secret is not configured');
        }

        $this->api->utility->verifyWebhookSignature($payloadRawData, $actualSignature, $webhookSecret);

    }

    public function getMerchantPreferences(array &$preferences)
    {
        try
        {
            $apiPreferencesUrl = $this->api->getFullUrl('/v1/preferences?key_id=' . $this->api->getKey());
            $response = \Requests::get($apiPreferencesUrl);
        }
        catch (\Exception $e)
        {
            $this->log->write($e->getMessage());
            throw new \Exception($e->getMessage());
        }

        $preferences['is_hosted'] = false;

        if ($response->status_code === 200) {

            $jsonResponse = json_decode($response->body, true);

            $preferences['image'] = $jsonResponse['options']['image'];

            if (empty($jsonResponse['options']['redirect']) === false) {
                $preferences['is_hosted'] = $jsonResponse['options']['redirects'];
            }
        }

    }

    protected function getApiIntance()
    {
        return new Api($this->config->get('payment_razorpay_key_id'), $this->config->get('payment_razorpay_key_secret'));
    }

    /**
     * This line of code tells api that if a customer is already created,
     * return the created customer instead of throwing an exception
     * https://docs.razorpay.com/v1/page/customers-api
     * @param $order
     * @return void
     */
    protected function getRazorpayCustomerData($order)
    {
        try
        {
            $customerData = [
                'email'         => $order['email'],
                'name'          => $order['firstname'] . " " . $order['lastname'],
                'contact'       => $order['telephone'],
                'fail_existing' => 0
            ];

            $customerResponse = $this->api->customer->create($customerData);

            return $customerResponse->id;
        }
        catch (\Exception $e)
        {
            $this->log->write("Razopray exception Customer: {$e->getMessage()}");
            $this->session->data['error'] = $e->getMessage();
            echo "<div class='alert alert-danger alert-dismissible'> Something went wrong</div>";

            return;
        }
    }

    /**
     * Fetch subscription list
     */
    public function subscriptions()
    {
        if (!$this->customer->isLogged())
        {
            $this->session->data['redirect'] = $this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true);

            $this->response->redirect($this->url->link('account/login', '', true));
        }

        $this->load->language('extension/razorpay/payment/razorpay');
        $this->document->setTitle($this->language->get('heading_title'));

        $url = '';

        if (isset($this->request->get['page']))
        {
            $url .= '&page=' . $this->request->get['page'];
        }

        $data['breadcrumbs'] = array();

        $data['breadcrumbs'][] = array(
            'text' => $this->language->get('text_home'),
            'href' => $this->url->link('common/home')
        );

        $data['breadcrumbs'][] = array(
            'text' => $this->language->get('text_account'),
            'href' => $this->url->link('account/account', '', true)
        );

        $data['breadcrumbs'][] = array(
            'text' => $this->language->get('heading_title'),
            'href' => $this->url->link('extension/razorpay/payment/razorpay/subscriptions', $url, true)
        );

        if (isset($this->request->get['page']))
        {
            $page = (int)$this->request->get['page'];
        }
        else
        {
            $page = 1;
        }

        $this->load->model('extension/razorpay/payment/razorpay');
        $recurring_total = $this->model_extension_razorpay_payment_razorpay->getTotalOrderRecurring();
        $results = $this->model_extension_razorpay_payment_razorpay->getSubscriptionByUserId(($page - 1) * 10, 10);

        foreach ($results as $result)
        {
            $data['subscriptions'][] = [
                'id' => $result['entity_id'],
                'subscription_id' => $result['subscription_id'],
                'productName' => $result['productName'],
                'status' => ucfirst($result["status"]),
                'total_count' => $result["total_count"],
                'paid_count' => $result["paid_count"],
                'remaining_count' => $result["remaining_count"],
                'start_at' => isset($result['start_at']) ? date($this->language->get('date_format_short'), strtotime($result['start_at'])) : "",
                'end_at' => isset($result['start_at']) ? date($this->language->get('date_format_short'), strtotime($result['end_at'])) : "",
                'subscription_created_at' => isset($result['subscription_created_at']) ? date($this->language->get('date_format_short'), strtotime($result['subscription_created_at'])) : "",
                'next_charge_at' => isset($result['next_charge_at']) ? date($this->language->get('date_format_short'), strtotime($result['next_charge_at'])) : "",
                'view' => $this->url->link('extension/razorpay/payment/razorpay/info', "subscription_id={$result['subscription_id']}", true),
            ];
        }

        $pagination = new Pagination();
        $pagination->total = $recurring_total;
        $pagination->page = $page;
        $pagination->limit = 10;
        $pagination->text = $this->language->get('text_pagination');
        $pagination->url = $this->url->link('extension/razorpay/payment/razorpay/subscriptions', 'page={page}', true);
        $data['pagination'] = $pagination->render();

        $data['continue'] = $this->url->link('account/account', '', true);
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['column_right'] = $this->load->controller('common/column_right');
        $data['content_top'] = $this->load->controller('common/content_top');
        $data['content_bottom'] = $this->load->controller('common/content_bottom');
        $data['footer'] = $this->load->controller('common/footer');
        $data['header'] = $this->load->controller('common/header');

        return $this->response->setOutput($this->load->view('extension/razorpay/payment/razorpay_subscription/razorpay_subscription', $data));
    }

    /**
     * Subscription details
     * @return mixed
     */
    public function info()
    {
        if (!$this->customer->isLogged())
        {
            $this->session->data['redirect'] = $this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true);

            $this->response->redirect($this->url->link('account/login', '', true));
        }
        $this->load->language('extension/razorpay/payment/razorpay');

        if (!empty($this->request->get['subscription_id']))
        {
            $subscription_id = $this->request->get['subscription_id'];
        }
        else
        {
            $subscription_id = 0;
        }

        $this->load->model('extension/razorpay/payment/razorpay');

        // Ownership check: the query is scoped to the logged-in customer, so a
        // subscription_id belonging to another customer resolves to empty and
        // falls through to the not_found page below.
        $recurring_info = $this->model_extension_razorpay_payment_razorpay->getSubscriptionDetails($subscription_id, (int)$this->customer->getId());

        if(isset($this->session->data['error']))
        {
            $data['error'] = $this->session->data['error'];
            unset($this->session->data['error']);
        }

        if(isset($this->session->data['success']))
        {
            $data['success'] = $this->session->data['success'];
            unset($this->session->data['success']);
        }

        if (!empty($recurring_info))
        {
            $this->document->setTitle($this->language->get('text_heading_title_subscription'));

            $url = '';

            if (isset($this->request->get['page']))
            {
                $url .= '&page=' . $this->request->get['page'];
            }

            $data['breadcrumbs'] = array();

            $data['breadcrumbs'][] = array(
                'text' => $this->language->get('text_home'),
                'href' => $this->url->link('common/home'),
            );

            $data['breadcrumbs'][] = array(
                'text' => $this->language->get('text_account'),
                'href' => $this->url->link('account/account', '', true),
            );

            $data['breadcrumbs'][] = array(
                'text' => $this->language->get('heading_title'),
                'href' => $this->url->link('extension/razorpay/payment/razorpay/subscriptions', $url, true),
            );

            $data['breadcrumbs'][] = array(
                'text' => $this->language->get('text_heading_title_subscription'),
                'href' => $this->url->link('extension/razorpay/payment/razorpay/info', 'subscription_id=' . $subscription_id . $url, true),
            );
            $data['subscription_details'] = $recurring_info;

            $subscriptionInvoice = $this->api->invoice->all(['subscription_id' => $subscription_id])->toArray();
            $data["items"] = $subscriptionInvoice["items"];

            if ($recurring_info["status"] == "active")
            {
                $data['pauseurl'] = $this->url->link('extension/razorpay/payment/razorpay/pause', 'subscription_id=' . $subscription_id, true);
            }
            else if ($recurring_info["status"] == "paused")
            {
                $data['resumeurl'] = $this->url->link('extension/razorpay/payment/razorpay/resume', 'subscription_id=' . $subscription_id, true);
            }

            $data['cancelurl'] = $this->url->link('extension/razorpay/payment/razorpay/cancel', 'subscription_id=' . $subscription_id, true);

            $data["plan_data"] = $this->model_extension_razorpay_payment_razorpay->getProductBasedPlans($recurring_info["product_id"]);
            $data["updateUrl"] = $this->url->link('extension/razorpay/payment/razorpay/update');


            $data['column_left'] = $this->load->controller('common/column_left');
            $data['column_right'] = $this->load->controller('common/column_right');
            $data['content_top'] = $this->load->controller('common/content_top');
            $data['content_bottom'] = $this->load->controller('common/content_bottom');
            $data['footer'] = $this->load->controller('common/footer');
            $data['header'] = $this->load->controller('common/header');

            return $this->response->setOutput($this->load->view('extension/razorpay/payment/razorpay_subscription/razorpay_subscription_info', $data));
        }
        else
        {
            $this->document->setTitle($this->language->get('text_heading_title_subscription'));

            $data['breadcrumbs'] = array();

            $data['breadcrumbs'][] = array(
                'text' => $this->language->get('text_home'),
                'href' => $this->url->link('common/home')
            );

            $data['breadcrumbs'][] = array(
                'text' => $this->language->get('text_account'),
                'href' => $this->url->link('account/account', '', true)
            );

            $data['breadcrumbs'][] = array(
                'text' => $this->language->get('heading_title'),
                'href' => $this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true)
            );

            $data['breadcrumbs'][] = array(
                'text' => $this->language->get('text_heading_title_subscription'),
                'href' => $this->url->link('extension/razorpay/payment/razorpay/subscriptions/info', 'subscription_id=' . $subscription_id, true)
            );

            $data['continue'] = $this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true);

            $data['column_left'] = $this->load->controller('common/column_left');
            $data['column_right'] = $this->load->controller('common/column_right');
            $data['content_top'] = $this->load->controller('common/content_top');
            $data['content_bottom'] = $this->load->controller('common/content_bottom');
            $data['footer'] = $this->load->controller('common/footer');
            $data['header'] = $this->load->controller('common/header');

            return $this->response->setOutput($this->load->view('error/not_found', $data));
        }
    }

    /**
     * Resume subscription
     */
    public function resume()
    {
        if (!$this->customer->isLogged())
        {
            $this->session->data['redirect'] = $this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true);

            $this->response->redirect($this->url->link('account/login', '', true));
        }
        $this->load->language('extension/razorpay/payment/razorpay');

        if (!empty($this->request->get['subscription_id']))
        {
            $subscription_id = $this->request->get['subscription_id'];
        }
        else
        {
            $subscription_id = 0;
        }

        $this->load->model('extension/razorpay/payment/razorpay');

        if (!$this->customerOwnsSubscription($subscription_id))
        {
            $this->session->data['error'] = $this->language->get('text_error');

            return $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true));
        }

        try
        {
            $subscriptionData = $this->api->subscription->fetch($subscription_id)->resume(array('pause_at' => 'now'));

            $this->model_extension_razorpay_payment_razorpay->updateSubscriptionStatus($this->request->get['subscription_id'], $subscriptionData->status);

            $subscriptionData = $this->model_extension_razorpay_payment_razorpay->getSubscriptionById($subscription_id);

            $this->session->data['success'] = $this->language->get('subscription_resumed_message');

            return $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/info', 'subscription_id=' . $subscription_id, true));
        }
        catch (\Razorpay\Api\Errors\Error $e)
        {
            $this->log->write($e->getMessage());
            $this->session->data['error'] = ucfirst($e->getMessage());

            return  $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/info', 'subscription_id=' . $this->request->get['subscription_id'], true));
        }
    }

    /**
     * Pause subscription
     */
    public function pause()
    {
        if (!$this->customer->isLogged())
        {
            $this->session->data['redirect'] = $this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true);

            $this->response->redirect($this->url->link('account/login', '', true));
        }
        $this->load->language('extension/razorpay/payment/razorpay');

        if (!empty($this->request->get['subscription_id']))
        {
            $subscription_id = $this->request->get['subscription_id'];
        }
        else
        {
            $subscription_id = 0;
        }

        $this->load->model('extension/razorpay/payment/razorpay');

        if (!$this->customerOwnsSubscription($subscription_id))
        {
            $this->session->data['error'] = $this->language->get('text_error');

            return $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true));
        }

        try
        {
            $subscriptionData = $this->api->subscription->fetch($subscription_id)->pause(array('pause_at' => 'now'));

            $this->model_extension_razorpay_payment_razorpay->updateSubscriptionStatus($subscription_id, $subscriptionData->status);

            $subscriptionData = $this->model_extension_razorpay_payment_razorpay->getSubscriptionById($subscription_id);

            $this->session->data['success'] = $this->language->get('subscription_paused_message');

            return $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/info', 'subscription_id=' . $subscription_id, true));

        }
        catch (\Razorpay\Api\Errors\Error $e)
        {
            $this->log->write($e->getMessage());
            $this->session->data['error'] = ucfirst($e->getMessage());
            return  $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/info', 'subscription_id=' . $this->request->get['subscription_id'], true));
        }
    }

    /**
     * Cancel Subscription
     */
    public function cancel()
    {
        if (!$this->customer->isLogged())
        {
            $this->session->data['redirect'] = $this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true);

            $this->response->redirect($this->url->link('account/login', '', true));
        }
        $this->load->language('extension/razorpay/payment/razorpay');

        if (!empty($this->request->get['subscription_id']))
        {
            $subscription_id = $this->request->get['subscription_id'];
        }
        else
        {
            $subscription_id = 0;
        }
        $this->load->model('extension/razorpay/payment/razorpay');

        if (!$this->customerOwnsSubscription($subscription_id))
        {
            $this->session->data['error'] = $this->language->get('text_error');

            return $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/subscriptions', '', true));
        }

        try
        {
            $subscriptionData = $this->api->subscription->fetch($subscription_id)->cancel(array('cancel_at_cycle_end'=>0));

            $this->model_extension_razorpay_payment_razorpay->updateSubscriptionStatus($subscription_id,$subscriptionData->status, "user" );

            $subscriptionData = $this->model_extension_razorpay_payment_razorpay->getSubscriptionById($subscription_id);

            $this->session->data['success'] = $this->language->get('subscription_cancelled_message');

            return $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/info', 'subscription_id=' . $subscription_id, true));
        }
        catch(\Razorpay\Api\Errors\Error $e)
        {
            $this->log->write($e->getMessage());
            $this->session->data['error'] = ucfirst($e->getMessage());

            return  $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/info', 'subscription_id=' . $this->request->get['subscription_id'], true));
        }
    }

    /**
     * Update subscription
     */
    public function update()
    {
        // STRIX-14375: endpoint disabled.
        //
        // The subscription view templates were deleted in commit e971ed5
        // ("deleted razorpay subscriptions view files"), so no storefront page links
        // to this route any more. The method has no authentication and no ownership
        // check, so any anonymous caller could rewrite the plan and quantity of any
        // subscription in the merchant's Razorpay account and overwrite the local
        // oc_razorpay_subscriptions record.
        //
        // The route now fails closed. The original body is left in place so the
        // behaviour can be restored together with the views.
        http_response_code(404);

        exit;

        try
        {
            $postData = $this->getKeyValueArray(file_get_contents('php://input'));

            $this->load->language('extension/razorpay/payment/razorpay');
            $this->load->model('extension/razorpay/payment/razorpay');
            $planData = $this->model_extension_razorpay_payment_razorpay->fetchPlanByEntityId($postData["plan_entity_id"]);

            $planUpdateData['plan_id'] = $planData['plan_id'];

            if($postData['qty'])
            {
                $planUpdateData['quantity'] = $postData['qty'];
            }

            $this->api->subscription->fetch($postData["subscriptionId"])->update($planUpdateData)->toArray();

            //Update plan in razorpay subscription table
            $this->model_extension_razorpay_payment_razorpay->updateSubscriptionPlan($postData);

            $this->session->data['success'] = $this->language->get('subscription_updated_message');

            return $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/info', 'subscription_id=' . $postData['subscriptionId'], true));

        }
        catch(\Razorpay\Api\Errors\Error $e)
        {
            $this->log->write($e->getMessage());
            $this->session->data['error'] = ucfirst($e->getMessage());
            return  $this->response->redirect($this->url->link('extension/razorpay/payment/razorpay/info', 'subscription_id=' . $postData['subscriptionId'], true));
        }
    }

    /**
     * Handling subscription.paused, subscription.resumed, subscription.cancelled events
     * @param array $data Webook Data
     */
    protected function updateOcSubscriptionStatus($data)
    {
        $subscriptionId = $data['payload']['subscription']['entity']['id'];

        if (empty($subscriptionId) === false)
        {
            $merchant_order_id = $data['payload']['subscription']['entity']['notes']['merchant_order_id'];

            if(isset($merchant_order_id) === true)
            {
                switch ($data['event'])
                {
                    case 'subscription.paused':
                        $status = 'paused';
                        $oc_status = 2;
                        break;

                    case 'subscription.resumed':
                        $status = 'active';
                        $oc_status = 1;
                        break;

                    case 'subscription.cancelled':
                        $status = 'cancelled';
                        $oc_status = 3;
                        break;
                }

                $this->load->model('extension/razorpay/payment/razorpay');
                $rzpSubscription = $this->model_extension_razorpay_payment_razorpay->getSubscriptionById($subscriptionId);

                if($rzpSubscription['status'] != $status)
                {
                    $this->model_extension_razorpay_payment_razorpay->updateSubscriptionStatus($subscriptionId, $status, "Webhook" );
                    $this->log->write("Subscription ".$status." webhook event processed for Opencart OrderID (:" . $merchant_order_id . ")");
                }

                return;
            }
        }
    }

    /**
     * Handling subscription.charged event
     * @param array $data Webook Data
     */
    protected function processSubscriptionCharged($data)
    {
        $paymentId = $data['payload']['payment']['entity']['id'];
        $subscriptionId = $data['payload']['subscription']['entity']['id'];
        $merchant_order_id = $data['payload']['subscription']['entity']['notes']['merchant_order_id'];
        $webhookSource = $data['payload']['subscription']['entity']['source'];
        $amount = number_format($data['payload']['payment']['entity']['amount'] / 100, 4, ".", "");

        $this->load->model('extension/razorpay/payment/razorpay');

        // Process only if its from opencart subscription source
        if ($webhookSource == "opencart-subscription")
        {
            $subscription = $this->api->subscription->fetch($subscriptionId)->toArray();
            $rzpSubscription = $this->model_extension_razorpay_payment_razorpay->getSubscriptionById($subscriptionId);

            if ($subscription['paid_count'] == 1)
            {
                if (in_array($rzpSubscription['status'], ['created', 'authenticated']) and
                 $rzpSubscription['paid_count'] == 0)
                {
                    $this->model_extension_razorpay_payment_razorpay->updateSubscription($subscription, $subscriptionId);

                    $this->model_checkout_order->addHistory($merchant_order_id, $this->config->get('payment_razorpay_order_status_id'), trim("Subscription charged Successfully. Razorpay Payment Id:" . $paymentId));
                }

                return;
            }
            else
            {
                $this->log->write("Subscription charged webhook event initiated for Opencart OrderID (:" . $merchant_order_id . ")");

                // Creating OC Recurring Transaction
                $ocRecurringData = $this->model_extension_razorpay_payment_razorpay->getOCSubscriptionStatus($merchant_order_id);
                $this->model_extension_razorpay_payment_razorpay->addOCRecurringTransaction($ocRecurringData['order_recurring_id'], $subscriptionId, $amount, "success");

                // Update RZP Subscription and OC subscription
                $this->model_extension_razorpay_payment_razorpay->updateSubscription($subscription, $subscriptionId);

                $this->model_checkout_order->addHistory($merchant_order_id, $this->config->get('payment_razorpay_order_status_id'), trim("Subscription charged Successfully. Razorpay Payment Id:" . $paymentId));
                $this->log->write("Subscription charged webhook event finished for Opencart OrderID (:" . $merchant_order_id . ")");
                
                return;
            }
        }
    }

    /**
     * A subscription is actionable only if the local record belongs to the
     * logged-in customer. The Razorpay API holds no per-customer ACL, so the
     * ownership check must happen before any pause/resume/cancel call.
     *
     * @param string $subscriptionId
     */
    protected function customerOwnsSubscription($subscriptionId)
    {
        if (empty($subscriptionId) === true)
        {
            return false;
        }

        $subscription = $this->model_extension_razorpay_payment_razorpay->getSubscriptionById($subscriptionId);

        return !empty($subscription)
            && (int)$subscription['opencart_user_id'] === (int)$this->customer->getId();
    }

    protected function getKeyValueArray($inputString) {
		$postStr = explode("&", $inputString);
		$post = [];
		
		foreach ($postStr as $ele) {
			$row = explode("=", $ele);
			$key = isset($row[0]) ? $row[0] : "";
			$val = isset($row[1]) ? $row[1] : "";
			if ($row[0] !== "") 
			{
				$post[$key] = isset($val) ? $val : "";
			}
		}

		return $post;
	}
}
