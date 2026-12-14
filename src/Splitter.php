<?php
/**
 * Created by Netivo for wp-core-wc-split-order
 *
 */

namespace Netivo\Module\WooCommerce\SplitOrder;

use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Shared order splitting logic used by both checkout (automatic split) and the admin panel (manual split).
 *
 * - Calculates missing quantities for cart and order items (variation aware).
 * - Clones an order into a new, linked order.
 * - Moves whole or partial order items between orders, keeping totals, taxes and stock reduction meta consistent.
 */
class Splitter {

	/**
	 * Calculates how many units of the product are missing to fulfill the requested quantity.
	 *
	 * @param WC_Product $product Product (or variation) to check.
	 * @param int|float $quantity Requested quantity.
	 * @param int|float $already_reduced Quantity already deducted from stock for this request
	 *                                   (order item `_reduced_stock` meta), so it is not counted twice.
	 *
	 * @return int|float Missing quantity, 0 when the product is available.
	 */
	public function get_missing_quantity( WC_Product $product, int|float $quantity, int|float $already_reduced = 0 ): int|float {
		if ( $quantity <= 0 ) {
			return 0;
		}

		$available = $this->get_available_quantity( $product, $already_reduced );
		if ( $available !== null ) {
			$missing = $quantity - $available;

			return $missing > 0 ? $missing : 0;
		}

		return $product->get_stock_status() === 'instock' ? 0 : $quantity;
	}

	/**
	 * Returns how many units are available for the request (order item or cart item).
	 *
	 * Stock already reduced for this request is added back, so for an order whose stock was reduced
	 * (e.g. stock 7, ordered 50, current stock -43) the result is 7, not -43.
	 *
	 * @param WC_Product $product Product (or variation) to check.
	 * @param int|float $already_reduced Quantity already deducted from stock for this request (`_reduced_stock` meta).
	 *
	 * @return int|float|null Available quantity (never negative), or null when the product does not manage stock.
	 */
	public function get_available_quantity( WC_Product $product, int|float $already_reduced = 0 ): int|float|null {
		if ( ! $product->managing_stock() ) {
			return null;
		}

		$available = (float) $product->get_stock_quantity() + (float) $already_reduced;
		if ( $available <= 0 ) {
			return 0;
		}

		return floor( $available ) == $available ? (int) $available : $available;
	}

	/**
	 * Returns missing quantities for cart items.
	 *
	 * @param \WC_Cart $cart Cart to check.
	 *
	 * @return array<string, int|float> Missing quantity indexed by cart item key, only items with something missing.
	 */
	public function get_missing_in_cart( \WC_Cart $cart ): array {
		$missing = array();
		foreach ( $cart->get_cart() as $key => $cart_item ) {
			$product_id = ! empty( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : ( $cart_item['product_id'] ?? 0 );
			$product    = wc_get_product( $product_id );
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$qty = $this->get_missing_quantity( $product, $cart_item['quantity'] ?? 0 );
			if ( $qty > 0 ) {
				$missing[ $key ] = $qty;
			}
		}

		return $missing;
	}

	/**
	 * Returns missing quantities for order line items.
	 *
	 * Stock already reduced by this order (item `_reduced_stock` meta) is treated as available for the item,
	 * so the result is the same before and after WooCommerce reduces stock levels.
	 *
	 * @param WC_Order $order Order to check.
	 *
	 * @return array<int, int|float> Missing quantity indexed by order item ID, only items with something missing.
	 */
	public function get_missing_in_order( WC_Order $order ): array {
		$missing = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$reduced = (float) $item->get_meta( '_reduced_stock', true );
			$qty     = $this->get_missing_quantity( $product, $item->get_quantity(), $reduced );
			if ( $qty > 0 ) {
				$missing[ $item_id ] = $qty;
			}
		}

		return $missing;
	}

