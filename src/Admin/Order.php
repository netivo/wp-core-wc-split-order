<?php
/**
 * Created by Netivo for wp-core-wc-split-order
 * User: manveru
 * Date: 13.02.2026
 * Time: 12:13
 *
 */

namespace Netivo\Module\WooCommerce\SplitOrder\Admin;

use Netivo\Module\WooCommerce\SplitOrder\Splitter;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Handles operations related to WooCommerce split orders.
 *
 * This class provides functionality to display metadata for orders that are part of a split process
 * within the WooCommerce admin interface. It adds information about related orders (source and destinations)
 * when viewing order details.
 */
class Order {

	protected Splitter $splitter;

	public function __construct( ?Splitter $splitter = null ) {
		$this->splitter = $splitter ?? new Splitter();

		add_action( 'woocommerce_admin_order_data_after_payment_info', array( $this, 'add_split_order_info' ), 10, 1 );
	}

	/**
	 * Adds split order information to the order view in WooCommerce.
	 *
	 * Shows the order this one was split from and all orders split out of this one
	 * (an order can be both, e.g. split at checkout and later split again by an admin).
	 *
	 * @param \WC_Order $order The WooCommerce order object to check and process.
	 *
	 * @return void
	 */
	public function add_split_order_info( \WC_Order $order ): void {
		if ( $order->get_meta( '_order_split' ) !== 'yes' ) {
			return;
		}

		$lines = array();

		$parent_id = (int) $order->get_meta( '_split_from_order' );
		$parent    = $parent_id > 0 ? wc_get_order( $parent_id ) : null;
		if ( ! empty( $parent ) ) {
			$lines[] = sprintf( __( 'Zamówienie wydzielone z zamówienia: <a href="%s" target="_blank">%s</a>', 'netivo' ), esc_url( $parent->get_edit_order_url() ), esc_html( $parent->get_order_number() ) );
		}

		$children = array();
		foreach ( $this->splitter->get_child_order_ids( $order ) as $child_id ) {
			$child = wc_get_order( $child_id );
			if ( ! empty( $child ) ) {
				$children[] = $child;
			}
		}

		if ( count( $children ) === 1 ) {
			$lines[] = sprintf( __( 'Część zamówienia została wydzielona do zamówienia: <a href="%s" target="_blank">%s</a>', 'netivo' ), esc_url( $children[0]->get_edit_order_url() ), esc_html( $children[0]->get_order_number() ) );
		} elseif ( count( $children ) > 1 ) {
			$links = array_map(
				fn( $child ) => sprintf( '<a href="%s" target="_blank">%s</a>', esc_url( $child->get_edit_order_url() ), esc_html( $child->get_order_number() ) ),
				$children
			);
			$lines[] = sprintf( __( 'Części zamówienia zostały wydzielone do zamówień: %s', 'netivo' ), implode( ', ', $links ) );
		}

		if ( empty( $lines ) ) {
			return;
		}

		?>
        <div class="order_data_header">
			<?php foreach ( $lines as $line ) : ?>
                <p class="woocommerce-order-data__meta order_number"><?php echo wp_kses_post( $line ); ?></p>
			<?php endforeach; ?>
        </div>
		<?php
	}
}
