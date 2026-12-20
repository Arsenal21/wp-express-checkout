<?php

namespace WP_Express_Checkout;

use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use WP_Express_Checkout\Debug\Logger;

/**
 * Process Stripe Checkout class
 */
class Payment_Processor_Stripe {

	/**
	 * @var array Shortcode transient data.
	 */
	private $trans = array();

	/**
	 * @var array The data came from initial ajax request.
	 */
	private $wpec_data = array();

	private StripeClient $stripe_client;

	/**
	 * The Stripe events the webhook processes (the endpoint in the Stripe Dashboard should send these).
	 */
	const WEBHOOK_EVENTS = array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded' );

	/**
	 * A session lock older than this (seconds) is left by a request that ended without releasing it, and can be taken over.
	 */
	const SESSION_LOCK_TIMEOUT = 600;

	/**
	 * The time a session lock was taken, from its value ("time:token").
	 */
	const LOCK_TIME_SQL = "CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED)";

	/**
	 * Stripe's limit for a metadata value (characters). A longer value would make the checkout session request fail.
	 */
	const METADATA_VALUE_MAX_LENGTH = 500;

	public function __construct() {
		add_action( 'init', array( $this, 'process_stripe_payment' ), 999 ); // Lower priority is important
		add_action( 'init', array( $this, 'process_stripe_webhook' ), 999 );
	}

	/**
	 * The webhook signing secret (whsec_...) for the current mode. The webhook is off while it is empty.
	 */
	public static function get_webhook_signing_secret() {
		$wpec = Main::get_instance();
		$key  = $wpec->get_setting( 'stripe_is_live' ) ? 'stripe_live_webhook_secret' : 'stripe_test_webhook_secret';
		return trim( (string) $wpec->get_setting( $key ) );
	}

	public static function is_webhook_enabled() {
		return '' !== self::get_webhook_signing_secret();
	}

	/**
	 * The URL to add as the webhook endpoint in the Stripe Dashboard.
	 */
	public static function get_webhook_url() {
		return add_query_arg( 'wpec_stripe_webhook', '1', site_url( '/' ) );
	}

	public function process_stripe_payment() {
		if ( ! isset( $_REQUEST["wpec_process_stripe_ipn"] ) ) {
			return;
		}

		$this->stripe_client = Utils::get_stripe_client();

		$ref_id = isset( $_GET["ref_id"] ) ? sanitize_text_field(wp_unslash($_GET["ref_id"])) : 0;

		$session_id = $ref_id;

		$this->trans = get_transient( 'wpec_checkout_session_' . $session_id );

		// Make sure fulfillment hasn't already been performed for this Checkout Session
		$order_id = self::get_checkout_session_order_id( $session_id );
		if ( $order_id ) {
			$this->show_processed_order( $order_id );
		}

		do_action('wpec_process_stripe_payment', $session_id, $this->trans);

		if ( is_array( $this->trans ) && isset( $this->trans['wpec_data'] ) ) {
			$this->wpec_data = $this->trans['wpec_data'];
		}

		// The webhook (or another return request) may be creating the order for this session at the same moment.
		if ( ! self::lock_checkout_session( $session_id ) ) {
			$order_id = self::wait_for_checkout_session_order( $session_id );
			if ( $order_id ) {
				$this->show_processed_order( $order_id );
			}
			wp_die( esc_html__( 'Your payment is being processed. You will receive an email when it is confirmed.', 'wp-express-checkout' ), '', array( 'response' => 200 ) );
		}
		$order_id = self::get_checkout_session_order_id( $session_id );
		if ( $order_id ) {
			// Created by the other request right before the lock was taken.
			$this->show_processed_order( $order_id );
		}

		try {
			$order_id = $this->process_checkout_session_and_create_order( $session_id );
		} catch ( \Exception $e ) {
			Logger::log( $e->getMessage() , false );
			wp_die( esc_html__('Error: Stripe payment data could not be processed!' , 'wp-express-checkout') );
		}

		$this->redirect_to_thank_you_page( $order_id );
	}

