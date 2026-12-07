<?php
/**
 * Crea y mantiene los 3 webhooks nativos de WooCommerce hacia YoLogistico.
 *
 * El gestor solo pega ID, URL y secreto del panel; el plugin registra
 * order.created / order.updated / order.deleted sin pasos manuales en
 * Ajustes → Avanzado → Webhooks.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Webhooks {

	const OPTION_IDS = 'yologistico_webhook_ids';
	const OPTION_URL = 'yologistico_webhook_url';

	/** @return list<string> */
	public static function topics(): array {
		return array( 'order.created', 'order.updated', 'order.deleted' );
	}

	public static function init(): void {
		foreach ( array( YL_Settings::OPTION_STORE_ID, YL_Settings::OPTION_SECRET, self::OPTION_URL ) as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'sync' ), 20 );
			add_action( 'add_option_' . $option, array( __CLASS__, 'sync' ), 20 );
		}
	}

	public static function delivery_url(): string {
		return (string) get_option( self::OPTION_URL, '' );
	}

	/**
	 * @return array<string,int> topic => webhook id
	 */
	public static function stored_ids(): array {
		$raw = get_option( self::OPTION_IDS, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $topic => $id ) {
			if ( is_string( $topic ) && (int) $id > 0 ) {
				$out[ $topic ] = (int) $id;
			}
		}

		return $out;
	}

	/**
	 * Crea o actualiza los 3 webhooks si hay URL + secreto.
	 *
	 * @return array{ok:bool,message:string,ids:array<string,int>}
	 */
	public static function sync(): array {
		if ( ! class_exists( 'WC_Webhook' ) || ! function_exists( 'wc_get_webhook' ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'WooCommerce aún no está listo para crear la conexión automática.', 'yologistico' ),
				'ids'     => self::stored_ids(),
			);
		}

		$url    = self::delivery_url();
		$secret = YL_Settings::secret();

		if ( '' === $url || '' === $secret ) {
			return array(
				'ok'      => false,
				'message' => __( 'Faltan la dirección de conexión o la clave de seguridad del panel.', 'yologistico' ),
				'ids'     => self::stored_ids(),
			);
		}

		if ( ! preg_match( '#^https://#i', $url ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'La dirección de conexión debe empezar por https://', 'yologistico' ),
				'ids'     => self::stored_ids(),
			);
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			$user_id = 1;
		}

		$ids     = self::stored_ids();
		$labels  = array(
			'order.created' => __( 'YoLogistico · Pedido creado', 'yologistico' ),
			'order.updated' => __( 'YoLogistico · Pedido actualizado', 'yologistico' ),
			'order.deleted' => __( 'YoLogistico · Pedido eliminado', 'yologistico' ),
		);

		foreach ( self::topics() as $topic ) {
			$webhook = null;
			$id      = $ids[ $topic ] ?? 0;
			if ( $id > 0 ) {
				$webhook = wc_get_webhook( $id );
			}

			if ( ! $webhook instanceof WC_Webhook ) {
				$webhook = new WC_Webhook();
			}

			$webhook->set_name( $labels[ $topic ] );
			$webhook->set_user_id( $user_id );
			$webhook->set_topic( $topic );
			$webhook->set_delivery_url( $url );
			$webhook->set_secret( $secret );
			$webhook->set_status( 'active' );
			if ( method_exists( $webhook, 'set_api_version' ) ) {
				$webhook->set_api_version( 'wp_api_v3' );
			}
			$saved = $webhook->save();
			if ( $saved > 0 ) {
				$ids[ $topic ] = (int) $saved;
			}
		}

		update_option( self::OPTION_IDS, $ids, false );

		return array(
			'ok'      => true,
			'message' => __( 'Conexión automática lista: los pedidos se avisarán solos a YoLogistico.', 'yologistico' ),
			'ids'     => $ids,
		);
	}

	/** Estado legible para la pantalla de ajustes (sin jerga técnica). */
	public static function status_summary(): string {
		$ids = self::stored_ids();
		if ( array() === $ids ) {
			return __( 'Avisos automáticos: aún no. Guarda el código, la dirección y la clave del panel.', 'yologistico' );
		}

		$labels = array(
			'order.created' => __( 'Pedido nuevo', 'yologistico' ),
			'order.updated' => __( 'Pedido actualizado', 'yologistico' ),
			'order.deleted' => __( 'Pedido eliminado', 'yologistico' ),
		);

		$ready = 0;
		$total = count( self::topics() );
		$parts = array();
		foreach ( self::topics() as $topic ) {
			$id = $ids[ $topic ] ?? 0;
			$ok = false;
			if ( $id > 0 && function_exists( 'wc_get_webhook' ) ) {
				$wh = wc_get_webhook( $id );
				$ok = $wh instanceof WC_Webhook && 'active' === $wh->get_status();
			}
			if ( $ok ) {
				++$ready;
			}
			$label   = $labels[ $topic ] ?? $topic;
			$parts[] = $label . ( $ok ? ': ' . __( 'activo', 'yologistico' ) : ': ' . __( 'pendiente', 'yologistico' ) );
		}

		$head = sprintf(
			/* translators: 1: avisos listos, 2: total */
			__( 'Avisos automáticos: %1$d de %2$d listos', 'yologistico' ),
			$ready,
			$total
		);

		return $head . ' — ' . implode( '; ', $parts );
	}

	/** Desactiva (no borra) los webhooks al desactivar el plugin. */
	public static function disable_all(): void {
		if ( ! function_exists( 'wc_get_webhook' ) ) {
			return;
		}
		foreach ( self::stored_ids() as $id ) {
			$webhook = wc_get_webhook( $id );
			if ( $webhook instanceof WC_Webhook ) {
				$webhook->set_status( 'disabled' );
				$webhook->save();
			}
		}
	}

	/** Borra los webhooks creados por el plugin. */
	public static function delete_all(): void {
		if ( ! function_exists( 'wc_get_webhook' ) ) {
			delete_option( self::OPTION_IDS );

			return;
		}
		foreach ( self::stored_ids() as $id ) {
			$webhook = wc_get_webhook( $id );
			if ( $webhook instanceof WC_Webhook ) {
				$webhook->delete( true );
			}
		}
		delete_option( self::OPTION_IDS );
	}
}
