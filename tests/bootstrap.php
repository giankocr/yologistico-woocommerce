<?php
/**
 * Arranque de pruebas SIN WordPress: dobles mínimos de las funciones y clases que usa
 * el plugin. Prueban la lógica propia (firma, limpieza, reglas del endpoint), no WordPress.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

require __DIR__ . '/../vendor/autoload.php';

$GLOBALS['yl_options']    = array();
$GLOBALS['yl_transients'] = array();
$GLOBALS['yl_orders']     = array();

function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES ); }
function absint( $v ) { return abs( (int) $v ); }
function get_option( $key, $default = false ) { return $GLOBALS['yl_options'][ $key ] ?? $default; }
function get_transient( $key ) { return $GLOBALS['yl_transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['yl_transients'][ $key ] = $value; return true; }
function wc_get_order( $id ) { return $GLOBALS['yl_orders'][ $id ] ?? false; }
function wp_date( $format, $ts, $tz = null ) { return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz ?? new DateTimeZone( 'UTC' ) )->format( $format ); }
function add_action() {}
function add_filter() {}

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
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function add_order_note( $note, $is_customer = false, $by_user = false ) { $this->notes[] = $note; }
	public function save() { $this->saved++; }
}

require __DIR__ . '/../includes/class-yl-signature.php';
require __DIR__ . '/../includes/class-yl-snapshot.php';
require __DIR__ . '/../includes/class-yl-settings.php';
require __DIR__ . '/../includes/class-yl-rest.php';
