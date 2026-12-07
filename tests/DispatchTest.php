<?php
/**
 * Marca / reintento de envío a YoLogistico (sin WordPress real).
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/class-yl-dispatch.php';

final class DispatchTest extends TestCase {

	public function test_mark_solo_la_primera_vez(): void {
		$order = new WC_Order();

		$this->assertTrue( YL_Dispatch::mark( $order ) );
		$this->assertTrue( YL_Dispatch::is_marked( $order ) );
		$this->assertSame( '1', $order->get_meta( YL_Dispatch::META_ATTEMPTS ) );
		$this->assertSame( 1, $order->saved );

		$this->assertFalse( YL_Dispatch::mark( $order ) );
		$this->assertSame( 1, $order->saved, 'mark no debe guardar de nuevo si ya estaba marcado' );
		$this->assertSame( '1', $order->get_meta( YL_Dispatch::META_ATTEMPTS ) );
	}

	public function test_rematch_vuelve_a_guardar_aunque_ya_este_marcado(): void {
		$order = new WC_Order();
		YL_Dispatch::mark( $order );
		$first_at = (string) $order->get_meta( YL_Dispatch::META_AT );

		YL_Dispatch::rematch( $order );

		$this->assertTrue( YL_Dispatch::is_marked( $order ) );
		$this->assertSame( '2', $order->get_meta( YL_Dispatch::META_ATTEMPTS ) );
		$this->assertSame( 2, $order->saved );
		$this->assertNotSame( '', (string) $order->get_meta( YL_Dispatch::META_AT ) );
		$this->assertNotSame( '', $first_at );
	}
}
