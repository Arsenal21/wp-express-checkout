<?php
/** Stripe webhook management uses a fake SDK HTTP client; no requests reach Stripe. */
class Test_Stripe_Webhook_Management extends WPEC_Ajax_Test_Case {
	private $original_client;
	private $webhooks;

	public function set_up() {
		parent::set_up();
		\WP_Express_Checkout\Utils::load_stripe_sdk();
		$this->original_client = \Stripe\ApiRequestor::httpClient();
		$this->webhooks = new \WP_Express_Checkout\Stripe_Webhook();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		WPEC_Test_Factory::update_settings( array(
			'access_permission' => 'manage_options',
			'stripe_is_live' => 0,
			'stripe_test_secret_key' => 'sk_test_fake',
			'stripe_live_secret_key' => 'sk_live_fake',
			'stripe_test_webhook_id' => 'we_old',
			'stripe_test_webhook_secret' => 'whsec_old',
			'stripe_live_webhook_id' => 'we_live',
			'stripe_live_webhook_secret' => 'whsec_live',
		) );
		add_filter( 'home_url', function ( $url ) { return set_url_scheme( $url, 'https' ); } );
	}

	public function tear_down() {
		\Stripe\ApiRequestor::setHttpClient( $this->original_client );
		parent::tear_down();
	}

	private function expect_requests( $responses ) {
		$client = $this->createMock( \Stripe\HttpClient\ClientInterface::class );
		$client->expects( $this->exactly( count( $responses ) ) )->method( 'request' )->willReturnCallback(
			function ( $method, $url ) use ( &$responses ) {
				$next = array_shift( $responses );
				$this->assertSame( $next[0], $method );
				$this->assertSame( 'https://api.stripe.com/v1/webhook_endpoints' . $next[1], $url );
				return array( json_encode( $next[3] ), $next[2], array() );
			}
		);
		\Stripe\ApiRequestor::setHttpClient( $client );
	}

	private function setting( $name ) {
		return \WP_Express_Checkout\Main::get_instance()->get_setting( $name );
	}

	private function create_webhook() {
		$_POST = array( 'mode' => 'test' );
		$_REQUEST = array( 'nonce' => wp_create_nonce( 'wpec-create-stripe-webhook' ) );
		$this->run_request( array( $this->webhooks, 'handle_create_stripe_webhook' ) );
		return $this->response();
	}

	public function test_secret_without_id_can_be_deleted_in_either_mode_without_api_keys() {
		$this->expect_requests( array() );
		foreach ( array( 'test', 'live' ) as $mode ) {
			WPEC_Test_Factory::update_settings( array( 'stripe_' . $mode . '_webhook_id' => '', 'stripe_' . $mode . '_secret_key' => '' ) );
			$this->assertSame( 'warning', $this->webhooks->check_webhook( $mode )['status'] );
			$this->assertTrue( $this->webhooks->delete_webhook( $mode ) );
			$this->assertSame( '', $this->setting( 'stripe_' . $mode . '_webhook_secret' ) );
		}
		$this->assertFalse( \WP_Express_Checkout\Stripe_Webhook::is_webhook_enabled() );
	}

	public function test_create_keeps_an_enabled_endpoint() {
		$this->expect_requests( array( array( 'get', '/we_old', 200, array( 'id' => 'we_old', 'status' => 'enabled' ) ) ) );
		$this->assertSame( 'yes', $this->create_webhook()['status'] );
		$this->assertSame( 'whsec_old', $this->setting( 'stripe_test_webhook_secret' ) );
	}

	public function test_create_preserves_disabled_endpoint_and_hides_create_button() {
		$this->expect_requests( array(
			array( 'get', '/we_old', 200, array( 'id' => 'we_old', 'status' => 'disabled' ) ),
		) );
		$response = $this->create_webhook();
		$this->assertSame( 'warning', $response['status'] );
		$this->assertTrue( $response['hidebtn'] );
		$this->assertSame( 'we_old', $this->setting( 'stripe_test_webhook_id' ) );
		$this->assertSame( 'whsec_old', $this->setting( 'stripe_test_webhook_secret' ) );
		$this->assertSame( 'whsec_live', $this->setting( 'stripe_live_webhook_secret' ) );
	}

