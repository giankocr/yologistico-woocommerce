<?php
/**
 * Ubicaciones de entrega guardadas por cliente (user meta).
 *
 * Se guarda la última usada y un historial acotado; el cliente puede elegir otra
 * en cada pedido. No se mezclan entre tiendas: viven en la cuenta de WordPress.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Locations {

	const USER_META = '_yologistico_delivery_locations';

	/** @return list<array{id:string,label:string,lat:float,lng:float,address:string,last_used_at:string}> */
	public static function for_user( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$raw = get_user_meta( $user_id, self::USER_META, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $row ) {
			$clean = self::sanitize_row( $row );
			if ( null !== $clean ) {
				$out[] = $clean;
			}
		}

		usort(
			$out,
			static function ( array $a, array $b ): int {
				return strcmp( $b['last_used_at'], $a['last_used_at'] );
			}
		);

		return $out;
	}

	/** @return array{id:string,label:string,lat:float,lng:float,address:string,last_used_at:string}|null */
	public static function last_for_user( int $user_id ): ?array {
		$list = self::for_user( $user_id );
		return $list[0] ?? null;
	}

	/**
	 * Upsert por proximidad (~25 m) o por id; pone esta ubicación como la más reciente.
	 *
	 * @param array{id?:string,label?:string,lat:float,lng:float,address?:string} $location
	 */
	public static function remember( int $user_id, array $location ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$lat = self::coord( $location['lat'] ?? null, 90 );
		$lng = self::coord( $location['lng'] ?? null, 180 );
		if ( null === $lat || null === $lng ) {
			return;
		}

		$list  = self::for_user( $user_id );
		$id    = isset( $location['id'] ) && is_string( $location['id'] ) && preg_match( '/^[a-z0-9-]{8,64}$/i', $location['id'] )
			? $location['id']
			: '';
		$label = sanitize_text_field( (string) ( $location['label'] ?? '' ) );
		$addr  = sanitize_text_field( (string) ( $location['address'] ?? '' ) );
		$now   = gmdate( 'c' );

		$matched = null;
		foreach ( $list as $i => $row ) {
			if ( ( '' !== $id && $row['id'] === $id ) || self::near( $row['lat'], $row['lng'], $lat, $lng ) ) {
				$matched = $i;
				break;
			}
		}

		$row = array(
			'id'           => '' !== $id ? $id : self::new_id(),
			'label'        => '' !== $label ? mb_substr( $label, 0, 80 ) : ( '' !== $addr ? mb_substr( $addr, 0, 80 ) : __( 'Ubicación guardada', 'yologistico' ) ),
			'lat'          => $lat,
			'lng'          => $lng,
			'address'      => mb_substr( $addr, 0, 255 ),
			'last_used_at' => $now,
		);

		if ( null !== $matched ) {
			$row['id']    = $list[ $matched ]['id'];
			$row['label'] = '' !== $label ? $row['label'] : $list[ $matched ]['label'];
			array_splice( $list, $matched, 1 );
		}

		array_unshift( $list, $row );
		$max = max( 1, min( 20, (int) apply_filters( 'yologistico_max_saved_locations', YL_Settings::map_max_locations() ) ) );
		$list = array_slice( $list, 0, $max );

		update_user_meta( $user_id, self::USER_META, array_values( $list ) );
	}

	public static function delete( int $user_id, string $id ): bool {
		if ( $user_id <= 0 || ! preg_match( '/^[a-z0-9-]{8,64}$/i', $id ) ) {
			return false;
		}

		$list = array_values(
			array_filter(
				self::for_user( $user_id ),
				static fn ( array $row ): bool => $row['id'] !== $id
			)
		);
		update_user_meta( $user_id, self::USER_META, $list );

		return true;
	}

	/** @param mixed $row */
	private static function sanitize_row( $row ): ?array {
		if ( ! is_array( $row ) ) {
			return null;
		}

		$lat = self::coord( $row['lat'] ?? null, 90 );
		$lng = self::coord( $row['lng'] ?? null, 180 );
		$id  = isset( $row['id'] ) && is_string( $row['id'] ) && preg_match( '/^[a-z0-9-]{8,64}$/i', $row['id'] ) ? $row['id'] : '';

		if ( null === $lat || null === $lng || '' === $id ) {
			return null;
		}

		return array(
			'id'           => $id,
			'label'        => mb_substr( sanitize_text_field( (string) ( $row['label'] ?? '' ) ), 0, 80 ),
			'lat'          => $lat,
			'lng'          => $lng,
			'address'      => mb_substr( sanitize_text_field( (string) ( $row['address'] ?? '' ) ), 0, 255 ),
			'last_used_at' => is_string( $row['last_used_at'] ?? null ) ? substr( $row['last_used_at'], 0, 40 ) : gmdate( 'c' ),
		);
	}

	/** @param mixed $value */
	public static function coord( $value, float $abs_max ): ?float {
		if ( is_string( $value ) && is_numeric( $value ) ) {
			$value = (float) $value;
		}
		if ( ! is_float( $value ) && ! is_int( $value ) ) {
			return null;
		}
		$f = (float) $value;
		if ( ! is_finite( $f ) || abs( $f ) > $abs_max ) {
			return null;
		}

		return round( $f, 7 );
	}

	private static function near( float $lat1, float $lng1, float $lat2, float $lng2 ): bool {
		// ~25 m en el ecuador; suficiente para no duplicar el mismo pin.
		$dlat = abs( $lat1 - $lat2 );
		$dlng = abs( $lng1 - $lng2 );

		return $dlat < 0.00025 && $dlng < 0.00025;
	}

	private static function new_id(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}

		return bin2hex( random_bytes( 8 ) );
	}
}
