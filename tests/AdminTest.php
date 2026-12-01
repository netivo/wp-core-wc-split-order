<?php

declare( strict_types=1 );

namespace Netivo\Module\WooCommerce\SplitOrder\Tests;

use Netivo\Module\WooCommerce\SplitOrder\Admin\Order;
use Netivo\Module\WooCommerce\SplitOrder\Admin\Panel;
use Netivo\Module\WooCommerce\SplitOrder\Admin\SplitOrder;
use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Mockery;

final class AdminTest extends TestCase {
	protected function setUp(): void {
		Monkey\setUp();
		$GLOBALS['wp_actions']    = [];
		$GLOBALS['wc_order_mock'] = null;
		unset( $GLOBALS['wc_orders'] );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
	}

	public function test_panel_initializes_order(): void {
		// Panel constructor should instantiate Order, which calls add_action
		new Panel();

		$hooks = array_column( $GLOBALS['wp_actions'], 'hook' );
		$this->assertSame( array( 'woocommerce_admin_order_data_after_payment_info', 'add_meta_boxes', 'wp_ajax_nt_split_order_admin' ), $hooks );
		$this->assertInstanceOf( Order::class, $GLOBALS['wp_actions'][0]['callable'][0] );
		$this->assertInstanceOf( SplitOrder::class, $GLOBALS['wp_actions'][1]['callable'][0] );
	}

	public function test_order_add_split_order_info_skips_if_not_split(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->with( '_order_split' )->andReturn( 'no' );

		$admin_order = new Order();

		ob_start();
		$admin_order->add_split_order_info( $order );
		$output = ob_get_clean();

		$this->assertEmpty( $output );
	}

	public function test_order_add_split_order_info_source_order(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->with( '_order_split' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_split_from_order' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_split_to_orders' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_split_to_order' )->andReturn( 123 );

		$dest_order = Mockery::mock( 'WC_Order' );
		$dest_order->shouldReceive( 'get_edit_order_url' )->andReturn( 'http://example.com/edit/123' );
		$dest_order->shouldReceive( 'get_order_number' )->andReturn( '123' );

		$GLOBALS['wc_order_mock'] = $dest_order;

		$admin_order = new Order();

		ob_start();
		$admin_order->add_split_order_info( $order );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'order_data_header', $output );
		$this->assertStringContainsString( 'Część zamówienia została wydzielona do zamówienia', $output );
		$this->assertStringContainsString( 'href="http://example.com/edit/123"', $output );
		$this->assertStringContainsString( '>123</a>', $output );
	}

	public function test_order_add_split_order_info_destination_order(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->with( '_order_split' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_split_to_order' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_split_to_orders' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_split_from_order' )->andReturn( 456 );

		$source_order = Mockery::mock( 'WC_Order' );
		$source_order->shouldReceive( 'get_edit_order_url' )->andReturn( 'http://example.com/edit/456' );
		$source_order->shouldReceive( 'get_order_number' )->andReturn( '456' );

		$GLOBALS['wc_order_mock'] = $source_order;

		$admin_order = new Order();

		ob_start();
		$admin_order->add_split_order_info( $order );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'order_data_header', $output );
		$this->assertStringContainsString( 'Zamówienie wydzielone z zamówienia', $output );
		$this->assertStringContainsString( 'href="http://example.com/edit/456"', $output );
		$this->assertStringContainsString( '>456</a>', $output );
	}

	private function linked_order( int $id ) {
		$linked = Mockery::mock( 'WC_Order' );
		$linked->shouldReceive( 'get_edit_order_url' )->andReturn( 'http://example.com/edit/' . $id );
		$linked->shouldReceive( 'get_order_number' )->andReturn( (string) $id );

		return $linked;
	}

	public function test_order_add_split_order_info_shows_parent_and_all_children(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->with( '_order_split' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_split_from_order' )->andReturn( 5 );
		$order->shouldReceive( 'get_meta' )->with( '_split_to_orders' )->andReturn( array( 20, 30 ) );
		$order->shouldReceive( 'get_meta' )->with( '_split_to_order' )->andReturn( 30 );

		$GLOBALS['wc_orders'] = array(
			5  => $this->linked_order( 5 ),
			20 => $this->linked_order( 20 ),
			30 => $this->linked_order( 30 ),
		);

		ob_start();
		( new Order() )->add_split_order_info( $order );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Zamówienie wydzielone z zamówienia: <a href="http://example.com/edit/5"', $output );
		$this->assertStringContainsString( 'Części zamówienia zostały wydzielone do zamówień: <a href="http://example.com/edit/20" target="_blank">20</a>, <a href="http://example.com/edit/30" target="_blank">30</a>', $output );
	}
}