	public function test_disabled_endpoint_can_be_reenabled_with_existing_settings() {
		$this->expect_requests( array(
			array( 'get', '/we_old', 200, array( 'id' => 'we_old', 'status' => 'disabled' ) ),
			array( 'get', '/we_old', 200, array( 'id' => 'we_old', 'status' => 'enabled' ) ),
		) );
		$response = $this->webhooks->check_webhook( 'test' );
		$this->assertSame( 'warning', $response['status'] );
		$this->assertTrue( $response['hidebtn'] );
		$this->assertSame( 'we_old', $this->setting( 'stripe_test_webhook_id' ) );
		$this->assertSame( 'whsec_old', $this->setting( 'stripe_test_webhook_secret' ) );
		$response = $this->webhooks->check_webhook( 'test' );
		$this->assertSame( 'yes', $response['status'] );
		$this->assertTrue( $response['hidebtn'] );
		$this->assertSame( 'whsec_old', $this->setting( 'stripe_test_webhook_secret' ) );
	}

	public function test_explicit_delete_removes_enabled_and_disabled_endpoints_in_both_modes() {
		$this->expect_requests( array(
			array( 'get', '/we_live', 200, array( 'id' => 'we_live', 'status' => 'enabled' ) ),
			array( 'get', '/we_old', 200, array( 'id' => 'we_old', 'status' => 'disabled' ) ),
			array( 'delete', '/we_live', 200, array( 'id' => 'we_live', 'deleted' => true ) ),
			array( 'delete', '/we_old', 200, array( 'id' => 'we_old', 'deleted' => true ) ),
		) );
		$this->webhooks->check_webhook( 'live' );
		$this->webhooks->check_webhook( 'test' );
		$_REQUEST = array( 'nonce' => wp_create_nonce( 'wpec-delete-stripe-webhook' ) );
		$this->run_request( array( $this->webhooks, 'handle_delete_stripe_webhooks' ) );
		$this->assertTrue( $this->response()['success'] );
		foreach ( array( 'live', 'test' ) as $mode ) {
			$this->assertSame( '', $this->setting( 'stripe_' . $mode . '_webhook_id' ) );
			$this->assertSame( '', $this->setting( 'stripe_' . $mode . '_webhook_secret' ) );
		}
	}

	public function test_failed_explicit_deletion_preserves_settings() {
		$this->expect_requests( array(
			array( 'delete', '/we_old', 403, array( 'error' => array( 'type' => 'invalid_request_error', 'message' => 'Permission denied' ) ) ),
		) );
		$this->assertFalse( $this->webhooks->delete_webhook( 'test' ) );
		$this->assertSame( 'we_old', $this->setting( 'stripe_test_webhook_id' ) );
		$this->assertSame( 'whsec_old', $this->setting( 'stripe_test_webhook_secret' ) );
	}

	public function test_failed_retrieval_does_not_create_another_endpoint() {
		$this->expect_requests( array(
			array( 'get', '/we_old', 401, array( 'error' => array( 'type' => 'invalid_request_error', 'message' => 'Invalid API key' ) ) ),
		) );
		$this->assertSame( 'no', $this->create_webhook()['status'] );
		$this->assertSame( 'we_old', $this->setting( 'stripe_test_webhook_id' ) );
		$this->assertSame( 'whsec_old', $this->setting( 'stripe_test_webhook_secret' ) );
	}

	public function test_missing_endpoint_can_be_replaced() {
		$this->expect_requests( array(
			array( 'get', '/we_old', 404, array( 'error' => array( 'type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such webhook' ) ) ),
			array( 'post', '', 200, array( 'id' => 'we_new', 'secret' => 'whsec_new' ) ),
		) );
		$this->assertSame( 'yes', $this->create_webhook()['status'] );
		$this->assertSame( 'we_new', $this->setting( 'stripe_test_webhook_id' ) );
	}

	public function test_deleting_an_already_missing_endpoint_clears_settings() {
		$this->expect_requests( array(
			array( 'delete', '/we_old', 404, array( 'error' => array( 'type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such webhook' ) ) ),
		) );
		$this->assertTrue( $this->webhooks->delete_webhook( 'test' ) );
		$this->assertSame( '', $this->setting( 'stripe_test_webhook_id' ) );
		$this->assertSame( '', $this->setting( 'stripe_test_webhook_secret' ) );
	}
}
