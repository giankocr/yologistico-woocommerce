<?php
/**
 * Limpia el envío que manda YoLogistico ANTES de guardarlo en el pedido.
 *
 * Lista blanca de claves, tipos forzados, textos sin HTML y con tope de largo, listas
 * acotadas. Aunque el mensaje venga firmado, el pedido solo guarda lo que este plugin sabe
 * mostrar. Las fechas se guardan como texto ISO 8601 y se formatean al mostrarlas.
 *
 * Sin dependencias de WordPress (salvo wp_strip_all_tags si existe): se prueba con PHPUnit.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Snapshot {

	const SCHEMA_VERSION = 1;
	const MAX_STEPS      = 50;
	const MAX_FIELDS     = 30;

	const STAGES = array(
		'awaiting_pickup',
		'pickup_in_progress',
		'picked_up',
		'ready_for_dispatch',
		'out_for_delivery',
		'delivered',
		'pickup_failed',
		'delivery_failed',
		'cancelled',
	);

	const STATUSES = array( 'pending', 'assigned', 'in_transit', 'delivered', 'failed', 'cancelled' );

	/** Etapas en las que la tienda ya no puede mandar cambios a YoLogistico. */
	const LOCKED_STAGES = array(
		'out_for_delivery',
		'delivered',
		'delivery_failed',
		'cancelled',
	);

	/** Estados de la entrega que bloquean la edición desde la tienda. */
	const LOCKED_DELIVERY_STATUSES = array(
		'in_transit',
		'delivered',
		'failed',
		'cancelled',
	);

	/**
	 * ¿Puede la tienda actualizar datos del comprador / pin?
	 * Sin snapshot todavía → sí (el webhook creará o actualizará).
	 * En ruta o terminal → no; hay que hablar con el centro de control.
	 *
	 * @param array<string,mixed>|null $snapshot
	 */
	public static function merchant_can_edit( ?array $snapshot ): bool {
		if ( ! is_array( $snapshot ) || empty( $snapshot['stage'] ) ) {
			return true;
		}

		if ( in_array( (string) $snapshot['stage'], self::LOCKED_STAGES, true ) ) {
			return false;
		}

		$delivery = is_array( $snapshot['delivery'] ?? null ) ? $snapshot['delivery'] : null;
		if ( is_array( $delivery ) ) {
			$status = (string) ( $delivery['status'] ?? '' );
			if ( in_array( $status, self::LOCKED_DELIVERY_STATUSES, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param mixed $raw
	 * @return array<string, mixed>|null  null si no es un envío válido.
	 */
	public static function sanitize( $raw ): ?array {
		if ( ! is_array( $raw ) || (int) ( $raw['schema_version'] ?? 0 ) !== self::SCHEMA_VERSION ) {
			return null;
		}

		$stage = (string) ( $raw['stage'] ?? '' );

		if ( ! in_array( $stage, self::STAGES, true ) ) {
			return null;
		}

		$stages = array();
		foreach ( array_slice( (array) ( $raw['stages'] ?? array() ), 0, 12 ) as $item ) {
			if ( is_array( $item ) && in_array( (string) ( $item['code'] ?? '' ), self::STAGES, true ) ) {
				$stages[] = array(
					'code'  => (string) $item['code'],
					'label' => self::text( $item['label'] ?? '', 60 ),
				);
			}
		}

		return array(
			'schema_version'    => self::SCHEMA_VERSION,
			'external_order_id' => self::text( $raw['external_order_id'] ?? '', 40 ),
			'order_number'      => self::text( $raw['order_number'] ?? '', 40 ),
			'mode'              => 'pair' === ( $raw['mode'] ?? '' ) ? 'pair' : 'single',
			'stage'             => $stage,
			'stage_label'       => self::text( $raw['stage_label'] ?? '', 60 ),
			'stages'            => $stages,
			'inconsistent'      => true === ( $raw['inconsistent'] ?? false ),
			'timezone'          => self::timezone( $raw['timezone'] ?? '' ),
			'tracking_url'      => self::url( $raw['tracking_url'] ?? '' ),
			'pickup'            => self::leg( $raw['pickup'] ?? null ),
			'delivery'          => self::leg( $raw['delivery'] ?? null ),
			'truncated'         => true === ( $raw['truncated'] ?? false ),
		);
	}

	/**
	 * @param mixed $raw
	 * @return array<string, mixed>|null
	 */
	private static function leg( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$status = (string) ( $raw['status'] ?? '' );

		$steps = array();
		foreach ( array_slice( (array) ( $raw['steps'] ?? array() ), 0, self::MAX_STEPS ) as $step ) {
			if ( is_array( $step ) ) {
				$steps[] = array(
					'label'       => self::text( $step['label'] ?? '', 80 ),
					'occurred_at' => self::date( $step['occurred_at'] ?? null ),
				);
			}
		}

		$fields = array();
		foreach ( array_slice( (array) ( $raw['fields'] ?? array() ), 0, self::MAX_FIELDS ) as $field ) {
			if ( is_array( $field ) ) {
				$fields[] = array(
					'label' => self::text( $field['label'] ?? '', 80 ),
					'value' => self::text( $field['value'] ?? '', 500 ),
				);
			}
		}

		$window = is_array( $raw['time_window'] ?? null ) ? $raw['time_window'] : array();

		return array(
			'title'             => self::text( $raw['title'] ?? '', 60 ),
			'status'            => in_array( $status, self::STATUSES, true ) ? $status : 'pending',
			'status_label'      => self::text( $raw['status_label'] ?? '', 40 ),
			'scheduled_for'     => self::date( $raw['scheduled_for'] ?? null ),
			'window_start'      => self::date( $window['start'] ?? null ),
			'window_end'        => self::date( $window['end'] ?? null ),
			'unit'              => self::text( $raw['unit'] ?? '', 80 ),
			'completed_at'      => self::date( $raw['completed_at'] ?? null ),
			'evidence_verified' => true === ( $raw['evidence_verified'] ?? false ),
			'failure_reason'    => self::text( $raw['failure_reason'] ?? '', 120 ),
			'steps'             => $steps,
			'fields'            => $fields,
		);
	}

	/** Texto plano: sin etiquetas, sin caracteres de control, con tope de largo. */
	public static function text( $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		// Igual que wp_strip_all_tags: el contenido de <script> y <style> también se quita.
		$text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $value );
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text );
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	private static function date( $value ): ?string {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}

		$ts = strtotime( $value );

		return false === $ts ? null : gmdate( 'c', $ts );
	}

	private static function timezone( $value ): string {
		$value = is_string( $value ) ? $value : '';

		return in_array( $value, timezone_identifiers_list(), true ) ? $value : 'UTC';
	}

	/** Solo https y, si está configurada, solo un dominio permitido. */
	public static function url( $value, ?array $allowed_hosts = null ): string {
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}

		$parts = parse_url( $value );

		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		if ( null !== $allowed_hosts && ! self::host_allowed( strtolower( $parts['host'] ), $allowed_hosts ) ) {
			return '';
		}

		return substr( $value, 0, 500 );
	}

	/**
	 * @param string[] $allowed  Dominios permitidos; cada uno acepta también sus subdominios.
	 */
	public static function host_allowed( string $host, array $allowed ): bool {
		foreach ( $allowed as $domain ) {
			$domain = strtolower( trim( (string) $domain ) );

			if ( '' !== $domain && ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) ) {
				return true;
			}
		}

		return false;
	}
}
