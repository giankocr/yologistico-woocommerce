<?php
/**
 * Firma de los mensajes que envía YoLogístico.
 *
 * Cabecera `X-Yologistico-Signature: t=<unix>,v1=<hex>` con
 * v1 = HMAC-SHA256( "<t>.<cuerpo crudo>", secreto ). Se acepta una ventana de ±300 s
 * para frenar reenvíos de mensajes viejos. La comparación es en tiempo constante.
 *
 * Sin dependencias de WordPress: se prueba con PHPUnit puro.
 */

defined( 'ABSPATH' ) || exit;

final class YL_Signature {

	const TOLERANCE = 300;

	public static function sign( string $body, string $secret, ?int $timestamp = null ): string {
		$t = null === $timestamp ? time() : $timestamp;

		return 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $body, $secret );
	}

	public static function verify( string $body, string $header, string $secret, int $tolerance = self::TOLERANCE, ?int $now = null ): bool {
		if ( '' === $secret || ! preg_match( '/^t=(\d{9,12}),v1=([a-f0-9]{64})$/', trim( $header ), $m ) ) {
			return false;
		}

		$now = null === $now ? time() : $now;

		if ( abs( $now - (int) $m[1] ) > $tolerance ) {
			return false;
		}

		return hash_equals( hash_hmac( 'sha256', $m[1] . '.' . $body, $secret ), $m[2] );
	}
}
