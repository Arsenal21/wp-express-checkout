<?php
/**
 * Fakes of the WooCommerce functions and classes the WooCommerce payment button requests use: WC() (the session and the cart),
 * wc_get_order() and WC_Order. Loaded only by test-woocommerce-button-requests.php. WC_Payment_Gateway is not faked, so the
 * plugin's other WooCommerce code (the gateways) stays off.
 */

class WPEC_Test_WC_Session {
	public $data = array();

	public function get( $key, $default = null ) {
		return isset( $this->data[ $key ] ) ? $this->data[ $key ] : $default;
	}

	public function set( $key, $value ) {
		$this->data[ $key ] = $value;
	}
}

class WPEC_Test_WC_Cart {
	public function get_total() {
		return '<span class="amount">$25.00</span>';
	}
}

class WPEC_Test_WC {
	public $session;
	public $cart;

	public function __construct() {
		$this->session = new WPEC_Test_WC_Session();
		$this->cart    = new WPEC_Test_WC_Cart();
	}
}

$GLOBALS['wpec_test_wc'] = new WPEC_Test_WC();

function WC() {
	return $GLOBALS['wpec_test_wc'];
}

class WC_Order {
	/**
	 * The fake orders: order ID => array( 'total', 'currency', 'customer_id', 'key' ).
	 *
	 * @var array
	 */
	public static $orders = array();

	private $id;

	public function __construct( $id ) {
		if ( ! isset( self::$orders[ $id ] ) ) {
			throw new Exception( 'Invalid order.' );
		}
		$this->id = (int) $id;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_total() {
		return self::$orders[ $this->id ]['total'];
	}

	public function get_currency() {
		return self::$orders[ $this->id ]['currency'];
	}

	public function get_customer_id() {
		return self::$orders[ $this->id ]['customer_id'];
	}

	public function get_checkout_order_received_url() {
		return 'http://example.org/checkout/order-received/' . $this->id . '/?key=' . self::$orders[ $this->id ]['key'];
	}
}

function wc_get_order( $id ) {
	return isset( WC_Order::$orders[ $id ] ) ? new WC_Order( $id ) : false;
}
