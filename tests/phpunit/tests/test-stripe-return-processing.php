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
		$this->assertFalse( \WP_Express_Checkout\Stripe_Webhook::is_webhook_enabled() );

		WPEC_Test_Factory::update_settings( array( 'stripe_test_webhook_secret' => '   ' ) );
		$this->assertFalse( \WP_Express_Checkout\Stripe_Webhook::is_webhook_enabled() );

		WPEC_Test_Factory::update_settings( array( 'stripe_test_webhook_secret' => ' whsec_test ' ) );
		$this->assertTrue( \WP_Express_Checkout\Stripe_Webhook::is_webhook_enabled() );
		$this->assertSame( 'whsec_test', \WP_Express_Checkout\Stripe_Webhook::get_webhook_signing_secret() );

		WPEC_Test_Factory::update_settings( array( 'stripe_is_live' => 1 ) );
		$this->assertSame( 'whsec_live', \WP_Express_Checkout\Stripe_Webhook::get_webhook_signing_secret() );
	}

	public function test_only_one_request_gets_the_lock_of_a_session() {
		$processor = \WP_Express_Checkout\Payment_Processor_Stripe::class;

		$lock_1 = $processor::lock_checkout_session( 'cs_test_lock_1' );
		$this->assertIsString( $lock_1 );
		$this->assertFalse( $processor::lock_checkout_session( 'cs_test_lock_1' ), 'A second lock of the same session.' );
		$this->assertTrue( $processor::is_checkout_session_locked( 'cs_test_lock_1' ) );
		$this->assertIsString( $processor::lock_checkout_session( 'cs_test_lock_2' ), 'Another session has its own lock.' );

		$processor::unlock_checkout_session( 'cs_test_lock_1', $lock_1 );
		$this->assertFalse( $processor::is_checkout_session_locked( 'cs_test_lock_1' ) );
		$this->assertIsString( $processor::lock_checkout_session( 'cs_test_lock_1' ), 'The lock can be taken again after it is released.' );
	}

	public function test_each_lock_has_its_own_token() {
		$processor = \WP_Express_Checkout\Payment_Processor_Stripe::class;

		$lock_1 = $processor::lock_checkout_session( 'cs_test_lock_5' );
		$processor::unlock_checkout_session( 'cs_test_lock_5', $lock_1 );
		$lock_2 = $processor::lock_checkout_session( 'cs_test_lock_5' );

		$this->assertMatchesRegularExpression( '/^\d+:[A-Za-z0-9]{20}$/', $lock_2 );
		$this->assertNotSame( $lock_1, $lock_2 );
		$this->assertSame( $lock_2, $this->lock_value( 'cs_test_lock_5' ) );
	}

	public function test_a_lock_left_by_a_request_that_ended_is_taken_over() {
		$processor = \WP_Express_Checkout\Payment_Processor_Stripe::class;
		$this->assertIsString( $processor::lock_checkout_session( 'cs_test_lock_3' ) );
		$this->set_lock_value( 'cs_test_lock_3', ( time() - 601 ) . ':oldownertoken0000000' );

		$this->assertFalse( $processor::is_checkout_session_locked( 'cs_test_lock_3' ) );
		$this->assertIsString( $processor::lock_checkout_session( 'cs_test_lock_3' ) );
	}

	public function test_a_lock_younger_than_ten_minutes_is_not_taken_over() {
		$processor = \WP_Express_Checkout\Payment_Processor_Stripe::class;
		$this->assertSame( 600, $processor::SESSION_LOCK_TIMEOUT );
		$this->assertIsString( $processor::lock_checkout_session( 'cs_test_lock_6' ) );
		$this->set_lock_value( 'cs_test_lock_6', ( time() - 590 ) . ':slowownertoken000000' );

		$this->assertTrue( $processor::is_checkout_session_locked( 'cs_test_lock_6' ) );
		$this->assertFalse( $processor::lock_checkout_session( 'cs_test_lock_6' ), 'A request that is still running keeps its lock.' );
	}

	public function test_the_old_owner_releasing_leaves_the_new_owners_lock_in_place() {
		//A request that outlived the timeout and ends after another request took its lock over.
		$processor = \WP_Express_Checkout\Payment_Processor_Stripe::class;
		$old_lock  = $processor::lock_checkout_session( 'cs_test_lock_7' );
		$this->assertIsString( $old_lock );
		$old_lock = ( time() - 601 ) . ':' . explode( ':', $old_lock )[1];
		$this->set_lock_value( 'cs_test_lock_7', $old_lock );
		$new_lock = $processor::lock_checkout_session( 'cs_test_lock_7' );
		$this->assertIsString( $new_lock, 'The new owner took the lock over.' );

		$processor::unlock_checkout_session( 'cs_test_lock_7', $old_lock );

		$this->assertSame( $new_lock, $this->lock_value( 'cs_test_lock_7' ), "The new owner's lock is still there." );
		$this->assertTrue( $processor::is_checkout_session_locked( 'cs_test_lock_7' ) );
		$this->assertFalse( $processor::lock_checkout_session( 'cs_test_lock_7' ) );

		$processor::unlock_checkout_session( 'cs_test_lock_7', $new_lock );
		$this->assertNull( $this->lock_value( 'cs_test_lock_7' ), 'The new owner releases it.' );
	}

	public function test_waiting_for_the_order_of_a_session_ends_when_the_lock_is_released() {
		$processor = \WP_Express_Checkout\Payment_Processor_Stripe::class;
		$this->create_stripe_order( 'cs_test_paid_4', 'ch_test_4' );

		$this->assertNotSame( 0, $processor::wait_for_checkout_session_order( 'cs_test_paid_4', 1 ) );
		$started = microtime( true );
		$this->assertSame( 0, $processor::wait_for_checkout_session_order( 'cs_test_no_order', 5 ) );
		$this->assertLessThan( 1, microtime( true ) - $started, 'No lock, so it stops after the first check.' );
	}

	private function lock_option_name( $session_id ) {
		return 'wpec_stripe_session_lock_' . md5( $session_id );
	}

	private function lock_value( $session_id ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->lock_option_name( $session_id ) ) );
	}

	private function set_lock_value( $session_id, $value ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $value, $this->lock_option_name( $session_id ) ) );
	}
}
