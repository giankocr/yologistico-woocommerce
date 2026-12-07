<?php
/**
 * Caja «YoLogistico» en la pantalla del pedido (HPOS y modo clásico).
 *
 * - Muestra el avance (recogida / entrega) y el pin de entrega.
 * - Permite editar el pin (y avisa sobre datos del comprador) solo mientras la
 *   entrega no está en ruta. Al guardar el pedido, Woo dispara order.updated y
 *   YoLogistico refresca el trabajo.
 * - Si ya está en ruta o más avanzado: mensaje fijo — hay que hablar con el
 *   centro de control.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Admin_Order {

	const NONCE = 'yologistico_order_map';

	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save' ), 60, 2 );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'shipping_hint' ), 20, 1 );
		YL_Admin_Notices::init();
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

		add_meta_box( 'yologistico-shipment', __( 'YoLogistico', 'yologistico' ), array( __CLASS__, 'render' ), $screen, 'side', 'high' );
	}

	/** @param array<string,mixed>|null $snapshot */
	public static function is_editable( ?array $snapshot ): bool {
		return YL_Snapshot::merchant_can_edit( $snapshot );
	}

	public static function locked_message(): string {
		return __( 'No se puede modificar porque el envío ya está en ruta. Comunícate con el centro de control directamente.', 'yologistico' );
	}

	/** @param WP_Post|WC_Order $post_or_order */
	public static function render( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		YL_Render::styles();

		$snapshot = $order->get_meta( '_yologistico_shipment' );
		$snapshot = is_array( $snapshot ) ? $snapshot : null;
		$editable = self::is_editable( $snapshot );
		$marked   = YL_Dispatch::is_marked( $order );

		echo '<div class="yl-dispatch" style="margin:0 0 12px">';
		echo '<p style="margin:0 0 8px"><strong>' . esc_html__( 'Envío a YoLogistico', 'yologistico' ) . '</strong></p>';
		if ( is_array( $snapshot ) && ! empty( $snapshot['stage'] ) ) {
			echo '<p class="yl-muted" style="margin:0">' . esc_html__( 'Este pedido ya tiene trabajo en YoLogistico.', 'yologistico' ) . '</p>';
		} else {
			if ( $marked ) {
				$at = (string) $order->get_meta( YL_Dispatch::META_AT );
				echo '<p class="yl-muted" style="margin:0 0 6px">' . esc_html__( 'Marcado para la cola. Si no aparece en YoLogistico, pulsa Reenviar.', 'yologistico' ) . '</p>';
				if ( '' !== $at ) {
					echo '<p class="yl-muted" style="margin:0 0 8px">' . esc_html( sprintf( /* translators: %s: ISO datetime */ __( 'Marcado el %s', 'yologistico' ), $at ) ) . '</p>';
				}
			} else {
				echo '<p class="yl-muted" style="margin:0 0 8px">' . esc_html__( 'El pedido llega solo a la cola de YoLogistico por webhook. Usa el botón solo si no apareció allí.', 'yologistico' ) . '</p>';
			}
			echo '<p style="margin:0"><a class="button button-primary" href="' . esc_url( YL_Dispatch::dispatch_url( $order ) ) . '">' . esc_html__( 'Reenviar a YoLogistico', 'yologistico' ) . '</a></p>';
			if ( ! $marked ) {
				$auto = YL_Settings::auto_dispatch_statuses();
				if ( array() !== $auto ) {
					echo '<p class="yl-muted" style="margin:8px 0 0">' . esc_html( sprintf( /* translators: %s: status slugs */ __( 'También se marca solo al pasar a: %s', 'yologistico' ), implode( ', ', $auto ) ) ) . '</p>';
				}
			}
		}
		echo '</div>';

		$lat = (string) $order->get_meta( '_yologistico_lat' );
		$lng = (string) $order->get_meta( '_yologistico_lng' );
		$map_addr = (string) $order->get_meta( '_yologistico_map_address' );

		if ( ! $editable ) {
			echo '<div class="yl-lock-notice" role="alert">';
			echo '<p class="yl-warn" style="margin:0 0 8px"><strong>' . esc_html__( 'Cambios bloqueados', 'yologistico' ) . '</strong></p>';
			echo '<p class="yl-muted" style="margin:0">' . esc_html( self::locked_message() ) . '</p>';
			echo '</div>';
		}

		echo '<div class="yl-map-edit" style="margin:0 0 12px">';
		echo '<p style="margin:0 0 8px"><strong>' . esc_html__( 'Punto de entrega', 'yologistico' ) . '</strong></p>';

		if ( $editable ) {
			wp_nonce_field( self::NONCE, 'yologistico_order_map_nonce' );
			echo '<p class="yl-muted" style="margin:0 0 8px">' . esc_html__( 'Si cambias el pin o los datos de envío del pedido y guardas, YoLogistico actualiza el trabajo (solo antes de salir en ruta).', 'yologistico' ) . '</p>';
			echo '<p style="margin:0 0 6px"><label for="yl_order_lat">' . esc_html__( 'Latitud', 'yologistico' ) . '</label><br>';
			echo '<input type="text" class="widefat" id="yl_order_lat" name="yologistico_lat" value="' . esc_attr( $lat ) . '" placeholder="9.9281" autocomplete="off" /></p>';
			echo '<p style="margin:0 0 6px"><label for="yl_order_lng">' . esc_html__( 'Longitud', 'yologistico' ) . '</label><br>';
			echo '<input type="text" class="widefat" id="yl_order_lng" name="yologistico_lng" value="' . esc_attr( $lng ) . '" placeholder="-84.0907" autocomplete="off" /></p>';
			echo '<p style="margin:0 0 6px"><label for="yl_order_map_address">' . esc_html__( 'Nota del pin', 'yologistico' ) . '</label><br>';
			echo '<input type="text" class="widefat" id="yl_order_map_address" name="yologistico_map_address" value="' . esc_attr( $map_addr ) . '" placeholder="' . esc_attr__( 'Ej. portón verde', 'yologistico' ) . '" autocomplete="off" /></p>';
		} elseif ( '' !== $lat && '' !== $lng ) {
			echo '<p class="yl-muted" style="margin:0">' . esc_html( $lat . ', ' . $lng );
			if ( '' !== $map_addr ) {
				echo '<br>' . esc_html( $map_addr );
			}
			echo '</p>';
			$osm = 'https://www.openstreetmap.org/?mlat=' . rawurlencode( $lat ) . '&mlon=' . rawurlencode( $lng ) . '#map=18/' . rawurlencode( $lat ) . '/' . rawurlencode( $lng );
			echo '<p style="margin:6px 0 0"><a href="' . esc_url( $osm ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Ver en el mapa', 'yologistico' ) . '</a></p>';
		} else {
			echo '<p class="yl-muted" style="margin:0">' . esc_html__( 'Sin punto de entrega marcado.', 'yologistico' ) . '</p>';
		}

		if ( $editable && '' !== $lat && '' !== $lng ) {
			$osm = 'https://www.openstreetmap.org/?mlat=' . rawurlencode( $lat ) . '&mlon=' . rawurlencode( $lng ) . '#map=18/' . rawurlencode( $lat ) . '/' . rawurlencode( $lng );
			echo '<p style="margin:6px 0 0"><a href="' . esc_url( $osm ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Ver en el mapa', 'yologistico' ) . '</a></p>';
		}
		echo '</div>';

		if ( ! is_array( $snapshot ) || empty( $snapshot['stage'] ) ) {
			if ( ! $marked ) {
				echo '<p class="yl-muted">' . esc_html__( 'Cuando envíes el pedido, aquí aparecerá el avance de la recogida y la entrega.', 'yologistico' ) . '</p>';
			}
			return;
		}

		echo YL_Render::summary( $snapshot, (string) $order->get_meta( '_yologistico_tracking_url' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- ya escapado en YL_Render.
	}

	/**
	 * Aviso junto a la dirección de envío cuando el envío ya no admite cambios.
	 *
	 * @param WC_Order $order Pedido.
	 */
	public static function shipping_hint( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$snapshot = $order->get_meta( '_yologistico_shipment' );
		if ( ! is_array( $snapshot ) || self::is_editable( $snapshot ) ) {
			return;
		}
		echo '<p class="yl-warn" style="margin:8px 0 0">' . esc_html( self::locked_message() ) . '</p>';
	}

	/**
	 * Guarda el pin en el pedido. Si el envío ya está en ruta, no escribe y avisa.
	 *
	 * @param int                  $order_id Id.
	 * @param WC_Order|WP_Post|null $order    Pedido (HPOS) o post.
	 */
	public static function save( $order_id, $order = null ): void {
		if ( empty( $_POST['yologistico_order_map_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['yologistico_order_map_nonce'] ) ), self::NONCE ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		$wc_order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $wc_order instanceof WC_Order ) {
			return;
		}

		$snapshot = $wc_order->get_meta( '_yologistico_shipment' );
		$snapshot = is_array( $snapshot ) ? $snapshot : null;

		if ( ! self::is_editable( $snapshot ) ) {
			YL_Admin_Notices::add( 'error', self::locked_message() );
			return;
		}

		$lat_raw = isset( $_POST['yologistico_lat'] ) ? wp_unslash( (string) $_POST['yologistico_lat'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$lng_raw = isset( $_POST['yologistico_lng'] ) ? wp_unslash( (string) $_POST['yologistico_lng'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$addr    = isset( $_POST['yologistico_map_address'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['yologistico_map_address'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$lat_raw = trim( $lat_raw );
		$lng_raw = trim( $lng_raw );

		// WooCommerce guarda el pedido después de este hook: solo tocamos meta.
		if ( '' === $lat_raw && '' === $lng_raw ) {
			$wc_order->delete_meta_data( '_yologistico_lat' );
			$wc_order->delete_meta_data( '_yologistico_lng' );
			$wc_order->delete_meta_data( '_yologistico_map_address' );
			return;
		}

		$lat = YL_Locations::coord( $lat_raw, 90 );
		$lng = YL_Locations::coord( $lng_raw, 180 );
		if ( null === $lat || null === $lng ) {
			YL_Admin_Notices::add( 'error', __( 'Las coordenadas del punto de entrega no son válidas.', 'yologistico' ) );
			return;
		}

		$wc_order->update_meta_data( '_yologistico_lat', (string) $lat );
		$wc_order->update_meta_data( '_yologistico_lng', (string) $lng );
		$wc_order->update_meta_data( '_yologistico_map_address', mb_substr( $addr, 0, 255 ) );

		YL_Admin_Notices::add(
			'success',
			__( 'Punto de entrega actualizado. Al guardar el pedido, YoLogistico recibe el cambio si el envío aún no está en ruta.', 'yologistico' )
		);
	}
}

/**
 * Avisos de admin que sobreviven al redirect de guardado del pedido.
 */
final class YL_Admin_Notices {

	const TRANSIENT = 'yologistico_admin_notice_';

	public static function add( string $type, string $message ): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		set_transient(
			self::TRANSIENT . $user_id,
			array(
				'type'    => in_array( $type, array( 'success', 'error', 'warning' ), true ) ? $type : 'info',
				'message' => $message,
			),
			60
		);
	}

	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
	}

	public static function render(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		$notice = get_transient( self::TRANSIENT . $user_id );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( self::TRANSIENT . $user_id );
		$type = (string) ( $notice['type'] ?? 'info' );
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( (string) $notice['message'] ) . '</p></div>';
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
			.yl-lock-notice{border:1px solid #8a2424;border-radius:6px;padding:10px;margin:0 0 12px;background:#fbeaea}
			.yl-map-edit input.widefat{max-width:100%}
			.yl-dispatch{border:1px solid #c3c4c7;border-radius:6px;padding:10px;background:#f6f7f7}
			.yl-dispatch .button-primary{width:100%;text-align:center;justify-content:center}
			.yl-box{margin:0 0 8px}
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
			$html .= '<p class="yl-warn">' . esc_html__( 'La entrega avanzó sin que se cerrara la recogida. YoLogistico lo está revisando.', 'yologistico' ) . '</p>';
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
