<?php
/**
 * The WooCommerce payment button requests (includes/integrations/woocommerce/class-woocommerce-payment-button-ajax-handler.php):
 * wpec_wc_generate_button (the classic checkout) and wpec_wc_block_payment_button_data (the checkout block).
 *
 * Fixed after 2.5.6: they returned any order's button data (the total, and the order-received URL with the order key, which opens
 * the order's details) for the order ID in the request, protected only by a nonce printed on the checkout page for every visitor.
 * Now the order must be the one in the visitor's WooCommerce session, or the logged-in customer's own order.
 * WooCommerce is faked (phpunit/includes/woocommerce-fakes.php).
 */
class Test_WooCommerce_Button_Requests extends WPEC_Ajax_Test_Case {

	const MY_ORDER    = 1001;
	const OTHER_ORDER = 1002;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__ ) . '/includes/woocommerce-fakes.php';
	}

	public function set_up() {
		parent::set_up();
		WPEC_Test_Factory::update_settings(
			array(
				'is_live'           => 0,
				'sandbox_client_id' => 'test-client-id',
			)
		);
		WC_Order::$orders = array(
			self::MY_ORDER    => array(
				'total'       => '25.00',
				'currency'    => 'USD',
				'customer_id' => 0,
				'key'         => 'wc_order_MYSECRETKEY',
			),
			self::OTHER_ORDER => array(
				'total'       => '99.00',
				'currency'    => 'USD',
				'customer_id' => 0,
				'key'         => 'wc_order_OTHERSECRETKEY',
			),
		);
		WC()->session->data = array();
	}

	public function tear_down() {
		WC()->session->data = array();
		parent::tear_down();
	}

	public function button_requests() {
		return array(
			'classic checkout' => array( 'wpec_wc_generate_button' ),
			'checkout block'   => array( 'wpec_wc_block_payment_button_data' ),
		);
	}

	private function request( $action, $order_id, $nonce = null ) {
		return $this->send_ajax(
			array(
				'action'      => $action,
				'order_id'    => $order_id,
				'modal_title' => 'Pay',
				'nonce'       => null === $nonce ? wp_create_nonce( 'wpec-wc-render-button-nonce' ) : $nonce,
			)
		);
	}

	private function assert_rejected_without_order_data() {
		$response = $this->response();
		$this->assertFalse( $response['success'], 'Response: ' . $this->response_body );
		$this->assertStringNotContainsString( 'SECRETKEY', $this->response_body, 'No order key.' );
		$this->assertStringNotContainsString( '99', $this->response_body, 'No order total.' );
	}

	/**
	 * @dataProvider button_requests
	 */
	public function test_the_order_in_the_visitors_session_gets_its_button_data( $action ) {
		WC()->session->set( 'order_awaiting_payment', self::MY_ORDER );

		$this->request( $action, self::MY_ORDER );

		$this->assertTrue( $this->response()['success'], 'Response: ' . $this->response_body );
		$this->assertStringContainsString( 'wc_order_MYSECRETKEY', $this->response_body, 'The buyer gets their own order-received URL.' );
	}

	/**
	 * @dataProvider button_requests
	 */
	public function test_another_customers_order_is_rejected( $action ) {
		WC()->session->set( 'order_awaiting_payment', self::MY_ORDER );

		$this->request( $action, self::OTHER_ORDER );

		$this->assert_rejected_without_order_data();
	}

	/**
	 * @dataProvider button_requests
	 */
	public function test_an_order_is_rejected_for_a_visitor_without_an_order_in_their_session( $action ) {
		$this->request( $action, self::OTHER_ORDER );

		$this->assert_rejected_without_order_data();
	}

	public function test_the_checkout_blocks_draft_order_is_accepted() {
		WC()->session->set( 'store_api_draft_order', self::MY_ORDER );

		$this->request( 'wpec_wc_block_payment_button_data', self::MY_ORDER );

		$this->assertTrue( $this->response()['success'], 'Response: ' . $this->response_body );
	}

	/**
	 * @dataProvider button_requests
	 */
	public function test_a_logged_in_customers_own_order_is_accepted_and_another_users_is_rejected( $action ) {
		$customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		$other    = self::factory()->user->create( array( 'role' => 'customer' ) );
		WC_Order::$orders[ self::OTHER_ORDER ]['customer_id'] = $customer;

		wp_set_current_user( $customer );
		$this->request( $action, self::OTHER_ORDER );
		$this->assertTrue( $this->response()['success'], 'The customer\'s own order. Response: ' . $this->response_body );

		wp_set_current_user( $other );
		$this->request( $action, self::OTHER_ORDER );
		$this->assert_rejected_without_order_data();
	}

	/**
	 * @dataProvider button_requests
	 */
	public function test_an_order_that_does_not_exist_is_rejected( $action ) {
		WC()->session->set( 'order_awaiting_payment', 999999 );

		$this->request( $action, 999999 );

		$this->assertFalse( $this->response()['success'] );
	}

	/**
	 * @dataProvider button_requests
	 */
	public function test_a_wrong_nonce_is_rejected( $action ) {
		WC()->session->set( 'order_awaiting_payment', self::MY_ORDER );

		$this->request( $action, self::MY_ORDER, 'wrong' );

		$this->assertFalse( $this->response()['success'] );
		$this->assertStringContainsString( 'Nonce verification failed', $this->response()['message'] );
	}
}
