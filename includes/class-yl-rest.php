<?php
/**
 * POST /wp-json/yologistico/v1/shipment — YoLogístico envía el avance de un pedido.
 *
 * Seguridad:
 * - Firma `t=…,v1=…` con el secreto compartido y ventana de ±300 s.
 * - Cada mensaje trae `X-Yologistico-Event-Id`: uno repetido en 10 minutos se ignora (200).
 * - `external_ref` debe ser un pedido existente de esta tienda.
 * - Un mensaje más viejo que el último guardado no lo pisa (llegadas fuera de orden).
 * - El cuerpo se limpia con YL_Snapshot antes de guardarse.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Rest {

	const MAX_BODY = 65536;

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		/*
		 * JWT Auth, Wordfence, etc. suelen devolver 401 en rest_authentication_errors
		 * ANTES de nuestro permission_callback. Sin este bypass la firma nunca se comprueba
		 * y YoLogístico solo ve «plugin respondió 401».
		 */
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'allow_signed_routes' ), 99 );
	}

	/**
	 * Deja pasar /yologistico/*: la auth real es la firma HMAC en authorize().
	 *
	 * @param  mixed $result Resultado previo del filtro.
	 * @return mixed
	 */
	public static function allow_signed_routes( $result ) {
		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] )
			? (string) $GLOBALS['wp']->query_vars['rest_route']
			: '';

		if ( '' === $route && isset( $_SERVER['REQUEST_URI'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$path = (string) wp_parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( preg_match( '#/wp-json(/yologistico/.*)$#', $path, $m ) ) {
				$route = $m[1];
			}
		}

		if ( 0 === strpos( $route, '/yologistico/' ) ) {
			return true;
		}

		return $result;
	}

	public static function routes(): void {
		register_rest_route(
			'yologistico/v1',
			'/shipment',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				// La autenticación ES la firma: se comprueba aquí, antes del callback.
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);
	}

	/** Cabecera de firma (proxies a veces cambian el nombre). */
	public static function signature_header( WP_REST_Request $request ): string {
		foreach ( array( 'x_yologistico_signature', 'X-Yologistico-Signature' ) as $key ) {
			$value = $request->get_header( $key );
			if ( is_string( $value ) && '' !== $value ) {
				return $value;
			}
		}

		$server = isset( $_SERVER['HTTP_X_YOLOGISTICO_SIGNATURE'] ) ? (string) $_SERVER['HTTP_X_YOLOGISTICO_SIGNATURE'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		return $server;
	}

	/** @return true|WP_Error */
	public static function authorize( WP_REST_Request $request ) {
		$body = (string) $request->get_body();

		if ( strlen( $body ) > self::MAX_BODY ) {
			return new WP_Error( 'yologistico_too_large', __( 'Mensaje demasiado grande.', 'yologistico' ), array( 'status' => 413 ) );
		}

		$secret = YL_Settings::secret();
		if ( '' === $secret ) {
			return new WP_Error(
				'yologistico_missing_secret',
				__( 'Falta la clave de seguridad en WooCommerce → YoLogístico. Pégala desde el panel (Claves → Generar clave nueva).', 'yologistico' ),
				array( 'status' => 503 )
			);
		}

		if ( ! YL_Signature::verify( $body, self::signature_header( $request ), $secret ) ) {
			return new WP_Error( 'yologistico_bad_signature', __( 'Firma inválida: la clave de seguridad del plugin no coincide con la del panel.', 'yologistico' ), array( 'status' => 401 ) );
		}

		return true;
	}

	public static function handle( WP_REST_Request $request ) {
		$event_id = (string) $request->get_header( 'x_yologistico_event_id' );
		if ( '' === $event_id && isset( $_SERVER['HTTP_X_YOLOGISTICO_EVENT_ID'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$event_id = (string) $_SERVER['HTTP_X_YOLOGISTICO_EVENT_ID']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}

		if ( ! preg_match( '/^[0-9a-f-]{36}$/i', $event_id ) ) {
			return new WP_Error( 'yologistico_event_id', __( 'Falta el identificador del mensaje.', 'yologistico' ), array( 'status' => 400 ) );
		}

		$replay_key = 'yl_evt_' . md5( $event_id );

		if ( false !== get_transient( $replay_key ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'duplicate' => true ), 200 );
		}

		$data = json_decode( (string) $request->get_body(), true );

		if ( ! is_array( $data ) || 1 !== (int) ( $data['schema_version'] ?? 0 ) ) {
			return new WP_Error( 'yologistico_schema', __( 'Versión de mensaje no compatible.', 'yologistico' ), array( 'status' => 422 ) );
		}

		$order_id = absint( $data['external_ref'] ?? 0 );
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;

		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'yologistico_order', __( 'Pedido no encontrado.', 'yologistico' ), array( 'status' => 404 ) );
		}

		$snapshot = YL_Snapshot::sanitize( $data['shipment'] ?? null );

		if ( null === $snapshot ) {
			return new WP_Error( 'yologistico_snapshot', __( 'El envío no tiene un formato válido.', 'yologistico' ), array( 'status' => 422 ) );
		}

		preg_match( '/^t=(\d+)/', self::signature_header( $request ), $m );
		$signed_at = (int) ( $m[1] ?? 0 );

		if ( $signed_at < (int) $order->get_meta( '_yologistico_signed_at' ) ) {
			set_transient( $replay_key, 1, 10 * MINUTE_IN_SECONDS );
			return new WP_REST_Response( array( 'ok' => true, 'stale' => true ), 200 );
		}

		$previous_stage = (string) $order->get_meta( '_yologistico_stage' );

		$order->update_meta_data( '_yologistico_shipment', $snapshot );
		$order->update_meta_data( '_yologistico_stage', $snapshot['stage'] );
		$order->update_meta_data( '_yologistico_tracking_url', YL_Snapshot::url( $snapshot['tracking_url'], YL_Settings::tracking_hosts() ) );
		$order->update_meta_data( '_yologistico_signed_at', $signed_at );

		if ( $previous_stage !== $snapshot['stage'] && '' !== $snapshot['stage_label'] ) {
			/* translators: %s: etapa del envío, p. ej. «En camino al comprador». */
			$order->add_order_note( sprintf( __( 'YoLogístico: %s', 'yologistico' ), $snapshot['stage_label'] ), false, false );
		}

		/*
		 * Entrega hecha en YoLogístico → pedido Completado en WooCommerce.
		 * update_status() ya guarda el pedido (incluye el meta de arriba).
		 */
		if ( 'delivered' === $snapshot['stage'] && self::complete_order_if_needed( $order ) ) {
			set_transient( $replay_key, 1, 10 * MINUTE_IN_SECONDS );

			return new WP_REST_Response( array( 'ok' => true, 'order_status' => 'completed' ), 200 );
		}

		$order->save();
		set_transient( $replay_key, 1, 10 * MINUTE_IN_SECONDS );

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Pasa el pedido a Completado si aún no está en un estado final.
	 * No toca cancelados, reembolsados ni fallidos.
	 */
	public static function complete_order_if_needed( WC_Order $order ): bool {
		$status = method_exists( $order, 'get_status' ) ? (string) $order->get_status() : '';
		$status = preg_replace( '/^wc-/', '', $status );

		if ( in_array( $status, array( 'completed', 'cancelled', 'refunded', 'failed', 'trash' ), true ) ) {
			return false;
		}

		$order->update_status(
			'completed',
			__( 'Pedido marcado como Completado: YoLogístico confirmó la entrega.', 'yologistico' )
		);

		return true;
	}
}
