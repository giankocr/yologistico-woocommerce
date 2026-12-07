<?php

use PHPUnit\Framework\TestCase;

/**
 * Temas y opción de webhooks (sin WooCommerce: no crea WC_Webhook reales).
 */
final class WebhooksTest extends TestCase {

	public function test_temas_pedido_creado_actualizado_eliminado(): void {
		$this->assertSame(
			array( 'order.created', 'order.updated', 'order.deleted' ),
			YL_Webhooks::topics()
		);
	}

	public function test_option_keys_estables(): void {
		$this->assertSame( 'yologistico_webhook_ids', YL_Webhooks::OPTION_IDS );
		$this->assertSame( 'yologistico_webhook_url', YL_Webhooks::OPTION_URL );
	}
}
