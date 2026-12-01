<?php
// Minimal in-memory replacement of WooCommerce WC_Order_Item_Shipping for unit tests.

if ( class_exists( 'WC_Order_Item_Shipping', false ) ) {
	return;
}

class WC_Order_Item_Shipping {
	public string $method_title = '';
	public string $method_id = '';
	public $instance_id = 0;
	public $total = 0;

	public function set_method_title( $value ): void { $this->method_title = (string) $value; }
	public function set_method_id( $value ): void { $this->method_id = (string) $value; }
	public function set_instance_id( $value ): void { $this->instance_id = $value; }
	public function set_total( $value ): void { $this->total = $value; }
	public function get_method_title() { return $this->method_title; }
	public function get_method_id() { return $this->method_id; }
	public function get_instance_id() { return $this->instance_id; }
	public function get_total() { return $this->total; }
}
