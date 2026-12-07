<?php

use PHPUnit\Framework\TestCase;

/**
 * Reglas del endpoint que recibe el avance desde YoLogistico.
 */
final class ShipmentEndpointTest extends TestCase {

	const SECRET = 'ylwh_secreto_de_prueba';

	protected function setUp(): void {
		$GLOBALS['yl_options']    = array( 'yologistico_secret' => self::SECRET );
		$GLOBALS['yl_transients'] = array();
		$GLOBALS['yl_orders']     = array( 501 => new WC_Order() );
	}

	private function shipment( string $stage = 'awaiting_pickup' ): array {
		return array(
			'schema_version'    => 1,
			'external_order_id' => '501',
			'order_number'      => '#501',
			'mode'              => 'pair',
			'stage'             => $stage,
			'stage_label'       => 'Esperando recogida',
			'stages'            => array( array( 'code' => 'awaiting_pickup', 'label' => 'Esperando recogida' ) ),
			'timezone'          => 'America/Costa_Rica',
			'tracking_url'      => 'https://app.yologistico.com/track/abc',
			'pickup'            => array(
				'title'         => 'Recogida en el comercio',
				'status'        => 'pending',
				'status_label'  => 'Pendiente',
				'scheduled_for' => null,
				'time_window'   => array( 'start' => null, 'end' => null ),
				'steps'         => array( array( 'code' => 'x', 'label' => '<b>Empaque</b> revisado', 'occurred_at' => '2026-12-04T10:00:00Z' ) ),
				'fields'        => array(),
			),
			'delivery'          => array( 'title' => 'Entrega al comprador', 'status' => 'pending', 'status_label' => 'Pendiente' ),
		);
	}

	private function request( array $payload, ?string $secret = null, ?int $t = null, string $event = '0190a3c2-1111-7000-8000-000000000001' ): WP_REST_Request {
		$body = json_encode( $payload );

		return new WP_REST_Request(
			$body,
			array(
				'x_yologistico_signature' => YL_Signature::sign( $body, $secret ?? self::SECRET, $t ),
				'x_yologistico_event_id'  => $event,
			)
		);
	}

	private function call( WP_REST_Request $request ) {
		$auth = YL_Rest::authorize( $request );

		return true === $auth ? YL_Rest::handle( $request ) : $auth;
	}

	public function test_rechaza_firma_de_otro_secreto(): void {
		$result = $this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $this->shipment() ), 'otro' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 401, $result->status() );
		$this->assertSame( array(), $GLOBALS['yl_orders'][501]->meta );
	}

	public function test_rechaza_firma_vieja(): void {
		$result = $this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $this->shipment() ), null, time() - 900 ) );

		$this->assertSame( 401, $result->status() );
	}

	public function test_sin_secreto_configurado_nada_pasa(): void {
		$GLOBALS['yl_options'] = array();
		$result                = $this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $this->shipment() ), '' ) );

		$this->assertSame( 503, $result->status() );
		$this->assertSame( 'yologistico_missing_secret', $result->code );
	}

	public function test_guarda_el_envio_limpio_y_anota_el_cambio_de_etapa(): void {
		$result = $this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $this->shipment() ) ) );
		$order  = $GLOBALS['yl_orders'][501];

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 'awaiting_pickup', $order->meta['_yologistico_stage'] );
		$this->assertSame( 'Empaque revisado', $order->meta['_yologistico_shipment']['pickup']['steps'][0]['label'] );
		$this->assertArrayNotHasKey( 'code', $order->meta['_yologistico_shipment']['pickup']['steps'][0] );
		$this->assertSame( 'https://app.yologistico.com/track/abc', $order->meta['_yologistico_tracking_url'] );
		$this->assertSame( array( 'YoLogistico: Esperando recogida' ), $order->notes );
	}

	public function test_el_mismo_mensaje_repetido_no_se_aplica_dos_veces(): void {
		$request = $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $this->shipment() ) );
		$this->call( $request );
		$second = $this->call( $request );

		$this->assertTrue( $second->data['duplicate'] );
		$this->assertSame( 1, $GLOBALS['yl_orders'][501]->saved );
	}

	public function test_un_mensaje_mas_viejo_no_pisa_al_nuevo(): void {
		$now = time();
		$this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $this->shipment( 'picked_up' ) ), null, $now ) );
		$old = $this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $this->shipment( 'awaiting_pickup' ) ), null, $now - 60, '0190a3c2-1111-7000-8000-000000000002' ) );

		$this->assertTrue( $old->data['stale'] );
		$this->assertSame( 'picked_up', $GLOBALS['yl_orders'][501]->meta['_yologistico_stage'] );
	}

	public function test_pedido_inexistente_responde_404(): void {
		$result = $this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '999', 'shipment' => $this->shipment() ) ) );

		$this->assertSame( 404, $result->status() );
	}

	public function test_no_guarda_enlaces_de_dominios_no_permitidos(): void {
		$shipment                 = $this->shipment();
		$shipment['tracking_url'] = 'https://evil.example.com/phish';
		$this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $shipment ) ) );

		$this->assertSame( '', $GLOBALS['yl_orders'][501]->meta['_yologistico_tracking_url'] );
	}

	public function test_rechaza_etapas_desconocidas(): void {
		$result = $this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $this->shipment( 'hackeado' ) ) ) );

		$this->assertSame( 422, $result->status() );
	}

	public function test_al_entregar_marca_el_pedido_como_completado(): void {
		$shipment                 = $this->shipment( 'delivered' );
		$shipment['stage_label']  = 'Entregado';
		$shipment['delivery']     = array(
			'title'        => 'Entrega al comprador',
			'status'       => 'delivered',
			'status_label' => 'Entregado',
		);

		$result = $this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $shipment ) ) );
		$order  = $GLOBALS['yl_orders'][501];

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 'completed', $result->data['order_status'] );
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertSame( 'delivered', $order->meta['_yologistico_stage'] );
		$this->assertContains( 'Pedido marcado como Completado: YoLogistico confirmó la entrega.', $order->notes );
	}

	public function test_si_ya_esta_completado_no_vuelve_a_cambiar_el_estado(): void {
		$order         = $GLOBALS['yl_orders'][501];
		$order->status = 'completed';

		$shipment                = $this->shipment( 'delivered' );
		$shipment['stage_label'] = 'Entregado';

		$result = $this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $shipment ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertArrayNotHasKey( 'order_status', $result->data );
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertNotContains( 'Pedido marcado como Completado: YoLogistico confirmó la entrega.', $order->notes );
	}

	public function test_no_completa_si_el_pedido_esta_cancelado(): void {
		$order         = $GLOBALS['yl_orders'][501];
		$order->status = 'cancelled';

		$shipment                = $this->shipment( 'delivered' );
		$shipment['stage_label'] = 'Entregado';

		$this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $shipment ) ) );

		$this->assertSame( 'cancelled', $order->get_status() );
	}

	public function test_una_etapa_intermedia_no_completa_el_pedido(): void {
		$this->call( $this->request( array( 'schema_version' => 1, 'external_ref' => '501', 'shipment' => $this->shipment( 'out_for_delivery' ) ) ) );

		$this->assertSame( 'processing', $GLOBALS['yl_orders'][501]->get_status() );
	}
}