	/**
	 * The return request found an order already created for its session (a reload of the return page, or the webhook was first).
	 * With the webhook on, the webhook often creates the order before the buyer is back, so the buyer goes to that order's Thank You page.
	 */
	private function show_processed_order( $order_id ) {
		if ( self::is_webhook_enabled() ) {
			Logger::log( 'Stripe: the order for this checkout session was already created (order ID ' . $order_id . ').' );
			$this->redirect_to_thank_you_page( $order_id );
		}
		wp_die( esc_html__( 'The order has captured already!', 'wp-express-checkout' ) );
	}

	private function redirect_to_thank_you_page( $order_id ) {
		//Everything passed. Redirecting user to thank you page.
		$thank_you_url = isset($this->trans['thank_you_url']) ? $this->trans['thank_you_url'] : '';

		if ( wp_http_validate_url( $thank_you_url ) ) {
			$thank_you_url = add_query_arg(
				array(
					'order_id' => $order_id,
					'_wpnonce' => wp_create_nonce( 'thank_you_url' . $order_id ),
				),
				$thank_you_url
			);
			Logger::log( 'Redirecting to:' . $thank_you_url );
			Utils::redirect_to_url( $thank_you_url );
		} else {
			Logger::log( 'Error! Thank you page URL configuration is wrong in the plugin settings.', false );
			Logger::log( 'Redirecting to home page.' );
			Utils::redirect_to_url( site_url() );
		}
	}

	/**
	 * The Stripe webhook: site_url/?wpec_stripe_webhook=1 (see get_webhook_url()). Off while the webhook signing secret is empty.
	 *
	 * It creates the order when the buyer pays but doesn't come back to the success URL (closes the tab, loses the connection),
	 * and for a delayed payment method (SEPA Direct Debit, ...) when checkout.session.async_payment_succeeded arrives.
	 * The order is the same as the return from Stripe creates (create_order()); the return and the webhook use a lock per
	 * checkout session, and whichever comes second finds the order and doesn't create another one.
	 */
	public function process_stripe_webhook() {
		if ( ! isset( $_GET['wpec_stripe_webhook'] ) ) {
			return;
		}
		$secret = self::get_webhook_signing_secret();
		if ( '' === $secret ) {
			// The webhook is off.
			return;
		}

		Utils::load_stripe_sdk();
		$payload   = (string) file_get_contents( 'php://input' );
		$signature = isset( $_SERVER['HTTP_STRIPE_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_STRIPE_SIGNATURE'] ) ) : '';
		try {
			$event = \Stripe\Webhook::constructEvent( $payload, $signature, $secret );
		} catch ( \Exception $e ) {
			Logger::log( 'Stripe webhook: the request is rejected (' . $e->getMessage() . ').', false );
			self::send_webhook_response( 400, 'Invalid signature.' );
		}

		if ( ! in_array( $event->type, self::WEBHOOK_EVENTS, true ) ) {
			self::send_webhook_response( 200, 'Event type not used.' );
		}

		$session    = $event->data->object;
		$session_id = (string) $session->id;
		if ( 'payment' !== $session->mode ) {
			self::send_webhook_response( 200, 'Not a one-time payment session.' );
		}

		$this->trans = get_transient( 'wpec_checkout_session_' . $session_id );
		if ( is_array( $this->trans ) && isset( $this->trans['wpec_data'] ) ) {
			$this->wpec_data = $this->trans['wpec_data'];
		} elseif ( ! $this->load_checkout_session_data_from_metadata( $session ) ) {
			// Another site or app on the same Stripe account, or a session created before the metadata was added.
			self::send_webhook_response( 200, 'Not a checkout session of this site.' );
		}

		if ( 'paid' !== $session->payment_status ) {
			// A delayed payment method: checkout.session.async_payment_succeeded comes when it is paid.
			self::send_webhook_response( 200, 'Not paid yet.' );
		}

		if ( self::check_if_checkout_session_processed( $session_id ) ) {
			self::send_webhook_response( 200, 'The order is already created.' );
		}
		if ( ! self::lock_checkout_session( $session_id ) ) {
			if ( self::wait_for_checkout_session_order( $session_id ) ) {
				self::send_webhook_response( 200, 'The order is already created.' );
			}
			// Stripe sends the event again later.
			self::send_webhook_response( 409, 'The checkout session is being processed by another request.' );
		}
		if ( self::check_if_checkout_session_processed( $session_id ) ) {
			self::send_webhook_response( 200, 'The order is already created.' );
		}

