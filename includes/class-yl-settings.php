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

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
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
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$has_secret = '' !== self::secret();
		$endpoint   = rest_url( 'yologistico/v1/shipment' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'YoLogístico', 'yologistico' ); ?></h1>
			<p style="max-width:720px">
				<?php esc_html_e( 'Conecta esta tienda con YoLogístico para ver en cada pedido el avance de la recogida y la entrega. Los datos de conexión están en el panel de YoLogístico → Ajustes → Tiendas en línea.', 'yologistico' ); ?>
			</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'yologistico' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="yl-store-id"><?php esc_html_e( 'ID de la tienda', 'yologistico' ); ?></label></th>
						<td><input id="yl-store-id" class="regular-text code" name="<?php echo esc_attr( self::OPTION_STORE_ID ); ?>" value="<?php echo esc_attr( (string) get_option( self::OPTION_STORE_ID, '' ) ); ?>" autocomplete="off" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="yl-secret"><?php esc_html_e( 'Secreto', 'yologistico' ); ?></label></th>
						<td>
							<input id="yl-secret" type="password" class="regular-text code" name="<?php echo esc_attr( self::OPTION_SECRET ); ?>" value="" autocomplete="new-password" placeholder="<?php echo $has_secret ? esc_attr__( 'Guardado — déjalo vacío para conservarlo', 'yologistico' ) : ''; ?>" />
							<p class="description"><?php esc_html_e( 'El mismo secreto que pegaste en los webhooks de WooCommerce. No se vuelve a mostrar.', 'yologistico' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="yl-hosts"><?php esc_html_e( 'Dominios de seguimiento permitidos', 'yologistico' ); ?></label></th>
						<td>
							<input id="yl-hosts" class="regular-text" name="<?php echo esc_attr( self::OPTION_TRACKING_HOST ); ?>" value="<?php echo esc_attr( implode( ',', self::tracking_hosts() ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Solo se muestran al comprador enlaces de estos dominios (separados por coma).', 'yologistico' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Correos al comprador', 'yologistico' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_EMAILS ); ?>" value="yes" <?php checked( self::show_in_emails() ); ?> /> <?php esc_html_e( 'Incluir el enlace «Seguir mi envío» en los correos del pedido', 'yologistico' ); ?></label></td>
					</tr>
				</table>
				<?php submit_button( __( 'Guardar', 'yologistico' ) ); ?>
			</form>
			<h2><?php esc_html_e( 'Para YoLogístico', 'yologistico' ); ?></h2>
			<p><?php esc_html_e( 'Dirección que usa YoLogístico para enviar el avance (no hace falta copiarla):', 'yologistico' ); ?> <code><?php echo esc_html( $endpoint ); ?></code></p>
			<p><?php esc_html_e( 'En el panel de YoLogístico, marca en la tienda «La tienda tiene el plugin de YoLogístico».', 'yologistico' ); ?></p>
		</div>
		<?php
	}
}
