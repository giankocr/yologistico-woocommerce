<?php
/**
 * Ajustes: WooCommerce → YoLogístico.
 *
 * El secreto se guarda sin autocarga y nunca se vuelve a mostrar: el campo queda vacío
 * y dejarlo vacío conserva el actual.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Settings {

	const OPTION_SECRET        = 'yologistico_secret';
	const OPTION_STORE_ID      = 'yologistico_store_id';
	const OPTION_TRACKING_HOST = 'yologistico_tracking_hosts';
	const OPTION_EMAILS        = 'yologistico_show_in_emails';
	const OPTION_MAP_ENABLED   = 'yologistico_map_enabled';
	const OPTION_MAP_REQUIRED  = 'yologistico_map_required';
	const OPTION_MAP_LAT       = 'yologistico_map_default_lat';
	const OPTION_MAP_LNG       = 'yologistico_map_default_lng';
	const OPTION_MAP_MAX       = 'yologistico_map_max_locations';
	/** Estados de Woo (sin prefijo wc-) que marcan el envío solos. Vacío = solo manual. */
	const OPTION_AUTO_DISPATCH = 'yologistico_auto_dispatch_statuses';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// Tras guardar ajustes, asegurar webhooks (también cubre el primer alta).
		add_action( 'admin_init', array( __CLASS__, 'maybe_sync_webhooks_after_save' ), 99 );
	}

	/** Estilos solo en la pantalla de ajustes de YoLogístico. */
	public static function assets( string $hook ): void {
		if ( 'woocommerce_page_yologistico' !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'yologistico-admin-settings',
			plugins_url( 'assets/css/admin-settings.css', YOLOGISTICO_WC_FILE ),
			array(),
			YOLOGISTICO_WC_VERSION
		);
	}

	/** Si acabamos de guardar la página de YoLogístico, sincroniza webhooks. */
	public static function maybe_sync_webhooks_after_save(): void {
		if ( empty( $_GET['settings-updated'] ) || empty( $_GET['page'] ) || 'yologistico' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$result = YL_Webhooks::sync();
		if ( $result['ok'] ) {
			YL_Admin_Notices::add( 'success', $result['message'] );
		} elseif ( '' !== YL_Settings::secret() && '' !== YL_Webhooks::delivery_url() ) {
			YL_Admin_Notices::add( 'warning', $result['message'] );
		}
	}

	/**
	 * Estados en los que se marca automáticamente «enviar a YoLogístico».
	 * Lista vacía = el gestor debe pulsar el botón en cada pedido.
	 *
	 * @return list<string>
	 */
	public static function auto_dispatch_statuses(): array {
		$raw = get_option( self::OPTION_AUTO_DISPATCH, array() );
		if ( is_string( $raw ) ) {
			$raw = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$allowed = array_keys( self::wc_status_choices() );
		$out     = array();
		foreach ( $raw as $status ) {
			$status = strtolower( preg_replace( '/^wc-/', '', (string) $status ) );
			if ( '' !== $status && in_array( $status, $allowed, true ) ) {
				$out[] = $status;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * @return array<string,string> slug => etiqueta
	 */
	public static function wc_status_choices(): array {
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			$out = array();
			foreach ( wc_get_order_statuses() as $key => $label ) {
				$slug         = preg_replace( '/^wc-/', '', (string) $key );
				$out[ $slug ] = (string) $label;
			}

			return $out;
		}

		return array(
			'pending'    => 'Pending payment',
			'processing' => 'Processing',
			'on-hold'    => 'On hold',
			'completed'  => 'Completed',
		);
	}

	public static function secret(): string {
		return (string) get_option( self::OPTION_SECRET, '' );
	}

	/** @return string[] */
	public static function tracking_hosts(): array {
		$raw = (string) get_option( self::OPTION_TRACKING_HOST, 'yologistico.com' );

		return array_values( array_filter( array_map( 'trim', explode( ',', strtolower( $raw ) ) ) ) );
	}

	public static function show_in_emails(): bool {
		return 'no' !== get_option( self::OPTION_EMAILS, 'yes' );
	}

	public static function map_enabled(): bool {
		return 'yes' === get_option( self::OPTION_MAP_ENABLED, 'yes' );
	}

	public static function map_required(): bool {
		return 'yes' === get_option( self::OPTION_MAP_REQUIRED, 'no' );
	}

	public static function map_default_lat(): float {
		$v = YL_Locations::coord( get_option( self::OPTION_MAP_LAT, '9.9281' ), 90 );

		return null !== $v ? $v : 9.9281;
	}

	public static function map_default_lng(): float {
		$v = YL_Locations::coord( get_option( self::OPTION_MAP_LNG, '-84.0907' ), 180 );

		return null !== $v ? $v : -84.0907;
	}

	public static function map_max_locations(): int {
		$n = (int) get_option( self::OPTION_MAP_MAX, 5 );

		return max( 1, min( 20, $n ) );
	}

	public static function menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'YoLogístico', 'yologistico' ),
			__( 'YoLogístico', 'yologistico' ),
			'manage_woocommerce',
			'yologistico',
			array( __CLASS__, 'render' )
		);
	}

	public static function register(): void {
		register_setting(
			'yologistico',
			self::OPTION_STORE_ID,
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					$value = trim( (string) $value );
					return preg_match( '/^[0-9a-f-]{36}$/i', $value ) ? strtolower( $value ) : '';
				},
			)
		);
		register_setting(
			'yologistico',
			YL_Webhooks::OPTION_URL,
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					$value = esc_url_raw( trim( (string) $value ), array( 'https' ) );
					return is_string( $value ) ? $value : '';
				},
			)
		);
		register_setting(
			'yologistico',
			self::OPTION_SECRET,
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					$value = trim( (string) $value );
					// Vacío = conservar el actual (el campo nunca muestra el secreto guardado).
					return '' === $value ? YL_Settings::secret() : substr( $value, 0, 200 );
				},
			)
		);
		register_setting(
			'yologistico',
			self::OPTION_TRACKING_HOST,
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					$hosts = array_filter( array_map( 'trim', explode( ',', strtolower( (string) $value ) ) ) );
					$hosts = array_filter( $hosts, static fn ( $h ) => (bool) preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $h ) );
					return implode( ',', $hosts ) ?: 'yologistico.com';
				},
			)
		);
		register_setting(
			'yologistico',
			self::OPTION_EMAILS,
			array(
				'type'              => 'string',
				'sanitize_callback' => static fn ( $value ) => 'yes' === $value ? 'yes' : 'no',
			)
		);
		register_setting(
			'yologistico',
			self::OPTION_MAP_ENABLED,
			array(
				'type'              => 'string',
				'sanitize_callback' => static fn ( $value ) => 'yes' === $value ? 'yes' : 'no',
			)
		);
		register_setting(
			'yologistico',
			self::OPTION_MAP_REQUIRED,
			array(
				'type'              => 'string',
				'sanitize_callback' => static fn ( $value ) => 'yes' === $value ? 'yes' : 'no',
			)
		);
		register_setting(
			'yologistico',
			self::OPTION_MAP_LAT,
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					$v = YL_Locations::coord( $value, 90 );
					return null !== $v ? (string) $v : '9.9281';
				},
			)
		);
		register_setting(
			'yologistico',
			self::OPTION_MAP_LNG,
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					$v = YL_Locations::coord( $value, 180 );
					return null !== $v ? (string) $v : '-84.0907';
				},
			)
		);
		register_setting(
			'yologistico',
			self::OPTION_MAP_MAX,
			array(
				'type'              => 'integer',
				'sanitize_callback' => static fn ( $value ) => max( 1, min( 20, (int) $value ) ),
			)
		);
		register_setting(
			'yologistico',
			self::OPTION_AUTO_DISPATCH,
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => static function ( $value ) {
					// Select múltiple vacío no envía la clave: el flag _submitted fuerza [].
					if ( isset( $_POST[ YL_Settings::OPTION_AUTO_DISPATCH . '_submitted' ] ) && ! is_array( $value ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
						$value = array();
					}
					if ( ! is_array( $value ) ) {
						return array();
					}
					$allowed = array_keys( YL_Settings::wc_status_choices() );
					$out     = array();
					foreach ( $value as $status ) {
						$status = strtolower( preg_replace( '/^wc-/', '', (string) $status ) );
						if ( in_array( $status, $allowed, true ) ) {
							$out[] = $status;
						}
					}

					return array_values( array_unique( $out ) );
				},
			)
		);

		// Select múltiple vacío: options.php no manda la clave; forzamos [].
		add_filter(
			'pre_update_option_' . self::OPTION_AUTO_DISPATCH,
			static function ( $value ) {
				if ( ! empty( $_POST[ YL_Settings::OPTION_AUTO_DISPATCH . '_submitted' ] ) && ! isset( $_POST[ YL_Settings::OPTION_AUTO_DISPATCH ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
					return array();
				}

				return $value;
			}
		);
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$has_secret   = '' !== self::secret();
		$has_store_id = '' !== (string) get_option( self::OPTION_STORE_ID, '' );
		$has_url      = '' !== YL_Webhooks::delivery_url();
		$ready        = $has_secret && $has_store_id && $has_url;
		$endpoint     = rest_url( 'yologistico/v1/shipment' );
		$selected     = self::auto_dispatch_statuses();
		?>
		<div class="wrap yl-settings">
			<div class="yl-settings__hero">
				<div>
					<h1><?php esc_html_e( 'YoLogístico', 'yologistico' ); ?></h1>
					<p class="yl-settings__hero-lead">
						<?php esc_html_e( 'Conecta esta tienda para crear trabajos en YoLogístico y mostrar el avance en cada pedido. Los datos salen del panel → Ajustes → Tiendas en línea.', 'yologistico' ); ?>
					</p>
				</div>
				<div class="yl-settings__status <?php echo $ready ? 'is-ready' : 'is-setup'; ?>">
					<p class="yl-settings__status-title">
						<?php echo $ready ? esc_html__( 'Conexión lista', 'yologistico' ) : esc_html__( 'Falta configurar', 'yologistico' ); ?>
					</p>
					<ul class="yl-settings__checklist">
						<li>
							<span class="yl-settings__dot <?php echo $has_store_id ? 'is-ok' : 'is-miss'; ?>" aria-hidden="true"></span>
							<span><?php esc_html_e( 'ID de la tienda', 'yologistico' ); ?></span>
						</li>
						<li>
							<span class="yl-settings__dot <?php echo $has_url ? 'is-ok' : 'is-miss'; ?>" aria-hidden="true"></span>
							<span><?php esc_html_e( 'URL del webhook', 'yologistico' ); ?></span>
						</li>
						<li>
							<span class="yl-settings__dot <?php echo $has_secret ? 'is-ok' : 'is-miss'; ?>" aria-hidden="true"></span>
							<span><?php esc_html_e( 'Secreto (ylwh_…)', 'yologistico' ); ?></span>
						</li>
						<li>
							<span class="yl-settings__dot is-ok" aria-hidden="true"></span>
							<span><?php echo esc_html( YL_Webhooks::status_summary() ); ?></span>
						</li>
					</ul>
				</div>
			</div>

			<?php if ( ! $ready ) : ?>
				<div class="notice notice-warning"><p>
					<?php esc_html_e( 'Pega el ID, la URL del webhook y el secreto que muestra el panel al conectar la tienda. Al guardar, este plugin crea solo los 3 webhooks de WooCommerce.', 'yologistico' ); ?>
				</p></div>
			<?php else : ?>
				<p class="yl-settings__hint">
					<?php esc_html_e( 'Los pedidos enviados llegan al panel de YoLogístico en «Cola online», donde el despacho arma la ruta (fecha + transportista). Aquí solo marcas cuándo crear el envío.', 'yologistico' ); ?>
				</p>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'yologistico' ); ?>

				<section class="yl-settings__card">
					<h2><?php esc_html_e( '1. Conexión con YoLogístico', 'yologistico' ); ?></h2>
					<p><?php esc_html_e( 'Copia estos tres valores desde el panel al conectar la tienda. No uses las claves ck_/cs_ de WooCommerce.', 'yologistico' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="yl-store-id"><?php esc_html_e( 'ID de la tienda', 'yologistico' ); ?></label></th>
							<td><input id="yl-store-id" class="regular-text code" name="<?php echo esc_attr( self::OPTION_STORE_ID ); ?>" value="<?php echo esc_attr( (string) get_option( self::OPTION_STORE_ID, '' ) ); ?>" autocomplete="off" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="yl-webhook-url"><?php esc_html_e( 'URL del webhook', 'yologistico' ); ?></label></th>
							<td>
								<input id="yl-webhook-url" class="large-text code" name="<?php echo esc_attr( YL_Webhooks::OPTION_URL ); ?>" value="<?php echo esc_attr( YL_Webhooks::delivery_url() ); ?>" placeholder="https://…/api/v1/webhooks/ecommerce/…" autocomplete="off" />
								<p class="description"><?php esc_html_e( 'La «dirección del webhook» del panel (misma para pedido creado, actualizado y eliminado).', 'yologistico' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="yl-secret"><?php esc_html_e( 'Secreto', 'yologistico' ); ?></label></th>
							<td>
								<input id="yl-secret" type="password" class="regular-text code" name="<?php echo esc_attr( self::OPTION_SECRET ); ?>" value="" autocomplete="new-password" placeholder="<?php echo $has_secret ? esc_attr__( 'Guardado — déjalo vacío para conservarlo', 'yologistico' ) : ''; ?>" />
								<p class="description">
									<?php if ( $has_secret ) : ?>
										<strong style="color:#008a20"><?php esc_html_e( 'Secreto guardado.', 'yologistico' ); ?></strong>
									<?php else : ?>
										<strong style="color:#b32d2e"><?php esc_html_e( 'Aún no hay secreto.', 'yologistico' ); ?></strong>
									<?php endif; ?>
									<?php esc_html_e( ' El ylwh_… del panel. Al guardar se aplica a los webhooks automáticamente.', 'yologistico' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Webhooks', 'yologistico' ); ?></th>
							<td>
								<p class="description" style="margin:0"><?php echo esc_html( YL_Webhooks::status_summary() ); ?></p>
								<p class="description"><?php esc_html_e( 'Se crean y actualizan solos. No los edites a mano en WooCommerce → Ajustes → Avanzado → Webhooks.', 'yologistico' ); ?></p>
							</td>
						</tr>
					</table>
				</section>

				<section class="yl-settings__card">
					<h2><?php esc_html_e( '2. Cuándo crear el envío', 'yologistico' ); ?></h2>
					<p><?php esc_html_e( 'Por defecto pulsas «Enviar a YoLogístico» en cada pedido. Si marcas estados, al pasar el pedido a uno de ellos se marca solo (hace falta el webhook Pedido actualizado).', 'yologistico' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="yl-auto-dispatch"><?php esc_html_e( 'Envío automático al pasar a', 'yologistico' ); ?></label></th>
							<td>
								<select
									id="yl-auto-dispatch"
									name="<?php echo esc_attr( self::OPTION_AUTO_DISPATCH ); ?>[]"
									multiple
									size="6"
									style="min-width:280px;height:auto"
								>
									<?php foreach ( self::wc_status_choices() as $slug => $label ) : ?>
										<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( in_array( $slug, $selected, true ) ); ?>>
											<?php echo esc_html( $label . ' (' . $slug . ')' ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_AUTO_DISPATCH ); ?>_submitted" value="1" />
								<p class="description">
									<?php esc_html_e( 'Sin selección (Ctrl/Cmd+clic para quitar): solo el botón del pedido. Ejemplo: processing y/o on-hold.', 'yologistico' ); ?>
								</p>
							</td>
						</tr>
					</table>
				</section>

				<section class="yl-settings__card">
					<h2><?php esc_html_e( '3. Seguimiento y correo', 'yologistico' ); ?></h2>
					<p><?php esc_html_e( 'Qué ve el comprador en correos y qué dominios de enlace de seguimiento se aceptan.', 'yologistico' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="yl-hosts"><?php esc_html_e( 'Dominios de seguimiento', 'yologistico' ); ?></label></th>
							<td>
								<input id="yl-hosts" class="regular-text" name="<?php echo esc_attr( self::OPTION_TRACKING_HOST ); ?>" value="<?php echo esc_attr( implode( ',', self::tracking_hosts() ) ); ?>" />
								<p class="description"><?php esc_html_e( 'Solo se muestran al comprador enlaces de estos dominios (separados por coma).', 'yologistico' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Correos al comprador', 'yologistico' ); ?></th>
							<td>
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_EMAILS ); ?>" value="no" />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_EMAILS ); ?>" value="yes" <?php checked( self::show_in_emails() ); ?> /> <?php esc_html_e( 'Incluir el enlace «Seguir mi envío» en los correos del pedido', 'yologistico' ); ?></label>
							</td>
						</tr>
					</table>
				</section>

				<section class="yl-settings__card">
					<h2><?php esc_html_e( '4. Mapa de ubicación exacta', 'yologistico' ); ?></h2>
					<p><?php esc_html_e( 'En el checkout el comprador marca el punto (OpenStreetMap). Se envía a YoLogístico como latitud y longitud. Checkout clásico, shortcode [yologistico_delivery_map] y bloques.', 'yologistico' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Activar mapa', 'yologistico' ); ?></th>
							<td>
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_MAP_ENABLED ); ?>" value="no" />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_MAP_ENABLED ); ?>" value="yes" <?php checked( self::map_enabled() ); ?> /> <?php esc_html_e( 'Mostrar el mapa en el checkout', 'yologistico' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Obligatorio', 'yologistico' ); ?></th>
							<td>
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_MAP_REQUIRED ); ?>" value="no" />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_MAP_REQUIRED ); ?>" value="yes" <?php checked( self::map_required() ); ?> /> <?php esc_html_e( 'No permitir pagar sin marcar el punto', 'yologistico' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="yl-map-lat"><?php esc_html_e( 'Centro del mapa (lat)', 'yologistico' ); ?></label></th>
							<td><input id="yl-map-lat" class="regular-text code" name="<?php echo esc_attr( self::OPTION_MAP_LAT ); ?>" value="<?php echo esc_attr( (string) self::map_default_lat() ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="yl-map-lng"><?php esc_html_e( 'Centro del mapa (lng)', 'yologistico' ); ?></label></th>
							<td>
								<input id="yl-map-lng" class="regular-text code" name="<?php echo esc_attr( self::OPTION_MAP_LNG ); ?>" value="<?php echo esc_attr( (string) self::map_default_lng() ); ?>" />
								<p class="description"><?php esc_html_e( 'Por defecto San José, Costa Rica. Cámbialo a la zona donde entregas.', 'yologistico' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="yl-map-max"><?php esc_html_e( 'Ubicaciones guardadas por cliente', 'yologistico' ); ?></label></th>
							<td>
								<input id="yl-map-max" type="number" min="1" max="20" name="<?php echo esc_attr( self::OPTION_MAP_MAX ); ?>" value="<?php echo esc_attr( (string) self::map_max_locations() ); ?>" />
								<p class="description"><?php esc_html_e( 'Se recuerda la última usada; el cliente puede elegir otra en cada pedido (máx. 20).', 'yologistico' ); ?></p>
							</td>
						</tr>
					</table>
				</section>

				<?php submit_button( __( 'Guardar cambios', 'yologistico' ) ); ?>
			</form>

			<div class="yl-settings__footer">
				<p><strong><?php esc_html_e( 'Para YoLogístico', 'yologistico' ); ?></strong></p>
				<p><?php esc_html_e( 'Dirección que usa YoLogístico para enviar el avance (no hace falta copiarla):', 'yologistico' ); ?> <code><?php echo esc_html( $endpoint ); ?></code></p>
				<p><?php esc_html_e( 'En el panel, marca en la tienda «La tienda tiene el plugin de YoLogístico».', 'yologistico' ); ?></p>
				<p><?php esc_html_e( 'Shortcode opcional:', 'yologistico' ); ?> <code>[yologistico_delivery_map]</code></p>
			</div>
		</div>
		<?php
	}
}
