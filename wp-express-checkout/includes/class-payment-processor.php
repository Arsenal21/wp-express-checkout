<?php
/**
 * This class is used to process the payment after successful charge.
 *
 * Inserts the payment date to the orders menu
 * Sends notification emails.
 * Triggers after payment processed hook: wpec_payment_completed
 * Sends to Thank You page.
 */

namespace WP_Express_Checkout;

use Exception;
use WP_Express_Checkout\Debug\Logger;

/**
 * Process IPN class
 */
class Payment_Processor {

	/**
	 * The order meta with PayPal's capture response, while the capture is pending.
	 */
	const PENDING_PAYMENT_META_KEY = 'wpec_order_pending_payment';

	/**
	 * The class instance.
	 *
	 * @var Payment_Processor
	 */
	protected static $instance = null;

	/**
	 * Construct the instance.
	 */
	public function __construct() {}

	/**
	 * Retrieves the instance.
	 *
	 * @return Payment_Processor
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}


	/**
	 * Processes the payment after server-side capture. 
	 * Saves order data to the database. Sends notification emails.
	 * It also returns the response to the client side.
	 */
	public function wpec_server_side_process_payment($payment, $data) {

		if ( empty( $payment ) ) {
			// no payment data provided.
			$this->send_error( __( 'No payment data received.', 'wp-express-checkout' ), 3001 );
		}

		if ( empty( $data ) ) {
			// no order data provided.
			$this->send_error( __( 'No order data received.', 'wp-express-checkout' ), 3002 );
		}

		$this->check_status( $payment );

		// A COMPLETED PayPal order can have a capture that is PENDING (for example held for review, or waiting for the merchant to accept it) or DECLINED.
		$capture_status = $this->get_capture_status( $payment );
		if ( ! in_array( $capture_status, array( 'COMPLETED', 'PENDING' ), true ) ) {
			/* translators: %s is payment status */
			$this->send_error( sprintf( __( 'Payment is not approved. Status: %s', 'wp-express-checkout' ), esc_attr( $capture_status ) ), 3008 );
		}
		$is_pending = 'PENDING' === $capture_status;

		// Log debug (if enabled).
		Logger::log( 'Processing payment (server-side capture) ...' );

		// get item name.
		$item_name = $data['name'];
		$trans_name = 'wp-ppdg-' . sanitize_title_with_dashes( $item_name );
		$trans = get_transient( $trans_name );

		// Debugging purposes.
		// Logger::log( 'Transient name: ' . $trans_name );
		// Logger::log( 'Transient data: ' . print_r($trans, true) );
		// Logger::log( 'WPEC data: ' . print_r($data, true) );
		// Logger::log( 'Payment data: ' . print_r($payment, true) );

		// let's check if the payment matches transient data.
		if ( ! $trans ) {
			// no price set.
			$this->send_error( __( 'No transaction info found in transient.', 'wp-express-checkout' ), 3004 );
		}
		$price    = $this->get_price( $payment, $trans, $data );
		$quantity = $trans['quantity'];
		$tax      = $trans['tax'];
		$shipping = $trans['shipping'];
		$currency = $trans['currency'];
		$item_id  = $trans['product_id'];

		$wpec_plugin = Main::get_instance();

		if ( $trans['custom_quantity'] ) {
			// custom quantity enabled. let's take quantity from wpec data (or we can get from the paypal order/transaction).
			//$quantity = $this->get_quantity( $payment );
			$quantity = $data['quantity'];
		}
		
		if (isset($trans['shipping_per_quantity']) && !empty($trans['shipping_per_quantity'])) {
			// $product_args = array(...$trans);
			$product_args['quantity'] = $quantity;
			$product_args['shipping'] = $trans['shipping'];
			$product_args['shipping_per_quantity'] = $trans['shipping_per_quantity'];
			$shipping = Utils::get_total_shipping_cost( $product_args ); // Get the total shipping cost including per quantity shipping cost.
		}

		try {
			$order   = Orders::create();
			$product = Products::retrieve( $item_id );
		} catch ( Exception $exc ) {
			$this->send_error( $exc->getMessage(), $exc->getCode() );
		}

		// The name sent by the browser is only used to find the product's price data (the transient); the order gets the product's name.
		$item_name = $product->get_item_name();

		$order->set_payment_gateway( 'paypal' );
		/* translators: Order title: {Quantity} {Item name} - {Status} */
		$order->set_description( sprintf( __( '%1$d %2$s - %3$s', 'wp-express-checkout' ), $quantity, $item_name, $capture_status ) );
		$order->set_currency( $currency );
		$order->set_resource_id( $this->get_transaction_id( $payment ) );
		$order->set_capture_id( $this->get_capture_id( $payment ) );
		$order->set_author_email( $payment['payer']['email_address'] );

		$product_item_meta = array(
			'product_type' => $product->get_type(),
		);
		$order->add_item( Products::$products_slug, $item_name, $price, $quantity, $item_id, true, $product_item_meta );
		$order->add_data( 'state', $this->get_transaction_status( $payment ) );
		$order->add_data( 'payer', $payment['payer'] );

		if ( $trans['shipping_enable'] || $trans['shipping'] ) {
			//If the physical product checkbox is enabled or shipping cost is set; then add shipping address to the order.
			$order->add_data( 'shipping_address', $this->get_address( $payment ) );
		}

		/**
		 * Runs after draft order created, but before adding items.
		 *
		 * @param Order $order   The order object.
		 * @param array      $payment The raw order data retrieved via API.
		 * @param array      $data    The purchase data generated on a client side.
		 */
		do_action( 'wpec_create_order', $order, $payment, $data );

		if ( $tax ) {
			$item_tax_amount = $this->get_item_tax_amount( $order->get_total(), $quantity, $tax );
			$order->add_item( 'tax', __( 'Tax', 'wp-express-checkout' ), $item_tax_amount * $quantity );
		}
		if ( $shipping ) {
			$order->add_item( 'shipping', __( 'Shipping', 'wp-express-checkout' ), $shipping );
		}

		//Txn amount for server side capture.
		$txn_amt = $payment['purchase_units'][0]['payments']['captures'][0]['amount']['value'];
		$amount = Utils::round_price( floatval( $txn_amt ) );
		// check if amount paid is less than original price x quantity. This has better fault tolerant than checking for equal (=).
		if ( $amount < $order->get_total() ) {
			// payment amount mismatch. Amount paid is less.
			Logger::log( 'Error! Payment amount mismatch. Expected: ' . $order->get_total() . ', Received: ' . $amount, false );
			$this->send_error( __( 'Payment amount mismatch with the original price.', 'wp-express-checkout' ), 3005 );
		}

		// check if payment currency matches.
		$txn_currency = $payment['purchase_units'][0]['payments']['captures'][0]['amount']['currency_code'];
		if ( $txn_currency !== $currency ) {
			// payment currency mismatch.
			$this->send_error( __( 'Payment currency mismatch.', 'wp-express-checkout' ), 3006 );
		}

		// stock control.
		if ( $product->is_stock_control_enabled() && $product->get_stock_items() < $quantity ) {
			$this->send_error( __( 'There are not enough product items in stock.', 'wp-express-checkout' ), 3009 );
		}

		// If code execution got this far, it means everything is ok with payment
		// let's insert order.
		// Like a manual checkout order, an order with a pending capture waits for the admin to mark it as paid.
		$order->set_status( $is_pending ? 'pending' : 'paid' );

		$product->update_stock_items( $quantity );

		$order_id  = $order->get_id();

		$order->generate_search_index();

		if ( $is_pending ) {
			$pending_reason = $this->get_capture_status_reason( $payment );
			Logger::log( 'The PayPal capture ' . $this->get_capture_id( $payment ) . ' is pending (reason: ' . $pending_reason . '). The order stays pending, the buyer gets no email.' );

			// Keep the capture response: 'wpec_payment_completed' needs it when the admin marks the order as paid (see complete_pending_payment()).
			update_post_meta( $order_id, self::PENDING_PAYMENT_META_KEY, wp_slash( $payment ) );

			// Tell the seller that the order needs attention.
			Emails::send_seller_email( $order, $this->get_pending_payment_notice( $order, $pending_reason ) );
		} else {
			// Send email to buyer if enabled.
			Emails::send_buyer_email( $order );

			// Send email to seller if needs.
			Emails::send_seller_email( $order );

			// Trigger the action hook.
			do_action( 'wpec_payment_completed', $payment, $order_id, $item_id );
			Logger::log( 'Payment processing completed' );
		}

		$res = array();

		$thank_you_url = $trans['thank_you_url'];

		if ( wp_http_validate_url( $thank_you_url ) ) {
			$redirect_url = add_query_arg(
				array(
					'order_id' => $order_id,
					'_wpnonce' => wp_create_nonce( 'thank_you_url' . $order_id ),
				),
				$thank_you_url
			);
			$res['redirect_url'] = esc_url_raw( $redirect_url );
		} else {
			$this->send_error( __( 'Error! Thank you page URL configuration is wrong in the plugin settings.', 'wp-express-checkout' ), 3007 );
		}

		$this->send_response( $res );
	}

