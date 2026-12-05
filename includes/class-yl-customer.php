<?php
/**
 * Lo que ve el comprador: etapa y botón «Seguir mi envío» en Mi cuenta y en los correos.
 *
 * Solo se enlaza a dominios permitidos (ajuste), aunque el mensaje venga firmado.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Customer {

	public static function init(): void {
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_details' ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'orders_actions' ), 10, 2 );
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'email' ), 20, 4 );
	}

	private static function tracking_url( WC_Order $order ): string {
		return YL_Snapshot::url( (string) $order->get_meta( '_yologistico_tracking_url' ), YL_Settings::tracking_hosts() );
	}

	public static function order_details( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$snapshot = $order->get_meta( '_yologistico_shipment' );
		$url      = self::tracking_url( $order );

		if ( ! is_array( $snapshot ) || empty( $snapshot['stage_label'] ) ) {
			return;
		}

		echo '<section class="yologistico-tracking"><h2>' . esc_html__( 'Tu envío', 'yologistico' ) . '</h2>';
		echo '<p>' . esc_html( (string) $snapshot['stage_label'] ) . '</p>';

		if ( '' !== $url ) {
			echo '<p><a class="button" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Seguir mi envío', 'yologistico' ) . '</a></p>';
		}

		echo '</section>';
	}

	/**
	 * @param array<string, array{url:string,name:string}> $actions
	 * @return array<string, array{url:string,name:string}>
	 */
	public static function orders_actions( $actions, $order ) {
		if ( $order instanceof WC_Order ) {
			$url = self::tracking_url( $order );

			if ( '' !== $url ) {
				$actions['yologistico_track'] = array(
					'url'  => $url,
					'name' => __( 'Seguir envío', 'yologistico' ),
				);
			}
		}

		return $actions;
	}

	public static function email( $order, $sent_to_admin, $plain_text, $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof WC_Order || ! YL_Settings::show_in_emails() ) {
			return;
		}

		$url = self::tracking_url( $order );

		if ( '' === $url ) {
			return;
		}

		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Sigue tu envío:', 'yologistico' ) . ' ' . esc_url_raw( $url ) . "\n";
			return;
		}

		echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Seguir mi envío', 'yologistico' ) . '</a></p>';
	}
}
