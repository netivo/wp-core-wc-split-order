<?php
/**
 * Created by Netivo for wp-core-wc-split-order
 *
 */

namespace Netivo\Module\WooCommerce\SplitOrder\Admin;

use Netivo\Module\WooCommerce\SplitOrder\Module;
use Netivo\Module\WooCommerce\SplitOrder\Splitter;
use RuntimeException;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Manual order splitting from the order edit screen.
 *
 * Adds a "Podziel zamówienie" meta box listing order items with quantities to move (prefilled with the quantity
 * missing in stock), shipping cost and status for the new order. The split is done via AJAX, because the meta box
 * lives inside the order edit form and cannot contain its own form.
 */
class SplitOrder {

	public const AJAX_ACTION = 'nt_split_order_admin';

	public const NONCE_ACTION = 'nt-split-order-admin';

	/**
	 * Order statuses which cannot be split.
	 */
	public const BLOCKED_STATUSES = array( 'completed', 'cancelled', 'refunded', 'checkout-draft', 'trash' );

	protected Splitter $splitter;

	public function __construct( ?Splitter $splitter = null ) {
		$this->splitter = $splitter ?? new Splitter();

		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_split' ) );
	}

	/**
	 * Registers the split meta box on the order edit screen (HPOS and legacy post storage).
	 *
	 * @return void
	 */
	public function register_meta_box(): void {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box(
			'nt-split-order',
			__( 'Podziel zamówienie', 'netivo' ),
			array( $this, 'render_meta_box' ),
			$screen,
			'normal',
			'low'
		);
	}