		Logger::log( 'Stripe webhook: ' . $event->type . ' for checkout session ' . $session_id . '.' );
		$this->stripe_client = Utils::get_stripe_client();
		try {
			$order_id = $this->process_checkout_session_and_create_order( $session_id );
		} catch ( \Exception $e ) {
			Logger::log( 'Stripe webhook: ' . $e->getMessage(), false );
			// Stripe sends the event again later.
			self::send_webhook_response( 500, 'The order could not be created.' );
		}
		self::send_webhook_response( 200, 'Order ' . $order_id . ' created.' );
	}

	/**
	 * When the checkout session's transient is gone, the webhook takes the purchase data from the session's metadata
	 * (saved by the checkout session request).
	 *
	 * @return bool False if the session wasn't created by this site.
	 */
	private function load_checkout_session_data_from_metadata( $session ) {
		$metadata = isset( $session->metadata ) ? $session->metadata : array();
		$metadata = is_object( $metadata ) ? $metadata->toArray() : (array) $metadata;
		if ( empty( $metadata['wpec_product_id'] ) || ! isset( $metadata['wpec_price'] ) || ! isset( $metadata['wpec_site'] ) || site_url() !== $metadata['wpec_site'] ) {
			return false;
		}

		$this->trans     = array( 'price' => $metadata['wpec_price'] );
		$this->wpec_data = array( 'product_id' => (int) $metadata['wpec_product_id'] );
		if ( ! empty( $metadata['wpec_coupon_code'] ) ) {
			$this->wpec_data['couponCode'] = $metadata['wpec_coupon_code'];
		}
		if ( ! empty( $metadata['wpec_variations'] ) ) {
			$this->wpec_data['variations'] = array( 'applied' => json_decode( $metadata['wpec_variations'], true ) );
		}
		Logger::log( 'Stripe webhook: the checkout session transient is gone, the purchase data is taken from the session metadata.' );
		return true;
	}

	private static function send_webhook_response( $status, $message ) {
		status_header( $status );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $message );
		exit;
	}

	/**
	 * The checkout session metadata the webhook needs when the session's transient is gone. Only sent while the webhook is on.
	 * A value over Stripe's limit is left out (and logged), so it never makes the checkout session request fail;
	 * without the product ID or the price, the webhook ignores the session and the return from Stripe creates the order as before.
	 */
	public static function get_checkout_session_metadata( $product, $trans, $data ) {
		$metadata = array(
			'wpec_product_id' => (string) $product->get_id(),
			'wpec_site'       => site_url(),
		);
		if ( is_array( $trans ) && isset( $trans['price'] ) ) {
			$metadata['wpec_price'] = (string) self::get_order_item_price( $product, $trans, $data );
		}
		if ( ! empty( $data['couponCode'] ) ) {
			$metadata['wpec_coupon_code'] = (string) $data['couponCode'];
		}
		if ( ! empty( $data['variations']['applied'] ) ) {
			$metadata['wpec_variations'] = wp_json_encode( $data['variations']['applied'] );
		}

		foreach ( $metadata as $key => $value ) {
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
			if ( $length > self::METADATA_VALUE_MAX_LENGTH ) {
				Logger::log( 'Stripe: the checkout session metadata ' . $key . ' is left out, its value is ' . $length . ' characters (Stripe allows ' . self::METADATA_VALUE_MAX_LENGTH . ').', false );
				unset( $metadata[ $key ] );
			}
		}
		return $metadata;
	}

	public function process_checkout_session_and_create_order( $session_id ) {
		Logger::log( 'Processing Stripe Checkout Session.' );

		try {
			$expand_items = apply_filters('wpec_stripe_session_obj_expand_items', array(
				'payment_intent',
				'payment_intent.latest_charge',
				'line_items',
			));

			// Retrieve the Checkout Session from the API with line_items expanded
			$sess = $this->stripe_client->checkout->sessions->retrieve(
				$session_id,
				array(
					'expand' => $expand_items,
				)
			);

			if ( empty($sess) ) {
				// Can't find session.
				$error_msg = sprintf( "Error! Payment with ref_id %s (Stripe Session ID) can't be found. This script should be accessed by Stripe's webhook only.", $session_id );
				Logger::log( $error_msg, false );
				wp_die( esc_html( $error_msg ) );
			}

			// Check the Checkout Session's payment_status property
			// to determine if fulfillment should be performed
			if ( $sess->payment_status != 'paid' ) {
				if ( self::is_webhook_enabled() ) {
					// A delayed payment method (SEPA Direct Debit, ...) returns unpaid; the webhook creates the order when Stripe reports the payment.
					wp_die( esc_html__( 'Your payment is being processed. You will receive an email when it is confirmed.', 'wp-express-checkout' ), '', array( 'response' => 200 ) );
				}
				wp_die( esc_html__( "The payment for this order hasn't been paid already", 'wp-express-checkout' ) );
			}

		} catch ( ApiErrorException $e ) {
			throw new \Exception( esc_html($e->getMessage()) );
		}

		// process and save order details form ipn_data.
		return $this->create_order( $sess );
	}

	public function create_order( $session_object ) {
		$session_id                = $session_object->id;
		$transaction_status        = $session_object->status;
		$payment_status            = $session_object->payment_status;
		$currency = $session_object->currency;
		
		$currency = strtoupper($currency);

		$product_id = $this->wpec_data['product_id'];

		$pi_array = array();
		$charge_array = array();
		$pi = $session_object->payment_intent;
		if (!empty( $pi )){
			//converting the payment intent object to array
			$pi_array = json_decode( json_encode( $pi ), true );
			$charge_array = isset($pi_array['latest_charge']) ? $pi_array['latest_charge'] : array();
		}

		$charge_id = isset($charge_array['id']) ? $charge_array['id'] : '';

		/**
		 * Retrieve Customer info.
		 */
		$customer_details = array();
		if ( !empty($session_object->customer_details) ){
			$customer_details = json_decode(json_encode($session_object->customer_details), true);
		}

		$stripe_email = isset($customer_details['email']) ? $customer_details['email'] : '';
		$name = isset($customer_details['name']) ? $customer_details['name'] : '';
		$phone = isset($customer_details['phone']) ? $customer_details['phone'] : '';

		$last_name    = (strpos($name, ' ') === false) ? '' : preg_replace('#.*\s([\w-]*)$#', '$1', $name);
		$first_name   = trim(preg_replace('#' . $last_name . '#', '', $name));

		// Construct payer info array similar to PayPal
		$payer = array(
			'name'          => array(
				'given_name' => $first_name,
				'surname'    => $last_name,
			),
			'email_address' => $stripe_email,
			'phone'         => $phone,
		);

		$billing_address  = $this->get_billing_address_str( $customer_details );
		$shipping_address = $this->get_shipping_address_str( $pi_array );

		// $amount_received_in_cents = floatval( $pi_array['amount_received'] );

		// $total_received_amount = Utils::amount_from_cents( $amount_received_in_cents, $currency );
		// $create_time = $pi_array['created'];

		$total_shipping = 0;
		if ( isset( $session_object['total_details']['amount_shipping'] ) ) {
			$total_shipping_in_cents = $session_object['total_details']['amount_shipping'];
			$total_shipping          = Utils::amount_from_cents( $total_shipping_in_cents, $currency );
		}

		$total_tax = 0;
		if ( isset( $session_object['total_details']['amount_tax'] ) ) {
			$total_tax_in_cents = $session_object['total_details']['amount_tax'];
			$total_tax          = Utils::amount_from_cents( $total_tax_in_cents, $currency );
		}

		$line_item = isset( $session_object->line_items->data[0] ) ? $session_object->line_items->data[0] : null;

		$quantity             = $line_item['quantity'];
		$unit_amount_in_cents = $line_item['price']['unit_amount'];
		$unit_amount          = Utils::amount_from_cents( $unit_amount_in_cents, $currency );

		try {
			$order   = Orders::create();
			$product = Products::retrieve( $product_id );
		} catch ( \Exception $e ) {
			wp_die( esc_html($e->getMessage()) );
		}

		$order_id = $order->get_id();

		$item_name = $product->get_item_name();

		$txn_id      = $charge_id;
		$resource_id = $session_id;

		$price = $this->get_price($product, $this->trans, $this->wpec_data );

		$order->set_payment_gateway( 'stripe' );
		// translators: 1: Quantity, 2: Item name, 3: Transaction status.
		$order->set_description( sprintf( __( '%1$d %2$s - %3$s', 'wp-express-checkout' ), $quantity, $item_name, $transaction_status ) );
		$order->set_currency( $currency );
		$order->set_resource_id( $resource_id );
		$order->set_capture_id( $txn_id );
		$order->set_author_email( $stripe_email );

		$product_item_meta = array(
			'product_type' => $product->get_type(),
		);
		$order->add_item( Products::$products_slug, $item_name, $price, $quantity, $product_id, true, $product_item_meta );
		$order->add_data( 'state', $transaction_status );

		$order->add_data( 'payer', $payer );
		$order->add_data( 'billing_address', $billing_address );
		$order->add_data( 'shipping_address', $shipping_address );

		/**
		 * Runs after draft order created, but before adding items.
		 *
		 * @param Order $order     The order object.
		 * @param array $payment   The raw order data retrieved via API.
		 * @param array $wpec_data The purchase data generated on a client side.
		 */
		do_action( 'wpec_create_order', $order, $session_object, $this->wpec_data );

		if ( ! empty( $total_tax ) ) {
			$order->add_item( 'tax', __( 'Tax', 'wp-express-checkout' ), $total_tax );
		}

		if ( ! empty( $total_shipping ) ) {
			$order->add_item( 'shipping', __( 'Shipping', 'wp-express-checkout' ), $total_shipping );
		}

		$order->set_status( $payment_status );

		$product->update_stock_items( $quantity );

		$order->generate_search_index();

		// Send email to buyer if enabled.
		Emails::send_buyer_email( $order );

		// Send email to seller if needs.
		Emails::send_seller_email( $order );

		/**
		 * This is used for the followings:
		 * redeem_coupon
		 * set_download_limits
		 * handle_signup (wpemember)
		 *
		 * @param array $payment  The raw order data retrieved via API.
		 * @param int $order_id   The order id.
		 * @param int $product_id The purchased product id.
		 */
		do_action( 'wpec_payment_completed', $session_object, $order_id, $product_id );
		Logger::log( 'Payment processing completed' );

		return $order_id;
	}

	public function get_shipping_address_str( $pi_data ) {
		if ( ! isset( $pi_data['shipping']['address'] ) ) {
			return '';
		}

		$shipping_addr = isset( $pi_data['shipping']['address'] ) ? $pi_data['shipping']['address'] : array();

		return Utils::get_stripe_address_str_from_array( $shipping_addr );
	}

	public function get_billing_address_str( $customer_details ) {
		if ( ! isset( $customer_details['address'] ) ) {
			return '';
		}

		$bd_addr = isset( $customer_details['address'] ) ? $customer_details['address'] : array();

		return Utils::get_stripe_address_str_from_array( $bd_addr );
	}

	protected function get_price( $product, $trans, $data = array() ) {
		$price = self::get_order_item_price( $product, $trans, $data );

		return apply_filters('wpec_stripe_create_order_product_price', $price, $product);
	}

	/**
	 * The product's price for the order item (before the 'wpec_stripe_create_order_product_price' filter).
	 * Also saved in the checkout session's metadata, for the webhook when the session's transient is gone.
	 */
	public static function get_order_item_price( $product, $trans, $data = array() ) {
		$price = $trans['price'];
		if ( !empty( $trans['custom_amount'] ) ) {
			// custom amount enabled. let's take amount from JS data, but not less than allowed.
			$price = max( $product->get_meta('wpec_product_min_amount'), $data['orig_price'] );
		}

		return $price;
	}

	/*	public static function prepare_address_array( $address ) {
		$city         = isset( $address['city'] ) ? $address['city'] : '';
		$state        = isset( $address['state'] ) ? $address['state'] : '';
		$postal_code  = isset( $address['postal_code'] ) ? $address['postal_code'] : '';
		$country_code = isset( $address['country'] ) ? $address['country'] : '';
		// $country       = Utils::get_country_name_by_country_code( $country_code );
		$line1 = isset( $address['line1'] ) ? $address['line1'] : '';
		$line2 = isset( $address['line2'] ) ? $address['line2'] : '';

		return array(
			'address_line_1' => $line1,
			'address_line_2' => $line2,
			'admin_area_1'   => $state,
			'admin_area_2'   => $city,
			'postal_code'    => $postal_code,
			'country_code'   => $country_code,
		);
	}*/

	/*	private function get_payment_data() {
			$payment = array(
				'id'          => $this->transaction_id,
				'intent'      => 'CAPTURE',
				'status'      => $this->transaction_status,
				'create_time' => current_time( 'mysql' ),
				'update_time' => current_time( 'mysql' ),
				'address' => billing_address,
				'shipping_address' => shipping_address,
			);

			return $payment;
		}*/


	public static function check_if_checkout_session_processed( $session_id ) {
		return 0 !== self::get_checkout_session_order_id( $session_id );
	}

	/**
	 * The ID of the order created for a checkout session, or 0.
	 */
	public static function get_checkout_session_order_id( $session_id ) {
		// create_order() saves the checkout session ID as the order's resource ID (the capture ID is the charge ID).
		// The capture ID is checked too, in case an order was saved with the session ID there.
		$query = new \WP_Query( array(
			'post_type'      => 'ppdgorder',
			'post_status'    => 'any',
			'posts_per_page' => 1, // Only need to know if it exists
			'cache_results'  => false, // Asked again while another request may be creating the order.
			'meta_query'     => [
				'relation' => 'OR',
				[
					'key'   => 'wpec_order_resource_id',
					'value' => sanitize_text_field( $session_id ),
				],
				[
					'key'   => 'wpec_order_capture_id',
					'value' => sanitize_text_field( $session_id ),
				],
			],
			'fields'         => 'ids',
		) );

		return $query->have_posts() ? (int) $query->posts[0] : 0;
	}

	/**
	 * Takes the lock for a checkout session, so the return from Stripe and the webhook don't both create an order for it.
	 * The lock is a row in the options table: inserting it is atomic (the option name is a unique key), so only one request gets it.
	 * Its value is the time it was taken and a token of its owner ("time:token"); it is released at the end of the request,
	 * only if it still has the owner's value.
	 *
	 * @return string|false The lock's value (the owner's token), or false if another request holds the lock.
	 */
	public static function lock_checkout_session( $session_id ) {
		global $wpdb;
		$name = self::get_checkout_session_lock_name( $session_id );

		// A lock left by a request that ended without releasing it.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND " . self::LOCK_TIME_SQL . ' < %d', $name, time() - self::SESSION_LOCK_TIMEOUT ) );

		$value  = time() . ':' . wp_generate_password( 20, false );
		$locked = 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
		if ( ! $locked ) {
			return false;
		}
		register_shutdown_function( array( __CLASS__, 'unlock_checkout_session' ), $session_id, $value );
		return $value;
	}

	/**
	 * Releases a checkout session's lock, only if it still has the value its owner got from lock_checkout_session():
	 * a request that outlived the timeout doesn't delete the lock another request took over.
	 */
	public static function unlock_checkout_session( $session_id, $lock_value ) {
		global $wpdb;
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::get_checkout_session_lock_name( $session_id ),
				'option_value' => (string) $lock_value,
			)
		);
	}

	public static function is_checkout_session_locked( $session_id ) {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s AND " . self::LOCK_TIME_SQL . ' >= %d', self::get_checkout_session_lock_name( $session_id ), time() - self::SESSION_LOCK_TIMEOUT ) );
	}

	private static function get_checkout_session_lock_name( $session_id ) {
		return 'wpec_stripe_session_lock_' . md5( $session_id );
	}

	/**
	 * Waits for the request that holds a checkout session's lock to create the order.
	 *
	 * @return int The order ID, or 0 if there is no order after $seconds, or when the lock was released without an order.
	 */
	public static function wait_for_checkout_session_order( $session_id, $seconds = 10 ) {
		$waited = 0;
		while ( $waited < $seconds * 1000 ) {
			usleep( 250000 );
			$waited += 250;
			$order_id = self::get_checkout_session_order_id( $session_id );
			if ( $order_id ) {
				return $order_id;
			}
			if ( ! self::is_checkout_session_locked( $session_id ) ) {
				break;
			}
		}
		return self::get_checkout_session_order_id( $session_id );
	}
}
