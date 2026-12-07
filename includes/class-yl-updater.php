<?php
/**
 * Actualizaciones desde GitHub Releases (no wordpress.org).
 *
 * WordPress consulta el transient de plugins; aquí inyectamos la última release
 * pública del repo si su versión es mayor que YOLOGISTICO_WC_VERSION. El ZIP
 * debe llamarse yologistico-woocommerce-<versión>.zip (lo genera bin/build-zip.py)
 * y estar adjunto a la release.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Updater {

	const REPO           = 'giankocr/yologistico-woocommerce';
	const TRANSIENT      = 'yl_github_latest_release';
	/** 6 horas: evita golpear la API de GitHub en cada carga del escritorio. */
	const CACHE_TTL = 21600;
	const ASSET_PREFIX   = 'yologistico-woocommerce-';
	const RELEASES_API   = 'https://api.github.com/repos/giankocr/yologistico-woocommerce/releases/latest';
	const RELEASES_PAGE  = 'https://github.com/giankocr/yologistico-woocommerce/releases';

	public static function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugins_api' ), 20, 3 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'allow_auto_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache_after_upgrade' ), 10, 2 );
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
	 * Normaliza el payload de GitHub a versión + ZIP + notas.
	 *
	 * @param  array<string,mixed> $payload
	 * @return array{version:string,zip_url:string,details_url:string,changelog:string}|null
	 */
	public static function parse_release( array $payload ): ?array {
		if ( ! empty( $payload['draft'] ) || ! empty( $payload['prerelease'] ) ) {
			return null;
		}

		$tag = isset( $payload['tag_name'] ) ? (string) $payload['tag_name'] : '';
		$version = self::version_from_tag( $tag );
		if ( '' === $version ) {
			return null;
		}

		$zip = self::zip_url_from_assets( isset( $payload['assets'] ) && is_array( $payload['assets'] ) ? $payload['assets'] : array(), $version );
		if ( '' === $zip ) {
			return null;
		}

		return array(
			'version'     => $version,
			'zip_url'     => $zip,
			'details_url' => isset( $payload['html_url'] ) ? (string) $payload['html_url'] : self::RELEASES_PAGE,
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
		$expected = self::ASSET_PREFIX . $version . '.zip';
		foreach ( $assets as $asset ) {
			$name = isset( $asset['name'] ) ? (string) $asset['name'] : '';
			$url  = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';
			if ( $name === $expected && '' !== $url ) {
				return $url;
			}
		}
		// Respaldo: cualquier ZIP del prefijo (por si el nombre de archivo no lleva la versión exacta).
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
	 * Ficha «Ver detalles» en Plugins → Actualizar.
	 *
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
		$zip     = $release['zip_url'] ?? '';
		$details = $release['details_url'] ?? self::RELEASES_PAGE;
		$notes   = $release['changelog'] ?? '';

		return (object) array(
			'name'          => 'YoLogístico para WooCommerce',
			'slug'          => $slug,
			'version'       => $version,
			'author'        => '<a href="https://yologistico.com">YoLogístico</a>',
			'homepage'      => 'https://yologistico.com',
			'requires'      => '6.3',
			'requires_php'  => '7.4',
			'download_link' => $zip,
			'trunk'         => $zip,
			'last_updated'  => gmdate( 'Y-m-d' ),
			'sections'      => array(
				'description' => __( 'Muestra el avance de envíos de YoLogístico y el mapa de entrega en el checkout.', 'yologistico' ),
				'changelog'   => '' !== $notes
					? nl2br( esc_html( $notes ) )
					: sprintf(
						/* translators: %s: URL de releases */
						__( 'Notas en <a href="%s" target="_blank" rel="noopener noreferrer">GitHub Releases</a>.', 'yologistico' ),
						esc_url( $details )
					),
			),
			'banners'       => array(),
			'external'      => true,
		);
	}

	/**
	 * Auto-actualización del cron de WordPress para este plugin (una vez publicada la release).
	 *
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
		$plugin = plugin_basename( YOLOGISTICO_WC_FILE );
		$checked = array();
		if ( ! empty( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
			$checked = $options['plugins'];
		} elseif ( ! empty( $options['plugin'] ) ) {
			$checked = array( $options['plugin'] );
		}
		if ( in_array( $plugin, $checked, true ) ) {
			delete_transient( self::TRANSIENT );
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

		$payload = self::fetch_latest_payload();
		if ( null === $payload ) {
			set_transient( self::TRANSIENT, array( 'empty' => true ), self::CACHE_TTL );

			return null;
		}

		$parsed = self::parse_release( $payload );
		if ( null === $parsed ) {
			set_transient( self::TRANSIENT, array( 'empty' => true ), self::CACHE_TTL );

			return null;
		}

		set_transient( self::TRANSIENT, $parsed, self::CACHE_TTL );

		return $parsed;
	}

	/** @return array<string,mixed>|null */
	private static function fetch_latest_payload(): ?array {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return null;
		}

		/*
		 * Un aviso PHP residual (SSL, DNS, fopen…) de wp_remote_get queda en
		 * error_get_last(). Con WP_DEBUG + display_errors, admin-header.php
		 * añade body.php-error y el core aplica:
		 *   .php-error #adminmenuback, .php-error #adminmenuwrap { margin-top: 2em; }
		 * → hueco en blanco bajo la barra superior. Limpiamos solo si el aviso
		 * nació durante esta petición HTTP.
		 */
		$before   = function_exists( 'error_get_last' ) ? error_get_last() : null;
		$response = wp_remote_get(
			self::RELEASES_API,
			array(
				'timeout' => 8,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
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
	 * Quita un warning/notice nuevo para que no active body.php-error en el escritorio.
	 *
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

	/**
	 * @return object
	 */
	private static function plugin_offer( string $version, string $package, string $url ) {
		return (object) array(
			'id'            => 'github.com/' . self::REPO,
			'slug'          => dirname( plugin_basename( YOLOGISTICO_WC_FILE ) ),
			'plugin'        => plugin_basename( YOLOGISTICO_WC_FILE ),
			'new_version'   => $version,
			'url'           => '' !== $url ? $url : self::RELEASES_PAGE,
			'package'       => $package,
			'icons'         => array(),
			'banners'       => array(),
			'banners_rtl'   => array(),
			'tested'        => '6.7',
			'requires_php'  => '7.4',
			'compatibility' => new stdClass(),
		);
	}
}
