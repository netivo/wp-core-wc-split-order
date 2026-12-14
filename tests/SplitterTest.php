<?php

declare( strict_types=1 );

namespace Netivo\Module\WooCommerce\SplitOrder\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\WooCommerce\SplitOrder\Splitter;
use PHPUnit\Framework\TestCase;
use WC_Order_Item_Product;

final class SplitterTest extends TestCase {
	protected function setUp(): void {
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
	}

	private function managed_product( $stock ) {
		$product = Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'managing_stock' )->andReturn( true );
		$product->shouldReceive( 'get_stock_quantity' )->andReturn( $stock );

		return $product;
	}

	private function unmanaged_product( string $status ) {
		$product = Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'managing_stock' )->andReturn( false );
		$product->shouldReceive( 'get_stock_status' )->andReturn( $status );

		return $product;
	}

	private function item( array $props, array $meta = array(), $product = null ): WC_Order_Item_Product {
		$item = new WC_Order_Item_Product();
		$item->set_props( $props );
		foreach ( $meta as $key => $value ) {
			$item->add_meta_data( $key, $value );
		}
		$item->product = $product;

		return $item;
	}

	/**
	 * Mock order holding given items; collects items added via add_item() and IDs removed via remove_item().
	 */
	private function order( array $items, array &$added = array(), array &$removed = array() ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_items' )->andReturn( $items );
		// Like WooCommerce, get_item() returns a fresh copy loaded from the database, not the order's own instance.
		$order->shouldReceive( 'get_item' )->andReturnUsing( fn( $id ) => isset( $items[ $id ] ) ? clone $items[ $id ] : false );
		$order->shouldReceive( 'add_item' )->andReturnUsing( function ( $item ) use ( &$added ) {
			$added[] = $item;
		} );
		$order->shouldReceive( 'remove_item' )->andReturnUsing( function ( $id ) use ( &$removed ) {
			$removed[] = $id;
		} );

		return $order;
	}

	public function test_missing_quantity_for_managed_stock(): void {
		$splitter = new Splitter();

		$this->assertSame( 0, $splitter->get_missing_quantity( $this->managed_product( 10 ), 10 ), 'Exact stock is not missing' );
		$this->assertSame( 0, $splitter->get_missing_quantity( $this->managed_product( 10 ), 5 ) );
		$this->assertEquals( 40, $splitter->get_missing_quantity( $this->managed_product( 10 ), 50 ) );
		$this->assertEquals( 3, $splitter->get_missing_quantity( $this->managed_product( - 5 ), 3 ), 'Negative stock (backorders)' );
		$this->assertEquals( 3, $splitter->get_missing_quantity( $this->managed_product( null ), 3 ) );
	}

	public function test_missing_quantity_counts_already_reduced_stock_as_available(): void {
		$splitter = new Splitter();

		// Order for 10, stock was 10 and is already reduced to 0 by this order -> nothing missing.
		$this->assertSame( 0, $splitter->get_missing_quantity( $this->managed_product( 0 ), 10, 10 ) );
		// Order for 50, stock was 10 and reduced to -40 by this order -> 40 missing.
		$this->assertEquals( 40, $splitter->get_missing_quantity( $this->managed_product( - 40 ), 50, 50 ) );
	}

	public function test_available_quantity_adds_back_reduced_stock(): void {
		$splitter = new Splitter();

		$this->assertSame( 7, $splitter->get_available_quantity( $this->managed_product( - 43 ), 50 ) );
		$this->assertSame( 8, $splitter->get_available_quantity( $this->managed_product( 8 ) ) );
		$this->assertSame( 0, $splitter->get_available_quantity( $this->managed_product( - 60 ), 50 ), 'Never negative' );
		$this->assertNull( $splitter->get_available_quantity( $this->unmanaged_product( 'instock' ) ) );
	}

	public function test_missing_quantity_for_unmanaged_stock(): void {
		$splitter = new Splitter();

		$this->assertSame( 0, $splitter->get_missing_quantity( $this->unmanaged_product( 'instock' ), 7 ) );
		$this->assertSame( 7, $splitter->get_missing_quantity( $this->unmanaged_product( 'outofstock' ), 7 ) );
		$this->assertSame( 7, $splitter->get_missing_quantity( $this->unmanaged_product( 'onbackorder' ), 7 ) );
	}

	public function test_missing_in_cart_checks_variation_stock(): void {
		$variation = $this->managed_product( 2 );
		$parent    = $this->managed_product( 100 );

		Functions\when( 'wc_get_product' )->alias( fn( $id ) => $id === 22 ? $variation : ( $id === 11 ? $parent : false ) );

		$cart = Mockery::mock( 'WC_Cart' );
		$cart->shouldReceive( 'get_cart' )->andReturn( array(
			'key-variation' => array( 'product_id' => 11, 'variation_id' => 22, 'quantity' => 5 ),
			'key-simple'    => array( 'product_id' => 11, 'variation_id' => 0, 'quantity' => 5 ),
			'key-missing'   => array( 'product_id' => 99, 'variation_id' => 0, 'quantity' => 5 ),
		) );

		$this->assertEquals( array( 'key-variation' => 3 ), ( new Splitter() )->get_missing_in_cart( $cart ) );
	}

	public function test_missing_in_order_uses_item_product_and_reduced_stock(): void {
		$items = array(
			1 => $this->item( array( 'quantity' => 10 ), array( '_reduced_stock' => 10 ), $this->managed_product( 0 ) ),
			2 => $this->item( array( 'quantity' => 50 ), array( '_reduced_stock' => 50 ), $this->managed_product( - 40 ) ),
			3 => $this->item( array( 'quantity' => 4 ), array(), $this->unmanaged_product( 'outofstock' ) ),
			4 => $this->item( array( 'quantity' => 4 ), array(), null ),
		);

		$this->assertEquals( array( 2 => 40, 3 => 4 ), ( new Splitter() )->get_missing_in_order( $this->order( $items ) ) );
	}

	public function test_move_whole_item_keeps_variation_totals_and_meta(): void {
		$item = $this->item( array(
			'name'         => 'Koszulka - L',
			'product_id'   => 11,
			'variation_id' => 22,
			'quantity'     => 5,
			'tax_class'    => 'reduced-rate',
			'subtotal'     => 100,
			'subtotal_tax' => 23,
			'total'        => 90,
			'total_tax'    => 20.7,
			'taxes'        => array( 'total' => array( 1 => 20.7 ), 'subtotal' => array( 1 => 23 ) ),
		), array( 'pa_size' => 'l', '_reduced_stock' => 5 ) );

		$added   = array();
		$removed = array();
		$source  = $this->order( array( 7 => $item ), $added, $removed );
		$target  = $this->order( array(), $added );

		$moved = ( new Splitter() )->move_items( $source, $target, array( 7 => 5 ) );

		$this->assertSame( array( 7 => 5 ), $moved );
		$this->assertSame( array( 7 ), $removed );
		$this->assertCount( 1, $added );

		$new = $added[0];
		$this->assertSame( 22, $new->get_variation_id() );
		$this->assertSame( 11, $new->get_product_id() );
		$this->assertSame( 5, $new->get_quantity() );
		$this->assertSame( 'reduced-rate', $new->get_tax_class() );
		$this->assertEquals( 90, $new->get_total() );
		$this->assertEquals( 20.7, $new->get_total_tax() );
		$this->assertEquals( array( 1 => 20.7 ), $new->get_taxes()['total'] );
		$this->assertSame( 'l', $new->get_meta( 'pa_size' ) );
		$this->assertSame( 5, $new->get_meta( '_reduced_stock' ) );
	}

	public function test_move_partial_item_splits_totals_taxes_and_reduced_stock(): void {
		$item = $this->item( array(
			'product_id'   => 11,
			'quantity'     => 50,
			'subtotal'     => 500,
			'subtotal_tax' => 115,
			'total'        => 500,
			'total_tax'    => 115,
			'taxes'        => array( 'total' => array( 1 => 115 ), 'subtotal' => array( 1 => 115 ) ),
		), array( '_reduced_stock' => 50 ) );

		$added   = array();
		$removed = array();
		$source  = $this->order( array( 3 => $item ), $added, $removed );
		$target  = $this->order( array(), $added );

		$moved = ( new Splitter() )->move_items( $source, $target, array( 3 => 40 ) );

		$this->assertEquals( array( 3 => 40 ), $moved );
		$this->assertSame( array(), $removed, 'Partially moved item stays in source order' );

		$new = $added[0];
		$this->assertEquals( 40, $new->get_quantity() );
		$this->assertEqualsWithDelta( 400, $new->get_total(), 0.0001 );
		$this->assertEqualsWithDelta( 92, $new->get_total_tax(), 0.0001 );
		$this->assertEqualsWithDelta( 92, $new->get_taxes()['total'][1], 0.0001 );
		$this->assertEquals( 40, $new->get_meta( '_reduced_stock' ) );

		$this->assertEquals( 10, $item->get_quantity() );
		$this->assertEqualsWithDelta( 100, $item->get_total(), 0.0001 );
		$this->assertEqualsWithDelta( 100, $item->get_subtotal(), 0.0001 );
		$this->assertEqualsWithDelta( 23, $item->get_total_tax(), 0.0001 );
		$this->assertEqualsWithDelta( 23, $item->get_taxes()['subtotal'][1], 0.0001 );
		$this->assertEquals( 10, $item->get_meta( '_reduced_stock' ) );
		$this->assertSame( 1, $item->saved );
	}

	public function test_move_partial_item_without_reduced_stock_does_not_add_it(): void {
		$item = $this->item( array( 'quantity' => 4, 'total' => 40, 'subtotal' => 40 ) );

		$added  = array();
		$target = $this->order( array(), $added );

		( new Splitter() )->move_items( $this->order( array( 1 => $item ) ), $target, array( 1 => 1 ) );

		$this->assertSame( '', $added[0]->get_meta( '_reduced_stock' ) );
		$this->assertSame( '', $item->get_meta( '_reduced_stock' ) );
		$this->assertEquals( 3, $item->get_quantity() );
	}

	public function test_move_items_clamps_quantity_and_skips_invalid_entries(): void {
		$item = $this->item( array( 'quantity' => 2, 'total' => 20 ) );

		$added   = array();
		$removed = array();
		$source  = $this->order( array( 1 => $item ), $added, $removed );
		$target  = $this->order( array(), $added );

		$moved = ( new Splitter() )->move_items( $source, $target, array( 1 => 99, 2 => 1, 3 => 0 ) );

		$this->assertSame( array( 1 => 2 ), $moved );
		$this->assertSame( array( 1 ), $removed );
		$this->assertCount( 1, $added );
	}

	public function test_child_order_ids_merge_legacy_meta(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->with( '_split_to_orders' )->andReturn( array( '20', 30 ) );
		$order->shouldReceive( 'get_meta' )->with( '_split_to_order' )->andReturn( '10' );

		$this->assertSame( array( 10, 20, 30 ), ( new Splitter() )->get_child_order_ids( $order ) );

		$legacy = Mockery::mock( 'WC_Order' );
		$legacy->shouldReceive( 'get_meta' )->with( '_split_to_orders' )->andReturn( '' );
		$legacy->shouldReceive( 'get_meta' )->with( '_split_to_order' )->andReturn( '10' );

		$this->assertSame( array( 10 ), ( new Splitter() )->get_child_order_ids( $legacy ) );
	}

	public function test_clone_order_links_orders_and_appends_child_id(): void {
		$new_meta = array();
		$new      = Mockery::mock( 'WC_Order' );
		$new->shouldReceive( 'get_id' )->andReturn( 30 );
		$new->shouldReceive( 'set_props' )->once();
		$new->shouldReceive( 'update_meta_data' )->andReturnUsing( function ( $k, $v ) use ( &$new_meta ) {
			$new_meta[ $k ] = $v;
		} );

		Functions\when( 'wc_create_order' )->justReturn( $new );

		$source_meta = array();
		$source      = Mockery::mock( 'WC_Order' );
		$source->shouldIgnoreMissing( '' );
		$source->shouldReceive( 'get_id' )->andReturn( 5 );
		$source->shouldReceive( 'get_meta' )->andReturnUsing( fn( $k ) => array(
			'_split_to_order'  => 20,
			'_split_to_orders' => array( 20 ),
			'_nip'             => '1234567890',
		)[ $k ] ?? '' );
		$source->shouldReceive( 'update_meta_data' )->andReturnUsing( function ( $k, $v ) use ( &$source_meta ) {
			$source_meta[ $k ] = $v;
		} );

		$this->assertSame( $new, ( new Splitter() )->clone_order( $source ) );

		$this->assertSame( 'yes', $new_meta['_order_split'] );
		$this->assertSame( 5, $new_meta['_split_from_order'] );
		$this->assertSame( '1234567890', $new_meta['_nip'] );
		$this->assertArrayNotHasKey( '_fv_vat', $new_meta );

		$this->assertSame( 'yes', $source_meta['_order_split'] );
		$this->assertSame( 30, $source_meta['_split_to_order'] );
		$this->assertSame( array( 20, 30 ), $source_meta['_split_to_orders'] );
	}

	public function test_clone_order_keeps_source_currency_and_tax_mode(): void {
		$props = array();
		$new   = Mockery::mock( 'WC_Order' );
		$new->shouldIgnoreMissing();
		$new->shouldReceive( 'get_id' )->andReturn( 30 );
		$new->shouldReceive( 'set_props' )->once()->andReturnUsing( function ( $p ) use ( &$props ) {
			$props = $p;
		} );

		Functions\when( 'wc_create_order' )->justReturn( $new );

		$source = Mockery::mock( 'WC_Order' );
		$source->shouldIgnoreMissing( '' );
		$source->shouldReceive( 'get_id' )->andReturn( 5 );
		$source->shouldReceive( 'get_currency' )->andReturn( 'EUR' );
		$source->shouldReceive( 'get_prices_include_tax' )->andReturn( true );

		( new Splitter() )->clone_order( $source );

		$this->assertSame( 'EUR', $props['currency'] );
		$this->assertTrue( $props['prices_include_tax'] );
	}
}
