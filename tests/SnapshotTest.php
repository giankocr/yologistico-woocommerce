<?php

use PHPUnit\Framework\TestCase;

final class SnapshotTest extends TestCase {

	public function test_texto_sin_html_ni_controles_y_con_tope(): void {
		$this->assertSame( 'hola mundo', YL_Snapshot::text( "<script>x</script>hola\x07 mundo", 50 ) );
		$this->assertSame( 'abc', YL_Snapshot::text( 'abcdef', 3 ) );
		$this->assertSame( '', YL_Snapshot::text( array( 'x' ), 3 ) );
	}

	public function test_url_solo_https_y_dominios_permitidos(): void {
		$allowed = array( 'yologistico.com' );

		$this->assertSame( 'https://app.yologistico.com/t/1', YL_Snapshot::url( 'https://app.yologistico.com/t/1', $allowed ) );
		$this->assertSame( '', YL_Snapshot::url( 'http://app.yologistico.com/t/1', $allowed ) );
		$this->assertSame( '', YL_Snapshot::url( 'https://yologistico.com.evil.io/t', $allowed ) );
		$this->assertSame( '', YL_Snapshot::url( 'javascript:alert(1)', $allowed ) );
		$this->assertSame( '', YL_Snapshot::url( 'https://user:pw@yologistico.com/t', $allowed ) );
	}

	public function test_modo_desconocido_cae_en_single_y_estado_desconocido_en_pending(): void {
		$snap = YL_Snapshot::sanitize(
			array(
				'schema_version' => 1,
				'stage'          => 'ready_for_dispatch',
				'mode'           => 'raro',
				'delivery'       => array( 'status' => 'volando' ),
				'timezone'       => 'Marte/Base',
			)
		);

		$this->assertSame( 'single', $snap['mode'] );
		$this->assertSame( 'pending', $snap['delivery']['status'] );
		$this->assertNull( $snap['pickup'] );
		$this->assertSame( 'UTC', $snap['timezone'] );
	}

	public function test_merchant_can_edit_antes_de_ruta_y_bloquea_en_ruta(): void {
		$this->assertTrue( YL_Snapshot::merchant_can_edit( null ) );
		$this->assertTrue( YL_Snapshot::merchant_can_edit( array() ) );
		$this->assertTrue(
			YL_Snapshot::merchant_can_edit(
				array(
					'stage'    => 'ready_for_dispatch',
					'delivery' => array( 'status' => 'assigned' ),
				)
			)
		);
		$this->assertFalse(
			YL_Snapshot::merchant_can_edit(
				array(
					'stage'    => 'out_for_delivery',
					'delivery' => array( 'status' => 'in_transit' ),
				)
			)
		);
		$this->assertFalse(
			YL_Snapshot::merchant_can_edit(
				array(
					'stage'    => 'ready_for_dispatch',
					'delivery' => array( 'status' => 'in_transit' ),
				)
			)
		);
		$this->assertFalse(
			YL_Snapshot::merchant_can_edit(
				array(
					'stage'    => 'delivered',
					'delivery' => array( 'status' => 'delivered' ),
				)
			)
		);
	}

	public function test_version_distinta_no_se_acepta(): void {
		$this->assertNull( YL_Snapshot::sanitize( array( 'schema_version' => 2, 'stage' => 'delivered' ) ) );
	}
}
