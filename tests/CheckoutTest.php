<?php

declare( strict_types=1 );

namespace Netivo\Module\WooCommerce\SplitOrder\Tests;

use Netivo\Module\WooCommerce\SplitOrder\Checkout;
use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;

final class CheckoutTest extends TestCase {
	protected function setUp(): void {
		Monkey\setUp();
		$GLOBALS['wp_actions']         = [];
		$GLOBALS['wp_filters']         = [];
		$GLOBALS['wp_removed_actions'] = [];
		$GLOBALS['products_to_split']  = null;
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
	}

	public function test_constructor_registers_expected_hooks_and_filters(): void {
		new Checkout();

		$hooks   = array_column( $GLOBALS['wp_actions'], 'hook' );
		$filters = array_column( $GLOBALS['wp_filters'], 'hook' );

		$this->assertContains( 'woocommerce_review_order_before_shipping', $hooks );
		$this->assertContains( 'woocommerce_checkout_order_created', $hooks );
		$this->assertContains( 'woocommerce_payment_complete', $hooks );
		$this->assertContains( 'woocommerce_checkout_order_processed', $hooks );
		$this->assertContains( 'wp_ajax_update_split_shipping', $hooks );
		$this->assertContains( 'wp_ajax_nopriv_update_split_shipping', $hooks );
		$this->assertContains( 'woocommerce_thankyou', $hooks );
		$this->assertContains( 'woocommerce_order_details_before_order_table', $hooks );

		$this->assertContains( 'woocommerce_package_rates', $filters );
		$this->assertContains( 'woocommerce_cart_item_name', $filters );
		$this->assertContains( 'woocommerce_cart_shipping_method_full_label', $filters );
		$this->assertContains( 'woocommerce_order_number', $filters );
		$this->assertContains( 'woocommerce_get_formatted_order_total', $filters );
		$this->assertContains( 'woocommerce_get_order_item_totals', $filters );

		// Removed default thankyou table
		$removedHooks     = array_column( $GLOBALS['wp_removed_actions'], 'hook' );
		$removedCallables = array_column( $GLOBALS['wp_removed_actions'], 'callable' );
		$this->assertContains( 'woocommerce_thankyou', $removedHooks );
		$this->assertContains( 'woocommerce_order_details_table', $removedCallables );
	}

	public function test_modify_double_delivery_label_formats_correctly(): void {
		$checkout = new Checkout();

		$withDouble = 'Kurier: 10,00 zł (podwójna dostawa)';
		$out1       = $checkout->modify_double_delivery_label( $withDouble, null );
		$this->assertSame( 'Kurier: 10,00 zł<span class="double-delivery"> </br> (podwójna dostawa) </span>', $out1 );

		$plain = 'Kurier: 10,00 zł';
		$out2  = $checkout->modify_double_delivery_label( $plain, null );
		$this->assertSame( 'Kurier: 10,00 zł', $out2 );
	}

	/**
	 * Sets up WC() with a cart holding given items (cart key => [product stock, quantity]) and session split flag.
	 */
	private function setup_cart( array $items, bool $split = false ): object {
		$products   = array();
		$cart_items = array();
		$i          = 1;
		foreach ( $items as $key => [ $stock, $qty ] ) {
			$product = Mockery::mock( 'WC_Product' );
			$product->shouldReceive( 'managing_stock' )->andReturn( true );
			$product->shouldReceive( 'get_stock_quantity' )->andReturn( $stock );
			$products[ $i ]     = $product;
			$cart_items[ $key ] = array( 'product_id' => $i, 'variation_id' => 0, 'quantity' => $qty );
			$i ++;
		}

		$cart = Mockery::mock( 'WC_Cart' );
		$cart->shouldReceive( 'get_cart' )->andReturnUsing( function () use ( &$cart_items ) {
			return $cart_items;
		} );

		$session = Mockery::mock( 'WC_Session' );
		$session->shouldReceive( 'get' )->with( 'split_shipping', false )->andReturn( $split );

		$wc          = new \stdClass();
		$wc->cart    = $cart;
		$wc->session = $session;
		$wc->items   = &$cart_items;

		Functions\when( 'WC' )->justReturn( $wc );
		Functions\when( 'wc_get_product' )->alias( fn( $id ) => $products[ $id ] ?? false );
		Functions\when( 'apply_filters' )->returnArg( 2 );

		return $wc;
	}

	public function test_missing_stock_label_for_whole_and_partial_items(): void {
		$this->setup_cart( array(
			'a' => array( 0, 5 ),
			'b' => array( 10, 50 ),
			'c' => array( 100, 5 ),
		) );
		$checkout = new Checkout();

		$this->assertSame(
			'Kawa <span class="nt-split-order-missing">Brak na stanie – oczekuje na dostawę</span>',
			$checkout->add_missing_stock_label( 'Kawa', array( 'quantity' => 5 ), 'a' )
		);
		$this->assertSame(
			'Herbata <span class="nt-split-order-missing">Brakuje 40 z 50 szt. – oczekuje na dostawę</span>',
			$checkout->add_missing_stock_label( 'Herbata', array( 'quantity' => 50 ), 'b' )
		);
		$this->assertSame( 'Cukier', $checkout->add_missing_stock_label( 'Cukier', array( 'quantity' => 5 ), 'c' ) );
	}