	/**
	 * Returns the reason why the order cannot be split, or null when it can.
	 *
	 * @param WC_Order $order Order to check.
	 *
	 * @return string|null
	 */
	public function get_split_block_reason( WC_Order $order ): ?string {
		if ( in_array( $order->get_status(), self::BLOCKED_STATUSES, true ) ) {
			return sprintf( __( 'Nie można podzielić zamówienia o statusie „%s”.', 'netivo' ), wc_get_order_status_name( $order->get_status() ) );
		}
		if ( ! empty( $order->get_refunds() ) ) {
			return __( 'Nie można podzielić zamówienia, w którym wykonano zwrot.', 'netivo' );
		}

		$quantity = 0;
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$quantity += $item->get_quantity();
			}
		}
		if ( $quantity <= 1 ) {
			return __( 'Zamówienie zawiera za mało produktów, aby je podzielić.', 'netivo' );
		}

		return null;
	}

	/**
	 * Renders the split meta box.
	 *
	 * @param WC_Order|\WP_Post $post_or_order Order (HPOS) or order post (legacy storage).
	 *
	 * @return void
	 */
	public function render_meta_box( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$reason = $this->get_split_block_reason( $order );
		if ( $reason !== null ) {
			echo '<p>' . esc_html( $reason ) . '</p>';

			return;
		}

		$this->enqueue_script();

		$missing = $this->splitter->get_missing_in_order( $order );
		?>
        <div class="nt-split-order-form"
             data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"
             data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>">
            <p class="description">
				<?php echo esc_html__( 'Wybrane ilości zostaną przeniesione do nowego zamówienia. Podpowiedź wypełniona jest brakującą ilością według stanu magazynowego. Niezapisane zmiany w tym zamówieniu zostaną utracone.', 'netivo' ); ?>
            </p>
            <table class="widefat striped nt-split-order-items">
                <thead>
                <tr>
                    <th><?php echo esc_html__( 'Produkt', 'netivo' ); ?></th>
                    <th><?php echo esc_html__( 'Zamówiono', 'netivo' ); ?></th>
                    <th><?php echo esc_html__( 'Dostępne dla zamówienia', 'netivo' ); ?></th>
                    <th><?php echo esc_html__( 'Przenieś do nowego zamówienia', 'netivo' ); ?></th>
                </tr>
                </thead>
                <tbody>
				<?php foreach ( $order->get_items() as $item_id => $item ) : ?>
					<?php
					if ( ! $item instanceof WC_Order_Item_Product ) {
						continue;
					}
					$product = $item->get_product();
					$sku     = $product instanceof WC_Product ? $product->get_sku() : '';
					?>
                    <tr>
                        <td>
							<?php echo esc_html( $item->get_name() ); ?>
							<?php if ( $sku ) : ?>
                                <br/><small><?php echo esc_html( $sku ); ?></small>
							<?php endif; ?>
                        </td>
                        <td><?php echo esc_html( $item->get_quantity() ); ?></td>
                        <td><?php $this->render_stock_cell( $item, $product ); ?></td>
                        <td>
                            <input type="number"
                                   class="nt-split-qty small-text"
                                   data-item-id="<?php echo esc_attr( $item_id ); ?>"
                                   min="0"
                                   max="<?php echo esc_attr( $item->get_quantity() ); ?>"
                                   step="1"
                                   value="<?php echo esc_attr( $missing[ $item_id ] ?? 0 ); ?>"
                                   aria-label="<?php echo esc_attr( sprintf( __( 'Ilość do przeniesienia: %s', 'netivo' ), $item->get_name() ) ); ?>"/>
                        </td>
                    </tr>
				<?php endforeach; ?>
                </tbody>
            </table>
            <p>
                <label for="nt-split-shipping-cost"><?php echo esc_html__( 'Koszt dostawy nowego zamówienia (netto)', 'netivo' ); ?></label><br/>
                <input type="text" id="nt-split-shipping-cost" class="short wc_input_price" value="0" inputmode="decimal"/>
            </p>
            <p>
                <label for="nt-split-status"><?php echo esc_html__( 'Status nowego zamówienia', 'netivo' ); ?></label><br/>
                <select id="nt-split-status">
					<?php foreach ( wc_get_order_statuses() as $status_key => $status_name ) : ?>
						<?php
						$status = $this->strip_status_prefix( $status_key );
						if ( in_array( $status, self::BLOCKED_STATUSES, true ) ) {
							continue;
						}
						?>
                        <option value="<?php echo esc_attr( $status ); ?>" <?php selected( $status, $order->get_status() ); ?>>
							<?php echo esc_html( $status_name ); ?>
                        </option>
					<?php endforeach; ?>
                </select>
            </p>
            <p>
                <label for="nt-split-note"><?php echo esc_html__( 'Notatka (opcjonalnie, widoczna tylko dla obsługi)', 'netivo' ); ?></label><br/>
                <textarea id="nt-split-note" rows="2" class="large-text"></textarea>
            </p>
            <p>
                <button type="button" id="nt-split-order-submit" class="button button-primary">
					<?php echo esc_html__( 'Podziel zamówienie', 'netivo' ); ?>
                </button>
                <span class="spinner"></span>
            </p>
            <div class="nt-split-order-message" role="alert" aria-live="assertive"></div>
        </div>
		<?php
	}

	/**
	 * AJAX handler of the split action.
	 *
	 * @return void Sends a JSON response and terminates execution.
	 */
	public function ajax_split(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'Brak uprawnień do edycji zamówień.', 'netivo' ) ), 403 );
		}

		$order = wc_get_order( absint( $_POST['order_id'] ?? 0 ) );
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Nie znaleziono zamówienia.', 'netivo' ) ), 404 );
		}

		$quantities = isset( $_POST['quantities'] ) && is_array( $_POST['quantities'] ) ? wp_unslash( $_POST['quantities'] ) : array();
		$shipping   = isset( $_POST['shipping_cost'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['shipping_cost'] ) ) ) : 0;
		$status     = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$note       = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

		try {
			$new_order = $this->split( $order, $quantities, (float) $shipping, $status, $note );
		} catch ( RuntimeException $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 400 );
		}

		wp_send_json_success( array(
			'order_id'     => $new_order->get_id(),
			'order_number' => $new_order->get_order_number(),
			'edit_url'     => $new_order->get_edit_order_url(),
			'reload_url'   => $order->get_edit_order_url(),
			'message'      => sprintf( __( 'Utworzono zamówienie #%s.', 'netivo' ), $new_order->get_order_number() ),
		) );
	}

	/**
	 * Splits the order: moves the given quantities to a new order.
	 *
	 * @param WC_Order $order Order to split.
	 * @param array $quantities Quantity to move indexed by order item ID.
	 * @param float $shipping_cost Net shipping cost of the new order (0 = no shipping line).
	 * @param string $status Status of the new order (empty = same as the source order).
	 * @param string $note Optional note added to both orders.
	 *
	 * @return WC_Order The new order.
	 * @throws RuntimeException When the order cannot be split or the input is invalid.
	 */
	public function split( WC_Order $order, array $quantities, float $shipping_cost = 0, string $status = '', string $note = '' ): WC_Order {
		$reason = $this->get_split_block_reason( $order );
		if ( $reason !== null ) {
			throw new RuntimeException( $reason );
		}

		$to_move = $this->validate_quantities( $order, $quantities );
		$status  = $this->validate_status( $order, $status );

		if ( $shipping_cost < 0 ) {
			throw new RuntimeException( __( 'Koszt dostawy nie może być ujemny.', 'netivo' ) );
		}

		$summary = array();
		foreach ( $to_move as $item_id => $qty ) {
			$summary[] = sprintf( '%s × %s', $order->get_item( $item_id )->get_name(), $qty );
		}

		$new_order = $this->splitter->clone_order( $order );
		$this->splitter->move_items( $order, $new_order, $to_move );

		if ( $shipping_cost > 0 ) {
			$new_order->add_item( $this->create_shipping_item( $order, $shipping_cost ) );
		}

		$order->calculate_totals();
		$new_order->calculate_totals();

		$order->save();
		$new_order->save();

		$this->splitter->copy_stock_reduced_flag( $order, $new_order );

		$items_text = implode( ', ', $summary );
		$note_text  = $note !== '' ? "\n" . $note : '';

		$order->add_order_note(
			sprintf( __( 'Część zamówienia wydzielona do zamówienia #%1$s: %2$s.', 'netivo' ), $new_order->get_order_number(), $items_text ) . $note_text,
			0,
			true
		);

		$new_note = sprintf( __( 'Zamówienie wydzielone z zamówienia #%1$s: %2$s.', 'netivo' ), $order->get_order_number(), $items_text );
		if ( $order->is_paid() ) {
			$new_note .= ' ' . sprintf( __( 'Płatność została zarejestrowana w zamówieniu #%s — ewentualny zwrot wykonaj z tamtego zamówienia.', 'netivo' ), $order->get_order_number() );
		}
		$new_order->update_status( $status, $new_note . $note_text, true );

		do_action( 'nt_split_order_admin_split', $new_order, $order, $to_move );

		return $new_order;
	}

	/**
	 * Validates quantities posted from the meta box.
	 *
	 * @param WC_Order $order Order to split.
	 * @param array $quantities Raw quantities indexed by order item ID.
	 *
	 * @return array<int, int|float> Quantities to move (only positive), indexed by order item ID.
	 * @throws RuntimeException When the input is invalid.
	 */
	protected function validate_quantities( WC_Order $order, array $quantities ): array {
		$to_move   = array();
		$remaining = 0;

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$raw = $quantities[ $item_id ] ?? 0;
			if ( $raw === '' || $raw === null ) {
				$raw = 0;
			}
			if ( ! is_numeric( $raw ) || $raw < 0 || $raw > $item->get_quantity() || floor( (float) $raw ) != $raw ) {
				throw new RuntimeException( sprintf( __( 'Nieprawidłowa ilość dla produktu „%s”.', 'netivo' ), $item->get_name() ) );
			}
			$qty = 0 + $raw;
			if ( $qty > 0 ) {
				$to_move[ $item_id ] = $qty;
			}
			$remaining += $item->get_quantity() - $qty;
		}

		foreach ( array_keys( $quantities ) as $item_id ) {
			if ( ! $order->get_item( $item_id ) instanceof WC_Order_Item_Product ) {
				throw new RuntimeException( __( 'Wybrana pozycja nie należy do tego zamówienia.', 'netivo' ) );
			}
		}

		if ( empty( $to_move ) ) {
			throw new RuntimeException( __( 'Wybierz co najmniej jeden produkt do przeniesienia.', 'netivo' ) );
		}
		if ( $remaining <= 0 ) {
			throw new RuntimeException( __( 'W zamówieniu musi zostać co najmniej jeden produkt.', 'netivo' ) );
		}

		return $to_move;
	}

	/**
	 * Validates the status for the new order.
	 *
	 * @param WC_Order $order Source order (its status is the default).
	 * @param string $status Requested status, with or without the `wc-` prefix.
	 *
	 * @return string Status without the `wc-` prefix.
	 * @throws RuntimeException When the status is not allowed.
	 */
	protected function validate_status( WC_Order $order, string $status ): string {
		$status = $status === '' ? $order->get_status() : $this->strip_status_prefix( $status );

		if ( in_array( $status, self::BLOCKED_STATUSES, true ) || ! array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ) {
			throw new RuntimeException( __( 'Nieprawidłowy status nowego zamówienia.', 'netivo' ) );
		}

		return $status;
	}

	/**
	 * Creates a shipping line for the new order, using the shipping method of the source order.
	 * Taxes are calculated by WooCommerce in calculate_totals().
	 *
	 * @param WC_Order $order Source order.
	 * @param float $cost Net shipping cost.
	 *
	 * @return \WC_Order_Item_Shipping
	 */
	protected function create_shipping_item( WC_Order $order, float $cost ): \WC_Order_Item_Shipping {
		$methods = $order->get_shipping_methods();
		$source  = reset( $methods );

		$item = new \WC_Order_Item_Shipping();
		$item->set_method_title( $source ? $source->get_method_title() : __( 'Dostawa', 'netivo' ) );
		$item->set_method_id( $source ? $source->get_method_id() : '' );
		if ( $source ) {
			$item->set_instance_id( $source->get_instance_id() );
		}
		$item->set_total( $cost );

		return $item;
	}

	/**
	 * Renders the "available for this order" cell.
	 *
	 * For products managing stock it shows the quantity available for this order (stock already reduced by
	 * the order is added back), with the current shop stock below when it differs - e.g. "7" and
	 * "stan w sklepie: -43" for 50 ordered units when only 7 were in stock.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @param WC_Product|null|false $product Product.
	 *
	 * @return void
	 */
	protected function render_stock_cell( WC_Order_Item_Product $item, $product ): void {
		if ( ! $product instanceof WC_Product ) {
			echo '—';

			return;
		}

		$reduced   = (float) $item->get_meta( '_reduced_stock', true );
		$available = $this->splitter->get_available_quantity( $product, $reduced );
		if ( $available === null ) {
			echo esc_html( $this->get_stock_status_label( $product ) );

			return;
		}

		echo esc_html( $available );

		$stock = (float) $product->get_stock_quantity();
		if ( $stock != $available ) {
			echo '<br/><small>' . esc_html( sprintf( __( 'stan w sklepie: %s', 'netivo' ), wc_stock_amount( $stock ) ) ) . '</small>';
		}
	}

	/**
	 * Returns a human-readable stock status label for products not managing stock.
	 *
	 * @param WC_Product $product Product.
	 *
	 * @return string
	 */
	protected function get_stock_status_label( WC_Product $product ): string {
		return match ( $product->get_stock_status() ) {
			'instock' => __( 'Dostępny', 'netivo' ),
			'onbackorder' => __( 'Na zamówienie', 'netivo' ),
			default => __( 'Brak', 'netivo' ),
		};
	}

	/**
	 * Enqueues the meta box script.
	 *
	 * @return void
	 */
	protected function enqueue_script(): void {
		wp_enqueue_script(
			'nt-split-order-admin',
			Module::get_module_uri() . '/dist/admin-split-order.js',
			array( 'jquery' ),
			'1.1.2',
			true
		);

		wp_localize_script(
			'nt-split-order-admin',
			'nt_split_order_admin',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'action'   => self::AJAX_ACTION,
				'i18n'     => array(
					'confirm' => __( 'Podzielić zamówienie? Niezapisane zmiany w tym zamówieniu zostaną utracone.', 'netivo' ),
					'empty'   => __( 'Wybierz co najmniej jeden produkt do przeniesienia.', 'netivo' ),
					'error'   => __( 'Nie udało się podzielić zamówienia. Spróbuj ponownie.', 'netivo' ),
				),
			)
		);
	}

	/**
	 * Removes the `wc-` prefix from a status key.
	 *
	 * @param string $status Status.
	 *
	 * @return string
	 */
	protected function strip_status_prefix( string $status ): string {
		return str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}
}
