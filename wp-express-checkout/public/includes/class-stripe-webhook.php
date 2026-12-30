<?php

namespace WP_Express_Checkout;

use WP_Express_Checkout\Debug\Logger;
use WP_Express_Checkout\Utils;

class Stripe_Webhook {

    public function __construct() {
        add_action('wp_ajax_wpec_check_stripe_webhooks', array($this, 'handle_check_stripe_webhooks'));
        add_action('wp_ajax_wpec_create_stripe_webhook', array($this, 'handle_create_stripe_webhook'));
        add_action('wp_ajax_wpec_delete_stripe_webhooks', array($this, 'handle_delete_stripe_webhooks'));
    }

    private function verify_admin_request() {
        $capability = Main::get_instance()->get_setting('access_permission');

        if (! current_user_can($capability)) {
            wp_send_json_error(
                array(
                    'message' => __('You do not have permission to manage Stripe webhooks.', 'wp-express-checkout'),
                )
            );
        }
    }

    public function handle_check_stripe_webhooks() {
        $this->verify_admin_request();

        // Nonce verification
        if (! check_ajax_referer('wpec-check-stripe-webhook', 'nonce', false)) {
            wp_send_json_error(
                array(
                    'message' => __('Nonce Verification Failed!',  'wp-express-checkout'),
                )
            );
        }

        $ret = array();
        foreach (array('live', 'test') as $mode) {
            $ret[$mode] = $this->check_webhook($mode);
        }

        wp_send_json_success($ret);
    }

    public function check_webhook($mode) {
        $webhook_id = Main::get_instance()->get_setting('stripe_' . $mode . '_webhook_id');

        $result = array(
            'status' => 'no',
            'msg' => '',
            'hidebtn' => false,
        );

        if (empty($webhook_id)) {
            if (self::get_webhook_signing_secret($mode) !== '') {
                $result['status'] = 'warning';
                $result['msg'] = __('A webhook signing secret is stored without a webhook ID. Use Delete Webhooks to turn it off, or Create Webhook to replace it.', 'wp-express-checkout');
                return $result;
            }
            $result['msg'] = __("No webhook found. Use the following Create Webhook button to create a new webhook automatically in your Stripe account.",  'wp-express-checkout' );
            return $result;
        }

        $secret_key = self::get_stripe_secret_key($mode);
        if (empty($secret_key)) {
            $result['msg'] = sprintf(__('Configure the Stripe secret key for %s mode first.', 'wp-express-checkout'), $mode);
            return $result;
        }

        $stripe = Utils::get_stripe_client($secret_key);

        try {
            $webhook = $stripe->webhookEndpoints->retrieve($webhook_id, array());

            // Logger::log_array_data($webhook);

            $status = isset($webhook->status) && ($webhook->status == 'enabled') ? 'yes' : 'no';

            if($status == 'yes'){
                $result['status'] = $status;
                $result['msg'] = __('Webhook exists. If you still have issues with webhooks, you can delete it and create again.',  'wp-express-checkout' );
                $result['hidebtn'] = true;
            } else {
                $result['status'] = 'warning';
                $result['msg'] = __('Webhook is disabled in Stripe. Re-enable it in your Stripe account to resume webhook delivery, or use Delete Webhooks to remove it.', 'wp-express-checkout');
                $result['hidebtn'] = true;
            }

        } catch (\Stripe\Exception\ApiErrorException $e) {
            if ($e->getStripeCode() === 'resource_missing') {
                $this->clear_webhook_settings($mode);
                $result['msg'] = __('Webhook no longer exists. Use the Create Webhook button to create a new one.', 'wp-express-checkout');
                return $result;
            }
            $msg = $e->getMessage();
            // Logger::log($msg, false);
            $result['msg'] = $msg;
        }

        return $result;
    }

    public function handle_create_stripe_webhook() {
        $this->verify_admin_request();

        $result = array(
            'status' => 'no',
            'msg' => '',
            'hidebtn' => false,
        );

        // Nonce verification
        if (! check_ajax_referer('wpec-create-stripe-webhook', 'nonce', false)) {
			$result['status'] = 'no';
			$result['msg']    = __( 'Nonce check failed. Please refresh page and try again.', 'wp-express-checkout' );
			wp_send_json( $result );
        }

        $mode = isset($_POST['mode']) ? sanitize_text_field($_POST['mode']) : 'test';
        if ( ! in_array( $mode, array( 'test', 'live' ) ) ) {
			// invalid mode specified.
			$result['status'] = 'no';
			$result['msg']    = __( 'Invalid mode specified', 'wp-express-checkout' );
			wp_send_json( $result );
		}

        // Check server-side too: the Create button can be submitted more than once.
        if (Main::get_instance()->get_setting('stripe_' . $mode . '_webhook_id')) {
            $existing = $this->check_webhook($mode);
            if (Main::get_instance()->get_setting('stripe_' . $mode . '_webhook_id')) {
                // Keep the existing endpoint on success or an inconclusive API error.
                wp_send_json($existing);
                return;
            }
        }

        $endpoint_url = self::get_endpoint_url();

		$protocol = wp_parse_url( $endpoint_url, PHP_URL_SCHEME );
		if ( $protocol !== 'https' ) {
			$result['status'] = 'no';
			$result['msg']    = __( 'Invalid webhook URL', 'wp-express-checkout' )  . ': ' . __( 'Note that the Stripe API requires your site to use HTTPS URLs. You must use an SSL certificate with HTTPS URLs to complete the setup of the stripe webhook and use it.', 'wp-express-checkout' );
			wp_send_json( $result );
		}

        $api_version = Utils::get_stripe_api_version();

        $secret_key = self::get_stripe_secret_key($mode);
        if (empty($secret_key)) {
            $result['msg'] = sprintf(__('Configure the Stripe secret key for %s mode first.', 'wp-express-checkout'), $mode);
            wp_send_json($result);
        }

        $stripe = Utils::get_stripe_client($secret_key);

        try {
            $endpoint = $stripe->webhookEndpoints->create(
                array(
                    'enabled_events' => self::allowed_stripe_webhook_events(),
                    'url' => $endpoint_url,
                    'api_version' => $api_version,
                )
            );

            // Logger::log_array_data($endpoint);

            $webhook_id = $endpoint->id;
            $webhook_secret = $endpoint->secret;

            Main::get_instance()->update_settings('stripe_' . $mode . '_webhook_id', $webhook_id);
            Main::get_instance()->update_settings('stripe_' . $mode . '_webhook_secret', $webhook_secret);

            $result['status'] = 'yes';
            $result['msg'] =  __( 'Webhook has been created', 'wp-express-checkout' );
            $result['hidebtn'] = true;

        } catch (\Stripe\Exception\ApiErrorException $e) {
            $msg = $e->getMessage();
            // Logger::log($e->getMessage(), false);
            $result['msg'] = $msg;
        }

        wp_send_json($result);
    }