	/**
	 * Creates a new order with customer, address and payment data copied from the given order
	 * and links both orders with split meta (not saved — caller saves both orders).
	 *
	 * @param WC_Order $order Source order.
	 *
	 * @return WC_Order The newly created order.
	 */
	public function clone_order( WC_Order $order ): WC_Order {
		$new_order = wc_create_order( array(
			'customer_id' => $order->get_customer_id(),
		) );

		// Amounts are copied as-is, so the new order must keep the source currency and tax mode,
		// otherwise wc_create_order() falls back to the store default (e.g. 12 EUR would become 12 PLN).
		$new_order->set_props( array(
			'currency'             => $order->get_currency(),
			'prices_include_tax'   => $order->get_prices_include_tax(),
			'billing_first_name'   => $order->get_billing_first_name(),
			'billing_last_name'    => $order->get_billing_last_name(),
			'billing_company'      => $order->get_billing_company(),
			'billing_address_1'    => $order->get_billing_address_1(),
			'billing_address_2'    => $order->get_billing_address_2(),
			'billing_city'         => $order->get_billing_city(),
			'billing_state'        => $order->get_billing_state(),
			'billing_postcode'     => $order->get_billing_postcode(),
			'billing_country'      => $order->get_billing_country(),
			'billing_email'        => $order->get_billing_email(),
			'billing_phone'        => $order->get_billing_phone(),
			'shipping_first_name'  => $order->get_shipping_first_name(),
			'shipping_last_name'   => $order->get_shipping_last_name(),
			'shipping_company'     => $order->get_shipping_company(),
			'shipping_address_1'   => $order->get_shipping_address_1(),
			'shipping_address_2'   => $order->get_shipping_address_2(),
			'shipping_city'        => $order->get_shipping_city(),
			'shipping_state'       => $order->get_shipping_state(),
			'shipping_postcode'    => $order->get_shipping_postcode(),
			'shipping_country'     => $order->get_shipping_country(),
			'shipping_phone'       => $order->get_shipping_phone(),
			'payment_method'       => $order->get_payment_method(),
			'payment_method_title' => $order->get_payment_method_title(),
			'customer_note'        => $order->get_customer_note(),
		) );

		$new_order->update_meta_data( '_order_split', 'yes' );
		$new_order->update_meta_data( '_split_from_order', $order->get_id() );

		foreach ( array( '_nip', '_fv_vat', '_is_b2b_order' ) as $meta_key ) {
			if ( $order->get_meta( $meta_key ) ) {
				$new_order->update_meta_data( $meta_key, $order->get_meta( $meta_key ) );
			}
		}

		$children   = $this->get_child_order_ids( $order );
		$children[] = $new_order->get_id();

		$order->update_meta_data( '_order_split', 'yes' );
		$order->update_meta_data( '_split_to_order', $new_order->get_id() );
		$order->update_meta_data( '_split_to_orders', array_values( array_unique( $children ) ) );

		return $new_order;
	}

	/**
	 * Returns IDs of all orders split out of the given order (supports legacy single `_split_to_order` meta).
	 *
	 * @param WC_Order $order Source order.
	 *
	 * @return int[]
	 */
	public function get_child_order_ids( WC_Order $order ): array {
		$ids = $order->get_meta( '_split_to_orders' );
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();

		$legacy = (int) $order->get_meta( '_split_to_order' );
		if ( $legacy > 0 && ! in_array( $legacy, $ids, true ) ) {
			array_unshift( $ids, $legacy );
		}

		return array_values( array_filter( $ids ) );
	}

