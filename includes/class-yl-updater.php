<?php
/**
 * Actualizaciones públicas sin pasar por la web de GitHub.
 *
 * 1) Lee update.json público (raw.githubusercontent.com …/update.json).
 * 2) Si falla, consulta la API pública de Releases.
 * WordPress descarga el ZIP e instala desde Plugins → Actualizaciones
 * (o en automático). El dueño de la tienda no entra a GitHub.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Updater {

	const REPO = 'giankocr/yologistico-woocommerce';

	/** Manifiesto versionado en el repo (público). */
	const UPDATE_JSON_URL = 'https://raw.githubusercontent.com/giankocr/yologistico-woocommerce/main/update.json';

	/** ZIP estable de la última release pública (sin listar releases a mano). */
	const DOWNLOAD_URL = 'https://github.com/giankocr/yologistico-woocommerce/releases/latest/download/yologistico-woocommerce.zip';

	const RELEASES_API  = 'https://api.github.com/repos/giankocr/yologistico-woocommerce/releases/latest';
	const DETAILS_URL   = 'https://yologistico.com';
	const TRANSIENT     = 'yl_public_plugin_update';
	/** 6 horas. */
	const CACHE_TTL     = 21600;
	const ASSET_PREFIX  = 'yologistico-woocommerce-';

	public static function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugins_api' ), 20, 3 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'allow_auto_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache_after_upgrade' ), 10, 2 );
		// «Comprobar de nuevo» en Escritorio → Actualizaciones borra este transient.
		add_action( 'delete_site_transient_update_plugins', array( __CLASS__, 'clear_cache' ) );
	}

	/** Olvida la última consulta a update.json / GitHub. */
	public static function clear_cache(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * ZIP con versión fija: no depende del nombre «latest» ni de un asset renombrado.
	 */
	public static function versioned_download_url( string $version ): string {
		$version = self::version_from_tag( $version );
		if ( '' === $version ) {
			return self::DOWNLOAD_URL;
		}

		return 'https://github.com/' . self::REPO . '/releases/download/v' . $version . '/' . self::ASSET_PREFIX . $version . '.zip';
	}

	/**
	 * URL pública del ZIP (instalación manual o botón «Descargar»).
	 */
	public static function download_url(): string {
		$release = self::latest_release();
		if ( is_array( $release ) && '' !== ( $release['zip_url'] ?? '' ) ) {
			return $release['zip_url'];
		}

		return self::DOWNLOAD_URL;
	}

	/**
	 * Enlace de un clic: WordPress descarga e instala solo (update.php).
	 * Vacío si no hay versión nueva o faltan APIs del escritorio.
	 */
	public static function upgrade_url(): string {
		if ( null === self::available() ) {
			return '';
		}
		if ( ! function_exists( 'wp_nonce_url' ) || ! function_exists( 'self_admin_url' ) ) {
			return '';
		}

		// Asegura que Plugins / update.php vean el paquete antes del clic.
		self::ensure_update_offered();

		$plugin = plugin_basename( YOLOGISTICO_WC_FILE );

		return wp_nonce_url(
			self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $plugin ) ),
			'upgrade-plugin_' . $plugin
		);
	}

	/**
	 * Inyecta la oferta en el transient de WordPress para que «Actualizar ahora» tenga ZIP.
	 */
	public static function ensure_update_offered(): void {
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return;
		}

		$transient = get_site_transient( 'update_plugins' );
		if ( ! is_object( $transient ) ) {
			$transient = new stdClass();
		}
		$transient = self::inject_update( $transient );
		set_site_transient( 'update_plugins', $transient );
	}

	/**
	 * ¿Hay una release más nueva que la instalada?
	 *
	 * @return array{version:string,zip_url:string,details_url:string,changelog:string}|null
	 */
	public static function available(): ?array {
		$release = self::latest_release();
		if ( null === $release ) {
			return null;
		}
		if ( version_compare( $release['version'], YOLOGISTICO_WC_VERSION, '<=' ) ) {
			return null;
		}

		return $release;
	}

	/**
	 * @param  array<string,mixed> $payload  update.json o release de GitHub ya normalizado
	 * @return array{version:string,zip_url:string,details_url:string,changelog:string}|null
	 */
	public static function parse_update_json( array $payload ): ?array {
		$version = isset( $payload['version'] ) ? self::version_from_tag( (string) $payload['version'] ) : '';
		if ( '' === $version ) {
			return null;
		}

		$zip = '';
		if ( ! empty( $payload['download_url'] ) && is_string( $payload['download_url'] ) ) {
			$zip = esc_url_raw( $payload['download_url'], array( 'https' ) );
		}
		if ( '' === $zip ) {
			// Preferir el ZIP con versión: no depende de /latest/ ni del nombre estable.
			$zip = self::versioned_download_url( $version );
		}

		$details = self::DETAILS_URL;
		if ( ! empty( $payload['details_url'] ) && is_string( $payload['details_url'] ) ) {
			$candidate = esc_url_raw( $payload['details_url'], array( 'https' ) );
			if ( '' !== $candidate ) {
				$details = $candidate;
			}
		}

		$changelog = '';
		if ( ! empty( $payload['sections']['changelog'] ) && is_string( $payload['sections']['changelog'] ) ) {
			$changelog = $payload['sections']['changelog'];
		} elseif ( ! empty( $payload['changelog'] ) && is_string( $payload['changelog'] ) ) {
			$changelog = $payload['changelog'];
		}

		return array(
			'version'     => $version,
			'zip_url'     => $zip,
			'details_url' => $details,
			'changelog'   => $changelog,
		);
	}

	/**
	 * Normaliza el payload de GitHub Releases.
	 *
	 * @param  array<string,mixed> $payload
	 * @return array{version:string,zip_url:string,details_url:string,changelog:string}|null
	 */
	public static function parse_release( array $payload ): ?array {
		if ( ! empty( $payload['draft'] ) || ! empty( $payload['prerelease'] ) ) {
			return null;
		}

		$tag     = isset( $payload['tag_name'] ) ? (string) $payload['tag_name'] : '';
		$version = self::version_from_tag( $tag );
		if ( '' === $version ) {
			return null;
		}

		$assets = isset( $payload['assets'] ) && is_array( $payload['assets'] ) ? $payload['assets'] : array();
		$zip    = self::zip_url_from_assets( $assets, $version );
		if ( '' === $zip ) {
			$zip = self::versioned_download_url( $version );
		}

		return array(
			'version'     => $version,
			'zip_url'     => $zip,
			'details_url' => self::DETAILS_URL,
			'changelog'   => isset( $payload['body'] ) ? (string) $payload['body'] : '',
		);
	}

	/** `v1.6.0` / `1.6.0` → `1.6.0`. */
	public static function version_from_tag( string $tag ): string {
		$tag = trim( $tag );
		if ( preg_match( '/^v?(\d+\.\d+\.\d+)$/', $tag, $m ) ) {
			return $m[1];
		}

		return '';
	}

	/**
	 * @param  list<array<string,mixed>> $assets
	 */
	public static function zip_url_from_assets( array $assets, string $version ): string {
		// Primero el ZIP con versión (siempre existió); el nombre estable es secundario.
		$preferred = array(
			self::ASSET_PREFIX . $version . '.zip',
			'yologistico-woocommerce.zip',
		);
		foreach ( $preferred as $expected ) {
			foreach ( $assets as $asset ) {
				$name = isset( $asset['name'] ) ? (string) $asset['name'] : '';
				$url  = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';
				if ( $name === $expected && '' !== $url ) {
					return $url;
				}
			}
		}
		foreach ( $assets as $asset ) {
			$name = isset( $asset['name'] ) ? (string) $asset['name'] : '';
			$url  = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';
			if ( '' !== $url && 0 === strpos( $name, self::ASSET_PREFIX ) && substr( $name, -4 ) === '.zip' ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * @param  object|null $transient
	 * @return object|null
	 */
	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		$update = self::available();
		$plugin = plugin_basename( YOLOGISTICO_WC_FILE );

		if ( null === $update ) {
			unset( $transient->response[ $plugin ] );
			$transient->no_update[ $plugin ] = self::plugin_offer( YOLOGISTICO_WC_VERSION, '', '' );

			return $transient;
		}

		unset( $transient->no_update[ $plugin ] );
		$transient->response[ $plugin ] = self::plugin_offer(
			$update['version'],
			$update['zip_url'],
			$update['details_url']
		);

		return $transient;
	}

	/**
	 * @param  false|object|array $result
	 * @param  string             $action
	 * @param  object|array|null  $args
	 * @return false|object|array
	 */
	public static function plugins_api( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || empty( $args->slug ) ) {
			return $result;
		}

		$slug = dirname( plugin_basename( YOLOGISTICO_WC_FILE ) );
		if ( $slug !== $args->slug && 'yologistico' !== $args->slug ) {
			return $result;
		}

		$release = self::latest_release();
		$version = $release['version'] ?? YOLOGISTICO_WC_VERSION;
		$zip     = $release['zip_url'] ?? self::DOWNLOAD_URL;
		$details = $release['details_url'] ?? self::DETAILS_URL;
		$notes   = $release['changelog'] ?? '';

		return (object) array(
			'name'          => 'YoLogistico para WooCommerce',
			'slug'          => $slug,
			'version'       => $version,
			'author'        => '<a href="https://yologistico.com">YoLogistico</a>',
			'homepage'      => 'https://yologistico.com',
			'requires'      => '6.3',
			'requires_php'  => '7.4',
			'download_link' => $zip,
			'trunk'         => $zip,
			'last_updated'  => gmdate( 'Y-m-d' ),
			'sections'      => array(
				'description' => __( 'Muestra el avance de envíos de YoLogistico y el mapa de entrega en el checkout.', 'yologistico' ),
				'changelog'   => '' !== $notes
					? nl2br( esc_html( $notes ) )
					: __( 'Las versiones nuevas se instalan desde Plugins → Actualizaciones.', 'yologistico' ),
			),
			'banners'       => array(),
			'external'      => true,
		);
	}

	/**
	 * @param  bool|null   $update
	 * @param  object|null $item
	 * @return bool|null
	 */
	public static function allow_auto_update( $update, $item ) {
		$plugin = plugin_basename( YOLOGISTICO_WC_FILE );
		if ( is_object( $item ) && isset( $item->plugin ) && $plugin === $item->plugin ) {
			return true;
		}

		return $update;
	}

	/**
	 * @param  WP_Upgrader $upgrader
	 * @param  array       $options
	 */
	public static function clear_cache_after_upgrade( $upgrader, $options ): void {
		if ( empty( $options['action'] ) || 'update' !== $options['action'] || empty( $options['type'] ) || 'plugin' !== $options['type'] ) {
			return;
		}
		$plugin  = plugin_basename( YOLOGISTICO_WC_FILE );
		$checked = array();
		if ( ! empty( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
			$checked = $options['plugins'];
		} elseif ( ! empty( $options['plugin'] ) ) {
			$checked = array( $options['plugin'] );
		}
		if ( in_array( $plugin, $checked, true ) ) {
			self::clear_cache();
		}
	}

	/**
	 * @return array{version:string,zip_url:string,details_url:string,changelog:string}|null
	 */
	private static function latest_release(): ?array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			if ( isset( $cached['empty'] ) && $cached['empty'] ) {
				return null;
			}
			if ( isset( $cached['version'], $cached['zip_url'] ) ) {
				return $cached;
			}
		}

		$parsed = self::fetch_from_update_json();
		if ( null === $parsed ) {
			$parsed = self::fetch_from_github_api();
		}

		if ( null === $parsed ) {
			set_transient( self::TRANSIENT, array( 'empty' => true ), self::CACHE_TTL );

			return null;
		}

		set_transient( self::TRANSIENT, $parsed, self::CACHE_TTL );

		return $parsed;
	}

	/** @return array{version:string,zip_url:string,details_url:string,changelog:string}|null */
	private static function fetch_from_update_json(): ?array {
		$body = self::http_get_json( self::UPDATE_JSON_URL );
		if ( null === $body ) {
			return null;
		}

		return self::parse_update_json( $body );
	}

	/** @return array{version:string,zip_url:string,details_url:string,changelog:string}|null */
	private static function fetch_from_github_api(): ?array {
		$body = self::http_get_json( self::RELEASES_API );
		if ( null === $body ) {
			return null;
		}

		return self::parse_release( $body );
	}

	/** @return array<string,mixed>|null */
	private static function http_get_json( string $url ): ?array {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return null;
		}

		$before   = function_exists( 'error_get_last' ) ? error_get_last() : null;
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 8,
				'headers' => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'YoLogistico-WooCommerce/' . YOLOGISTICO_WC_VERSION,
				),
			)
		);
		self::discard_new_php_error( $before );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return null;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $body ) ? $body : null;
	}

	/**
	 * @param  array{type?:int,message?:string,file?:string,line?:int}|null $before
	 */
	public static function discard_new_php_error( $before ): void {
		if ( ! function_exists( 'error_get_last' ) || ! function_exists( 'error_clear_last' ) ) {
			return;
		}
		$after = error_get_last();
		if ( null === $after ) {
			return;
		}
		if ( is_array( $before ) && $before === $after ) {
			return;
		}
		error_clear_last();
	}

	/** @return object */
	private static function plugin_offer( string $version, string $package, string $url ) {
		$icon_1x = plugins_url( 'assets/img/icon-192.png', YOLOGISTICO_WC_FILE );
		$icon_2x = plugins_url( 'assets/img/icon-256.png', YOLOGISTICO_WC_FILE );

		return (object) array(
			'id'            => 'yologistico-woocommerce',
			'slug'          => dirname( plugin_basename( YOLOGISTICO_WC_FILE ) ),
			'plugin'        => plugin_basename( YOLOGISTICO_WC_FILE ),
			'new_version'   => $version,
			'url'           => '' !== $url ? $url : self::DETAILS_URL,
			'package'       => $package,
			'icons'         => array(
				'1x'  => $icon_1x,
				'2x'  => $icon_2x,
				'svg' => plugins_url( 'assets/img/logo.svg', YOLOGISTICO_WC_FILE ),
			),
			'banners'       => array(),
			'banners_rtl'   => array(),
			'tested'        => '6.7',
			'requires_php'  => '7.4',
			'compatibility' => new stdClass(),
		);
	}
}
