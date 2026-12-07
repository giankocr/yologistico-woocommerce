<?php
/**
 * Envío a YoLogístico gestionado por el comercio.
 *
 * Por defecto NO se crea trabajo al nacer el pedido. El gestor pulsa
 * «Enviar a YoLogístico» (meta `_yologistico_dispatch=yes`) o configura
 * estados de WooCommerce que lo marquen solos. El webhook nativo lleva
 * esa marca a YoLogístico.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Dispatch {

	const META_FLAG = '_yologistico_dispatch';
	const META_AT   = '_yologistico_dispatched_at';
	const NONCE     = 'yologistico_dispatch_order';

	public static function init(): void {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'maybe_auto_dispatch' ), 20, 4 );
		add_action( 'admin_post_yologistico_dispatch_order', array( __CLASS__, 'handle_admin_dispatch' ) );
	}

	public static function is_marked( WC_Order $order ): bool {
		$raw = strtolower( trim( (string) $order->get_meta( self::META_FLAG ) ) );

		return in_array( $raw, array( 'yes', '1', 'true' ), true );
	}

	/**
	 * Marca el pedido para crear/actualizar el trabajo en YoLogístico.
	 * El guardado dispara el webhook `order.updated` de WooCommerce.
	 */
	public static function mark( WC_Order $order ): bool {
		if ( self::is_marked( $order ) ) {
			return false;
		}

		$order->update_meta_data( self::META_FLAG, 'yes' );
		$order->update_meta_data( self::META_AT, gmdate( 'c' ) );
		$order->save();

		return true;
	}

	/**
	 * @param int         $order_id   Id.
	 * @param string      $from       Estado anterior.
	 * @param string      $to         Estado nuevo (sin prefijo wc-).
	 * @param WC_Order    $order      Pedido.
	 */
	public static function maybe_auto_dispatch( $order_id, $from, $to, $order ): void {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$statuses = YL_Settings::auto_dispatch_statuses();
		if ( array() === $statuses ) {
			return;
		}

		$to = (string) $to;
		if ( 0 === strpos( $to, 'wc-' ) ) {
			$to = substr( $to, 3 );
		}

		if ( ! in_array( $to, $statuses, true ) ) {
			return;
		}

		self::mark( $order );
	}

	public static function handle_admin_dispatch(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'No tienes permiso para enviar este pedido.', 'yologistico' ), 403 );
		}

		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( $order_id <= 0 || ! wp_verify_nonce( $nonce, self::NONCE . $order_id ) ) {
			wp_die( esc_html__( 'La solicitud no es válida.', 'yologistico' ), 400 );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'No encontramos ese pedido.', 'yologistico' ), 404 );
		}

		if ( self::mark( $order ) ) {
			YL_Admin_Notices::add(
				'success',
				__( 'Pedido marcado para YoLogístico. El webhook de WooCommerce creará el trabajo en unos segundos.', 'yologistico' )
			);
		} else {
			YL_Admin_Notices::add(
				'warning',
				__( 'Este pedido ya estaba marcado para envío a YoLogístico.', 'yologistico' )
			);
		}

		$redirect = $order->get_edit_order_url();
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function dispatch_url( WC_Order $order ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=yologistico_dispatch_order&order_id=' . $order->get_id() ),
			self::NONCE . $order->get_id()
		);
	}
}
