<?php
/**
 * Ajustes: WooCommerce → YoLogístico.
 *
 * Pantalla pensada para quien gestiona la tienda (no para desarrolladores):
 * lenguaje sencillo, checklist de conexión y pestañas cortas.
 * El secreto se guarda sin autocarga y nunca se vuelve a mostrar: el campo
 * queda vacío y dejarlo vacío conserva el actual.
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

	/** Panel donde se conecta la tienda y se copian ID / dirección / clave. */
	const PANEL_STORES_URL = 'https://panel.yologistico.com/#settings-stores';
	/**
	 * ZIP público de la última versión (enlace directo; WordPress también
	 * actualiza solo desde Plugins → Actualizaciones).
	 */
	const PLUGIN_DOWNLOAD_URL = 'https://github.com/giankocr/yologistico-woocommerce/releases/latest/download/yologistico-woocommerce.zip';
	/** Sitio del producto. */
	const PRODUCT_URL = 'https://yologistico.com';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( YOLOGISTICO_WC_FILE ), array( __CLASS__, 'plugin_links' ) );
		// Tras guardar ajustes, asegurar avisos automáticos (también cubre el primer alta).
		add_action( 'admin_init', array( __CLASS__, 'maybe_sync_webhooks_after_save' ), 99 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_force_update_check' ), 5 );
	}

	/**
	 * Botón «Buscar actualizaciones»: limpia caché y vuelve a consultar el manifiesto.
	 */
	public static function maybe_force_update_check(): void {
		if ( empty( $_GET['page'] ) || 'yologistico' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( empty( $_GET['yl_check_updates'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		check_admin_referer( 'yl_check_updates' );

		if ( class_exists( 'YL_Updater' ) ) {
			YL_Updater::clear_cache();
			YL_Updater::ensure_update_offered();
		}
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( 'update_plugins' );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=yologistico&yl_checked=1' ) );
		exit;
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
			esc_html__( 'Guía de conexión', 'yologistico' )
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
		wp_localize_script(
			'yologistico-admin-settings',
			'ylSettingsL10n',
			array(
				'show' => __( 'Mostrar', 'yologistico' ),
				'hide' => __( 'Ocultar', 'yologistico' ),
			)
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

	/** Si acabamos de guardar la página de YoLogístico, sincroniza avisos automáticos. */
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
			'pending'    => __( 'Pendiente de pago', 'yologistico' ),
			'processing' => __( 'Procesando', 'yologistico' ),
			'on-hold'    => __( 'En espera', 'yologistico' ),
			'completed'  => __( 'Completado', 'yologistico' ),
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

		// Lista vacía: options.php no manda la clave; forzamos [].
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

	/**
	 * Badge de estado: listo / pendiente.
	 */
	private static function status_badge( bool $ok ): void {
		if ( $ok ) {
			echo '<span class="yl-badge yl-badge--ok">' . esc_html__( 'Listo', 'yologistico' ) . '</span>';
		} else {
			echo '<span class="yl-badge yl-badge--miss">' . esc_html__( 'Pendiente', 'yologistico' ) . '</span>';
		}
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
		$done_count   = (int) $has_store_id + (int) $has_url + (int) $has_secret;

		$tab_labels = array(
			'connection' => __( 'Conectar', 'yologistico' ),
			'dispatch'   => __( 'Envíos', 'yologistico' ),
			'tracking'   => __( 'Seguimiento', 'yologistico' ),
			'map'        => __( 'Mapa', 'yologistico' ),
			'help'       => __( 'Guía', 'yologistico' ),
		);
		?>
		<div class="wrap" id="yl-yologistico-settings" data-yl-active-tab="<?php echo esc_attr( $active_tab ); ?>">

			<header class="yl-hero">
				<div class="yl-hero__text">
					<p class="yl-hero__eyebrow"><?php esc_html_e( 'WooCommerce · YoLogístico', 'yologistico' ); ?></p>
					<h1 class="yl-hero__title"><?php echo esc_html( get_admin_page_title() ); ?></h1>
					<p class="yl-hero__lead">
						<?php esc_html_e( 'Conecta tu tienda para que los pedidos lleguen a YoLogístico y tus clientes puedan seguir el envío.', 'yologistico' ); ?>
					</p>
				</div>
				<div class="yl-hero__actions">
					<a class="button button-primary yl-btn-panel" href="<?php echo esc_url( self::PANEL_STORES_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Abrir mi panel YoLogístico', 'yologistico' ); ?>
					</a>
					<a class="button" href="<?php echo esc_url( $settings_url . '&yl_tab=help' ); ?>">
						<?php esc_html_e( 'Ver guía paso a paso', 'yologistico' ); ?>
					</a>
				</div>
				<p class="yl-hero__version">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: versión instalada del plugin */
							__( 'Versión instalada: %s', 'yologistico' ),
							YOLOGISTICO_WC_VERSION
						)
					);
					?>
					·
					<a href="<?php echo esc_url( wp_nonce_url( $settings_url . '&yl_check_updates=1', 'yl_check_updates' ) ); ?>">
						<?php esc_html_e( 'Buscar actualizaciones', 'yologistico' ); ?>
					</a>
				</p>
			</header>

			<?php
			if ( ! empty( $_GET['yl_checked'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				?>
				<div class="yl-callout yl-callout--ok">
					<p><?php esc_html_e( 'Listo: ya consultamos si hay una versión nueva.', 'yologistico' ); ?></p>
				</div>
				<?php
			}

			$plugin_update = class_exists( 'YL_Updater' ) ? YL_Updater::available() : null;
			if ( is_array( $plugin_update ) ) :
				$upgrade_url = YL_Updater::upgrade_url();
				$plugins_url = self_admin_url( 'plugins.php' );
				?>
				<div class="yl-callout yl-callout--warn yl-callout--update">
					<div class="yl-callout__body">
						<p class="yl-callout__title">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: versión instalada, 2: versión nueva */
									__( 'Hay una versión nueva (%1$s → %2$s)', 'yologistico' ),
									YOLOGISTICO_WC_VERSION,
									$plugin_update['version']
								)
							);
							?>
						</p>
						<p class="yl-callout__text">
							<?php esc_html_e( 'Pulsa Actualizar ahora: WordPress la descarga e instala solo. No hace falta bajar el ZIP a mano.', 'yologistico' ); ?>
						</p>
					</div>
					<div class="yl-callout__actions">
						<?php if ( '' !== $upgrade_url ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( $upgrade_url ); ?>">
								<?php esc_html_e( 'Actualizar ahora', 'yologistico' ); ?>
							</a>
						<?php endif; ?>
						<a class="button" href="<?php echo esc_url( $plugins_url ); ?>">
							<?php esc_html_e( 'Ver en Plugins', 'yologistico' ); ?>
						</a>
					</div>
				</div>
			<?php elseif ( ! empty( $_GET['yl_checked'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="yl-callout">
					<p><?php esc_html_e( 'Tu plugin ya está al día: no hay una versión más nueva.', 'yologistico' ); ?></p>
				</div>
			<?php endif; ?>

			<section class="yl-status <?php echo $ready ? 'yl-status--ready' : 'yl-status--setup'; ?>" aria-live="polite">
				<div class="yl-status__head">
					<?php if ( $ready ) : ?>
						<span class="yl-status__icon" aria-hidden="true">✓</span>
						<div>
							<h2 class="yl-status__title"><?php esc_html_e( 'Tu tienda ya está conectada', 'yologistico' ); ?></h2>
							<p class="yl-status__text">
								<?php esc_html_e( 'Los pedidos que envíes aparecen en el panel de YoLogístico (Cola online), donde se arma la ruta con fecha y transportista.', 'yologistico' ); ?>
							</p>
						</div>
					<?php else : ?>
						<span class="yl-status__icon yl-status__icon--setup" aria-hidden="true"><?php echo esc_html( (string) $done_count ); ?>/3</span>
						<div>
							<h2 class="yl-status__title"><?php esc_html_e( 'Faltan unos datos para conectar', 'yologistico' ); ?></h2>
							<p class="yl-status__text">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: URL del panel Tiendas en línea */
										__( 'Abre el <a href="%s" target="_blank" rel="noopener noreferrer">panel → Tiendas en línea</a>, conecta la tienda y copia aquí los tres datos. Al guardar, el resto se configura solo.', 'yologistico' ),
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
						</div>
					<?php endif; ?>
				</div>
				<ul class="yl-checklist">
					<li class="yl-checklist__item">
						<?php self::status_badge( $has_store_id ); ?>
						<span class="yl-checklist__label"><?php esc_html_e( 'Código de la tienda', 'yologistico' ); ?></span>
					</li>
					<li class="yl-checklist__item">
						<?php self::status_badge( $has_url ); ?>
						<span class="yl-checklist__label"><?php esc_html_e( 'Dirección de conexión', 'yologistico' ); ?></span>
					</li>
					<li class="yl-checklist__item">
						<?php self::status_badge( $has_secret ); ?>
						<span class="yl-checklist__label"><?php esc_html_e( 'Clave de seguridad', 'yologistico' ); ?></span>
					</li>
					<li class="yl-checklist__item yl-checklist__item--wide">
						<span class="yl-checklist__label yl-checklist__label--muted"><?php echo esc_html( YL_Webhooks::status_summary() ); ?></span>
					</li>
				</ul>
			</section>

			<nav class="yl-tabs nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e( 'Secciones de YoLogístico', 'yologistico' ); ?>">
				<?php foreach ( $tab_labels as $tab_id => $label ) : ?>
					<a
						href="<?php echo esc_url( $settings_url . '&yl_tab=' . rawurlencode( $tab_id ) ); ?>"
						class="nav-tab<?php echo $active_tab === $tab_id ? ' nav-tab-active' : ''; ?>"
						data-yl-tab="<?php echo esc_attr( $tab_id ); ?>"
					><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="options.php" class="yl-form">
				<?php settings_fields( 'yologistico' ); ?>

				<section class="yl-panel" data-yl-panel="connection" <?php echo 'connection' === $active_tab ? '' : 'hidden'; ?>>
					<div class="yl-panel__intro">
						<h2><?php esc_html_e( 'Paso 1 · Pegar los datos del panel', 'yologistico' ); ?></h2>
						<p><?php esc_html_e( 'En el panel de YoLogístico, al conectar la tienda, aparecen tres datos. Cópialos aquí uno por uno. No uses las claves ck_ / cs_ de WooCommerce: no sirven para esto.', 'yologistico' ); ?></p>
					</div>

					<div class="yl-fields">
						<div class="yl-field">
							<label class="yl-field__label" for="yl-store-id">
								<span class="yl-field__step">1</span>
								<?php esc_html_e( 'Código de la tienda', 'yologistico' ); ?>
							</label>
							<p class="yl-field__hint"><?php esc_html_e( 'Es un código largo que identifica tu tienda en YoLogístico.', 'yologistico' ); ?></p>
							<input id="yl-store-id" class="yl-input regular-text code" name="<?php echo esc_attr( self::OPTION_STORE_ID ); ?>" value="<?php echo esc_attr( (string) get_option( self::OPTION_STORE_ID, '' ) ); ?>" autocomplete="off" spellcheck="false" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" />
						</div>

						<div class="yl-field">
							<label class="yl-field__label" for="yl-webhook-url">
								<span class="yl-field__step">2</span>
								<?php esc_html_e( 'Dirección de conexión', 'yologistico' ); ?>
							</label>
							<p class="yl-field__hint"><?php esc_html_e( 'En el panel aparece como «dirección del webhook». Es el mismo enlace para pedidos nuevos, actualizados y eliminados.', 'yologistico' ); ?></p>
							<input id="yl-webhook-url" class="yl-input large-text code" name="<?php echo esc_attr( YL_Webhooks::OPTION_URL ); ?>" value="<?php echo esc_attr( YL_Webhooks::delivery_url() ); ?>" placeholder="https://" autocomplete="off" spellcheck="false" />
						</div>

						<div class="yl-field">
							<label class="yl-field__label" for="yl-secret">
								<span class="yl-field__step">3</span>
								<?php esc_html_e( 'Clave de seguridad', 'yologistico' ); ?>
							</label>
							<p class="yl-field__hint">
								<?php if ( $has_secret ) : ?>
									<strong class="yl-text-ok"><?php esc_html_e( 'Ya tienes una clave guardada.', 'yologistico' ); ?></strong>
									<?php esc_html_e( ' Déjala en blanco para no cambiarla. Solo pega una nueva si la regeneraste en el panel.', 'yologistico' ); ?>
								<?php else : ?>
									<?php esc_html_e( 'Empieza por ylwh_… El panel la muestra una sola vez: guárdala bien.', 'yologistico' ); ?>
								<?php endif; ?>
							</p>
							<div class="yl-input-row">
								<input id="yl-secret" type="password" class="yl-input regular-text code" name="<?php echo esc_attr( self::OPTION_SECRET ); ?>" value="" autocomplete="new-password" placeholder="<?php echo $has_secret ? esc_attr__( 'Guardada — déjala vacía para conservarla', 'yologistico' ) : 'ylwh_…'; ?>" />
								<button type="button" class="button yl-toggle-secret" data-yl-toggle-secret aria-controls="yl-secret">
									<?php esc_html_e( 'Mostrar', 'yologistico' ); ?>
								</button>
							</div>
						</div>

						<div class="yl-field yl-field--info">
							<p class="yl-field__label"><?php esc_html_e( 'Avisos automáticos', 'yologistico' ); ?></p>
							<p class="yl-field__hint" style="margin-top:0"><?php echo esc_html( YL_Webhooks::status_summary() ); ?></p>
							<p class="yl-field__hint"><?php esc_html_e( 'Se crean solos al guardar. No hace falta tocar WooCommerce → Ajustes → Avanzado.', 'yologistico' ); ?></p>
						</div>
					</div>
				</section>

				<section class="yl-panel" data-yl-panel="dispatch" <?php echo 'dispatch' === $active_tab ? '' : 'hidden'; ?>>
					<div class="yl-panel__intro">
						<h2><?php esc_html_e( '¿Cuándo enviar el pedido a YoLogístico?', 'yologistico' ); ?></h2>
						<p><?php esc_html_e( 'Por defecto tú decides: abres el pedido y pulsas «Enviar a YoLogístico». Si marcas estados abajo, el envío se marca solo cuando el pedido pasa a uno de ellos.', 'yologistico' ); ?></p>
					</div>

					<div class="yl-field yl-field--info" style="margin-bottom:16px">
						<p class="yl-field__label"><?php esc_html_e( 'Cuando la entrega termina', 'yologistico' ); ?></p>
						<p class="yl-field__hint" style="margin-bottom:0">
							<?php esc_html_e( 'Si YoLogístico marca el envío como entregado, este plugin pone el pedido de WooCommerce en Completado solo (no toca pedidos cancelados o reembolsados).', 'yologistico' ); ?>
						</p>
					</div>

					<div class="yl-choice-block">
						<p class="yl-choice-block__title"><?php esc_html_e( 'Enviar automáticamente cuando el pedido esté en:', 'yologistico' ); ?></p>
						<p class="yl-field__hint"><?php esc_html_e( 'Si no marcas ninguno, solo se envía con el botón del pedido. Lo más habitual es «Procesando».', 'yologistico' ); ?></p>
						<input type="hidden" name="<?php echo esc_attr( self::OPTION_AUTO_DISPATCH ); ?>_submitted" value="1" />
						<ul class="yl-choices">
							<?php foreach ( self::wc_status_choices() as $slug => $label ) : ?>
								<li>
									<label class="yl-choice">
										<input
											type="checkbox"
											name="<?php echo esc_attr( self::OPTION_AUTO_DISPATCH ); ?>[]"
											value="<?php echo esc_attr( $slug ); ?>"
											<?php checked( in_array( $slug, $selected, true ) ); ?>
										/>
										<span class="yl-choice__text">
											<span class="yl-choice__name"><?php echo esc_html( $label ); ?></span>
										</span>
									</label>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				</section>

				<section class="yl-panel" data-yl-panel="tracking" <?php echo 'tracking' === $active_tab ? '' : 'hidden'; ?>>
					<div class="yl-panel__intro">
						<h2><?php esc_html_e( 'Lo que ve tu cliente', 'yologistico' ); ?></h2>
						<p><?php esc_html_e( 'Controla el enlace «Seguir mi envío» en los correos y qué sitios web se aceptan como seguimiento.', 'yologistico' ); ?></p>
					</div>

					<div class="yl-fields">
						<div class="yl-field">
							<label class="yl-switch">
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_EMAILS ); ?>" value="no" />
								<input id="yl-emails" type="checkbox" name="<?php echo esc_attr( self::OPTION_EMAILS ); ?>" value="yes" <?php checked( self::show_in_emails() ); ?> />
								<span class="yl-switch__ui" aria-hidden="true"></span>
								<span class="yl-switch__label">
									<strong><?php esc_html_e( 'Mostrar «Seguir mi envío» en los correos', 'yologistico' ); ?></strong>
									<span><?php esc_html_e( 'El cliente recibe el enlace junto con el correo del pedido.', 'yologistico' ); ?></span>
								</span>
							</label>
						</div>

						<div class="yl-field">
							<label class="yl-field__label" for="yl-hosts"><?php esc_html_e( 'Sitios web de seguimiento permitidos', 'yologistico' ); ?></label>
							<p class="yl-field__hint"><?php esc_html_e( 'Solo se muestran enlaces de estos sitios (separados por coma). Lo normal es dejar yologistico.com.', 'yologistico' ); ?></p>
							<input id="yl-hosts" class="yl-input regular-text" name="<?php echo esc_attr( self::OPTION_TRACKING_HOST ); ?>" value="<?php echo esc_attr( implode( ',', self::tracking_hosts() ) ); ?>" />
						</div>
					</div>
				</section>

				<section class="yl-panel" data-yl-panel="map" <?php echo 'map' === $active_tab ? '' : 'hidden'; ?>>
					<div class="yl-panel__intro">
						<h2><?php esc_html_e( 'Mapa al pagar', 'yologistico' ); ?></h2>
						<p><?php esc_html_e( 'En la pantalla de pago, el cliente marca en el mapa el punto exacto de entrega. Así el chofer llega al lugar correcto.', 'yologistico' ); ?></p>
					</div>

					<div class="yl-fields">
						<div class="yl-field">
							<label class="yl-switch">
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_MAP_ENABLED ); ?>" value="no" />
								<input id="yl-map-enabled" type="checkbox" name="<?php echo esc_attr( self::OPTION_MAP_ENABLED ); ?>" value="yes" <?php checked( self::map_enabled() ); ?> />
								<span class="yl-switch__ui" aria-hidden="true"></span>
								<span class="yl-switch__label">
									<strong><?php esc_html_e( 'Mostrar el mapa al pagar', 'yologistico' ); ?></strong>
									<span><?php esc_html_e( 'Recomendado si entregas a domicilio.', 'yologistico' ); ?></span>
								</span>
							</label>
						</div>

						<div class="yl-field">
							<label class="yl-switch">
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_MAP_REQUIRED ); ?>" value="no" />
								<input id="yl-map-required" type="checkbox" name="<?php echo esc_attr( self::OPTION_MAP_REQUIRED ); ?>" value="yes" <?php checked( self::map_required() ); ?> />
								<span class="yl-switch__ui" aria-hidden="true"></span>
								<span class="yl-switch__label">
									<strong><?php esc_html_e( 'Obligar a marcar el punto antes de pagar', 'yologistico' ); ?></strong>
									<span><?php esc_html_e( 'El cliente no puede finalizar la compra sin elegir la ubicación.', 'yologistico' ); ?></span>
								</span>
							</label>
						</div>

						<div class="yl-field yl-field--split">
							<div>
								<label class="yl-field__label" for="yl-map-lat"><?php esc_html_e( 'Centro del mapa · latitud', 'yologistico' ); ?></label>
								<p class="yl-field__hint"><?php esc_html_e( 'Norte / sur. Por defecto: San José, Costa Rica.', 'yologistico' ); ?></p>
								<input id="yl-map-lat" class="yl-input regular-text code" name="<?php echo esc_attr( self::OPTION_MAP_LAT ); ?>" value="<?php echo esc_attr( (string) self::map_default_lat() ); ?>" inputmode="decimal" />
							</div>
							<div>
								<label class="yl-field__label" for="yl-map-lng"><?php esc_html_e( 'Centro del mapa · longitud', 'yologistico' ); ?></label>
								<p class="yl-field__hint"><?php esc_html_e( 'Este / oeste. Cámbialo a la zona donde entregas.', 'yologistico' ); ?></p>
								<input id="yl-map-lng" class="yl-input regular-text code" name="<?php echo esc_attr( self::OPTION_MAP_LNG ); ?>" value="<?php echo esc_attr( (string) self::map_default_lng() ); ?>" inputmode="decimal" />
							</div>
						</div>

						<div class="yl-field">
							<label class="yl-field__label" for="yl-map-max"><?php esc_html_e( 'Ubicaciones guardadas por cliente', 'yologistico' ); ?></label>
							<p class="yl-field__hint"><?php esc_html_e( 'Se recuerda la última usada; el cliente puede elegir otra en cada pedido (máximo 20).', 'yologistico' ); ?></p>
							<input id="yl-map-max" type="number" class="yl-input small-text" min="1" max="20" name="<?php echo esc_attr( self::OPTION_MAP_MAX ); ?>" value="<?php echo esc_attr( (string) self::map_max_locations() ); ?>" />
						</div>
					</div>
				</section>

				<section class="yl-panel" data-yl-panel="help" <?php echo 'help' === $active_tab ? '' : 'hidden'; ?>>
					<div class="yl-panel__intro">
						<h2><?php esc_html_e( 'Guía rápida · de cero a conectado', 'yologistico' ); ?></h2>
						<p><?php esc_html_e( 'Sigue estos pasos la primera vez. Si el plugin ya está activo, empieza en el paso 3.', 'yologistico' ); ?></p>
					</div>

					<ol class="yl-guide">
						<li class="yl-guide__step">
							<span class="yl-guide__num">1</span>
							<div>
								<strong><?php esc_html_e( 'Descarga el plugin', 'yologistico' ); ?></strong>
								<p><?php esc_html_e( 'Baja el ZIP con el enlace de abajo (o, si ya lo tienes, actualízalo en Plugins → Actualizaciones).', 'yologistico' ); ?></p>
							</div>
						</li>
						<li class="yl-guide__step">
							<span class="yl-guide__num">2</span>
							<div>
								<strong><?php esc_html_e( 'Instálalo en WordPress', 'yologistico' ); ?></strong>
								<p><?php esc_html_e( 'Plugins → Añadir nuevo → Subir plugin → Activa «YoLogístico para WooCommerce».', 'yologistico' ); ?></p>
							</div>
						</li>
						<li class="yl-guide__step">
							<span class="yl-guide__num">3</span>
							<div>
								<strong><?php esc_html_e( 'Copia los datos del panel', 'yologistico' ); ?></strong>
								<p><?php esc_html_e( 'En YoLogístico: Ajustes → Tiendas en línea → Conectar tienda (WooCommerce). Copia el código, la dirección de conexión y la clave.', 'yologistico' ); ?></p>
							</div>
						</li>
						<li class="yl-guide__step">
							<span class="yl-guide__num">4</span>
							<div>
								<strong><?php esc_html_e( 'Pégalos y guarda', 'yologistico' ); ?></strong>
								<p><?php esc_html_e( 'Vuelve a la pestaña Conectar de esta pantalla, pégalos y pulsa Guardar. Los avisos se crean solos.', 'yologistico' ); ?></p>
							</div>
						</li>
						<li class="yl-guide__step">
							<span class="yl-guide__num">5</span>
							<div>
								<strong><?php esc_html_e( 'Activa la recepción en el panel', 'yologistico' ); ?></strong>
								<p><?php esc_html_e( 'Marca «La tienda tiene el plugin de YoLogístico» y enciende recibir pedidos.', 'yologistico' ); ?></p>
							</div>
						</li>
					</ol>

					<div class="yl-link-cards">
						<a class="yl-link-card" href="<?php echo esc_url( class_exists( 'YL_Updater' ) ? YL_Updater::download_url() : self::PLUGIN_DOWNLOAD_URL ); ?>" rel="noopener noreferrer">
							<strong><?php esc_html_e( 'Descargar el plugin (ZIP)', 'yologistico' ); ?></strong>
							<span><?php esc_html_e( 'Última versión pública, lista para subir en WordPress', 'yologistico' ); ?></span>
						</a>
						<a class="yl-link-card" href="<?php echo esc_url( self::PANEL_STORES_URL ); ?>" target="_blank" rel="noopener noreferrer">
							<strong><?php esc_html_e( 'Abrir panel · Tiendas en línea', 'yologistico' ); ?></strong>
							<span><?php esc_html_e( 'Ahí copias el código, la dirección y la clave', 'yologistico' ); ?></span>
						</a>
						<a class="yl-link-card" href="<?php echo esc_url( $settings_url . '&yl_tab=connection' ); ?>">
							<strong><?php esc_html_e( 'Ir a Conectar', 'yologistico' ); ?></strong>
							<span><?php esc_html_e( 'Para pegar los tres datos en esta misma página', 'yologistico' ); ?></span>
						</a>
						<a class="yl-link-card" href="<?php echo esc_url( self::PRODUCT_URL ); ?>" target="_blank" rel="noopener noreferrer">
							<strong><?php esc_html_e( 'Sitio de YoLogístico', 'yologistico' ); ?></strong>
							<span><?php esc_html_e( 'Más información del producto', 'yologistico' ); ?></span>
						</a>
					</div>

					<details class="yl-advanced">
						<summary><?php esc_html_e( 'Datos técnicos (solo si te los piden)', 'yologistico' ); ?></summary>
						<div class="yl-advanced__body">
							<p>
								<?php esc_html_e( 'Código corto opcional del mapa:', 'yologistico' ); ?>
								<code>[yologistico_delivery_map]</code>
							</p>
							<p>
								<?php esc_html_e( 'Dirección interna de avance (no hace falta copiarla):', 'yologistico' ); ?>
								<code><?php echo esc_html( $endpoint ); ?></code>
							</p>
						</div>
					</details>
				</section>

				<p class="yl-submit">
					<?php submit_button( __( 'Guardar cambios', 'yologistico' ), 'primary large', 'submit', false ); ?>
					<span class="yl-submit__hint"><?php esc_html_e( 'Se guardan todas las pestañas a la vez.', 'yologistico' ); ?></span>
				</p>
			</form>

			<p class="yl-footer">
				<a href="<?php echo esc_url( self::PANEL_STORES_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Panel · Tiendas en línea', 'yologistico' ); ?></a>
				<span aria-hidden="true">·</span>
				<a href="<?php echo esc_url( class_exists( 'YL_Updater' ) ? YL_Updater::download_url() : self::PLUGIN_DOWNLOAD_URL ); ?>"><?php esc_html_e( 'Descargar plugin', 'yologistico' ); ?></a>
				<span aria-hidden="true">·</span>
				<a href="<?php echo esc_url( $settings_url . '&yl_tab=help' ); ?>"><?php esc_html_e( 'Guía', 'yologistico' ); ?></a>
			</p>
		</div>
		<?php
	}
}
