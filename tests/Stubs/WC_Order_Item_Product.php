<?php
// Minimal in-memory replacement of WooCommerce WC_Order_Item_Product for unit tests.

if ( class_exists( 'WC_Order_Item_Product', false ) ) {
	return;
}

class WC_Order_Item_Product {
	public array $props = array(
		'name'         => '',
		'product_id'   => 0,
		'variation_id' => 0,
		'quantity'     => 1,
		'tax_class'    => '',
		'subtotal'     => 0,
		'subtotal_tax' => 0,
		'total'        => 0,
		'total_tax'    => 0,
		'taxes'        => array( 'total' => array(), 'subtotal' => array() ),
	);

	/** @var object[] */
	public array $meta = array();

	public $product = null;

	public int $saved = 0;

	public function set_props( array $props ): void {
		foreach ( $props as $key => $value ) {
			$this->props[ $key ] = $value;
		}
	}

	public function get_name() { return $this->props['name']; }
	public function get_product_id() { return $this->props['product_id']; }
	public function get_variation_id() { return $this->props['variation_id']; }
	public function get_quantity() { return $this->props['quantity']; }
	public function get_tax_class() { return $this->props['tax_class']; }
	public function get_subtotal() { return $this->props['subtotal']; }
	public function get_subtotal_tax() { return $this->props['subtotal_tax']; }
	public function get_total() { return $this->props['total']; }
	public function get_total_tax() { return $this->props['total_tax']; }
	public function get_taxes() { return $this->props['taxes']; }
	public function get_product() { return $this->product; }

	public function get_meta_data(): array {
		return $this->meta;
	}

	public function get_meta( $key, $single = true ) {
		foreach ( $this->meta as $meta ) {
			if ( $meta->key === $key ) {
				return $meta->value;
			}
		}

		return '';
	}

	public function add_meta_data( $key, $value, $unique = false ): void {
		if ( $unique ) {
			$this->delete_meta_data( $key );
		}
		$this->meta[] = (object) array( 'key' => $key, 'value' => $value );
	}

	public function update_meta_data( $key, $value ): void {
		$this->delete_meta_data( $key );
		$this->add_meta_data( $key, $value );
	}

	public function delete_meta_data( $key ): void {
		$this->meta = array_values( array_filter( $this->meta, fn( $m ) => $m->key !== $key ) );
	}

	public function save(): int {
		$this->saved ++;

		return 1;
	}
}
