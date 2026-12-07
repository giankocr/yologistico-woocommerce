<?php
/**
 * Arranque de pruebas SIN WordPress: dobles mínimos de las funciones y clases que usa
 * el plugin. Prueban la lógica propia (firma, limpieza, reglas del endpoint), no WordPress.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
if ( ! defined( 'YOLOGISTICO_WC_VERSION' ) ) {
	define( 'YOLOGISTICO_WC_VERSION', '1.7.10' );
}
if ( ! defined( 'YOLOGISTICO_WC_FILE' ) ) {
	define( 'YOLOGISTICO_WC_FILE', dirname( __DIR__ ) . '/yologistico.php' );
}

require __DIR__ . '/../vendor/autoload.php';

$GLOBALS['yl_options']    = array();
$GLOBALS['yl_transients'] = array();
$GLOBALS['yl_orders']     = array();
$GLOBALS['yl_user_meta']  = array();

function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES ); }
function absint( $v ) { return abs( (int) $v ); }
function get_option( $key, $default = false ) { return $GLOBALS['yl_options'][ $key ] ?? $default; }
function get_transient( $key ) { return $GLOBALS['yl_transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['yl_transients'][ $key ] = $value; return true; }
function delete_transient( $key ) { unset( $GLOBALS['yl_transients'][ $key ] ); return true; }
function plugin_basename( $file ) {
	$file = str_replace( '\\', '/', (string) $file );
	return basename( dirname( $file ) ) . '/' . basename( $file );
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function wc_get_order( $id ) { return $GLOBALS['yl_orders'][ $id ] ?? false; }
function wp_date( $format, $ts, $tz = null ) { return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz ?? new DateTimeZone( 'UTC' ) )->format( $format ); }
function add_action() {}
function add_filter() {}
function apply_filters( $hook, $value ) { return $value; }
function sanitize_text_field( $str ) { return trim( strip_tags( (string) $str ) ); }
function get_user_meta( $user_id, $key, $single = false ) {
	$v = $GLOBALS['yl_user_meta'][ (int) $user_id ][ $key ] ?? '';
	return $single ? $v : array( $v );
}
function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['yl_user_meta'][ (int) $user_id ][ $key ] = $value;
	return true;
}
function wp_generate_uuid4() {
	return sprintf( '%04x%04x-%04x-%04x-%04x-%04x%04x%04x', random_int(0,0xffff), random_int(0,0xffff), random_int(0,0xffff), random_int(0,0x0fff)|0x4000, random_int(0,0x3fff)|0x8000, random_int(0,0xffff), random_int(0,0xffff), random_int(0,0xffff) );
}
if ( ! function_exists( 'mb_substr' ) ) {
	function mb_substr( $s, $start, $len = null ) {
		return null === $len ? substr( $s, $start ) : substr( $s, $start, $len );
	}
}
if ( ! function_exists( 'mb_strtolower' ) ) {
	function mb_strtolower( $s ) { return strtolower( $s ); }
}

class WP_Error {
	public $code;
	public $data;
	public function __construct( $code = '', $message = '', $data = array() ) { $this->code = $code; $this->data = $data; }
	public function status() { return $this->data['status'] ?? 500; }
}

class WP_REST_Response {
	public $data;
	public $status;
	public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
}

class WP_REST_Request {
	private $body;
	private $headers;
	public function __construct( string $body, array $headers ) { $this->body = $body; $this->headers = $headers; }
	public function get_body() { return $this->body; }
	public function get_header( $key ) { return $this->headers[ $key ] ?? null; }
}

class WC_Order {
	public $meta  = array();
	public $notes = array();
	public $saved = 0;
	public $user_id = 0;
	public $status = 'processing';
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
	public function get_user_id() { return (int) $this->user_id; }
	public function get_status() { return $this->status; }
	public function update_status( $status, $note = '' ) {
		$this->status = preg_replace( '/^wc-/', '', (string) $status );
		if ( '' !== $note ) {
			$this->notes[] = $note;
		}
		$this->save();
	}
	public function add_order_note( $note, $is_customer = false, $by_user = false ) { $this->notes[] = $note; }
	public function save() { $this->saved++; }
}

function esc_url_raw( $url, $protocols = null ) {
	$url = trim( (string) $url );
	if ( is_array( $protocols ) && $protocols && 0 !== strpos( $url, 'https://' ) && 0 !== strpos( $url, 'http://' ) ) {
		$ok = false;
		foreach ( $protocols as $p ) {
			if ( 0 === strpos( $url, $p . '://' ) ) {
				$ok = true;
				break;
			}
		}
		if ( ! $ok ) {
			return '';
		}
	} elseif ( 0 !== strpos( $url, 'https://' ) && 0 !== strpos( $url, 'http://' ) ) {
		return '';
	}
	return $url;
}
function get_current_user_id() { return 1; }
function update_option( $key, $value, $autoload = true ) {
	$GLOBALS['yl_options'][ $key ] = $value;
	return true;
}
function delete_option( $key ) {
	unset( $GLOBALS['yl_options'][ $key ] );
	return true;
}
function register_deactivation_hook() {}

require __DIR__ . '/../includes/class-yl-signature.php';
require __DIR__ . '/../includes/class-yl-snapshot.php';
require __DIR__ . '/../includes/class-yl-locations.php';
require __DIR__ . '/../includes/class-yl-settings.php';
require __DIR__ . '/../includes/class-yl-webhooks.php';
require __DIR__ . '/../includes/class-yl-rest.php';
require __DIR__ . '/../includes/class-yl-updater.php';