	/**
	 * Processes the payment on AJAX call.
	 */
	public function wpec_process_payment() {

		$payment = $this->get_payment_data();
		$data    = $this->get_order_data();

		if ( empty( $payment ) ) {
			// no payment data provided.
			$this->send_error( __( 'No payment data received.', 'wp-express-checkout' ), 3001 );
		}

		if ( empty( $data ) ) {
			// no order data provided.
			$this->send_error( __( 'No order data received.', 'wp-express-checkout' ), 3002 );
		}

		if ( ! check_ajax_referer( $data['id'] . $data['product_id'], 'nonce', false ) ) {
			$this->send_error( __( 'Error! Nonce value is missing in the URL or Nonce verification failed.', 'wp-express-checkout' ), 3003 );
		}

		/**
		 * Runs before processing anything.
		 *
		 *  Usage:
		 *  - prevalidate_free_checkout
		 *
		 * @param array $payment The raw order data retrieved via API.
		 * @param array $data    The purchase data generated on a client side.
		 */
		do_action('wpec_process_payment', $payment, $data);

		$this->check_status( $payment );

		// Log debug (if enabled).
		Logger::log( 'Received IPN. Processing payment ...' );

		// get item name.
		$item_name  = $this->get_item_name( $payment );
		$trans      = $this->get_transient_data( $payment );
		// let's check if the payment matches transient data.
		if ( ! $trans ) {
			// no price set.
			$this->send_error( __( 'No transaction info found in transient.', 'wp-express-checkout' ), 3004 );
		}
		$price    = $this->get_price( $payment, $trans, $data );
		$quantity = $trans['quantity'];
		$tax      = $trans['tax'];
		$shipping = $trans['shipping'];
		$currency = $trans['currency'];
		$item_id  = $trans['product_id'];

		$wpec_plugin = Main::get_instance();

		if ( $trans['custom_quantity'] ) {
			// custom quantity enabled. let's take quantity from PayPal results.
			$quantity = $this->get_quantity( $payment );
		}
		
		if (isset($trans['shipping_per_quantity']) && !empty($trans['shipping_per_quantity'])) {
			// $product_args = array(...$trans);
			$product_args['quantity'] = $quantity;
			$product_args['shipping'] = $trans['shipping'];
			$product_args['shipping_per_quantity'] = $trans['shipping_per_quantity'];
			$shipping = Utils::get_total_shipping_cost( $product_args ); // Get the total shipping cost including per quantity shipping cost.
		}

		try {
			$order   = Orders::create();
			$product = Products::retrieve( $item_id );
		} catch ( Exception $exc ) {
			$this->send_error( $exc->getMessage(), $exc->getCode() );
		}

		// The name sent by the browser is only used to find the product's price data (the transient); the order gets the product's name.
		$item_name = $product->get_item_name();

		$order->set_payment_gateway( 'paypal' );
		/* translators: Order title: {Quantity} {Item name} - {Status} */
		$order->set_description( sprintf( __( '%1$d %2$s - %3$s', 'wp-express-checkout' ), $quantity, $item_name, $this->get_transaction_status( $payment ) ) );
		$order->set_currency( $currency );
		$order->set_resource_id( $this->get_transaction_id( $payment ) );
		$order->set_capture_id( $this->get_capture_id( $payment ) );
		$order->set_author_email( $payment['payer']['email_address'] );

		$product_item_meta = array(
			'product_type' => $product->get_type(),
		);
		$order->add_item( Products::$products_slug, $item_name, $price, $quantity, $item_id, true, $product_item_meta );
		$order->add_data( 'state', $this->get_transaction_status( $payment ) );
		$order->add_data( 'payer', $payment['payer'] );

		if ( $trans['shipping_enable'] || $trans['shipping'] ) {
			$order->add_data( 'shipping_address', $this->get_address( $payment ) );
		}

		/**
		 * Runs after draft order created, but before adding items.
		 *
		 *  Usage:
		 *  - add_discount_to_order
		 *  - add_variations_to_order
		 *
		 * @param Order $order   The order object.
		 * @param array      $payment The raw order data retrieved via API.
		 * @param array      $data    The purchase data generated on a client side.
		 */
		do_action( 'wpec_create_order', $order, $payment, $data );

		if ( $tax ) {
			$item_tax_amount = $this->get_item_tax_amount( $order->get_total(), $quantity, $tax );
			$order->add_item( 'tax', __( 'Tax', 'wp-express-checkout' ), $item_tax_amount * $quantity );
		}
		if ( $shipping ) {
			$order->add_item( 'shipping', __( 'Shipping', 'wp-express-checkout' ), $shipping );
		}

		$amount = Utils::round_price( floatval( $this->get_total( $payment ) ) );
		// check if amount paid is less than original price x quantity. This has better fault tolerant than checking for equal (=).
		if ( $amount < $order->get_total() ) {
			// payment amount mismatch. Amount paid is less.
			Logger::log( 'Error! Payment amount mismatch. Expected: ' . $order->get_total() . ', Received: ' . $amount, false );

			// Delete the draft order as the payment is invalid.
			wp_delete_post( $order->get_id(), true );

			$this->send_error( __( 'Payment amount mismatch with the original price.', 'wp-express-checkout' ), 3005 );
		}

		// check if payment currency matches.
		if ( $this->get_currency( $payment ) !== $currency ) {
			// payment currency mismatch.
			$this->send_error( __( 'Payment currency mismatch.', 'wp-express-checkout' ), 3006 );
		}

		// stock control.
		if ( $product->is_stock_control_enabled() && $product->get_stock_items() < $quantity ) {
			$this->send_error( __( 'There are not enough product items in stock.', 'wp-express-checkout' ), 3009 );
		}

		// If code execution got this far, it means everything is ok with payment
		// let's insert order.
		$order_status = apply_filters( 'wpec_create_order_final_status', 'paid');

		$order->set_status( $order_status );

		$product->update_stock_items( $quantity );

		$order_id  = $order->get_id();

		$order->generate_search_index();

		// Send email to buyer if enabled.
		Emails::send_buyer_email( $order );

		// Send email to seller if needs.
		Emails::send_seller_email( $order );

		// Trigger the action hook.
		do_action( 'wpec_payment_completed', $payment, $order_id, $item_id );
		Logger::log( 'Payment processing completed' );

		$res = array();

		$thank_you_url = $trans['thank_you_url'];

		if ( wp_http_validate_url( $thank_you_url ) ) {
			$redirect_url = add_query_arg(
				array(
					'order_id' => $order_id,
					'_wpnonce' => wp_create_nonce( 'thank_you_url' . $order_id ),
				),
				$thank_you_url
			);
			$res['redirect_url'] = esc_url_raw( $redirect_url );
		} else {
			$this->send_error( __( 'Error! Thank you page URL configuration is wrong in the plugin settings.', 'wp-express-checkout' ), 3007 );
		}

		$this->send_response( $res );
	} // @codeCoverageIgnore

