<?php

namespace WP_Express_Checkout\Admin;

use Exception;
use WP_Express_Checkout\Emails;
use WP_Express_Checkout\Main;
use WP_Express_Checkout\Order_Tags_Html;
use WP_Express_Checkout\Orders;
use WP_Express_Checkout\Payment_Processor;
use WP_Express_Checkout\Products;
use WP_Express_Checkout\Utils;
use WP_Express_Checkout\Utils_Kses;
use WP_Express_Checkout\Variations;
use WP_Express_Checkout\Debug\Logger;
use WP_Post;

/**
 * Order page metaboxes
 *
 * @since 1.9.5
 */
class Orders_Meta_Boxes {

	var $WPECAdmin;
	var $WPEC_Main;

	public function __construct() {
		$this->WPECAdmin = Admin::get_instance();
		$this->WPEC_Main = Main::get_instance();

		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
		add_action( 'admin_menu', array( $this, 'remove_meta_boxes' ) );
		add_action( 'save_post_' . Orders::PTYPE, array( $this, 'save' ), 10, 3 );

		add_action( 'wp_ajax_wpec_order_action_resend_email', array( $this, 'resend_email_callback' ) );
		add_action( 'wp_ajax_wpec_order_action_reset_download_counts', array( $this, 'reset_download_counts_callback' ) );
		add_action( 'wp_ajax_wpec_order_action_payment_refund', array( $this, 'payment_refund_callback' ) );
		add_action( 'wp_ajax_wpec_add_order_note', array( $this, 'wpec_add_order_note_callback' ) );
		add_action( 'wp_ajax_wpec_delete_order_note', array( $this, 'wpec_delete_order_note_callback' ) );
		add_action( 'wp_ajax_wpec_get_order_product_by_id', array( $this, 'wpec_get_order_product_by_id_callback' ) );
		add_action( 'wp_ajax_wpec_order_action_set_paid_and_send_email', array( $this, 'set_paid_and_send_email_callback' ) );
	}

	public function add_meta_boxes() {
		if (Utils::is_order_edit_screen()) {
			add_meta_box( 'wpec_order_items', __( 'Order Summary', 'wp-express-checkout' ), array( $this, 'display_summary_meta_box' ), Orders::PTYPE, 'normal', 'high' );
			add_meta_box( 'wpec_order_details', __( 'Order Details', 'wp-express-checkout' ), array( $this, 'display_order_details_meta_box' ), Orders::PTYPE, 'normal', 'high' );
			add_meta_box( 'wpec_order_downloads', __( 'Order Downloads', 'wp-express-checkout' ), array( $this, 'display_downloads_meta_box' ), Orders::PTYPE, 'normal', 'high' );
			add_meta_box( 'wpec_order_actions', __( 'Order Actions', 'wp-express-checkout' ), array( $this, 'display_actions_meta_box' ), Orders::PTYPE, 'side', 'high' );
		} else {
			add_meta_box( 'wpec_new_order_details', __( 'New Order Details', 'wp-express-checkout' ), array( $this, 'display_new_order_details_meta_box' ), Orders::PTYPE, 'normal', 'high' );
		}

		add_meta_box( 'wpec_order_notes', __( 'Order Notes', 'wp-express-checkout' ), array( $this, 'display_notes_meta_box' ), Orders::PTYPE, 'side', 'low' );

		wp_enqueue_script( 'wpec-admin-scripts', WPEC_PLUGIN_URL . '/assets/js/admin.js', array(), WPEC_PLUGIN_VER, true );
		wp_localize_script( 'wpec-admin-scripts', 'wpecAdminSideVars', array(
			'ajaxurl' => get_admin_url() . 'admin-ajax.php',			
			'add_order_note_nonance' => wp_create_nonce('wpec_add_order_note_ajax_nonce'),
			'add_new_order_nonce' => wp_create_nonce('wpec_get_order_product_nonce'),
			'delete_order_note_nonance' => wp_create_nonce('wpec_delete_order_note_ajax_nonce'),
		) );
	}

