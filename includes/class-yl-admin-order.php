<?php
/**
 * Caja «YoLogístico» en la pantalla del pedido (HPOS y modo clásico).
 *
 * Dos tarjetas cuando el envío es Recogida + Entrega; una cuando es un solo trabajo.
 * Todo lo que se pinta pasa por esc_html / esc_url.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Admin_Order {

	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register' ) );
	}

	public static function register(): void {
		$screen = 'shop_order';

		if (
			class_exists( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )
			&& function_exists( 'wc_get_container' )
			&& wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
		) {
			$screen = wc_get_page_screen_id( 'shop-order' );
		}

		add_meta_box( 'yologistico-shipment', __( 'YoLogístico', 'yologistico' ), array( __CLASS__, 'render' ), $screen, 'side', 'high' );
	}

	/** @param WP_Post|WC_Order $post_or_order */
	public static function render( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$lat = $order->get_meta( '_yologistico_lat' );
		$lng = $order->get_meta( '_yologistico_lng' );
		if ( '' !== (string) $lat && '' !== (string) $lng ) {
			$map_addr = (string) $order->get_meta( '_yologistico_map_address' );
			echo '<p style="margin:0 0 10px"><strong>' . esc_html__( 'Punto de entrega', 'yologistico' ) . '</strong><br>';
			echo '<span class="yl-muted">' . esc_html( (string) $lat . ', ' . (string) $lng ) . '</span>';
			if ( '' !== $map_addr ) {
				echo '<br><span class="yl-muted">' . esc_html( $map_addr ) . '</span>';
			}
			$osm = 'https://www.openstreetmap.org/?mlat=' . rawurlencode( (string) $lat ) . '&mlon=' . rawurlencode( (string) $lng ) . '#map=18/' . rawurlencode( (string) $lat ) . '/' . rawurlencode( (string) $lng );
			echo '<br><a href="' . esc_url( $osm ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Ver en el mapa', 'yologistico' ) . '</a></p>';
		}

		$snapshot = $order->get_meta( '_yologistico_shipment' );

		if ( ! is_array( $snapshot ) || empty( $snapshot['stage'] ) ) {
			if ( '' === (string) $lat || '' === (string) $lng ) {
				echo '<p style="color:#646970">' . esc_html__( 'Aún no hay información de YoLogístico para este pedido. Aparece cuando YoLogístico crea el trabajo.', 'yologistico' ) . '</p>';
			}
			return;
		}

		YL_Render::styles();
		echo YL_Render::summary( $snapshot, (string) $order->get_meta( '_yologistico_tracking_url' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- ya escapado en YL_Render.
	}
}

/**
 * Piezas de presentación compartidas (admin y cuenta del comprador).
 */
final class YL_Render {

	const TONES = array(
		'pending'    => array( '#f0f0f1', '#3c434a' ),
		'assigned'   => array( '#e5f0fa', '#0a4b78' ),
		'in_transit' => array( '#fcf0e3', '#8a4b00' ),
		'delivered'  => array( '#e6f4ea', '#1e6b34' ),
		'failed'     => array( '#fbeaea', '#8a2424' ),
		'cancelled'  => array( '#f0f0f1', '#50575e' ),
	);

	public static function styles(): void {
		static $done = false;

		if ( $done ) {
			return;
		}

		$done = true;
		echo '<style>
			.yl-stage{font-weight:600;margin:0 0 8px}
			.yl-card{border:1px solid #dcdcde;border-radius:6px;padding:10px;margin:0 0 10px;background:#fff}
			.yl-card h4{margin:0 0 6px;display:flex;justify-content:space-between;align-items:center;gap:6px;font-size:13px}
			.yl-chip{display:inline-block;border-radius:999px;padding:2px 8px;font-size:11px;font-weight:600}
			.yl-muted{color:#646970;font-size:12px;line-height:1.6}
			.yl-card ul{margin:6px 0 0 16px;list-style:disc;font-size:12px}
			.yl-warn{color:#8a2424;font-size:12px}
		</style>';
	}

	public static function chip( string $status, string $label ): string {
		$tone = self::TONES[ $status ] ?? self::TONES['pending'];

		return '<span class="yl-chip" style="background:' . esc_attr( $tone[0] ) . ';color:' . esc_attr( $tone[1] ) . '">' . esc_html( $label ) . '</span>';
	}

	public static function when( ?string $iso, string $timezone, string $format = '' ): string {
		if ( null === $iso || '' === $iso ) {
			return '';
		}

		$ts = strtotime( $iso );

		if ( false === $ts ) {
			return '';
		}

		$format = '' !== $format ? $format : get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		return (string) wp_date( $format, $ts, new DateTimeZone( $timezone ) );
	}

	/** @param array<string, mixed> $snapshot */
	public static function summary( array $snapshot, string $tracking_url ): string {
		$tz   = (string) ( $snapshot['timezone'] ?? 'UTC' );
		$html = '<div class="yl-box">';
		$html .= '<p class="yl-stage">' . esc_html( (string) $snapshot['stage_label'] ) . '</p>';

		if ( ! empty( $snapshot['inconsistent'] ) ) {
			$html .= '<p class="yl-warn">' . esc_html__( 'La entrega avanzó sin que se cerrara la recogida. YoLogístico lo está revisando.', 'yologistico' ) . '</p>';
		}

		foreach ( array( 'pickup', 'delivery' ) as $key ) {
			if ( is_array( $snapshot[ $key ] ?? null ) ) {
				$html .= self::leg( $snapshot[ $key ], $tz );
			}
		}

		if ( '' !== $tracking_url ) {
			$html .= '<p><a class="button" href="' . esc_url( $tracking_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Ver seguimiento', 'yologistico' ) . '</a></p>';
		}

		return $html . '</div>';
	}

	/** @param array<string, mixed> $leg */
	private static function leg( array $leg, string $tz ): string {
		$lines = array();

		$lines[] = empty( $leg['scheduled_for'] )
			? esc_html__( 'Sin programar todavía', 'yologistico' )
			: esc_html( self::when( $leg['scheduled_for'], $tz, (string) get_option( 'date_format' ) ) );

		if ( ! empty( $leg['window_start'] ) || ! empty( $leg['window_end'] ) ) {
			$time = (string) get_option( 'time_format' );
			/* translators: 1: hora de inicio, 2: hora de fin. */
			$lines[] = esc_html( sprintf( __( 'Entre %1$s y %2$s', 'yologistico' ), self::when( $leg['window_start'], $tz, $time ), self::when( $leg['window_end'], $tz, $time ) ) );
		}

		if ( ! empty( $leg['unit'] ) ) {
			/* translators: %s: nombre de la unidad (vehículo). */
			$lines[] = esc_html( sprintf( __( 'Unidad: %s', 'yologistico' ), $leg['unit'] ) );
		}

		if ( ! empty( $leg['completed_at'] ) ) {
			/* translators: %s: fecha y hora. */
			$lines[] = esc_html( sprintf( __( 'Hecho: %s', 'yologistico' ), self::when( $leg['completed_at'], $tz ) ) );
		}

		if ( ! empty( $leg['evidence_verified'] ) ) {
			$lines[] = esc_html__( 'Con evidencia de entrega', 'yologistico' );
		}

		$html  = '<div class="yl-card"><h4><span>' . esc_html( (string) $leg['title'] ) . '</span>' . self::chip( (string) $leg['status'], (string) $leg['status_label'] ) . '</h4>';
		$html .= '<div class="yl-muted">' . implode( '<br>', $lines ) . '</div>';

		if ( ! empty( $leg['failure_reason'] ) ) {
			/* translators: %s: motivo. */
			$html .= '<p class="yl-warn">' . esc_html( sprintf( __( 'Motivo: %s', 'yologistico' ), $leg['failure_reason'] ) ) . '</p>';
		}

		if ( ! empty( $leg['steps'] ) ) {
			$html .= '<ul>';
			foreach ( $leg['steps'] as $step ) {
				$html .= '<li>' . esc_html( (string) $step['label'] ) . ' <span class="yl-muted">' . esc_html( self::when( $step['occurred_at'] ?? null, $tz, (string) get_option( 'time_format' ) ) ) . '</span></li>';
			}
			$html .= '</ul>';
		}

		foreach ( (array) ( $leg['fields'] ?? array() ) as $field ) {
			$html .= '<div class="yl-muted"><strong>' . esc_html( (string) $field['label'] ) . ':</strong> ' . esc_html( (string) $field['value'] ) . '</div>';
		}

		return $html . '</div>';
	}
}