	/**
	 * Logs error message and sends it as a JSON response back to an Ajax request.
	 *
	 * @param string $msg  Message to encode as JSON, then print and die.
	 * @param string $code Error code for recognizing an error.
	 *
	 * @return never
	 */
	protected function send_error( $msg, $code ) {
		Logger::log( "Code $code - $msg", false );
		$this->send_response( $msg );
	} // @codeCoverageIgnore

	/**
	 * Logs error message and sends it as a JSON response back to an Ajax request.
	 *
	 * @param mixed $data Variable (usually an array or object) to encode as JSON, then print and die.
	 *
	 * @return never
	 */
	protected function send_response( $data ) {
		wp_send_json( $data );
	} // @codeCoverageIgnore

	/**
	 * Retrieves the payment data from AJAX POST request
	 *
	 * @return array
	 */
	protected function get_payment_data() {
		$payment = isset( $_POST['wp_ppdg_payment'] ) ? stripslashes_deep( $_POST['wp_ppdg_payment'] ) : array();
		// The buyer details (name, email, phone, address) come from the browser: keep text only.
		$payment = is_array( $payment ) ? map_deep( $payment, 'sanitize_text_field' ) : array();
		return $payment;
	}

	/**
	 * Retrieves the order data from AJAX POST request
	 *
	 * @return array
	 */
	protected function get_order_data() {
		$data = isset( $_POST['data'] ) ? stripslashes_deep( $_POST['data'] ) : array();
		return $data;
	}