	public function test_missing_stock_label_not_shown_when_nothing_is_missing(): void {
		$this->setup_cart( array( 'a' => array( 10, 5 ) ) );

		$this->assertSame( 'Kawa', ( new Checkout() )->add_missing_stock_label( 'Kawa', array( 'quantity' => 5 ), 'a' ) );
	}

	public function test_missing_products_cache_is_refreshed_when_cart_changes(): void {
		$wc       = $this->setup_cart( array( 'a' => array( 10, 5 ) ) );
		$checkout = new Checkout();

		$this->assertSame( 'Kawa', $checkout->add_missing_stock_label( 'Kawa', array( 'quantity' => 5 ), 'a' ) );

		$wc->items['a']['quantity'] = 12;

		$this->assertStringContainsString(
			'Brakuje 2 z 12 szt.',
			$checkout->add_missing_stock_label( 'Kawa', array( 'quantity' => 12 ), 'a' )
		);
	}

	public function test_split_option_row_shows_wait_notice_when_not_split(): void {
		$this->setup_cart( array( 'a' => array( 0, 5 ), 'b' => array( 10, 1 ) ), false );

		ob_start();
		( new Checkout() )->add_split_shipping_option_in_table();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'aria-describedby="nt-split-order-notice"', $html );
		$this->assertStringContainsString( 'nt-split-order-notice--wait', $html );
		$this->assertStringContainsString( 'zostanie wysłane dopiero po skompletowaniu wszystkich produktów', $html );
		$this->assertStringNotContainsString( 'checked=', $html );
	}

	public function test_split_option_row_shows_split_notice_when_split(): void {
		$this->setup_cart( array( 'a' => array( 0, 5 ), 'b' => array( 10, 1 ) ), true );

		ob_start();
		( new Checkout() )->add_split_shipping_option_in_table();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'nt-split-order-notice--split', $html );
		$this->assertStringContainsString( 'Produkty dostępne wyślemy od razu', $html );
		$this->assertStringContainsString( 'Koszt dostawy zostanie naliczony za każdą przesyłkę.', $html );
		$this->assertStringContainsString( 'checked="checked"', $html );
	}

	public function test_split_option_row_hidden_when_nothing_is_missing(): void {
		$this->setup_cart( array( 'a' => array( 10, 5 ) ) );

		ob_start();
		( new Checkout() )->add_split_shipping_option_in_table();

		$this->assertSame( '', ob_get_clean() );
	}

	public function test_split_option_row_hidden_when_every_product_is_missing(): void {
		$this->setup_cart( array( 'a' => array( 10, 50 ), 'b' => array( 0, 1 ) ), true );

		ob_start();
		( new Checkout() )->add_split_shipping_option_in_table();

		$this->assertSame( '', ob_get_clean() );
	}

	public function test_missing_label_still_shown_when_every_product_is_missing(): void {
		$this->setup_cart( array( 'a' => array( 10, 50 ) ) );

		$this->assertStringContainsString(
			'Brakuje 40 z 50 szt.',
			( new Checkout() )->add_missing_stock_label( 'Kawa', array( 'quantity' => 50 ), 'a' )
		);
	}

	private function rate( float $cost ): object {
		return (object) array( 'cost' => $cost, 'taxes' => array( 1 => $cost * 0.23 ), 'label' => 'Kurier' );
	}

	public function test_shipping_not_doubled_when_every_product_is_missing(): void {
		$this->setup_cart( array( 'a' => array( 10, 50 ) ), true );

		$rates = ( new Checkout() )->update_shipping_costs( array( 'flat' => $this->rate( 10 ) ), array() );

		$this->assertEquals( 10, $rates['flat']->cost );
		$this->assertSame( 'Kurier', $rates['flat']->label );
	}

	public function test_shipping_doubled_when_split_is_possible_and_selected(): void {
		$this->setup_cart( array( 'a' => array( 10, 50 ), 'b' => array( 10, 1 ) ), true );

		$rates = ( new Checkout() )->update_shipping_costs( array( 'flat' => $this->rate( 10 ) ), array() );

		$this->assertEquals( 20, $rates['flat']->cost );
		$this->assertStringContainsString( '(podwójna dostawa)', $rates['flat']->label );
	}

	public function test_split_order_skipped_when_every_order_item_is_missing(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->with( '_order_split' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_order_to_split' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_items' )->andReturn( array( 1 => new \WC_Order_Item_Product() ) );

		$splitter = Mockery::mock( \Netivo\Module\WooCommerce\SplitOrder\Splitter::class );
		$splitter->shouldReceive( 'get_missing_in_order' )->andReturn( array( 1 => 40 ) );
		$splitter->shouldNotReceive( 'clone_order' );

		$method = new \ReflectionMethod( Checkout::class, 'split_order' );

		$this->assertSame( 0, $method->invoke( new Checkout( $splitter ), $order ) );
	}
}
