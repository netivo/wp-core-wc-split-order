<?php

declare( strict_types=1 );

namespace Netivo\Module\WooCommerce\SplitOrder\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\WooCommerce\SplitOrder\Admin\SplitOrder;
use Netivo\Module\WooCommerce\SplitOrder\Splitter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;

final class SplitOrderTest extends TestCase {
	protected function setUp(): void {
		Monkey\setUp();
		$GLOBALS['wp_actions'] = [];
		$GLOBALS['wp_scripts'] = [];

		Functions\when( 'wc_get_order_statuses' )->justReturn( array(
			'wc-pending'    => 'Oczekujące na płatność',
			'wc-processing' => 'W trakcie realizacji',
			'wc-on-hold'    => 'Wstrzymane',
			'wc-completed'  => 'Zrealizowane',
			'wc-cancelled'  => 'Anulowane',
		) );
		Functions\when( 'wc_get_order_status_name' )->returnArg();
		Functions\when( 'do_action' )->justReturn( null );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
	}

	private function item( string $name, int $qty ): WC_Order_Item_Product {
		$item = new WC_Order_Item_Product();
		$item->set_props( array( 'name' => $name, 'quantity' => $qty ) );

		return $item;
	}

	/**
	 * @param WC_Order_Item_Product[] $items
	 */
	private function order( array $items, string $status = 'processing', array $refunds = array() ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'get_refunds' )->andReturn( $refunds );
		$order->shouldReceive( 'get_items' )->andReturn( $items );
		$order->shouldReceive( 'get_item' )->andReturnUsing( fn( $id ) => $items[ (int) $id ] ?? false );
		$order->shouldReceive( 'get_order_number' )->andReturn( '100' );