	/**
	 * Filters the custom amount option.
	 *
	 * @param type $true
	 * @return bool
	 */
	public function is_custom_amount( $true ) {
		return !! $true;
	}

	/**
	 * Checks the payment status before processing.
	 *
	 * @param array $payment
	 */
	protected function check_status( $payment ) {
		$status = $this->get_transaction_status( $payment );
		if ( strtoupper( $status ) !== 'COMPLETED' ) {
			// payment is unsuccessful.
			/* translators: %s is payment status */
			$this->send_error( sprintf( __( 'Payment is not approved. Status: %s', 'wp-express-checkout' ), esc_attr($status) ), 3008 );
		}
	}

	/**
	 * Retrieves the item name from transaction data.
	 *
	 * @param array $payment
	 * @return string
	 */
	protected function get_item_name( $payment ) {
		return $payment['purchase_units'][0]['description'];
	}

	/**
	 * Retrieves transition name.
	 *
	 * @param array $payment
	 * @return string
	 */
	protected function get_transition_name( $payment ) {
		$item_name  = $this->get_item_name( $payment );
		$trans_name = 'wp-ppdg-' . sanitize_title_with_dashes( $item_name );

		return $trans_name;
	}

	/**
	 * Retrieves transition data.
	 *
	 * @param array $payment
	 * @return array
	 */
	protected function get_transient_data( $payment ) {
		return get_transient( $this->get_transition_name( $payment ) );
	}

