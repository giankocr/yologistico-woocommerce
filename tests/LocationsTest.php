<?php

use PHPUnit\Framework\TestCase;

/**
 * Ubicaciones guardadas del cliente: deduplicación por proximidad y tope.
 */
final class LocationsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['yl_user_meta'] = array();
		$GLOBALS['yl_options'][ YL_Settings::OPTION_MAP_MAX ] = 3;
	}

	public function test_remember_upserts_nearby_points(): void {
		YL_Locations::remember( 7, array( 'lat' => 9.9281000, 'lng' => -84.0907000, 'address' => 'Casa', 'label' => 'Casa' ) );
		YL_Locations::remember( 7, array( 'lat' => 9.9281001, 'lng' => -84.0907001, 'address' => 'Casa actualizada', 'label' => 'Casa' ) );

		$list = YL_Locations::for_user( 7 );
		$this->assertCount( 1, $list );
		$this->assertSame( 'Casa actualizada', $list[0]['address'] );
	}

	public function test_remember_keeps_distinct_locations_and_caps(): void {
		YL_Locations::remember( 3, array( 'lat' => 9.93, 'lng' => -84.09, 'label' => 'A' ) );
		YL_Locations::remember( 3, array( 'lat' => 9.94, 'lng' => -84.08, 'label' => 'B' ) );
		YL_Locations::remember( 3, array( 'lat' => 9.95, 'lng' => -84.07, 'label' => 'C' ) );
		YL_Locations::remember( 3, array( 'lat' => 9.96, 'lng' => -84.06, 'label' => 'D' ) );

		$list = YL_Locations::for_user( 3 );
		$this->assertCount( 3, $list );
		$this->assertSame( 'D', $list[0]['label'] );
		$this->assertSame( 'C', $list[1]['label'] );
		$this->assertSame( 'B', $list[2]['label'] );
	}

	public function test_last_for_user_is_most_recent(): void {
		YL_Locations::remember( 1, array( 'lat' => 1.0, 'lng' => 1.0, 'label' => 'Vieja' ) );
		usleep( 1000 );
		YL_Locations::remember( 1, array( 'lat' => 2.0, 'lng' => 2.0, 'label' => 'Nueva' ) );

		$last = YL_Locations::last_for_user( 1 );
		$this->assertNotNull( $last );
		$this->assertSame( 'Nueva', $last['label'] );
	}

	public function test_delete_removes_by_id(): void {
		YL_Locations::remember( 9, array( 'lat' => 10.0, 'lng' => -84.0, 'label' => 'X' ) );
		$id = YL_Locations::for_user( 9 )[0]['id'];
		$this->assertTrue( YL_Locations::delete( 9, $id ) );
		$this->assertSame( array(), YL_Locations::for_user( 9 ) );
	}

	public function test_coord_rejects_out_of_range(): void {
		$this->assertNull( YL_Locations::coord( 200, 90 ) );
		$this->assertNull( YL_Locations::coord( 'nope', 90 ) );
		$this->assertSame( 9.9281, YL_Locations::coord( '9.9281', 90 ) );
	}
}
