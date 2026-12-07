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

	/** Panel donde se conecta la tienda y se copian ID / webhook / secreto. */
	const PANEL_STORES_URL = 'https://panel.yologistico.com/#settings-stores';
	/** Releases del plugin (ZIP listo para instalar en WordPress). */
	const PLUGIN_RELEASES_URL = 'https://github.com/giankocr/yologistico-woocommerce/releases';
	/** Sitio del producto. */
	const PRODUCT_URL = 'https://yologistico.com';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( YOLOGISTICO_WC_FILE ), array( __CLASS__, 'plugin_links' ) );
		// Tras guardar ajustes, asegurar webhooks (también cubre el primer alta).
		add_action( 'admin_init', array( __CLASS__, 'maybe_sync_webhooks_after_save' ), 99 );
	}

	/**
	 * Enlaces bajo el nombre del plugin en Plugins → Plugins instalados.
	 *
	 * @param array<string,string> $links
	 * @return array<string,string>
	 */
	public static function plugin_links( array $links ): array {
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=yologistico' ) ),
			esc_html__( 'Ajustes', 'yologistico' )
		);
		$guide = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=yologistico&yl_tab=help' ) ),
			esc_html__( 'Cómo conectar', 'yologistico' )
		);
		$panel = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::PANEL_STORES_URL ),
			esc_html__( 'Abrir panel', 'yologistico' )
		);

		return array_merge( array( 'settings' => $settings, 'guide' => $guide, 'panel' => $panel ), $links );
	}

	/**
	 * CSS/JS solo en WooCommerce → YoLogístico (no en el resto del admin).
	 *
	 * Se comprueba el hook Y `page=yologistico` por si Woo cambia el sufijo del hook.
	 */
	public static function assets( string $hook ): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'yologistico' !== $page && 'woocommerce_page_yologistico' !== $hook ) {
			return;
		}

		// Sin dependencias de core: declarar `common` en algunos hosts (Atomic/Jetpack)
		// reordena hojas del escritorio y deja un hueco bajo la barra superior.
		wp_enqueue_style(
			'yologistico-admin-settings',
			plugins_url( 'assets/css/admin-settings.css', YOLOGISTICO_WC_FILE ),
			array(),
			YOLOGISTICO_WC_VERSION
		);
		wp_enqueue_script(
			'yologistico-admin-settings',
			plugins_url( 'assets/js/admin-settings.js', YOLOGISTICO_WC_FILE ),
			array(),
			YOLOGISTICO_WC_VERSION,
			true
		);
	}

	/** @return list<string> */
	public static function tabs(): array {
		return array( 'connection', 'dispatch', 'tracking', 'map', 'help' );
	}

	public static function current_tab(): string {
		$tab = isset( $_GET['yl_tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['yl_tab'] ) ) : 'connection'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, self::tabs(), true ) ? $tab : 'connection';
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
		$active_tab   = self::current_tab();
		$settings_url = admin_url( 'admin.php?page=yologistico' );

		$tab_labels = array(
			'connection' => __( 'Conexión', 'yologistico' ),
			'dispatch'   => __( 'Envío', 'yologistico' ),
			'tracking'   => __( 'Seguimiento', 'yologistico' ),
			'map'        => __( 'Mapa', 'yologistico' ),
			'help'       => __( 'Cómo conectar', 'yologistico' ),
		);
		?>
		<div class="wrap" id="yl-yologistico-settings" data-yl-active-tab="<?php echo esc_attr( $active_tab ); ?>">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Conecta esta tienda para crear trabajos en YoLogístico y mostrar el avance en cada pedido.', 'yologistico' ); ?>
			</p>

			<p class="yl-actions">
				<a class="button button-primary" href="<?php echo esc_url( self::PANEL_STORES_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Abrir Tiendas en línea (panel)', 'yologistico' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( self::PLUGIN_RELEASES_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Descargar / actualizar plugin', 'yologistico' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( $settings_url . '&yl_tab=help' ); ?>">
					<?php esc_html_e( 'Ver guía paso a paso', 'yologistico' ); ?>
				</a>
			</p>

			<?php
			$plugin_update = class_exists( 'YL_Updater' ) ? YL_Updater::available() : null;
			if ( is_array( $plugin_update ) ) :
				$update_url = self_admin_url( 'plugins.php' );
				?>
				<div class="notice notice-warning inline">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: versión instalada, 2: versión nueva */
								__( 'Hay una actualización del plugin: %1$s → %2$s. WordPress puede instalarla solo (Plugins → Actualizaciones) o al activar las auto-actualizaciones.', 'yologistico' ),
								YOLOGISTICO_WC_VERSION,
								$plugin_update['version']
							)
						);
						?>
						<a href="<?php echo esc_url( $update_url ); ?>"><?php esc_html_e( 'Ir a Plugins', 'yologistico' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $ready ) : ?>
				<div class="notice notice-success inline">
					<p><strong><?php esc_html_e( 'Conexión lista', 'yologistico' ); ?></strong></p>
					<ul class="yl-status-list">
						<li><span class="yl-status-ok"><?php esc_html_e( 'OK', 'yologistico' ); ?></span> — <?php esc_html_e( 'ID de la tienda', 'yologistico' ); ?></li>
						<li><span class="yl-status-ok"><?php esc_html_e( 'OK', 'yologistico' ); ?></span> — <?php esc_html_e( 'URL del webhook', 'yologistico' ); ?></li>
						<li><span class="yl-status-ok"><?php esc_html_e( 'OK', 'yologistico' ); ?></span> — <?php esc_html_e( 'Secreto', 'yologistico' ); ?></li>
						<li><?php echo esc_html( YL_Webhooks::status_summary() ); ?></li>
					</ul>
				</div>
				<div class="notice notice-info inline">
					<p><?php esc_html_e( 'Los pedidos enviados llegan al panel en «Cola online», donde el despacho arma la ruta (fecha + transportista). Aquí solo marcas cuándo crear el envío.', 'yologistico' ); ?></p>
				</div>
			<?php else : ?>
				<div class="notice notice-warning inline">
					<p>
						<?php
						echo wp_kses(
							sprintf(
								/* translators: %s: URL del panel Tiendas en línea */
								__( 'Abre el <a href="%s" target="_blank" rel="noopener noreferrer">panel → Tiendas en línea</a>, conecta la tienda y pega aquí el ID, la URL del webhook y el secreto. Al guardar, este plugin crea los 3 webhooks solo.', 'yologistico' ),
								esc_url( self::PANEL_STORES_URL )
							),
							array(
								'a' => array(
									'href'   => true,
									'target' => true,
									'rel'    => true,
								),
							)
						);
						?>
					</p>
					<ul class="yl-status-list">
						<li>
							<?php if ( $has_store_id ) : ?>
								<span class="yl-status-ok"><?php esc_html_e( 'OK', 'yologistico' ); ?></span>
							<?php else : ?>
								<span class="yl-status-miss"><?php esc_html_e( 'Falta', 'yologistico' ); ?></span>
							<?php endif; ?>
							— <?php esc_html_e( 'ID de la tienda', 'yologistico' ); ?>
						</li>
						<li>
							<?php if ( $has_url ) : ?>
								<span class="yl-status-ok"><?php esc_html_e( 'OK', 'yologistico' ); ?></span>
							<?php else : ?>
								<span class="yl-status-miss"><?php esc_html_e( 'Falta', 'yologistico' ); ?></span>
							<?php endif; ?>
							— <?php esc_html_e( 'URL del webhook', 'yologistico' ); ?>
						</li>
						<li>
							<?php if ( $has_secret ) : ?>
								<span class="yl-status-ok"><?php esc_html_e( 'OK', 'yologistico' ); ?></span>
							<?php else : ?>
								<span class="yl-status-miss"><?php esc_html_e( 'Falta', 'yologistico' ); ?></span>
							<?php endif; ?>
							— <?php esc_html_e( 'Secreto (ylwh_…)', 'yologistico' ); ?>
						</li>
						<li><?php echo esc_html( YL_Webhooks::status_summary() ); ?></li>
					</ul>
				</div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e( 'Secciones de YoLogístico', 'yologistico' ); ?>">
				<?php foreach ( $tab_labels as $tab_id => $label ) : ?>
					<a
						href="<?php echo esc_url( $settings_url . '&yl_tab=' . rawurlencode( $tab_id ) ); ?>"
						class="nav-tab<?php echo $active_tab === $tab_id ? ' nav-tab-active' : ''; ?>"
						data-yl-tab="<?php echo esc_attr( $tab_id ); ?>"
					><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="options.php">
				<?php settings_fields( 'yologistico' ); ?>

				<section class="yl-panel" data-yl-panel="connection" <?php echo 'connection' === $active_tab ? '' : 'hidden'; ?>>
					<h2><?php esc_html_e( 'Conexión con YoLogístico', 'yologistico' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Copia estos tres valores desde el panel al conectar la tienda. No uses las claves ck_/cs_ de WooCommerce.', 'yologistico' ); ?></p>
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
										<strong class="yl-status-ok"><?php esc_html_e( 'Secreto guardado.', 'yologistico' ); ?></strong>
									<?php else : ?>
										<strong class="yl-status-miss"><?php esc_html_e( 'Aún no hay secreto.', 'yologistico' ); ?></strong>
									<?php endif; ?>
									<?php esc_html_e( ' El ylwh_… del panel. Al guardar se aplica a los webhooks automáticamente.', 'yologistico' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Webhooks', 'yologistico' ); ?></th>
							<td>
								<p class="description" style="margin-top:0"><?php echo esc_html( YL_Webhooks::status_summary() ); ?></p>
								<p class="description"><?php esc_html_e( 'Se crean y actualizan solos. No los edites a mano en WooCommerce → Ajustes → Avanzado → Webhooks.', 'yologistico' ); ?></p>
							</td>
						</tr>
					</table>
				</section>

				<section class="yl-panel" data-yl-panel="dispatch" <?php echo 'dispatch' === $active_tab ? '' : 'hidden'; ?>>
					<h2><?php esc_html_e( 'Cuándo crear el envío', 'yologistico' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Por defecto pulsas «Enviar a YoLogístico» en cada pedido. Si marcas estados, al pasar el pedido a uno de ellos se marca solo (hace falta el webhook Pedido actualizado).', 'yologistico' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="yl-auto-dispatch"><?php esc_html_e( 'Envío automático al pasar a', 'yologistico' ); ?></label></th>
							<td>
								<select
									id="yl-auto-dispatch"
									name="<?php echo esc_attr( self::OPTION_AUTO_DISPATCH ); ?>[]"
									multiple
									size="6"
									class="regular-text"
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

				<section class="yl-panel" data-yl-panel="tracking" <?php echo 'tracking' === $active_tab ? '' : 'hidden'; ?>>
					<h2><?php esc_html_e( 'Seguimiento y correo', 'yologistico' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Qué ve el comprador en correos y qué dominios de enlace de seguimiento se aceptan.', 'yologistico' ); ?></p>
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
								<label for="yl-emails">
									<input id="yl-emails" type="checkbox" name="<?php echo esc_attr( self::OPTION_EMAILS ); ?>" value="yes" <?php checked( self::show_in_emails() ); ?> />
									<?php esc_html_e( 'Incluir el enlace «Seguir mi envío» en los correos del pedido', 'yologistico' ); ?>
								</label>
							</td>
						</tr>
					</table>
				</section>

				<section class="yl-panel" data-yl-panel="map" <?php echo 'map' === $active_tab ? '' : 'hidden'; ?>>
					<h2><?php esc_html_e( 'Mapa de ubicación exacta', 'yologistico' ); ?></h2>
					<p class="description"><?php esc_html_e( 'En el checkout el comprador marca el punto (OpenStreetMap). Se envía a YoLogístico como latitud y longitud. Checkout clásico, shortcode [yologistico_delivery_map] y bloques.', 'yologistico' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Activar mapa', 'yologistico' ); ?></th>
							<td>
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_MAP_ENABLED ); ?>" value="no" />
								<label for="yl-map-enabled">
									<input id="yl-map-enabled" type="checkbox" name="<?php echo esc_attr( self::OPTION_MAP_ENABLED ); ?>" value="yes" <?php checked( self::map_enabled() ); ?> />
									<?php esc_html_e( 'Mostrar el mapa en el checkout', 'yologistico' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Obligatorio', 'yologistico' ); ?></th>
							<td>
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_MAP_REQUIRED ); ?>" value="no" />
								<label for="yl-map-required">
									<input id="yl-map-required" type="checkbox" name="<?php echo esc_attr( self::OPTION_MAP_REQUIRED ); ?>" value="yes" <?php checked( self::map_required() ); ?> />
									<?php esc_html_e( 'No permitir pagar sin marcar el punto', 'yologistico' ); ?>
								</label>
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
								<input id="yl-map-max" type="number" class="small-text" min="1" max="20" name="<?php echo esc_attr( self::OPTION_MAP_MAX ); ?>" value="<?php echo esc_attr( (string) self::map_max_locations() ); ?>" />
								<p class="description"><?php esc_html_e( 'Se recuerda la última usada; el cliente puede elegir otra en cada pedido (máx. 20).', 'yologistico' ); ?></p>
							</td>
						</tr>
					</table>
				</section>

				<section class="yl-panel" data-yl-panel="help" <?php echo 'help' === $active_tab ? '' : 'hidden'; ?>>
					<h2><?php esc_html_e( 'Cómo instalar y conectar', 'yologistico' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Sigue estos pasos la primera vez. Si el plugin ya está activo, empieza en el paso 3. Las versiones nuevas se ofrecen en Plugins (y pueden instalarse solas) cuando publicamos una release en GitHub.', 'yologistico' ); ?></p>
					<ol class="yl-steps">
						<li><?php esc_html_e( 'Descarga el ZIP desde Releases (enlace abajo).', 'yologistico' ); ?></li>
						<li><?php esc_html_e( 'En WordPress: Plugins → Añadir nuevo → Subir plugin → Activa «YoLogístico para WooCommerce».', 'yologistico' ); ?></li>
						<li><?php esc_html_e( 'En el panel de YoLogístico: Ajustes → Tiendas en línea → Conectar tienda (WooCommerce). Copia ID, URL del webhook y secreto.', 'yologistico' ); ?></li>
						<li><?php esc_html_e( 'Vuelve a la pestaña Conexión de esta pantalla, pégalos y guarda. Los webhooks se crean solos.', 'yologistico' ); ?></li>
						<li><?php esc_html_e( 'En el panel, marca «La tienda tiene el plugin de YoLogístico» y enciende recibir pedidos.', 'yologistico' ); ?></li>
					</ol>
					<ul class="yl-links">
						<li>
							<a href="<?php echo esc_url( self::PLUGIN_RELEASES_URL ); ?>" target="_blank" rel="noopener noreferrer">
								<?php esc_html_e( 'Descargar el plugin (ZIP de instalación)', 'yologistico' ); ?>
							</a>
							<span class="description"><?php esc_html_e( 'GitHub → Releases → yologistico-woocommerce-….zip', 'yologistico' ); ?></span>
						</li>
						<li>
							<a href="<?php echo esc_url( self::PANEL_STORES_URL ); ?>" target="_blank" rel="noopener noreferrer">
								<?php esc_html_e( 'Abrir panel → Tiendas en línea', 'yologistico' ); ?>
							</a>
							<span class="description"><?php esc_html_e( 'Ahí obtienes el ID, la URL del webhook y el secreto ylwh_…', 'yologistico' ); ?></span>
						</li>
						<li>
							<a href="<?php echo esc_url( $settings_url . '&yl_tab=connection' ); ?>">
								<?php esc_html_e( 'Ir a la pestaña Conexión', 'yologistico' ); ?>
							</a>
							<span class="description"><?php esc_html_e( 'Para pegar los tres valores en esta misma página.', 'yologistico' ); ?></span>
						</li>
						<li>
							<a href="<?php echo esc_url( self::PRODUCT_URL ); ?>" target="_blank" rel="noopener noreferrer">
								<?php esc_html_e( 'Sitio de YoLogístico', 'yologistico' ); ?>
							</a>
						</li>
					</ul>
					<p class="description"><?php esc_html_e( 'Shortcode opcional del mapa:', 'yologistico' ); ?> <code>[yologistico_delivery_map]</code></p>
					<p class="description"><?php esc_html_e( 'Endpoint de avance (no hace falta copiarlo):', 'yologistico' ); ?> <code><?php echo esc_html( $endpoint ); ?></code></p>
				</section>

				<?php submit_button( __( 'Guardar cambios', 'yologistico' ) ); ?>
			</form>

			<p class="yl-footer description">
				<a href="<?php echo esc_url( self::PANEL_STORES_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Panel · Tiendas en línea', 'yologistico' ); ?></a>
				|
				<a href="<?php echo esc_url( self::PLUGIN_RELEASES_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Descargar plugin', 'yologistico' ); ?></a>
				|
				<a href="<?php echo esc_url( $settings_url . '&yl_tab=help' ); ?>"><?php esc_html_e( 'Guía', 'yologistico' ); ?></a>
			</p>
		</div>
		<?php
	}
}
