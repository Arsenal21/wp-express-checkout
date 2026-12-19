<?php
/**
 * The return from Stripe (Payment_Processor_Stripe, /?wpec_process_stripe_ipn=1&ref_id=<checkout session ID>).
 * The whole return is in the endpoint tests; this checks the duplicate check on its own.
 * Also the parts of the Stripe webhook that don't end the request: the signing secret setting and the lock per checkout session
 * (the webhook requests themselves are in the endpoint tests).
 */
class Test_Stripe_Return_Processing extends WP_UnitTestCase {

	/**
	 * An order like create_order() saves it: the session ID as the resource ID, the charge ID as the capture ID.
	 */
	private function create_stripe_order( $session_id, $charge_id ) {
		$order = \WP_Express_Checkout\Orders::create();
		$order->set_payment_gateway( 'stripe' );
		$order->set_resource_id( $session_id );
		$order->set_capture_id( $charge_id );
		$order->set_status( 'paid' );
		return $order;
	}

	public function test_a_session_with_an_order_is_processed() {
		//Fixed after 2.5.5: the check looked for the session ID in the capture ID, so opening the return URL again created another order.
		$this->create_stripe_order( 'cs_test_paid_1', 'ch_test_1' );

		$this->assertTrue( \WP_Express_Checkout\Payment_Processor_Stripe::check_if_checkout_session_processed( 'cs_test_paid_1' ) );
	}

	public function test_a_session_without_an_order_is_not_processed() {
		$this->create_stripe_order( 'cs_test_paid_1', 'ch_test_1' );

		$this->assertFalse( \WP_Express_Checkout\Payment_Processor_Stripe::check_if_checkout_session_processed( 'cs_test_other' ) );
		$this->assertFalse( \WP_Express_Checkout\Payment_Processor_Stripe::check_if_checkout_session_processed( 'ch_test_other' ) );
	}

	public function test_an_order_with_the_session_id_as_the_capture_id_is_also_found() {
		$this->create_stripe_order( 'something-else', 'cs_test_paid_2' );

		$this->assertTrue( \WP_Express_Checkout\Payment_Processor_Stripe::check_if_checkout_session_processed( 'cs_test_paid_2' ) );
	}

	public function test_the_order_id_of_a_session_is_found() {
		$order = $this->create_stripe_order( 'cs_test_paid_3', 'ch_test_3' );

		$this->assertSame( $order->get_id(), \WP_Express_Checkout\Payment_Processor_Stripe::get_checkout_session_order_id( 'cs_test_paid_3' ) );
		$this->assertSame( 0, \WP_Express_Checkout\Payment_Processor_Stripe::get_checkout_session_order_id( 'cs_test_other' ) );
	}

	// ---- The Stripe webhook ----

	public function test_the_webhook_is_off_until_the_signing_secret_of_the_current_mode_is_set() {
		WPEC_Test_Factory::update_settings( array( 'stripe_is_live' => 0, 'stripe_test_webhook_secret' => '', 'stripe_live_webhook_secret' => 'whsec_live' ) );
		$this->assertFalse( \WP_Express_Checkout\Payment_Processor_Stripe::is_webhook_enabled() );

		WPEC_Test_Factory::update_settings( array( 'stripe_test_webhook_secret' => ' whsec_test ' ) );
		$this->assertTrue( \WP_Express_Checkout\Payment_Processor_Stripe::is_webhook_enabled() );
		$this->assertSame( 'whsec_test', \WP_Express_Checkout\Payment_Processor_Stripe::get_webhook_signing_secret() );

		WPEC_Test_Factory::update_settings( array( 'stripe_is_live' => 1 ) );
		$this->assertSame( 'whsec_live', \WP_Express_Checkout\Payment_Processor_Stripe::get_webhook_signing_secret() );
	}

	public function test_only_one_request_gets_the_lock_of_a_session() {
		$processor = \WP_Express_Checkout\Payment_Processor_Stripe::class;

		$this->assertTrue( $processor::lock_checkout_session( 'cs_test_lock_1' ) );
		$this->assertFalse( $processor::lock_checkout_session( 'cs_test_lock_1' ), 'A second lock of the same session.' );
		$this->assertTrue( $processor::is_checkout_session_locked( 'cs_test_lock_1' ) );
		$this->assertTrue( $processor::lock_checkout_session( 'cs_test_lock_2' ), 'Another session has its own lock.' );

		$processor::unlock_checkout_session( 'cs_test_lock_1' );
		$this->assertFalse( $processor::is_checkout_session_locked( 'cs_test_lock_1' ) );
		$this->assertTrue( $processor::lock_checkout_session( 'cs_test_lock_1' ), 'The lock can be taken again after it is released.' );
	}

	public function test_a_lock_left_by_a_request_that_ended_is_taken_over() {
		global $wpdb;
		$processor = \WP_Express_Checkout\Payment_Processor_Stripe::class;
		$this->assertTrue( $processor::lock_checkout_session( 'cs_test_lock_3' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", (string) ( time() - 600 ), 'wpec_stripe_session_lock_' . md5( 'cs_test_lock_3' ) ) );

		$this->assertFalse( $processor::is_checkout_session_locked( 'cs_test_lock_3' ) );
		$this->assertTrue( $processor::lock_checkout_session( 'cs_test_lock_3' ) );
	}

	public function test_waiting_for_the_order_of_a_session_ends_when_the_lock_is_released() {
		$processor = \WP_Express_Checkout\Payment_Processor_Stripe::class;
		$this->create_stripe_order( 'cs_test_paid_4', 'ch_test_4' );

		$this->assertNotSame( 0, $processor::wait_for_checkout_session_order( 'cs_test_paid_4', 1 ) );
		$started = microtime( true );
		$this->assertSame( 0, $processor::wait_for_checkout_session_order( 'cs_test_no_order', 5 ) );
		$this->assertLessThan( 1, microtime( true ) - $started, 'No lock, so it stops after the first check.' );
	}
}