    public function handle_delete_stripe_webhooks() {
        $this->verify_admin_request();

        if (! check_ajax_referer('wpec-delete-stripe-webhook', 'nonce', false)) {
			wp_send_json_error( 
                array(
                    'message' => __( 'Nonce check failed. Please refresh page and try again.', 'wp-express-checkout' ),
                ) 
            );
        }

        $failed_modes = array();
        foreach ( array( 'live', 'test' ) as $mode ) {
            if ( ! $this->delete_webhook( $mode ) ) {
                $failed_modes[] = $mode;
            }
        }

        if ( $failed_modes ) {
            wp_send_json_error( array(
                'message' => sprintf( __( 'Could not delete the Stripe webhook for: %s.', 'wp-express-checkout' ), implode( ', ', $failed_modes ) ),
            ) );
        }

        wp_send_json_success(
            array(
                'message' => __( 'Webhooks have been deleted.', 'wp-express-checkout' ),
            )
        );
    }

    public function delete_webhook($mode){
        $secret_key = self::get_stripe_secret_key($mode);

        $ppdg = Main::get_instance();
        $webhook_id = $ppdg->get_setting('stripe_' . $mode . '_webhook_id');
        if(empty($webhook_id)){
            $this->clear_webhook_settings($mode);
            return true;
        }

        if (empty($secret_key)) {
            Logger::log('Cannot delete ' . $mode . ' Stripe webhook without its secret key.', false);
            return false;
        }

        Logger::log('Deleting ' . $mode . ' stripe webhook of id: '. $webhook_id);

        $stripe = Utils::get_stripe_client($secret_key);

        try {
            $result = $stripe->webhookEndpoints->delete($webhook_id, array());

            // Logger::log_array_data($result);

            if ( empty($result->deleted) ){
                Logger::log('Webhook of id: '. $webhook_id . ' could not be deleted', false);
                return false;
            } else {
                $this->clear_webhook_settings($mode);
                return true;
            }

        } catch (\Stripe\Exception\ApiErrorException $e) {
            if ($e->getStripeCode() === 'resource_missing') {
                $this->clear_webhook_settings($mode);
                return true;
            }
            $msg = $e->getMessage();
            Logger::log('Webhook of id: '. $webhook_id . ' could not be deleted', false);
            Logger::log($msg, false);
            return false;
        }
    }

    private function clear_webhook_settings($mode) {
        Main::get_instance()->update_settings('stripe_' . $mode . '_webhook_id', '');
        Main::get_instance()->update_settings('stripe_' . $mode . '_webhook_secret', '');
    }

    public static function get_stripe_secret_key($mode) {
        if (strtolower($mode) == 'live') {
            $secret_key = Main::get_instance()->get_setting('stripe_live_secret_key');
        } else {
            $secret_key = Main::get_instance()->get_setting('stripe_test_secret_key');
        }

        return $secret_key;
    }

    public static function get_endpoint_url() {
        return add_query_arg( 'wpec_stripe_webhook_event', '1', home_url( '/' ) );
    }

    public static function allowed_stripe_webhook_events(){
        return apply_filters('wpec_allowed_stripe_webhook_events', 
            array( 
                'checkout.session.completed',
                'checkout.session.async_payment_succeeded' 
            )
        );
    }

    public static function get_webhook_signing_secret($mode = '') {
        $mode = sanitize_text_field($mode);
        if(empty($mode)) {
            $is_live = Main::get_instance()->get_setting( 'stripe_is_live' );
            
            $mode = !empty($is_live) ? 'live' : 'test';
        }

        return trim( (string) Main::get_instance()->get_setting( 'stripe_' . $mode . '_webhook_secret' ) );
	}

	public static function is_webhook_enabled() {
		return '' !== self::get_webhook_signing_secret();
	}

    public static function send_webhook_response( $status, $message ) {
        Logger::log( 'Webhook response: ' . $status . ' - ' . $message );
		status_header( $status );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $message );
		exit;
	}
}