		return $order;
	}

	private function default_items(): array {
		return array(
			1 => $this->item( 'Kawa', 50 ),
			2 => $this->item( 'Herbata', 3 ),
		);
	}

	public function test_constructor_registers_meta_box_and_ajax_hooks(): void {
		new SplitOrder();

		$hooks = array_column( $GLOBALS['wp_actions'], 'hook' );
		$this->assertSame( array( 'add_meta_boxes', 'wp_ajax_nt_split_order_admin' ), $hooks );
	}

	public function test_block_reason_for_closed_refunded_and_too_small_orders(): void {
		$split = new SplitOrder();

		$this->assertNull( $split->get_split_block_reason( $this->order( $this->default_items() ) ) );
		$this->assertNotNull( $split->get_split_block_reason( $this->order( $this->default_items(), 'completed' ) ) );
		$this->assertNotNull( $split->get_split_block_reason( $this->order( $this->default_items(), 'cancelled' ) ) );
		$this->assertNotNull( $split->get_split_block_reason( $this->order( $this->default_items(), 'processing', array( 'refund' ) ) ) );
		$this->assertNotNull( $split->get_split_block_reason( $this->order( array( 1 => $this->item( 'Kawa', 1 ) ) ) ) );
		$this->assertNull( $split->get_split_block_reason( $this->order( array( 1 => $this->item( 'Kawa', 2 ) ) ) ) );
	}

	public static function invalid_input_provider(): array {
		return array(
			'nothing selected'     => array( array( 1 => 0, 2 => '' ), 0.0, '' ),
			'more than ordered'    => array( array( 1 => 51 ), 0.0, '' ),
			'negative quantity'    => array( array( 1 => - 1 ), 0.0, '' ),
			'fractional quantity'  => array( array( 1 => 1.5 ), 0.0, '' ),
			'not a number'         => array( array( 1 => 'abc' ), 0.0, '' ),
			'foreign item'         => array( array( 1 => 1, 99 => 1 ), 0.0, '' ),
			'everything moved'     => array( array( 1 => 50, 2 => 3 ), 0.0, '' ),
			'closed status'        => array( array( 1 => 1 ), 0.0, 'completed' ),
			'unknown status'       => array( array( 1 => 1 ), 0.0, 'foo' ),
			'negative shipping'    => array( array( 1 => 1 ), - 5.0, '' ),
		);
	}

	#[DataProvider( 'invalid_input_provider' )]
	public function test_split_rejects_invalid_input( array $quantities, float $shipping, string $status ): void {
		$splitter = Mockery::mock( Splitter::class );
		$splitter->shouldNotReceive( 'clone_order' );

		$this->expectException( RuntimeException::class );

		( new SplitOrder( $splitter ) )->split( $this->order( $this->default_items() ), $quantities, $shipping, $status );
	}

	public function test_split_rejects_blocked_order(): void {
		$splitter = Mockery::mock( Splitter::class );
		$splitter->shouldNotReceive( 'clone_order' );

		$this->expectException( RuntimeException::class );

		( new SplitOrder( $splitter ) )->split( $this->order( $this->default_items(), 'refunded' ), array( 1 => 1 ) );
	}

	public function test_split_moves_quantities_adds_shipping_and_sets_status(): void {
		$order = $this->order( $this->default_items(), 'processing' );
		$order->shouldReceive( 'calculate_totals' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'is_paid' )->andReturn( true );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array( 7 => ( function () {
			$s = new WC_Order_Item_Shipping();
			$s->set_method_title( 'Kurier DPD' );
			$s->set_method_id( 'flat_rate' );
			$s->set_instance_id( 3 );

			return $s;
		} )() ) );

		$source_notes = array();
		$order->shouldReceive( 'add_order_note' )->andReturnUsing( function ( $note ) use ( &$source_notes ) {
			$source_notes[] = $note;
		} );

		$added    = array();
		$new      = Mockery::mock( 'WC_Order' );
		$new->shouldReceive( 'get_order_number' )->andReturn( '101' );
		$new->shouldReceive( 'add_item' )->andReturnUsing( function ( $item ) use ( &$added ) {
			$added[] = $item;
		} );
		$new->shouldReceive( 'calculate_totals' )->once();
		$new->shouldReceive( 'save' )->once();
		$new->shouldReceive( 'update_status' )
		    ->once()
		    ->with( 'on-hold', Mockery::on( function ( $note ) {
			    return str_contains( $note, 'Kawa × 40' )
			           && str_contains( $note, 'Płatność została zarejestrowana w zamówieniu #100' )
			           && str_contains( $note, 'Błędny stan' );
		    } ), true );

		$splitter = Mockery::mock( Splitter::class );
		$splitter->shouldReceive( 'clone_order' )->once()->with( $order )->andReturn( $new );
		$splitter->shouldReceive( 'move_items' )->once()->with( $order, $new, array( 1 => 40 ) );
		$splitter->shouldReceive( 'copy_stock_reduced_flag' )->once()->with( $order, $new );

		$result = ( new SplitOrder( $splitter ) )->split( $order, array( 1 => '40', 2 => '0' ), 15.5, 'wc-on-hold', 'Błędny stan' );

		$this->assertSame( $new, $result );
		$this->assertCount( 1, $added );
		$this->assertInstanceOf( WC_Order_Item_Shipping::class, $added[0] );
		$this->assertSame( 'Kurier DPD', $added[0]->get_method_title() );
		$this->assertSame( 'flat_rate', $added[0]->get_method_id() );
		$this->assertSame( 15.5, $added[0]->get_total() );

		$this->assertCount( 1, $source_notes );
		$this->assertStringContainsString( '#101', $source_notes[0] );
		$this->assertStringContainsString( 'Kawa × 40', $source_notes[0] );
	}

	public function test_split_without_shipping_cost_and_default_status(): void {
		$order = $this->order( $this->default_items(), 'on-hold' );
		$order->shouldReceive( 'calculate_totals', 'save', 'add_order_note' );
		$order->shouldReceive( 'is_paid' )->andReturn( false );

		$new = Mockery::mock( 'WC_Order' );
		$new->shouldReceive( 'get_order_number' )->andReturn( '101' );
		$new->shouldNotReceive( 'add_item' );
		$new->shouldReceive( 'calculate_totals', 'save' );
		$new->shouldReceive( 'update_status' )->once()->with( 'on-hold', Mockery::on( fn( $n ) => ! str_contains( $n, 'Płatność' ) ), true );

		$splitter = Mockery::mock( Splitter::class );
		$splitter->shouldReceive( 'clone_order' )->andReturn( $new );
		$splitter->shouldReceive( 'move_items' )->once()->with( $order, $new, array( 2 => 3 ) );
		$splitter->shouldReceive( 'copy_stock_reduced_flag' );

		$this->assertSame( $new, ( new SplitOrder( $splitter ) )->split( $order, array( 2 => 3 ) ) );
	}

	public function test_render_meta_box_prefills_missing_quantities(): void {
		$items = $this->default_items();
		$order = $this->order( $items, 'processing' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );

		$splitter = Mockery::mock( Splitter::class );
		$splitter->shouldReceive( 'get_missing_in_order' )->andReturn( array( 1 => 40 ) );

		ob_start();
		( new SplitOrder( $splitter ) )->render_meta_box( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'data-order-id="100"', $html );
		// The meta box wrapper rendered by WordPress already uses the "nt-split-order" ID - it must not be duplicated.
		$this->assertStringNotContainsString( 'id="nt-split-order"', $html );
		$this->assertStringContainsString( 'class="nt-split-order-form"', $html );
		$this->assertMatchesRegularExpression( '/data-item-id="1"[^>]*max="50"[^>]*value="40"/s', $html );
		$this->assertMatchesRegularExpression( '/data-item-id="2"[^>]*max="3"[^>]*value="0"/s', $html );
		$this->assertStringContainsString( '<option value="processing" selected="selected">', $html );
		$this->assertStringNotContainsString( 'value="completed"', $html );
		$this->assertSame( 'nt-split-order-admin', $GLOBALS['wp_scripts'][0]['handle'] );
	}

	public function test_render_meta_box_shows_quantity_available_for_order_instead_of_negative_stock(): void {
		Functions\when( 'wc_stock_amount' )->alias( fn( $v ) => (int) $v );

		// 7 in stock, 50 ordered and already reduced -> shop stock -43.
		$reduced_product = Mockery::mock( 'WC_Product' );
		$reduced_product->shouldReceive( 'managing_stock' )->andReturn( true );
		$reduced_product->shouldReceive( 'get_stock_quantity' )->andReturn( - 43 );
		$reduced_product->shouldReceive( 'get_sku' )->andReturn( 'gm-bas-012' );

		$plain_product = Mockery::mock( 'WC_Product' );
		$plain_product->shouldReceive( 'managing_stock' )->andReturn( true );
		$plain_product->shouldReceive( 'get_stock_quantity' )->andReturn( 8 );
		$plain_product->shouldReceive( 'get_sku' )->andReturn( 'gm-bas-023' );

		$reduced = $this->item( 'Zestaw podstawek okrągłych', 50 );
		$reduced->add_meta_data( '_reduced_stock', 50 );
		$reduced->product = $reduced_product;

		$plain          = $this->item( 'Zestaw podstawek kwadratowych', 1 );
		$plain->product = $plain_product;

		$order = $this->order( array( 1 => $reduced, 2 => $plain ) );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );

		ob_start();
		( new SplitOrder( new Splitter() ) )->render_meta_box( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Dostępne dla zamówienia', $html );
		$this->assertMatchesRegularExpression( '#<td>\s*7<br/><small>stan w sklepie: -43</small></td>#', $html );
		$this->assertMatchesRegularExpression( '#<td>\s*8</td>#', $html, 'No shop stock note when it equals available quantity' );
		$this->assertMatchesRegularExpression( '/data-item-id="1"[^>]*value="43"/s', $html );
		$this->assertMatchesRegularExpression( '/data-item-id="2"[^>]*value="0"/s', $html );
	}

	public function test_render_meta_box_shows_reason_for_blocked_order(): void {
		$splitter = Mockery::mock( Splitter::class );
		$splitter->shouldNotReceive( 'get_missing_in_order' );

		ob_start();
		( new SplitOrder( $splitter ) )->render_meta_box( $this->order( $this->default_items(), 'completed' ) );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Nie można podzielić zamówienia o statusie', $html );
		$this->assertStringNotContainsString( 'nt-split-order-submit', $html );
	}
}