	/**
	 * Retrieves peoduct queantity from transaction data.
	 *
	 * @param array $payment
	 * @return int
	 */
	protected function get_quantity( $payment ) {
		return $payment['purchase_units'][0]['items'][0]['quantity'];
	}

	/**
	 * Retrieves item price from transaction data.
	 *
	 * @param array $payment
	 * @param array $trans
	 *
	 * @return string
	 */
	protected function get_price( $payment, $trans, $data = array() ) {
		$price = $trans['price'];
		if ( $this->is_custom_amount( $trans['custom_amount'] ) ) {
			// custom amount enabled. let's take amount from JS data, but not
			// less then allowed.
			$product = get_post( $trans['product_id'] );
			$price   = max( $product->wpec_product_min_amount, $data['orig_price'] );
		}
		return $price;
	}

	/**
	 * Retrieves order total from transaction data.
	 *
	 * @param array $payment
	 * @return string
	 */
	protected function get_total( $payment ) {
		return $payment['purchase_units'][0]['amount']['value'];
	}

	/**
	 * Retrieves currency from transaction data.
	 *
	 * @param array $payment
	 * @return string
	 */
	protected function get_currency( $payment ) {
		return $payment['purchase_units'][0]['amount']['currency_code'];
	}

	/**
	 * Retrieves payer address from transaction data.
	 *
	 * @param array $payment
	 * @return string
	 */
	protected function get_address( $payment ) {
		$address = '';
		if ( ! empty( $payment['purchase_units'][0]['shipping']['address'] ) ) {
			$address = implode( ', ', (array) $payment['purchase_units'][0]['shipping']['address'] );
		}
		return $address;
	}

	/**
	 * Retrieves transaction id.
	 *
	 * @param array $payment
	 * @return string
	 */
	protected function get_transaction_id( $payment ) {
		return $payment['id'];
	}

	protected function get_capture_id( $payment ) {
		if(isset($payment["purchase_units"]) && is_array($payment["purchase_units"]) && sizeof($payment["purchase_units"])>0)
		{
			$purchase_unit_obj = $payment["purchase_units"][0];
			
			if(isset($purchase_unit_obj["payments"]))
			{
				if(isset($purchase_unit_obj["payments"]["captures"]) && is_array($purchase_unit_obj["payments"]["captures"]) && sizeof($purchase_unit_obj["payments"]["captures"])>0)
				{
					$capture_id=$purchase_unit_obj["payments"]["captures"][0]["id"];
					return $capture_id;
				}
			}
		}

		return "";
	}