	/**
	 * Moves order items (whole or partial quantities) from the source order to the target order.
	 *
	 * Totals and taxes are split proportionally (the remaining part is calculated by subtraction, so the sum
	 * stays exact) and `_reduced_stock` meta is split as well, so WooCommerce neither reduces stock twice
	 * nor restores it incorrectly. Orders are not saved and totals are not recalculated — caller does that.
	 *
	 * @param WC_Order $source Order to move items from.
	 * @param WC_Order $target Order to move items to.
	 * @param array<int, int|float> $quantities Quantity to move indexed by source order item ID.
	 *
	 * @return array<int, int|float> Actually moved quantities indexed by source order item ID.
	 */
	public function move_items( WC_Order $source, WC_Order $target, array $quantities ): array {
		$moved = array();
		// Use the order's own item instances: WC_Order::get_item() loads a fresh copy from the database by default,
		// so changes made to it would be ignored by $source->calculate_totals().
		$items = $source->get_items();
		foreach ( $quantities as $item_id => $qty ) {
			$item = $items[ $item_id ] ?? null;
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$original_qty = $item->get_quantity();
			$qty          = min( (float) $qty, (float) $original_qty );
			if ( $qty <= 0 || $original_qty <= 0 ) {
				continue;
			}
			$is_whole = $qty >= $original_qty;
			$ratio    = $is_whole ? 1 : $qty / $original_qty;

			$new_item = $this->create_item();
			$new_item->set_props( array(
				'name'         => $item->get_name(),
				'product_id'   => $item->get_product_id(),
				'variation_id' => $item->get_variation_id(),
				'quantity'     => $is_whole ? $original_qty : $qty,
				'tax_class'    => $item->get_tax_class(),
				'subtotal'     => (float) $item->get_subtotal() * $ratio,
				'subtotal_tax' => (float) $item->get_subtotal_tax() * $ratio,
				'total'        => (float) $item->get_total() * $ratio,
				'total_tax'    => (float) $item->get_total_tax() * $ratio,
				'taxes'        => $this->scale_taxes( $item->get_taxes(), $ratio ),
			) );
			foreach ( $item->get_meta_data() as $meta ) {
				$new_item->add_meta_data( $meta->key, $meta->value );
			}

			if ( $is_whole ) {
				$target->add_item( $new_item );
				$source->remove_item( $item_id );
				$moved[ $item_id ] = $original_qty;
				continue;
			}

			$reduced = $item->get_meta( '_reduced_stock', true );
			if ( $reduced !== '' && $reduced !== null && $reduced !== false ) {
				$moved_reduced     = min( (float) $reduced, $qty );
				$remaining_reduced = (float) $reduced - $moved_reduced;
				$new_item->update_meta_data( '_reduced_stock', $moved_reduced );
				if ( $remaining_reduced > 0 ) {
					$item->update_meta_data( '_reduced_stock', $remaining_reduced );
				} else {
					$item->delete_meta_data( '_reduced_stock' );
				}
			}

			$item->set_props( array(
				'quantity'     => $original_qty - $qty,
				'subtotal'     => (float) $item->get_subtotal() - (float) $new_item->get_subtotal(),
				'subtotal_tax' => (float) $item->get_subtotal_tax() - (float) $new_item->get_subtotal_tax(),
				'total'        => (float) $item->get_total() - (float) $new_item->get_total(),
				'total_tax'    => (float) $item->get_total_tax() - (float) $new_item->get_total_tax(),
				'taxes'        => $this->subtract_taxes( $item->get_taxes(), $new_item->get_taxes() ),
			) );
			$item->save();

			$target->add_item( $new_item );
			$moved[ $item_id ] = $qty;
		}

		return $moved;
	}

	/**
	 * Marks the target order as "stock reduced" when the source order already had its stock reduced.
	 *
	 * Moved items carry their `_reduced_stock` meta, so stock is never reduced twice. Without the order level flag,
	 * however, cancelling the target order (e.g. while still pending) would not restore stock. Call after both
	 * orders are saved.
	 *
	 * @param WC_Order $source Order the items were moved from.
	 * @param WC_Order $target Order the items were moved to.
	 *
	 * @return void
	 */
	public function copy_stock_reduced_flag( WC_Order $source, WC_Order $target ): void {
		$store = $source->get_data_store();
		if ( empty( $store ) || ! $store->get_stock_reduced( $source->get_id() ) ) {
			return;
		}

		if ( method_exists( $target, 'set_order_stock_reduced' ) ) {
			$target->set_order_stock_reduced( true );
			$target->save();

			return;
		}

		$target->get_data_store()->set_stock_reduced( $target->get_id(), true );
	}

	/**
	 * Creates an empty product order item. Separate method so tests can replace it.
	 *
	 * @return WC_Order_Item_Product
	 */
	protected function create_item(): WC_Order_Item_Product {
		return new WC_Order_Item_Product();
	}

	/**
	 * Multiplies every tax amount in an order item taxes array (`['total' => [...], 'subtotal' => [...]]`).
	 *
	 * @param array $taxes Taxes array.
	 * @param float|int $ratio Multiplier.
	 *
	 * @return array
	 */
	protected function scale_taxes( array $taxes, float|int $ratio ): array {
		$result = array();
		foreach ( array( 'total', 'subtotal' ) as $type ) {
			$result[ $type ] = array();
			foreach ( $taxes[ $type ] ?? array() as $rate_id => $amount ) {
				$result[ $type ][ $rate_id ] = is_numeric( $amount ) ? (float) $amount * $ratio : $amount;
			}
		}

		return $result;
	}

	/**
	 * Subtracts taxes array $b from $a per type and rate.
	 *
	 * @param array $a Taxes array.
	 * @param array $b Taxes array to subtract.
	 *
	 * @return array
	 */
	protected function subtract_taxes( array $a, array $b ): array {
		$result = array();
		foreach ( array( 'total', 'subtotal' ) as $type ) {
			$result[ $type ] = array();
			foreach ( $a[ $type ] ?? array() as $rate_id => $amount ) {
				$sub                         = $b[ $type ][ $rate_id ] ?? 0;
				$result[ $type ][ $rate_id ] = is_numeric( $amount ) ? (float) $amount - (float) $sub : $amount;
			}
		}

		return $result;
	}
}
