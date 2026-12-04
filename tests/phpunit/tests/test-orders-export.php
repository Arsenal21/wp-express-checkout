<?php
/**
 * The orders CSV export (admin/includes/class-orders-list.php): the header row and an order's row.
 */
class Test_Orders_Export extends WP_UnitTestCase {

	/**
	 * A paid order of 2 x a $10 product, with the given variations (name => price per item), like the payment processing saves it.
	 */
	private function order( $variations = array() ) {
		$product_id = WPEC_Test_Factory::create_product( '10', array(), 'Export Product' );
		$order      = \WP_Express_Checkout\Orders::create();
		$order->add_item( 'ppec-products', 'Export Product', 10, 2, $product_id, true );
		foreach ( $variations as $name => $price ) {
			$order->add_item( 'variation', $name, $price, 2, $product_id );
		}
		$order->set_status( 'paid' );
		return \WP_Express_Checkout\Orders::retrieve( $order->get_id() );
	}

	/**
	 * The order's export row, with the header names as keys.
	 */
	private function row( $order ) {
		$headers = \WP_Express_Checkout\Admin\Orders_List::get_order_export_headers();
		$row     = \WP_Express_Checkout\Admin\Orders_List::get_order_export_row( get_post( $order->get_id() ), $order );
		$this->assertCount( count( $headers ), $row, 'The row has a value for each header.' );
		return array_combine( $headers, $row );
	}

	public function test_the_variations_column_comes_right_after_the_item_name() {
		$headers = \WP_Express_Checkout\Admin\Orders_List::get_order_export_headers();

		$this->assertSame( 'Variations', $headers[ array_search( 'Item Name', $headers, true ) + 1 ] );
	}

	public function test_an_order_with_one_variation_group() {
		$row = $this->row( $this->order( array( 'Size - Large' => 5 ) ) );

		$this->assertSame( 'Export Product', $row['Item Name'] );
		$this->assertSame( 'Size - Large', $row['Variations'] );
		$this->assertEquals( 2, $row['Quantity'] );
	}

	public function test_an_order_with_two_variation_groups() {
		$row = $this->row( $this->order( array( 'Size - Large' => 5, 'Color - Red' => 0 ) ) );

		$this->assertSame( 'Size - Large | Color - Red', $row['Variations'] );
	}

	public function test_an_order_without_variations_has_an_empty_variations_value() {
		$row = $this->row( $this->order() );

		$this->assertSame( '', $row['Variations'] );
		$this->assertEquals( 10, $row['Unit Price'] );
		$this->assertEquals( 20, $row['Item Amount'] );
		$this->assertSame( '20.00', $row['Total Amount'] );
	}

	public function test_html_in_a_variation_name_is_removed() {
		$row = $this->row( $this->order( array( 'Size - <b>Large</b>' => 5 ) ) );

		$this->assertSame( 'Size - Large', $row['Variations'] );
	}

	public function test_the_export_filters_can_add_columns_and_the_row_stays_aligned() {
		$add_header = function ( $headers ) {
			$headers[] = 'Extra';
			return $headers;
		};
		$add_value  = function ( $data, $order ) {
			$data[] = 'extra-' . $order->get_id();
			return $data;
		};
		add_filter( 'wpec_export_order_headers', $add_header );
		add_filter( 'wpec_export_order_data', $add_value, 10, 2 );

		$order = $this->order( array( 'Size - Large' => 5 ) );
		$row   = $this->row( $order );

		remove_filter( 'wpec_export_order_headers', $add_header );
		remove_filter( 'wpec_export_order_data', $add_value, 10 );
		$this->assertSame( 'extra-' . $order->get_id(), $row['Extra'] );
		$this->assertSame( 'Size - Large', $row['Variations'] );
	}

	public function test_the_unit_price_and_item_amount_include_the_variation_price() {
		//Fixed after 2.5.6: they were the product's base price only ($10 and $20). 2 x ($10 + $5 Large) = $30.
		$row = $this->row( $this->order( array( 'Size - Large' => 5 ) ) );

		$this->assertEquals( 15, $row['Unit Price'] );
		$this->assertEquals( 30, $row['Item Amount'] );
		$this->assertSame( '30.00', $row['Total Amount'] );
	}

	public function test_the_unit_price_includes_every_variation_group() {
		//2 x ($10 + $5 Large + $2.50 Gold) = $35.
		$row = $this->row( $this->order( array( 'Size - Large' => 5, 'Color - Gold' => 2.5 ) ) );

		$this->assertEquals( 17.5, $row['Unit Price'] );
		$this->assertEquals( 35, $row['Item Amount'] );
		$this->assertSame( '35.00', $row['Total Amount'] );
	}

	public function test_a_product_priced_by_its_variations_gets_the_variation_price() {
		//"Hide amount input" products: the product item's price is 0 and the variation is the price.
		$product_id = WPEC_Test_Factory::create_product( '0', array( 'wpec_product_hide_amount_input' => 1 ), 'Plan Product' );
		$order      = \WP_Express_Checkout\Orders::create();
		$order->add_item( 'ppec-products', 'Plan Product', 0, 1, $product_id, true );
		$order->add_item( 'variation', 'Plan - Pro', 50, 1, $product_id );
		$order->set_status( 'paid' );

		$row = $this->row( \WP_Express_Checkout\Orders::retrieve( $order->get_id() ) );

		$this->assertEquals( 50, $row['Unit Price'] );
		$this->assertEquals( 50, $row['Item Amount'] );
	}
}