	/**
	 * Retrieves the status of the PayPal capture (COMPLETED, PENDING, DECLINED...). The status of the PayPal order doesn't tell whether the money was received.
	 *
	 * @param array $payment
	 * @return string
	 */
	protected function get_capture_status( $payment ) {
		return isset( $payment['purchase_units'][0]['payments']['captures'][0]['status'] ) ? strtoupper( $payment['purchase_units'][0]['payments']['captures'][0]['status'] ) : '';
	}

	/**
	 * Retrieves the reason PayPal gives for a pending capture.
	 *
	 * @param array $payment
	 * @return string
	 */
	protected function get_capture_status_reason( $payment ) {
		return isset( $payment['purchase_units'][0]['payments']['captures'][0]['status_details']['reason'] ) ? $payment['purchase_units'][0]['payments']['captures'][0]['status_details']['reason'] : '';
	}

	/**
	 * The text for the seller about an order with a pending capture (at the top of the seller email).
	 *
	 * @param Order  $order
	 * @param string $reason The reason PayPal gives for the pending capture (can be empty).
	 * @return string
	 */
	protected function get_pending_payment_notice( $order, $reason ) {
		$notice = __( 'The PayPal payment for this order is pending. The order is not paid yet, and the buyer has not received the purchase email.', 'wp-express-checkout' );
		if ( '' !== $reason ) {
			/* translators: %s is the reason code PayPal gives, for example PENDING_REVIEW */
			$notice .= ' ' . sprintf( __( 'Reason given by PayPal: %s.', 'wp-express-checkout' ), sanitize_text_field( $reason ) );
		}
		/* translators: %s is the URL of the order in the admin area */
		$notice .= "\n\n" . sprintf( __( 'Check the payment in your PayPal account. When it is completed, open the order and click "Set Order as Paid & Send Email": %s', 'wp-express-checkout' ), admin_url( 'post.php?post=' . $order->get_id() . '&action=edit' ) );

		return $notice;
	}

	/**
	 * Completes an order that had a pending PayPal capture, after the admin has marked it as paid: runs 'wpec_payment_completed' with
	 * the capture response saved with the order (as PayPal sent it, so the status of its capture is still PENDING).
	 *
	 * Does nothing for other orders. The saved response is deleted first, so the action runs once even if the admin clicks twice.
	 *
	 * @param Order $order
	 * @return bool True if the action was run.
	 */
	public static function complete_pending_payment( $order ) {
		$order_id = $order->get_id();
		$payment  = get_post_meta( $order_id, self::PENDING_PAYMENT_META_KEY, true );

		if ( empty( $payment ) || ! delete_post_meta( $order_id, self::PENDING_PAYMENT_META_KEY ) ) {
			return false;
		}

		$product_item = $order->get_item( Products::$products_slug );
		$item_id      = isset( $product_item['post_id'] ) ? $product_item['post_id'] : 0;

		// Trigger the action hook.
		do_action( 'wpec_payment_completed', $payment, $order_id, $item_id );
		Logger::log( 'The order ' . $order_id . ' had a pending PayPal capture and is now marked as paid. Payment processing completed.' );

		return true;
	}

	/**
	 * Retrieves transaction status.
	 *
	 * @param array $payment
	 * @return string
	 */
	protected function get_transaction_status( $payment ) {
		return $payment['status'];
	}

	/**
	 * Retrieves the tax amount depending on the way the PayPal calcualtes it.
	 *
	 * For regular instant payments PayPal calculates it from the one item and
	 * then rounds, for subscriptions it calculates for a quantity and then rounds.
	 *
	 * This difference in approach creates a lot of difficulties in the total
	 * amount validation. This method allows override it.
	 *
	 * @param float $price
	 * @param int $quantity
	 * @param float $tax
	 * @return float
    */
	protected function get_item_tax_amount( $price, $quantity, $tax ) {
		return Utils::round_price( Utils::get_tax_amount( $price / $quantity, $tax ) );
	}


}
