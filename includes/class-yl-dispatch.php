<?php
/**
 * Marca opcional de reintento hacia YoLogistico.
 *
 * El trabajo se crea solo con el webhook del pedido (cola online). Esta marca
 * (`_yologistico_dispatch=yes`) fuerza un `order.updated` útil si el webhook
 * falló, o si el gestor configura estados que la activen solos.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Dispatch {

	const META_FLAG     = '_yologistico_dispatch';
	const META_AT       = '_yologistico_dispatched_at';
	const META_ATTEMPTS = '_yologistico_dispatch_attempts';
	const NONCE         = 'yologistico_dispatch_order';

	public static function init(): void {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'maybe_auto_dispatch' ), 20, 4 );
		add_action( 'admin_post_yologistico_dispatch_order', array( __CLASS__, 'handle_admin_dispatch' ) );
	}

	public static function is_marked( WC_Order $order ): bool {
		$raw = strtolower( trim( (string) $order->get_meta( self::META_FLAG ) ) );

		return in_array( $raw, array( 'yes', '1', 'true' ), true );
	}

	/**
	 * Primera marca (p. ej. al pasar a un estado automático).
	 * Si ya estaba marcado, no vuelve a guardar (evita spam de webhooks).
	 */
	public static function mark( WC_Order $order ): bool {
		if ( self::is_marked( $order ) ) {
			return false;
		}

		self::rematch( $order );

		return true;
	}

	/**
	 * Marca o reintenta: siempre actualiza fecha/intento y guarda el pedido
	 * para que WooCommerce vuelva a emitir `order.updated`.
	 */
	public static function rematch( WC_Order $order ): void {
		$attempts = (int) $order->get_meta( self::META_ATTEMPTS );
		$order->update_meta_data( self::META_FLAG, 'yes' );
		$order->update_meta_data( self::META_AT, gmdate( 'c' ) );
		$order->update_meta_data( self::META_ATTEMPTS, (string) ( $attempts + 1 ) );
		$order->save();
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

		self::rematch( $order );
		YL_Admin_Notices::add(
			'success',
			__( 'Pedido actualizado hacia YoLogistico. Si no estaba en la cola, debería aparecer en breve.', 'yologistico' )
		);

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
