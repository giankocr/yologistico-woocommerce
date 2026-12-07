<?php

use PHPUnit\Framework\TestCase;

/**
 * Parser de releases de GitHub (sin red).
 */
final class UpdaterTest extends TestCase {

	public function test_version_from_tag_acepta_v_o_sin_v(): void {
		$this->assertSame( '1.6.0', YL_Updater::version_from_tag( 'v1.6.0' ) );
		$this->assertSame( '1.6.0', YL_Updater::version_from_tag( '1.6.0' ) );
		$this->assertSame( '', YL_Updater::version_from_tag( 'latest' ) );
		$this->assertSame( '', YL_Updater::version_from_tag( 'v1.6' ) );
	}

	public function test_zip_url_prefiere_nombre_con_version(): void {
		$assets = array(
			array(
				'name'                 => 'source.zip',
				'browser_download_url' => 'https://example.test/source.zip',
			),
			array(
				'name'                 => 'yologistico-woocommerce-1.6.0.zip',
				'browser_download_url' => 'https://example.test/yologistico-woocommerce-1.6.0.zip',
			),
		);

		$this->assertSame(
			'https://example.test/yologistico-woocommerce-1.6.0.zip',
			YL_Updater::zip_url_from_assets( $assets, '1.6.0' )
		);
	}

	public function test_parse_release_ignora_borradores_y_prereleases(): void {
		$base = array(
			'tag_name'   => 'v1.6.0',
			'html_url'   => 'https://github.com/giankocr/yologistico-woocommerce/releases/tag/v1.6.0',
			'body'       => 'Notas',
			'assets'     => array(
				array(
					'name'                 => 'yologistico-woocommerce-1.6.0.zip',
					'browser_download_url' => 'https://example.test/plugin.zip',
				),
			),
			'draft'      => false,
			'prerelease' => false,
		);

		$ok = YL_Updater::parse_release( $base );
		$this->assertNotNull( $ok );
		$this->assertSame( '1.6.0', $ok['version'] );
		$this->assertSame( 'https://example.test/plugin.zip', $ok['zip_url'] );

		$draft = $base;
		$draft['draft'] = true;
		$this->assertNull( YL_Updater::parse_release( $draft ) );

		$pre = $base;
		$pre['prerelease'] = true;
		$this->assertNull( YL_Updater::parse_release( $pre ) );
	}

	public function test_parse_release_exige_zip(): void {
		$this->assertNull(
			YL_Updater::parse_release(
				array(
					'tag_name' => 'v1.6.0',
					'assets'   => array(),
				)
			)
		);
	}

	public function test_discard_new_php_error_limpia_aviso_nuevo(): void {
		if ( ! function_exists( 'error_clear_last' ) ) {
			$this->markTestSkipped( 'error_clear_last no disponible' );
		}

		$before = error_get_last();
		// Genera un aviso controlado (propiedad sobre null).
		@$undefined->slug;
		$mid = error_get_last();
		$this->assertNotNull( $mid );
		$this->assertNotSame( $before, $mid );

		YL_Updater::discard_new_php_error( $before );
		$this->assertNull( error_get_last() );
	}
}
