<?php
/**
 * Mapa de ubicación exacta en el checkout (Leaflet + Nominatim / OpenStreetMap).
 *
 * - Classic / shortcode: hook en el formulario de WooCommerce.
 * - Blocks: extensión Store API + UI inyectada (sin romper otros plugins).
 * - Shortcode [yologistico_delivery_map] para maquetadores.
 *
 * Persiste en el pedido `_yologistico_lat` / `_yologistico_lng` (contrato Plan 3).
 */

defined( 'ABSPATH' ) || exit;

final class YL_Checkout_Map {

	const META_LAT     = '_yologistico_lat';
	const META_LNG     = '_yologistico_lng';
	const META_ADDRESS = '_yologistico_map_address';
	const META_LABEL   = '_yologistico_map_label';

	public static function init(): void {
		if ( ! YL_Settings::map_enabled() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'woocommerce_after_order_notes', array( __CLASS__, 'render_classic' ), 8 );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'validate_classic' ) );
		add_action( 'woocommerce_checkout_update_order_meta', array( __CLASS__, 'save_classic' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'save_blocks' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'remember_after_blocks' ), 10, 1 );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api' ) );

		add_action( 'wp_ajax_yologistico_geocode', array( __CLASS__, 'ajax_geocode' ) );
		add_action( 'wp_ajax_nopriv_yologistico_geocode', array( __CLASS__, 'ajax_geocode' ) );
		add_action( 'wp_ajax_yologistico_delete_location', array( __CLASS__, 'ajax_delete_location' ) );

		add_shortcode( 'yologistico_delivery_map', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * Extensión Store API: el checkout por bloques manda lat/lng sin chocar con otros plugins.
	 */
	public static function register_store_api(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		if ( ! class_exists( \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::class ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER,
				'namespace'       => 'yologistico',
				'data_callback'   => static fn (): array => array(),
				'schema_callback' => static function (): array {
					return array(
						'lat'         => array(
							'description' => __( 'Latitud del punto de entrega', 'yologistico' ),
							'type'        => array( 'number', 'null' ),
							'context'     => array( 'view', 'edit' ),
							'arg_options' => array(
								'validate_callback' => static function ( $value ) {
									return null === $value || null !== YL_Locations::coord( $value, 90 );
								},
							),
						),
						'lng'         => array(
							'description' => __( 'Longitud del punto de entrega', 'yologistico' ),
							'type'        => array( 'number', 'null' ),
							'context'     => array( 'view', 'edit' ),
							'arg_options' => array(
								'validate_callback' => static function ( $value ) {
									return null === $value || null !== YL_Locations::coord( $value, 180 );
								},
							),
						),
						'address'     => array(
							'description' => __( 'Etiqueta de dirección del mapa', 'yologistico' ),
							'type'        => 'string',
							'context'     => array( 'view', 'edit' ),
						),
						'label'       => array(
							'description' => __( 'Nombre corto de la ubicación', 'yologistico' ),
							'type'        => 'string',
							'context'     => array( 'view', 'edit' ),
						),
						'location_id' => array(
							'description' => __( 'Id de ubicación guardada', 'yologistico' ),
							'type'        => 'string',
							'context'     => array( 'view', 'edit' ),
						),
					);
				},
			)
		);
	}

	public static function assets(): void {
		if ( ! self::should_load() ) {
			return;
		}

		$ver = YOLOGISTICO_WC_VERSION;
		wp_register_style( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css', array(), '1.9.4' );
		wp_register_script( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', array(), '1.9.4', true );
		wp_register_style( 'yologistico-checkout-map', plugins_url( 'assets/css/checkout-map.css', YOLOGISTICO_WC_FILE ), array( 'leaflet' ), $ver );
		wp_register_script( 'yologistico-checkout-map', plugins_url( 'assets/js/checkout-map.js', YOLOGISTICO_WC_FILE ), array( 'leaflet' ), $ver, true );

		$user_id   = get_current_user_id();
		$locations = YL_Locations::for_user( $user_id );
		$last      = YL_Locations::last_for_user( $user_id );

		wp_localize_script(
			'yologistico-checkout-map',
			'yologisticoMap',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'yologistico_map' ),
				'required'      => YL_Settings::map_required(),
				'defaultLat'    => YL_Settings::map_default_lat(),
				'defaultLng'    => YL_Settings::map_default_lng(),
				'defaultZoom'   => 15,
				'locations'     => $locations,
				'lastLocation'  => $last,
				'i18n'          => array(
					'title'           => __( 'Ubicación exacta de entrega', 'yologistico' ),
					'hint'            => __( 'Busca tu dirección o mueve el pin. Así el conductor llega al punto correcto.', 'yologistico' ),
					'search'          => __( 'Buscar dirección o lugar…', 'yologistico' ),
					'searchBtn'       => __( 'Buscar', 'yologistico' ),
					'useGps'          => __( 'Usar mi ubicación', 'yologistico' ),
					'saved'           => __( 'Tus ubicaciones', 'yologistico' ),
					'lastUsed'        => __( 'Última usada', 'yologistico' ),
					'clear'           => __( 'Quitar pin', 'yologistico' ),
					'delete'          => __( 'Eliminar', 'yologistico' ),
					'requiredError'   => __( 'Marca en el mapa el punto exacto de entrega.', 'yologistico' ),
					'gpsDenied'       => __( 'No pudimos obtener tu ubicación. Busca la dirección o mueve el mapa.', 'yologistico' ),
					'notFound'        => __( 'No encontramos ese lugar. Prueba con otra búsqueda.', 'yologistico' ),
					'selected'        => __( 'Punto seleccionado', 'yologistico' ),
					'labelCasa'       => __( 'Casa', 'yologistico' ),
					'labelTrabajo'    => __( 'Trabajo', 'yologistico' ),
					'labelOtro'       => __( 'Otro', 'yologistico' ),
				),
			)
		);

		wp_enqueue_style( 'yologistico-checkout-map' );
		wp_enqueue_script( 'yologistico-checkout-map' );
	}

	private static function should_load(): bool {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}

		return is_checkout() || is_wc_endpoint_url( 'order-pay' ) || self::has_shortcode();
	}

	private static function has_shortcode(): bool {
		if ( ! is_singular() ) {
			return false;
		}
		$post = get_post();
		return $post instanceof WP_Post && has_shortcode( (string) $post->post_content, 'yologistico_delivery_map' );
	}

	/** @param array<string,string> $atts */
	public static function shortcode( $atts = array() ): string {
		wp_enqueue_style( 'yologistico-checkout-map' );
		wp_enqueue_script( 'yologistico-checkout-map' );
		ob_start();
		self::render_markup( 'shortcode' );
		return (string) ob_get_clean();
	}

	public static function render_classic(): void {
		self::render_markup( 'classic' );
	}

	private static function render_markup( string $context ): void {
		$required = YL_Settings::map_required();
		?>
		<section
			id="yologistico-delivery-map"
			class="yologistico-map"
			data-context="<?php echo esc_attr( $context ); ?>"
			data-required="<?php echo $required ? '1' : '0'; ?>"
			aria-label="<?php esc_attr_e( 'Ubicación exacta de entrega', 'yologistico' ); ?>"
		>
			<header class="yologistico-map__header">
				<h3 class="yologistico-map__title"><?php esc_html_e( 'Ubicación exacta de entrega', 'yologistico' ); ?></h3>
				<p class="yologistico-map__hint"><?php esc_html_e( 'Busca tu dirección o mueve el pin. Así el conductor llega al punto correcto.', 'yologistico' ); ?></p>
			</header>

			<div class="yologistico-map__saved" data-role="saved" hidden></div>

			<div class="yologistico-map__search">
				<label class="screen-reader-text" for="yologistico-map-query"><?php esc_html_e( 'Buscar dirección o lugar', 'yologistico' ); ?></label>
				<input type="search" id="yologistico-map-query" class="yologistico-map__input" autocomplete="off" placeholder="<?php esc_attr_e( 'Buscar dirección o lugar…', 'yologistico' ); ?>" />
				<button type="button" class="yologistico-map__btn yologistico-map__btn--primary" data-role="search"><?php esc_html_e( 'Buscar', 'yologistico' ); ?></button>
				<button type="button" class="yologistico-map__btn yologistico-map__btn--ghost" data-role="gps"><?php esc_html_e( 'Usar mi ubicación', 'yologistico' ); ?></button>
			</div>
			<ul class="yologistico-map__results" data-role="results" hidden></ul>

			<div id="yologistico-map-canvas" class="yologistico-map__canvas" role="application" aria-label="<?php esc_attr_e( 'Mapa para elegir el punto de entrega', 'yologistico' ); ?>"></div>

			<p class="yologistico-map__status" data-role="status" aria-live="polite"></p>

			<input type="hidden" name="yologistico_lat" id="yologistico_lat" value="" autocomplete="off" />
			<input type="hidden" name="yologistico_lng" id="yologistico_lng" value="" autocomplete="off" />
			<input type="hidden" name="yologistico_map_address" id="yologistico_map_address" value="" autocomplete="off" />
			<input type="hidden" name="yologistico_map_label" id="yologistico_map_label" value="" autocomplete="off" />
			<input type="hidden" name="yologistico_location_id" id="yologistico_location_id" value="" autocomplete="off" />
		</section>
		<?php
	}

	public static function validate_classic(): void {
		if ( ! YL_Settings::map_required() ) {
			return;
		}

		$lat = YL_Locations::coord( wp_unslash( $_POST['yologistico_lat'] ?? '' ), 90 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$lng = YL_Locations::coord( wp_unslash( $_POST['yologistico_lng'] ?? '' ), 180 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( null === $lat || null === $lng ) {
			wc_add_notice( __( 'Marca en el mapa el punto exacto de entrega.', 'yologistico' ), 'error' );
		}
	}

	public static function save_classic( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$lat = YL_Locations::coord( wp_unslash( $_POST['yologistico_lat'] ?? '' ), 90 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$lng = YL_Locations::coord( wp_unslash( $_POST['yologistico_lng'] ?? '' ), 180 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::persist_order(
			$order,
			$lat,
			$lng,
			sanitize_text_field( wp_unslash( (string) ( $_POST['yologistico_map_address'] ?? '' ) ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			sanitize_text_field( wp_unslash( (string) ( $_POST['yologistico_map_label'] ?? '' ) ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			sanitize_text_field( wp_unslash( (string) ( $_POST['yologistico_location_id'] ?? '' ) ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
	}

	/**
	 * Checkout Blocks / Store API.
	 *
	 * Lee extensions.yologistico; si el cliente perdió el namespace en un refresh
	 * del carrito, también mira el cuerpo JSON crudo como red de seguridad.
	 *
	 * @param WC_Order        $order   Pedido.
	 * @param WP_REST_Request $request Request.
	 */
	public static function save_blocks( $order, $request ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$ext = $request['extensions']['yologistico'] ?? null;
		if ( ! is_array( $ext ) ) {
			$ext = self::extensions_from_json_body( $request );
		}

		$lat = YL_Locations::coord( $ext['lat'] ?? null, 90 );
		$lng = YL_Locations::coord( $ext['lng'] ?? null, 180 );

		if ( YL_Settings::map_required() && ( null === $lat || null === $lng ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'yologistico_map_required',
				__( 'Marca en el mapa el punto exacto de entrega.', 'yologistico' ),
				400
			);
		}

		self::persist_order(
			$order,
			$lat,
			$lng,
			sanitize_text_field( (string) ( $ext['address'] ?? '' ) ),
			sanitize_text_field( (string) ( $ext['label'] ?? '' ) ),
			sanitize_text_field( (string) ( $ext['location_id'] ?? '' ) )
		);
	}

	/**
	 * Fallback si `extensions` llegó vacío en params pero sí en el JSON del POST.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private static function extensions_from_json_body( $request ): array {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_body' ) ) {
			return array();
		}
		$raw = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$ext = $raw['extensions']['yologistico'] ?? null;
		return is_array( $ext ) ? $ext : array();
	}

	public static function remember_after_blocks( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$user_id = (int) $order->get_user_id();
		$lat     = YL_Locations::coord( $order->get_meta( self::META_LAT ), 90 );
		$lng     = YL_Locations::coord( $order->get_meta( self::META_LNG ), 180 );
		if ( $user_id > 0 && null !== $lat && null !== $lng ) {
			YL_Locations::remember(
				$user_id,
				array(
					'id'      => (string) $order->get_meta( '_yologistico_location_id' ),
					'lat'     => $lat,
					'lng'     => $lng,
					'address' => (string) $order->get_meta( self::META_ADDRESS ),
					'label'   => (string) $order->get_meta( self::META_LABEL ),
				)
			);
		}
	}

	private static function persist_order( WC_Order $order, ?float $lat, ?float $lng, string $address, string $label, string $location_id ): void {
		if ( null === $lat || null === $lng ) {
			$order->delete_meta_data( self::META_LAT );
			$order->delete_meta_data( self::META_LNG );
			$order->delete_meta_data( self::META_ADDRESS );
			$order->delete_meta_data( self::META_LABEL );
			$order->delete_meta_data( '_yologistico_location_id' );
			$order->save();
			return;
		}

		$order->update_meta_data( self::META_LAT, (string) $lat );
		$order->update_meta_data( self::META_LNG, (string) $lng );
		$order->update_meta_data( self::META_ADDRESS, mb_substr( $address, 0, 255 ) );
		$order->update_meta_data( self::META_LABEL, mb_substr( $label, 0, 80 ) );
		if ( '' !== $location_id ) {
			$order->update_meta_data( '_yologistico_location_id', mb_substr( $location_id, 0, 64 ) );
		}
		$order->save();

		$user_id = (int) $order->get_user_id();
		if ( $user_id > 0 ) {
			YL_Locations::remember(
				$user_id,
				array(
					'id'      => $location_id,
					'lat'     => $lat,
					'lng'     => $lng,
					'address' => $address,
					'label'   => $label,
				)
			);
		}
	}

	public static function ajax_geocode(): void {
		check_ajax_referer( 'yologistico_map', 'nonce' );

		$q = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['q'] ?? '' ) ) );
		if ( strlen( $q ) < 3 ) {
			wp_send_json_error( array( 'message' => __( 'Escribe al menos 3 caracteres.', 'yologistico' ) ), 400 );
		}

		// Nominatim exige identificar la app; el proxy evita CORS y respeta 1 req/s con transient.
		$cache_key = 'yl_geo_' . md5( mb_strtolower( $q ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			wp_send_json_success( array( 'results' => $cached ) );
		}

		$lock = get_transient( 'yl_nominatim_lock' );
		if ( $lock ) {
			usleep( 1100000 );
		}
		set_transient( 'yl_nominatim_lock', 1, 2 );

		$url = add_query_arg(
			array(
				'q'      => $q,
				'format' => 'jsonv2',
				'limit'  => 5,
				'addressdetails' => 0,
			),
			'https://nominatim.openstreetmap.org/search'
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 8,
				'headers' => array(
					'User-Agent' => 'YoLogistico-WooCommerce/' . YOLOGISTICO_WC_VERSION . ' (checkout-map; ' . home_url( '/' ) . ')',
					'Accept'     => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( array( 'message' => __( 'No encontramos ese lugar. Prueba con otra búsqueda.', 'yologistico' ) ), 502 );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			wp_send_json_error( array( 'message' => __( 'No encontramos ese lugar. Prueba con otra búsqueda.', 'yologistico' ) ), 502 );
		}

		$results = array();
		foreach ( $body as $row ) {
			$lat = YL_Locations::coord( $row['lat'] ?? null, 90 );
			$lng = YL_Locations::coord( $row['lon'] ?? null, 180 );
			if ( null === $lat || null === $lng ) {
				continue;
			}
			$results[] = array(
				'lat'     => $lat,
				'lng'     => $lng,
				'label'   => sanitize_text_field( (string) ( $row['display_name'] ?? '' ) ),
			);
		}

		set_transient( $cache_key, $results, 12 * HOUR_IN_SECONDS );
		wp_send_json_success( array( 'results' => $results ) );
	}

	public static function ajax_delete_location(): void {
		check_ajax_referer( 'yologistico_map', 'nonce' );
		$user_id = get_current_user_id();
		$id      = sanitize_text_field( wp_unslash( (string) ( $_POST['id'] ?? '' ) ) );
		if ( $user_id <= 0 || ! YL_Locations::delete( $user_id, $id ) ) {
			wp_send_json_error( null, 400 );
		}
		wp_send_json_success( array( 'locations' => YL_Locations::for_user( $user_id ) ) );
	}
}