	public function display_summary_meta_box( $post ) {
		global $post;

		try {
			$order = Orders::retrieve( $post->ID );
		} catch ( Exception $exc ) {
			return;
		}

		?>
		<style type="text/css">
			#admin-order-summary tbody td{
				padding-top: 10px;
				padding-bottom: 10px;
			}
			#admin-order-summary{
				margin-bottom: 20px;
			}
			#post-body-content{
				display: none;
			}
		</style>
		<?php

		$table = new Admin_Order_Summary_Table( $order );
		$table->show( array(
			'class' => 'widefat',
			'id' => 'admin-order-summary'
		) );
	}

    public function display_new_order_details_meta_box( $post ) {
	    $order_status_options = array(
		    'pending' => __('Pending', 'wp-express-checkout'),
		    'incomplete' => __('Incomplete', 'wp-express-checkout'),
		    'paid' => __('Paid', 'wp-express-checkout'),
            'refunded' => __('Refunded', 'wp-express-checkout'),
		);

		$transaction_id = 'admin_checkout_' . strtoupper( substr( sha1( time() . wp_rand( 0, 1000 ) ), 0, 20 ) );

	    ?>
        <table class="widefat" style="border: none">
            <tbody>
				<tr>
					<td><?php esc_html_e( 'Product', 'wp-express-checkout' ); ?>: </td>
					<td>
						<?php
						echo wp_kses(
							$this->get_product_select_html(),
							array_merge(
								Utils_Kses::wp_kses_select_tags(),
								array(
									'div' => array(
										'class'            => true,
										'data-placeholder' => true,
									),
								)
							)
						);
						?>
						<div id="wpec_new_order_product_description"></div>
						<div id="wpec_new_order_product_quantity"></div>
						<div id="wpec_new_order_product_variations"></div>
	                </td>
				</tr>
				<tr>
                    <td><?php esc_html_e( 'Transaction ID', 'wp-express-checkout' ); ?>: </td>
                    <td>
						<input type="text" name="wpec_order_capture_id" value="<?php echo esc_attr($transaction_id); ?>" size="40" readonly required>
					</td>
                </tr>
                <tr>
                    <td><?php esc_html_e( 'Status', 'wp-express-checkout' ); ?>: </td>
                    <td>
                        <select name="wpec_order_state">
                        <?php foreach ( $order_status_options as $status_value => $status_text ) { ?>
                            <option value="<?php echo esc_attr( $status_value ); ?>"><?php echo esc_html( $status_text ); ?></option>
                        <?php } ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('First Name', 'wp-express-checkout'); ?></td>
                    <td>
                        <input type="text" name="wpec_order_customer_first_name" value="" size="40">
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Last Name', 'wp-express-checkout'); ?></td>
                    <td>
                        <input type="text" name="wpec_order_customer_last_name" value="" size="40">
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Email Address', 'wp-express-checkout'); ?></td>
                    <td>
                        <input type="email" name="wpec_order_customer_email" value="" size="40" required>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Phone no.', 'wp-express-checkout'); ?></td>
                    <td>
                        <input type="text" name="wpec_order_customer_phone" value="" size="40">
                    </td>
                </tr>
                <tr>
                    <td>
                        <?php esc_html_e( 'Billing Address:', 'wp-express-checkout' ); ?>
                    </td>
                    <td>
                        <textarea name="wpec_order_customer_billing_address" rows="2" style="width: 100%"></textarea>
                    </td>
                </tr>
                <tr>
                    <td>
                        <?php esc_html_e( 'Shipping Address:', 'wp-express-checkout' ); ?>
                    </td>
                    <td>
                        <textarea name="wpec_order_customer_shipping_address" rows="2" style="width: 100%"></textarea>
                    </td>
                </tr>
            </tbody>
        </table>
	    <?php
    }

    public function display_order_details_meta_box( $post ) {
	    try {
		    $order = Orders::retrieve( $post->ID );
	    } catch ( Exception $exc ) {
		    return;
	    }

	    $payer = $order->get_data('payer');

	    $payer_first_name = '';
	    $payer_last_name  = '';
	    $payer_email      = '';
	    if ( $payer ) {
		    $payer_first_name = isset( $payer['name']['given_name'] ) ? sanitize_text_field( $payer['name']['given_name'] ) : '';
		    $payer_last_name  = isset( $payer['name']['surname'] ) ? sanitize_text_field( $payer['name']['surname'] ) : '';
		    $payer_email      = isset( $payer['email_address'] ) ? sanitize_email( $payer['email_address'] ) : '';
	    }

        $payer_phone = $order->get_phone();

	    $wp_username = '';
	    $wp_user = get_userdata( $order->get_author() );
	    if ( $wp_user ) {
		    $wp_username = $wp_user->user_login;
	    }

	    $ip_address       = ! empty( $order->get_ip_address() ) ? $order->get_ip_address() : __( 'N/A', 'wp-express-checkout' );

	    $billing_address  = $order->get_billing_address();
	    $shipping_address = $order->get_shipping_address();

	    $buyer_email_sent = get_post_meta( $order->get_id(), 'wpec_buyer_email_sent', true );
	    $buyer_email_sent = !empty($buyer_email_sent) ? $buyer_email_sent : __('No', 'wp-express-checkout');

	    $order_status_options = array(
		    'pending' => __('Pending', 'wp-express-checkout'),
		    'incomplete' => __('Incomplete', 'wp-express-checkout'),
		    'paid' => __('Paid', 'wp-express-checkout'),
            'refunded' => __('Refunded', 'wp-express-checkout'),
	    )

	    ?>
        <table class="widefat" style="border: none">
            <tbody>
                <tr>
                    <td><?php esc_html_e( 'Order ID', 'wp-express-checkout' ); ?>: </td>
                    <td><?php echo esc_attr($order->get_id()); ?></td>
                </tr>
                <tr>
                    <td><?php esc_html_e( 'Transaction ID', 'wp-express-checkout' ); ?>: </td>
                    <td><?php echo esc_attr($order->get_capture_id()); ?></td>
                </tr>
                <tr>
                    <td><?php esc_html_e( 'Order Time', 'wp-express-checkout' ); ?>: </td>
                    <td><?php echo esc_attr(get_post_time( 'F j, Y, g:i a', false, $order->get_id() )); ?></td>
                </tr>
                <tr>
                    <td><?php esc_html_e( 'Currency', 'wp-express-checkout' ); ?>: </td>
                    <td><?php echo esc_attr($order->get_currency()); ?></td>
                </tr>
                <?php if($order->get_refund_date()):?>
                <tr>
                    <th><?php esc_html_e( 'Refund Time', 'wp-express-checkout' ); ?>: </th>
                    <td><?php echo esc_attr($order->get_refund_date('F j, Y, g:i a')); ?></td>
                </tr>
                <?php endif;?>
                <tr>
                    <td><?php esc_html_e( 'Status', 'wp-express-checkout' ); ?>: </td>
                    <td>
                        <select name="wpec_order_state">
                        <?php foreach ($order_status_options as $status_value => $status_text) { ?>
                            <option value="<?php echo esc_attr( $status_value ); ?>" <?php echo ( $status_value == $order->get_status() ? 'selected' : '' ); ?> ><?php echo esc_html( $status_text ); ?></option>
                        <?php } ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('First Name', 'wp-express-checkout'); ?></td>
                    <td>
                        <input type="text" name="wpec_order_customer_first_name" value="<?php echo esc_attr($payer_first_name); ?>" size="40">
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Last Name', 'wp-express-checkout'); ?></td>
                    <td>
                        <input type="text" name="wpec_order_customer_last_name" value="<?php echo esc_attr($payer_last_name); ?>" size="40">
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Email Address', 'wp-express-checkout'); ?></td>
                    <td>
                        <input type="email" name="wpec_order_customer_email" value="<?php echo esc_attr($payer_email); ?>" size="40" required>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Phone no.', 'wp-express-checkout'); ?></td>
                    <td>
                        <input type="text" name="wpec_order_customer_phone" value="<?php echo esc_attr($payer_phone); ?>" size="40">
                    </td>
                </tr>
                <?php if (!empty($wp_username)) {?>
                    <tr>
                        <td>
                            <?php esc_html_e( 'WP Username', 'wp-express-checkout' ); ?>
                        </td>
                        <td><?php echo esc_attr($wp_username); ?></td>
                    </tr>
                <?php } ?>

                <?php if ( !empty($ip_address) ) { ?>
                    <tr>
                        <td><?php esc_html_e( 'IP Address', 'wp-express-checkout' ); ?></td>
                        <td><?php echo esc_attr($order->get_ip_address()); ?></td>
                    </tr>
                <?php } ?>

                <tr>
                    <td><?php esc_html_e( 'Buyer Email Sent?', 'wp-express-checkout' ); ?></td>
                    <td><?php echo esc_attr($buyer_email_sent); ?></td>
                </tr>

                <tr>
                    <td>
                        <?php esc_html_e( 'Billing Address:', 'wp-express-checkout' ); ?>
                    </td>
                    <td>
                        <textarea name="wpec_order_customer_billing_address" rows="2" style="width: 100%"><?php echo esc_attr($billing_address); ?></textarea>
                    </td>
                </tr>

                <tr>
                    <td>
                        <?php esc_html_e( 'Shipping Address:', 'wp-express-checkout' ); ?>
                    </td>
                    <td>
                        <textarea name="wpec_order_customer_shipping_address" rows="2" style="width: 100%"><?php echo esc_attr($shipping_address); ?></textarea>
                    </td>
                </tr>
            </tbody>
        </table>
        <p>
            <input type="submit" class="button button-primary" id="wpec_admin_update_order_details_submit" value="<?php esc_html_e( 'Update', 'wp-express-checkout' ); ?>" />
        </p>

	    <?php
    }

	public function display_downloads_meta_box( $post ) {
		global $post;

		$error_msg = __( 'There are no downloads for this order.', 'wp-express-checkout' );

		try {
			$order = Orders::retrieve( $post->ID );
		} catch ( Exception $exc ) {
			echo esc_html( $error_msg );
			return;
		}

		$renderer = new Order_Tags_Html( $order );

		$output = $renderer->download_link( array(
			'anchor_text' => '',
		) );

		$output = ! empty( $output ) ? $output : $error_msg;

		echo wp_kses_post( $output );
	}

	/**
	 * Displays the order status summary
	 *
	 * @param  WP_Post $post Post object
	 *
	 * @return void
	 */
	public function display_actions_meta_box( $post ){

		try {
			$order = Orders::retrieve( $post->ID );
			$is_manual_payment = strtolower($order->get_payment_gateway()) == 'manual_checkout' || stripos($order->get_capture_id(), 'manual') !== false;
			$is_admin_checkout = strpos($order->get_capture_id(), 'admin');
		} catch ( Exception $exc ) {
			return;
		}
		?>
		<ul>
			<li>
				<a class="button wpec-order-action" data-action="resend_email" data-order="<?php echo esc_attr( $order->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'resend-email' ) ); ?>" href="#">
					<span class="dashicons dashicons-email"></span>
					<span class="wpec-order-action-label">
						<?php esc_html_e( 'Resend Sale Notification Email', 'wp-express-checkout' ); ?>
					</span>
				</a>
			</li>
			<li>
				<a class="button wpec-order-action" data-action="reset_download_counts" data-order="<?php echo esc_attr( $order->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'reset-download-counts' ) ); ?>" href="#">
					<span class="dashicons dashicons-update"></span>
					<span class="wpec-order-action-label">
						<?php esc_html_e( 'Regenerate Download Permissions', 'wp-express-checkout' ); ?>
					</span>
				</a>
			</li>
            <?php if ( empty($is_manual_payment) && $is_admin_checkout === false) { // Don't show refund action button for manual payment or admin checkout?>
			<li>
				<?php if( $order->get_status()=="refunded" ){ ?>
					<div class="wpec-grey-box">
						<div class="wpec-order-action-txn-refunded-msg"><?php esc_html_e( 'Transaction Refunded', 'wp-express-checkout' ); ?></div>
					</div>
				<?php }else{ ?>
                    <?php if ($order->is_refundable()) { ?>
                    <a class="button wpec-order-action" data-action="payment_refund" data-order="<?php echo esc_attr( $order->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wpec-payment-refund' ) ); ?>" href="#">
                        <span class="dashicons dashicons-money"></span>
                        <span class="wpec-order-action-label">
                            <?php esc_html_e( 'Refund Transaction', 'wp-express-checkout' ); ?>
                        </span>
                    </a>
                    <?php } ?>
				<?php } ?>
			</li>
            <?php } ?>
			
			<?php if ( strtolower($order->get_status()) == 'pending' ) { // A manual checkout order, or a PayPal order with a pending capture ?>
			<li>
				<a class="button wpec-order-action" data-action="set_paid_and_send_email" data-order="<?php echo esc_attr( $order->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'set_paid_and_send_email' ) ); ?>" href="#">
					<span class="dashicons dashicons-yes-alt"></span>
					<span class="wpec-order-action-label">
						<?php esc_html_e( 'Set Order as Paid & Send Email', 'wp-express-checkout' ); ?>
					</span>
				</a>
			</li>
			<?php } ?>
		</ul>
		<?php

	}

	/**
	 * Displays the order notes box
	 * @param  object $post Wordpress Post object
	 * @return void
	 */
	function display_notes_meta_box ( $post ){

		try {
			$order = Orders::retrieve( $post->ID );
		} catch ( Exception $exc ) {
			return;
		}
		?>
		<style type="text/css">
			#wpec_order_note{
				width:100%;
				min-height: 70px;
			}
			.wpec-single-note{
				margin:20px 0;
			}
			.wpec-single-note p{
				margin:0;
				background: #d7cad3;
				color:#000;
				padding:10px 10px
			}
			.wpec-single-note .wpec-single-note-meta{
				color: #c0c4c7;
			}
			.wpec-single-note .wpec-single-note-meta span{
				border-bottom: 1px dotted #c0c4c7;				
			}
			.wpec-single-note .wpec-single-note-meta a{
				color:#a57178
			}
		</style>
		
		<div class="wpec-order-note-form">			
				<div><textarea id="wpec_order_note" name="wpec_order_note"></textarea></div>
				<input type="hidden" value="<?php echo esc_attr($post->ID); ?>" id="wpec_order_id" name="wpec_order_id" />
				<input type="submit" class="button" id="wpec_order_note_btn_submit"  value="<?php echo esc_html_e( 'Add', 'wp-express-checkout' ); ?>" />			
		</div>

		<div id="wpec-admin-order-notes">		
            <?php
            $order_notes = get_post_meta( $post->ID, 'wpec_order_notes', true );

			if(!is_array($order_notes))
			{
				$order_notes = array();
			}

            foreach ( $order_notes as $note ) {
                $admin_name  = get_userdata( $note['admin_id'] )->display_name;
                $date_time   = wp_date('F j, Y \a\t g:ia', $note['timestamp'] );
                $note_content = $note['content'];

				?>
				<div class="wpec-single-note" id="wpec_single_note_<?php echo esc_attr( $note['id'] ); ?>">
					<p><?php echo esc_html( $note_content ); ?></p>
					<div class="wpec-single-note-meta">
						<span title="Added by <?php echo esc_attr( $admin_name ); ?>">added on <?php echo esc_html( $date_time ); ?></span>
						<a href="#" class="wpec-delete-order-note" data-orderid="<?php echo esc_attr($post->ID); ?>" data-note-id="<?php echo esc_attr( $note['id'] ) ?>">Delete</a>
					</div>
				</div>
				<?php                
            }
            ?>        
		</div>
		<div class="clear"></div>
		<?php

	}

	public function save( $post_id, $post, $update ) {
		if ( ! isset( $_POST['action'] ) ) {
			// this is probably not edit or new post creation event.
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! isset( $post_id ) ) {
			return;
		}

		try {
			$order = Orders::retrieve( $post->ID );
            $order_data = $order->get_data();
			$payer = $order->get_data('payer');
			if (empty($payer)) {
				$payer = array(
					'name' => array(),
				);
			}

			if ( isset( $_POST['wpec_order_customer_email'] ) ) {
                $email_address = sanitize_email( wp_unslash($_POST['wpec_order_customer_email']) );

                $payer['email_address'] = $email_address;

				update_post_meta( $post_id, 'wpec_order_customer_email', $email_address );
			}

			if ( isset( $_POST['wpec_order_customer_phone'] ) ) {
				$payer['phone'] = sanitize_text_field( wp_unslash($_POST['wpec_order_customer_phone']) );
			}

            if ( isset($_POST['wpec_order_state']) ){
				update_post_meta( $post_id, 'wpec_order_state', sanitize_text_field( wp_unslash($_POST['wpec_order_state']) ) );
            }

            if ( isset($_POST['wpec_order_customer_first_name']) ){
                $payer['name']['given_name'] = sanitize_text_field( wp_unslash($_POST['wpec_order_customer_first_name']) );
            }

			if ( isset($_POST['wpec_order_customer_last_name']) ){
				$payer['name']['surname'] = sanitize_text_field( wp_unslash($_POST['wpec_order_customer_last_name']) );
			}

            if (isset($_POST['wpec_order_customer_billing_address'])){
                $billing_address = sanitize_text_field(wp_unslash($_POST['wpec_order_customer_billing_address']));

                $order_data['billing_address'] = $billing_address;
            }

			if (isset($_POST['wpec_order_customer_shipping_address'])){
				$shipping_address = sanitize_text_field(wp_unslash($_POST['wpec_order_customer_shipping_address']));

				$order_data['shipping_address'] = $shipping_address;
			}

			$order_data['payer'] = $payer;

            update_post_meta( $post_id, 'wpec_order_data', $order_data );

			if(Utils::is_order_edit_screen()){
				do_action('wpec_order_details_update', $post_id, $order_data);
			} else {
				if (isset($_POST['wpec_order_product_id']) && !empty($_POST['wpec_order_product_id'])){
					$order_product_id = (int) sanitize_text_field(wp_unslash($_POST['wpec_order_product_id']));
					$product = Products::retrieve($order_product_id);

					$quantity = isset($_POST['wpec_order_product_quantity']) ? (int) sanitize_text_field(wp_unslash($_POST['wpec_order_product_quantity'])) : 1;

					$item_name = $product->get_item_name();
					$item_price = $product->get_price();
					$txn_status = isset($_POST['wpec_order_state']) ? sanitize_text_field(wp_unslash($_POST['wpec_order_state'])) : 'pending';

					$order->set_payment_gateway( 'admin_checkout' );

					remove_action('save_post_' . Orders::PTYPE, array($this, 'save')); // To Prevent the infinite loop.
					/* translators: 1: quantity, 2: item name, 3: transaction status */
					$order->set_description( sprintf( __( '%1$d %2$s - %3$s', 'wp-express-checkout' ), $quantity, $item_name, $txn_status ) );
					add_action('save_post_' . Orders::PTYPE, array($this, 'save'));

					$product_item_meta = array(
						'product_type' => $product->get_type(),
					);
					$order->add_item( Products::$products_slug, $item_name, $item_price, $quantity, $order_product_id, true, $product_item_meta );
				
					if(isset($_POST['wpec_order_product_var'])){
						$applied_variations = $_POST['wpec_order_product_var'];
						Variations::add_variations_to_order($order, array(), array(
							'variations' => array(
								'applied' => $applied_variations,
							)
						));
					}

					$current_total = $order->get_total();

					$total_tax = Utils::get_tax_amount($current_total, $product->get_tax());
					if ( ! empty( $total_tax ) ) {
						$order->add_item( 'tax', __( 'Tax', 'wp-express-checkout' ), $total_tax );
					}

					$total_shipping = Utils::get_total_shipping_cost(
						array(
							'shipping' => $product->get_shipping(),
							'shipping_per_quantity' => $product->get_shipping_per_quantity(),
							'quantity' => $quantity,
						)
					);
					if ( ! empty( $total_shipping ) ) {
						$order->add_item( 'shipping', __( 'Shipping', 'wp-express-checkout' ), $total_shipping );
					}
				}

				if ( isset($_POST['wpec_order_capture_id']) ){
					$txn_id = sanitize_text_field( wp_unslash($_POST['wpec_order_capture_id']) );
					$order->set_capture_id($txn_id);
				}

				do_action('wpec_create_admin_order', $order);
			}

		} catch ( Exception $exc ) {
			return;
		}

	}

	public function remove_meta_boxes() {
		if(Utils::is_order_edit_screen()){
			remove_meta_box( 'submitdiv', Orders::PTYPE, 'side' );
		}

		remove_meta_box( 'slugdiv', Orders::PTYPE, 'normal' );
		remove_meta_box( 'authordiv', Orders::PTYPE, 'normal');
	}

	public function resend_email_callback() {

		check_ajax_referer( 'resend-email', 'nonce' );

		try {
			$order = Orders::retrieve( sanitize_text_field(wp_unslash($_POST['order']) ) );
		} catch ( Exception $exc ) {
			wp_send_json_error( $exc->getMessage() );
		}

		$response = Emails::send_buyer_email( $order );

		if ( ! $response ) {
			wp_send_json_error( __( 'Something went wrong, email is not sent!', 'wp-express-checkout' ) );
		}

		wp_send_json_success( __( 'Email successfully sent!', 'wp-express-checkout' ) );
	}

	public function payment_refund_callback()
	{
		check_ajax_referer( 'wpec-payment-refund', 'nonce' );

		try {
			$order = Orders::retrieve( sanitize_text_field(wp_unslash($_POST['order']) ) );
		} catch ( Exception $exc ) {
			wp_send_json_error( $exc->getMessage() );
		}

		$response = Orders::refund( $order );		
		
		if(is_wp_error($response) ){
				wp_send_json_error( $response->get_error_message() );
		}		

		wp_send_json_success( __( 'Order refunded successfully!', 'wp-express-checkout' ) );
	}

	public function set_paid_and_send_email_callback(){

		check_ajax_referer( 'set_paid_and_send_email', 'nonce' );

		try {
			$order = Orders::retrieve( sanitize_text_field(wp_unslash($_POST['order'])) );

		} catch ( Exception $exc ) {
			wp_send_json_error( $exc->getMessage() );
		}
		
		Logger::log( "Setting order status to 'paid'." );
		$order->set_status('paid');

		Logger::log( "Calling send buyer email function." );
		$response = Emails::send_buyer_email( $order );

		// A PayPal order with a pending capture: run what runs for a completed capture (coupon, download limits, integrations), even if the email isn't sent.
		Payment_Processor::complete_pending_payment( $order );

		if ( ! $response ) {
			wp_send_json_error( __( 'Something went wrong, email is not sent!', 'wp-express-checkout' ) );
		}

		wp_send_json_success( __( 'Order has been set to paid and buyer notification email sent successfully!', 'wp-express-checkout' ) );
	}

	public function wpec_add_order_note_callback()
	{
		check_ajax_referer( 'wpec_add_order_note_ajax_nonce', 'nonce' );

		$note = isset( $_POST['wpec_note'] ) ? sanitize_textarea_field( wp_unslash($_POST['wpec_note']) ) : '';
		
		if ( $note !== '' ) {
			$current_time = current_time( 'timestamp' );
			$note_data = array(
				'id'         => uniqid("",true),
				'admin_id'   => get_current_user_id(),
				'timestamp'  => $current_time,
				'content'    => $note
			);
	
			$order_id = isset( $_POST['wpec_order_id'] ) ? intval( $_POST['wpec_order_id'] ) : 0;
			$order_notes = get_post_meta( $order_id, 'wpec_order_notes', true );
	
			if ( ! is_array( $order_notes ) ) {
				$order_notes = array();
			}
	
			$order_notes[] = $note_data;
	
			update_post_meta( $order_id, 'wpec_order_notes', $order_notes );
	
			$admin_user = get_userdata(get_current_user_id());
			$username  = $admin_user->user_login !== $admin_user->display_name ? $admin_user->display_name . ' (' . $admin_user->user_login . ') ' : $admin_user->user_login;
			
			$note_data["admin_name"]=$username;
			$note_data["note_date"]= wp_date('F j, Y \a\t g:ia', $current_time);
			$note_data["order_id"]	=$order_id;

			wp_send_json_success( array( 'note' => $note_data ) );
		} else {
			wp_send_json_error( 'Invalid order note.' );
		}

	}

	public function wpec_delete_order_note_callback()
	{
		check_ajax_referer( 'wpec_delete_order_note_ajax_nonce', 'nonce' ); // Verify the AJAX request's nonce

		$note_id = isset( $_POST['wpec_note_id'] ) ? sanitize_text_field( wp_unslash($_POST['wpec_note_id']) ) : '';
	
		if ( $note_id !== '' ) {
			$order_id = isset( $_POST['wpec_order_id'] ) ? intval( $_POST['wpec_order_id'] ) : 0;
			$order_notes = get_post_meta( $order_id, 'wpec_order_notes', true );
	
			if ( ! empty( $order_notes ) ) {
				foreach ( $order_notes as $index => $note ) {
					if ( $note['id'] === $note_id ) {
						unset( $order_notes[ $index ] );
						break;
					}
				}
	
				// Update the order notes meta
				update_post_meta( $order_id, 'wpec_order_notes', array_values( $order_notes ) );
	
				wp_send_json_success();
			} else {
				wp_send_json_error( 'No order notes found.' );
			}
		} else {
			wp_send_json_error( 'Invalid note ID.' );
		}
	}

	public function reset_download_counts_callback() {

		check_ajax_referer( 'reset-download-counts', 'nonce' );

		try {
			$order = Orders::retrieve( sanitize_text_field(wp_unslash($_POST['order'])) );
		} catch ( Exception $exc ) {
			wp_send_json_error( $exc->getMessage() );
		}

		// Reset counter and duration.
		$order->add_data( 'downloads_counter', array() );
		$order->add_data( 'download_start_date', time() );

		wp_send_json_success( __( 'Download permissions reset!', 'wp-express-checkout' ) );
	}

	public function get_product_select_html() {
		// Query all one time products
		$posts = get_posts( array(
			'post_type'      => 'ppec-products',
			'posts_per_page' => -1,
			'post_status'    => 'publish',
			'orderby'        => 'title',
			'order'          => 'DESC',
			'meta_query' => array(
				array(
					'key'   => 'wpec_product_type',
					'value' => 'one_time',
					'compare' => '=',
				),
			)
		) );

		$html = '';
		$html .= '<div class="wpec-search-select" data-placeholder="'.esc_attr__('Select Product', 'wp-express-checkout').'">';
		$html .= '<select name="wpec_order_product_id" id="wpec_add_new_order_product_id" style="width: 100%" required>';

		// Loop through posts and create options
		foreach ( $posts as $post ) {
			$product = Products::retrieve($post->ID);

			$option_text = $product->get_item_name();
			$option_text .= ' (' . Utils::price_format($product->get_price()) . ')';

			$html .= sprintf(
				'<option value="%d">%s</option>',
				esc_attr( $post->ID ),
				esc_html( $option_text )
			);
		}

		$html .= '</select>';
		$html .= '</div>';

		return $html;
	}

	public function wpec_get_order_product_by_id_callback(){
		if ( ! check_ajax_referer( 'wpec_get_order_product_nonce', 'nonce', false ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Nonce Verification Failed!', 'wp-express-checkout' ),
				)
			);
		}

		$product_id = isset($_POST['productId']) && !empty($_POST['productId']) ? intval($_POST['productId']) : null;
		if (empty($product_id)) {
			wp_send_json_error(
				array(
					'message' => __( 'No product id!', 'wp-express-checkout' ),
				)
			);
		}

		$product = Products::retrieve($product_id);

		$extra_data = apply_filters('wpec_get_order_product_by_id_extra_fields', array(), $product_id);

		wp_send_json_success(
			array(
				'message' => __( 'Product retrieved!', 'wp-express-checkout' ),
				'product' => array(
					'name' => $product->get_item_name(),
					'quantity' => $product->get_quantity(),
					'isCustomQuantity' => $product->is_custom_quantity(),
					'stockItems' => $product->get_stock_items(),
					'isStockControl' => $product->is_stock_control_enabled(),
					'price' => $product->get_price(),
					'shipping' => $product->get_shipping(),
					'shippingPerQuantity' => $product->get_shipping_per_quantity(),
					'tax' => $product->get_tax(),
					'variations' => $product->get_variations(),
				),
				"extra" => $extra_data, 
			)
		);
	}
}
