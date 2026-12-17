<?php
/**
 * A small stand-in for WordPress, so the payment tests run with plain PHP and no WordPress install:
 *   php tests/<name>-test.php
 * Not a test itself. A test that finds no ABSPATH requires this file; inside a real WordPress
 * (wp eval-file) the same test runs on WordPress and this file is never loaded.
 *
 * What it provides: hooks with priorities, options and transients (in an in-memory SQLite database, in
 * a wp_options table, so SQL on $wpdb->options works), posts and post meta, $wpdb on SQLite (prepare()
 * with %s %d %f %i; the MySQL statements the plugin and coinsnap-core use are translated), the REST
 * route table with rest_do_request() (route pattern, argument validation, permission_callback, callback),
 * and the HTTP functions. There is no network code at all: wp_remote_request() answers only what a
 * test's pre_http_request filter returns; every other request fails and is listed in
 * $GLOBALS['stub_unhandled_http'].
 *
 * It then loads the plugin as WordPress does: the main file, the activation hook, plugins_loaded, init,
 * rest_api_init. A test that must prepare data first sets $GLOBALS['stub_no_boot'] = true before requiring
 * this file and calls stub_boot() itself. A test that sets $GLOBALS['stub_legacy_core'] = true gets a site
 * where another plugin's coinsnap-core 1.0.0 is already running.
 *
 * It is not WordPress: a test passing here still has to pass under wp eval-file on a test site.
 */
if ( PHP_SAPI !== 'cli' ) {
	exit; // command line only
}
// phpcs:ignoreFile -- test stubs.

error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/wp-stub-root/' );
define( 'COINSNAP_BITCOIN_VOTING_TEST_STUBS', true );
foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'ARRAY_A' => 'ARRAY_A', 'OBJECT' => 'OBJECT', 'EP_ROOT' => 64 ) as $stub_c => $stub_v ) {
	define( $stub_c, $stub_v );
}

$GLOBALS['wp_filter']           = array();
$GLOBALS['stub_did']            = array();
$GLOBALS['stub_user']           = 0;      // 1 = administrator, 2 = subscriber, 0 = visitor
$GLOBALS['stub_routes']         = array();
$GLOBALS['stub_unhandled_http'] = array();
$GLOBALS['stub_settings_errors'] = array();
$GLOBALS['stub_cron']           = array();
$GLOBALS['stub_shortcodes']     = array();
$GLOBALS['stub_upload_dir']     = sys_get_temp_dir() . '/cbv-test-uploads-' . getmypid();

/** Thrown where WordPress would end the request (wp_die, wp_send_json_*, a redirect followed by exit). */
class Stub_Exit extends Exception {
	public $kind;
	public $payload;
	public function __construct( string $kind, $payload = null ) {
		parent::__construct( $kind );
		$this->kind    = $kind;
		$this->payload = $payload;
	}
}

/* ---------------------------------------------------------------------------------------------------
 * Hooks
 * ------------------------------------------------------------------------------------------------- */
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['wp_filter'][ $hook ][ $priority ][] = array( $cb, $args );
	ksort( $GLOBALS['wp_filter'][ $hook ] );
	return true;
}
function add_action( $hook, $cb, $priority = 10, $args = 1 ) {
	return add_filter( $hook, $cb, $priority, $args );
}
function remove_filter( $hook, $cb, $priority = 10 ) {
	foreach ( $GLOBALS['wp_filter'][ $hook ][ $priority ] ?? array() as $i => $h ) {
		if ( $h[0] === $cb ) {
			unset( $GLOBALS['wp_filter'][ $hook ][ $priority ][ $i ] );
			return true;
		}
	}
	return false;
}
function remove_action( $hook, $cb, $priority = 10 ) {
	return remove_filter( $hook, $cb, $priority );
}
function remove_all_filters( $hook ) {
	unset( $GLOBALS['wp_filter'][ $hook ] );
	return true;
}
function has_filter( $hook, $cb = false ) {
	return ! empty( $GLOBALS['wp_filter'][ $hook ] );
}
function has_action( $hook, $cb = false ) {
	return has_filter( $hook, $cb );
}
function apply_filters( $hook, $value, ...$more ) {
	foreach ( $GLOBALS['wp_filter'][ $hook ] ?? array() as $callbacks ) {
		foreach ( $callbacks as $h ) {
			$value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $more ), 0, max( 1, (int) $h[1] ) ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	$GLOBALS['stub_did'][ $hook ] = ( $GLOBALS['stub_did'][ $hook ] ?? 0 ) + 1;
	foreach ( $GLOBALS['wp_filter'][ $hook ] ?? array() as $callbacks ) {
		foreach ( $callbacks as $h ) {
			call_user_func_array( $h[0], array_slice( $args, 0, (int) $h[1] ) );
		}
	}
}
function did_action( $hook ) {
	return $GLOBALS['stub_did'][ $hook ] ?? 0;
}

/* ---------------------------------------------------------------------------------------------------
 * $wpdb on SQLite
 * ------------------------------------------------------------------------------------------------- */
class Stub_WPDB {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $posts      = 'wp_posts';
	public $postmeta   = 'wp_postmeta';
	public $last_error = '';
	public $insert_id  = 0;
	public $queries    = array();
	/** @var PDO */
	public $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT UNIQUE, option_value TEXT, autoload TEXT)' );
		$this->pdo->exec( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY AUTOINCREMENT, post_title TEXT, post_content TEXT, post_status TEXT, post_type TEXT)' );
		$this->pdo->exec( 'CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)' );
	}

	public function get_charset_collate() {
		return '';
	}
	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	private function ident( $name ) {
		return '`' . str_replace( '`', '``', (string) $name ) . '`';
	}

	/** %s, %d, %f, %i and %%, like wpdb::prepare(); a single array argument holds the values. */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%(%|s|d|f|i)/',
			function ( $m ) use ( &$i, $args ) {
				if ( '%' === $m[1] ) {
					return '%';
				}
				$value = $args[ $i++ ] ?? null;
				switch ( $m[1] ) {
					case 'd':
						return (string) (int) $value;
					case 'f':
						return sprintf( '%F', (float) $value );
					case 'i':
						return $this->ident( $value );
					default:
						return $this->pdo->quote( (string) $value );
				}
			},
			$query
		);
	}

	/** MySQL as the plugin and coinsnap-core write it -> SQLite. */
	private function translate( $sql ) {
		$sql = trim( $sql );
		if ( preg_match( '/^SHOW TABLES LIKE (.+)$/is', $sql, $m ) ) {
			return "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE " . $m[1] . " ESCAPE '\\'";
		}
		if ( preg_match( '/^DELETE t1 FROM /i', $sql ) ) {
			// The plugin's one-time removal of duplicate invoice rows (MySQL multi-table DELETE): the test table has none.
			return 'SELECT 0 WHERE 0';
		}
		$sql = preg_replace( '/^INSERT IGNORE INTO/i', 'INSERT OR IGNORE INTO', $sql );
		if ( preg_match( '/\bLIKE\b/i', $sql ) && false === stripos( $sql, ' ESCAPE ' ) && false !== strpos( $sql, '\\' ) ) {
			$sql = preg_replace( "/(LIKE\s+'(?:[^']|'')*')/i", "$1 ESCAPE '\\'", $sql );
		}
		return $sql;
	}

	private function run( $sql ) {
		$this->last_error = '';
		$this->queries[]  = $sql;
		try {
			return $this->pdo->query( $this->translate( $sql ) );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}

	public function query( $sql ) {
		$st = $this->run( $sql );
		if ( false === $st ) {
			return false;
		}
		if ( preg_match( '/^\s*(INSERT|REPLACE)/i', $sql ) ) {
			$this->insert_id = (int) $this->pdo->lastInsertId();
		}
		return preg_match( '/^\s*(SELECT|SHOW)/i', $sql ) ? count( $st->fetchAll() ) : $st->rowCount();
	}

	public function get_results( $sql, $output = OBJECT ) {
		$st = $this->run( $sql );
		if ( false === $st ) {
			return array();
		}
		$rows = $st->fetchAll( PDO::FETCH_ASSOC );
		return ARRAY_A === $output ? $rows : array_map( function ( $r ) { return (object) $r; }, $rows );
	}

	public function get_row( $sql, $output = OBJECT ) {
		$rows = $this->get_results( $sql, $output );
		return $rows ? $rows[0] : null;
	}

	public function get_var( $sql ) {
		$st = $this->run( $sql );
		if ( false === $st ) {
			return null;
		}
		$value = $st->fetchColumn();
		return false === $value ? null : (string) $value;
	}

	public function get_col( $sql ) {
		$st = $this->run( $sql );
		return false === $st ? array() : array_map( 'strval', $st->fetchAll( PDO::FETCH_COLUMN ) );
	}

	public function insert( $table, $data, $format = null ) {
		$cols = implode( ', ', array_map( array( $this, 'ident' ), array_keys( $data ) ) );
		$vals = implode( ', ', array_map( function ( $v ) { return null === $v ? 'NULL' : $this->pdo->quote( (string) $v ); }, array_values( $data ) ) );
		return $this->query( 'INSERT INTO ' . $this->ident( $table ) . " ($cols) VALUES ($vals)" );
	}

	private function where( array $where ) {
		$parts = array();
		foreach ( $where as $k => $v ) {
			$parts[] = $this->ident( $k ) . ' = ' . $this->pdo->quote( (string) $v );
		}
		return $parts ? implode( ' AND ', $parts ) : '1 = 1';
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$set = array();
		foreach ( $data as $k => $v ) {
			$set[] = $this->ident( $k ) . ' = ' . ( null === $v ? 'NULL' : $this->pdo->quote( (string) $v ) );
		}
		return $this->query( 'UPDATE ' . $this->ident( $table ) . ' SET ' . implode( ', ', $set ) . ' WHERE ' . $this->where( $where ) );
	}

	public function delete( $table, $where, $where_format = null ) {
		return $this->query( 'DELETE FROM ' . $this->ident( $table ) . ' WHERE ' . $this->where( $where ) );
	}
}
$GLOBALS['wpdb'] = new Stub_WPDB();

/** dbDelta(): creates the table when it is missing (column definitions as written for MySQL). */
function dbDelta( $sql ) {
	global $wpdb;
	if ( ! preg_match( '/CREATE TABLE\s+(?:IF NOT EXISTS\s+)?(\S+)\s*\((.*)\)[^)]*$/is', $sql, $m ) ) {
		return array();
	}
	$cols = array();
	foreach ( preg_split( '/,\s*\n/', trim( $m[2] ) ) as $line ) {
		$line = trim( $line );
		if ( '' === $line || preg_match( '/^(PRIMARY KEY|KEY)\b/i', $line ) ) {
			continue;
		}
		if ( preg_match( '/^UNIQUE KEY\s+\S+\s*\((.+)\)$/i', $line, $u ) ) {
			$cols[] = 'UNIQUE (' . $u[1] . ')';
			continue;
		}
		if ( false !== stripos( $line, 'AUTO_INCREMENT' ) ) {
			$cols[] = strtok( $line, ' ' ) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
			continue;
		}
		$cols[] = preg_replace( array( '/\bunsigned\b/i', '/\bON UPDATE CURRENT_TIMESTAMP\b/i' ), '', $line );
	}
	$wpdb->query( 'CREATE TABLE IF NOT EXISTS ' . $m[1] . ' (' . implode( ', ', $cols ) . ')' );
	return array();
}

/* ---------------------------------------------------------------------------------------------------
 * Options, transients, object cache
 * ------------------------------------------------------------------------------------------------- */
function maybe_serialize( $v ) {
	return ( is_array( $v ) || is_object( $v ) ) ? serialize( $v ) : $v;
}
function maybe_unserialize( $v ) {
	if ( is_string( $v ) && preg_match( '/^(a|O|s|i|b|d):/', $v ) ) {
		$u = @unserialize( $v );
		return ( false === $u && 'b:0;' !== $v ) ? $v : $u;
	}
	return $v;
}
function stub_raw_option( $name ) {
	global $wpdb;
	$row = $wpdb->pdo->query( 'SELECT option_value FROM wp_options WHERE option_name = ' . $wpdb->pdo->quote( $name ) )->fetch( PDO::FETCH_ASSOC );
	return $row ? array( maybe_unserialize( $row['option_value'] ) ) : null;
}
function get_option( $name, $default = false ) {
	$pre = apply_filters( 'pre_option_' . $name, false, $name, $default );
	if ( false !== $pre ) {
		return $pre;
	}
	$raw = stub_raw_option( $name );
	return null === $raw ? apply_filters( 'default_option_' . $name, $default, $name, false ) : apply_filters( 'option_' . $name, $raw[0], $name );
}
function stub_write_option( $name, $value, $autoload ) {
	global $wpdb;
	$st = $wpdb->pdo->prepare( 'INSERT INTO wp_options (option_name, option_value, autoload) VALUES (?, ?, ?) ON CONFLICT(option_name) DO UPDATE SET option_value = excluded.option_value' );
	$st->execute( array( $name, (string) maybe_serialize( $value ), false === $autoload ? 'no' : 'yes' ) );
}
function add_option( $name, $value = '', $deprecated = '', $autoload = null ) {
	if ( null !== stub_raw_option( $name ) ) {
		return false;
	}
	$value = apply_filters( 'sanitize_option_' . $name, $value, $name, $value );
	stub_write_option( $name, $value, $autoload );
	do_action( 'add_option_' . $name, $name, $value );
	do_action( 'added_option', $name, $value );
	return true;
}
function update_option( $name, $value, $autoload = null ) {
	$old   = get_option( $name );
	$value = apply_filters( 'sanitize_option_' . $name, $value, $name, $value );
	$value = apply_filters( 'pre_update_option_' . $name, $value, $old, $name );
	if ( $value === $old || maybe_serialize( $value ) === maybe_serialize( $old ) ) {
		return false;
	}
	if ( null === stub_raw_option( $name ) ) {
		stub_write_option( $name, $value, $autoload );
		do_action( 'add_option_' . $name, $name, $value );
		do_action( 'added_option', $name, $value );
		return true;
	}
	stub_write_option( $name, $value, $autoload );
	do_action( 'update_option_' . $name, $old, $value, $name );
	do_action( 'updated_option', $name, $old, $value );
	return true;
}
function delete_option( $name ) {
	global $wpdb;
	return (bool) $wpdb->pdo->exec( 'DELETE FROM wp_options WHERE option_name = ' . $wpdb->pdo->quote( $name ) );
}
function get_transient( $name ) {
	$timeout = stub_raw_option( '_transient_timeout_' . $name );
	if ( null !== $timeout && (int) $timeout[0] < time() ) {
		delete_transient( $name );
		return false;
	}
	$raw = stub_raw_option( '_transient_' . $name );
	return null === $raw ? false : $raw[0];
}
function set_transient( $name, $value, $ttl = 0 ) {
	stub_write_option( '_transient_' . $name, $value, false );
	if ( $ttl > 0 ) {
		stub_write_option( '_transient_timeout_' . $name, time() + (int) $ttl, false );
	}
	return true;
}
function delete_transient( $name ) {
	delete_option( '_transient_timeout_' . $name );
	return delete_option( '_transient_' . $name );
}
function wp_cache_get( $key, $group = '' ) {
	return $GLOBALS['stub_cache'][ $group ][ $key ] ?? false;
}
function wp_cache_set( $key, $value, $group = '', $ttl = 0 ) {
	$GLOBALS['stub_cache'][ $group ][ $key ] = $value;
	return true;
}
function wp_cache_delete( $key, $group = '' ) {
	unset( $GLOBALS['stub_cache'][ $group ][ $key ] );
	return true;
}
function register_setting( $group, $name, $args = array() ) {
	if ( is_array( $args ) && isset( $args['sanitize_callback'] ) ) {
		add_filter( 'sanitize_option_' . $name, $args['sanitize_callback'] );
	}
}
function add_settings_error( $setting, $code, $message, $type = 'error' ) {
	$GLOBALS['stub_settings_errors'][] = array( 'setting' => $setting, 'code' => $code, 'message' => $message, 'type' => $type );
}
function get_settings_errors( $setting = '' ) {
	return array_values( array_filter( $GLOBALS['stub_settings_errors'], function ( $e ) use ( $setting ) { return '' === $setting || $e['setting'] === $setting; } ) );
}
function settings_errors( $setting = '' ) {
	foreach ( get_settings_errors( $setting ) as $e ) {
		echo '<div class="notice notice-' . esc_attr( $e['type'] ) . '"><p>' . $e['message'] . '</p></div>';
	}
}

/* ---------------------------------------------------------------------------------------------------
 * Posts and post meta
 * ------------------------------------------------------------------------------------------------- */
function wp_insert_post( $data ) {
	global $wpdb;
	$wpdb->insert( $wpdb->posts, array(
		'post_title'   => (string) ( $data['post_title'] ?? '' ),
		'post_content' => (string) ( $data['post_content'] ?? '' ),
		'post_status'  => (string) ( $data['post_status'] ?? 'draft' ),
		'post_type'    => (string) ( $data['post_type'] ?? 'post' ),
	) );
	return (int) $wpdb->insert_id;
}
function get_post( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM wp_posts WHERE ID = %d', (int) $id ) );
}
function get_post_type( $id ) {
	$p = get_post( $id );
	return $p ? $p->post_type : false;
}
function get_post_status( $id ) {
	$p = get_post( $id );
	return $p ? $p->post_status : false;
}
function get_post_field( $field, $id, $context = 'display' ) {
	$p = get_post( $id );
	return $p ? (string) ( $p->$field ?? '' ) : '';
}
function get_the_title( $id ) {
	return get_post_field( 'post_title', $id );
}
function get_permalink( $id ) {
	return get_post( $id ) ? home_url( '/?p=' . (int) $id ) : false;
}
function wp_delete_post( $id, $force = false ) {
	global $wpdb;
	$wpdb->delete( $wpdb->postmeta, array( 'post_id' => (int) $id ) );
	return (bool) $wpdb->delete( $wpdb->posts, array( 'ID' => (int) $id ) );
}
function get_post_meta( $id, $key = '', $single = false ) {
	global $wpdb;
	$values = array_map( 'maybe_unserialize', $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM wp_postmeta WHERE post_id = %d AND meta_key = %s ORDER BY meta_id', (int) $id, $key ) ) );
	return $single ? ( $values ? $values[0] : '' ) : $values;
}
function update_post_meta( $id, $key, $value ) {
	global $wpdb;
	$wpdb->delete( $wpdb->postmeta, array( 'post_id' => (int) $id, 'meta_key' => $key ) );
	return (bool) $wpdb->insert( $wpdb->postmeta, array( 'post_id' => (int) $id, 'meta_key' => $key, 'meta_value' => maybe_serialize( $value ) ) );
}
function delete_post_meta( $id, $key ) {
	global $wpdb;
	return (bool) $wpdb->delete( $wpdb->postmeta, array( 'post_id' => (int) $id, 'meta_key' => $key ) );
}
function get_posts( $args = array() ) {
	global $wpdb;
	$where = array( '1 = 1' );
	if ( ! empty( $args['post_type'] ) ) {
		$where[] = $wpdb->prepare( 'p.post_type = %s', $args['post_type'] );
	}
	$status = $args['post_status'] ?? 'publish';
	if ( 'any' !== $status ) {
		$where[] = $wpdb->prepare( 'p.post_status = %s', $status );
	}
	if ( isset( $args['meta_key'] ) ) {
		$where[] = $wpdb->prepare( 'EXISTS (SELECT 1 FROM wp_postmeta m WHERE m.post_id = p.ID AND m.meta_key = %s' . ( isset( $args['meta_value'] ) ? ' AND m.meta_value = %s' : '' ) . ')', $args['meta_key'], $args['meta_value'] ?? '' );
	}
	$rows = $wpdb->get_results( 'SELECT p.* FROM wp_posts p WHERE ' . implode( ' AND ', $where ) . ' ORDER BY p.ID DESC' );
	return 'ids' === ( $args['fields'] ?? '' ) ? array_map( function ( $r ) { return (int) $r->ID; }, $rows ) : $rows;
}
function register_post_type( $type, $args = array() ) {
	$GLOBALS['stub_post_types'][ $type ] = $args;
}
function post_type_exists( $type ) {
	return isset( $GLOBALS['stub_post_types'][ $type ] );
}
function register_meta( ...$a ) {
	return true;
}
function register_post_meta( ...$a ) {
	return true;
}

/* ---------------------------------------------------------------------------------------------------
 * Users, nonces
 * ------------------------------------------------------------------------------------------------- */
function wp_set_current_user( $id ) {
	$GLOBALS['stub_user'] = (int) $id;
}
function get_current_user_id() {
	return (int) $GLOBALS['stub_user'];
}
function current_user_can( $cap ) {
	return 1 === (int) $GLOBALS['stub_user'];
}
function is_user_logged_in() {
	return $GLOBALS['stub_user'] > 0;
}
function wp_create_nonce( $action = -1 ) {
	return substr( hash( 'sha256', 'nonce|' . $action . '|' . $GLOBALS['stub_user'] ), 0, 10 );
}
function wp_verify_nonce( $nonce, $action = -1 ) {
	return is_string( $nonce ) && hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false;
}
function check_admin_referer( $action = -1, $arg = '_wpnonce' ) {
	if ( ! wp_verify_nonce( (string) ( $_REQUEST[ $arg ] ?? '' ), $action ) ) {
		throw new Stub_Exit( 'wp_die', array( 'message' => 'The link you followed has expired.', 'response' => 403 ) );
	}
	return 1;
}
function wp_nonce_url( $url, $action = -1, $name = '_wpnonce' ) {
	return add_query_arg( $name, wp_create_nonce( $action ), $url );
}
function wp_nonce_field( ...$a ) {
	return '';
}

/* ---------------------------------------------------------------------------------------------------
 * Text, URLs, small helpers
 * ------------------------------------------------------------------------------------------------- */
function __return_true() { return true; }
function __return_false() { return false; }
function __return_null() { return null; }
function __return_empty_array() { return array(); }
function __return_empty_string() { return ''; }
function __( $s, $d = null ) { return $s; }
function _e( $s, $d = null ) { echo $s; }
function esc_html__( $s, $d = null ) { return esc_html( $s ); }
function esc_html_e( $s, $d = null ) { echo esc_html( $s ); }
function esc_attr__( $s, $d = null ) { return esc_attr( $s ); }
function esc_attr_e( $s, $d = null ) { echo esc_attr( $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_js( $s ) { return addslashes( (string) $s ); }
function esc_url( $s, $protocols = null ) { return htmlspecialchars( trim( (string) $s ), ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( $s ) { return preg_match( '#^(https?://|/)#i', trim( (string) $s ) ) ? trim( (string) $s ) : ''; }
function sanitize_url( $s ) { return esc_url_raw( $s ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s ) ) ); }
function sanitize_text_field( $s ) { return is_scalar( $s ) ? trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( (string) $s ) ) ) : ''; }
function sanitize_textarea_field( $s ) { return trim( wp_strip_all_tags( (string) $s ) ); }
function sanitize_email( $s ) { return filter_var( trim( (string) $s ), FILTER_VALIDATE_EMAIL ) ? trim( (string) $s ) : ''; }
function sanitize_key( $s ) { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function is_email( $s ) { return (bool) filter_var( (string) $s, FILTER_VALIDATE_EMAIL ); }
function absint( $v ) { return abs( (int) $v ); }
function wp_unslash( $v ) { return $v; }
function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
function wp_json_encode( $v, $flags = 0, $depth = 512 ) { return json_encode( $v, $flags, $depth ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, is_array( $args ) ? $args : array() ); }
function wp_generate_password( $length = 12, $special = true, $extra = false ) { return substr( bin2hex( random_bytes( $length ) ), 0, $length ); }
function wp_hash( $s ) { return hash_hmac( 'md5', (string) $s, 'test-salt' ); }
function get_locale() { return 'en_US'; }
function determine_locale() { return 'en_US'; }
function get_bloginfo( $k = '' ) { return 'version' === $k ? '6.9' : 'Test site'; }
function is_admin() { return ! empty( $GLOBALS['stub_is_admin'] ); }
function is_ssl() { return true; }
function wp_doing_ajax() { return ! empty( $GLOBALS['stub_ajax'] ); }
function current_time( $type, $gmt = 0 ) { return 'timestamp' === $type ? time() : gmdate( 'mysql' === $type ? 'Y-m-d H:i:s' : $type ); }
function human_time_diff( $from, $to = 0 ) { return max( 1, (int) round( abs( $to - $from ) / 60 ) ) . ' mins'; }
function _doing_it_wrong( $function, $message, $version ) { $GLOBALS['stub_doing_it_wrong'][] = $function . ': ' . $message; }
function home_url( $path = '' ) { return 'https://vote.test' . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) ); }
function get_home_url( $blog = null, $path = '' ) { return home_url( $path ); }
function site_url( $path = '' ) { return home_url( $path ); }
function get_site_url( $blog = null, $path = '' ) { return home_url( $path ); }
function admin_url( $path = '' ) { return 'https://vote.test/wp-admin/' . ltrim( $path, '/' ); }
function rest_url( $path = '' ) { return 'https://vote.test/wp-json/' . ltrim( $path, '/' ); }
function get_rest_url( $blog = null, $path = '' ) { return rest_url( $path ); }
function plugin_dir_path( $file ) { return rtrim( dirname( $file ), '/' ) . '/'; }
function plugin_dir_url( $file ) { return 'https://vote.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/'; }
function plugin_basename( $file ) { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function plugins_url( $path = '', $file = '' ) { return plugin_dir_url( $file ) . ltrim( $path, '/' ); }
function wp_upload_dir() { return array( 'basedir' => $GLOBALS['stub_upload_dir'], 'baseurl' => 'https://vote.test/wp-content/uploads' ); }
function wp_mkdir_p( $dir ) { return is_dir( $dir ) || mkdir( $dir, 0777, true ); }
function wp_delete_file( $file ) { if ( is_file( $file ) ) { unlink( $file ); } }
function add_query_arg( ...$a ) {
	if ( is_array( $a[0] ) ) {
		$pairs = $a[0];
		$url   = (string) ( $a[1] ?? '' );
	} else {
		$pairs = array( $a[0] => $a[1] );
		$url   = (string) ( $a[2] ?? '' );
	}
	foreach ( $pairs as $k => $v ) {
		$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
	}
	return $url;
}
/** As WordPress: a relative address or one on this site's host passes; anything else gives the fallback. */
function wp_validate_redirect( $location, $fallback = '' ) {
	$location = trim( (string) $location );
	if ( '' === $location ) {
		return $fallback;
	}
	$host = parse_url( $location, PHP_URL_HOST );
	if ( null === $host || false === $host ) {
		return '/' === $location[0] ? $location : $fallback;
	}
	return strtolower( (string) $host ) === 'vote.test' ? $location : $fallback;
}
function wp_safe_redirect( $location, $status = 302 ) { throw new Stub_Exit( 'redirect', $location ); }
function wp_redirect( $location, $status = 302 ) { throw new Stub_Exit( 'redirect', $location ); }
function status_header( $code ) { $GLOBALS['stub_status_header'] = (int) $code; }
function wp_die( $message = '', $title = '', $args = array() ) { throw new Stub_Exit( 'wp_die', array( 'message' => $message, 'response' => is_array( $args ) ? ( $args['response'] ?? 500 ) : (int) $args ) ); }
function wp_send_json_success( $data = null, $status = null ) { throw new Stub_Exit( 'json', array( 'success' => true, 'data' => $data, 'status' => $status ) ); }
function wp_send_json_error( $data = null, $status = null ) { throw new Stub_Exit( 'json', array( 'success' => false, 'data' => $data, 'status' => $status ) ); }

function register_activation_hook( $file, $cb ) { $GLOBALS['stub_activation'] = $cb; }
function register_deactivation_hook( $file, $cb ) { $GLOBALS['stub_deactivation'] = $cb; }
function flush_rewrite_rules( ...$a ) {}
function add_rewrite_endpoint( ...$a ) {}
function add_shortcode( $tag, $cb ) { $GLOBALS['stub_shortcodes'][ $tag ] = $cb; }
function shortcode_exists( $tag ) { return isset( $GLOBALS['stub_shortcodes'][ $tag ] ); }
function has_shortcode( $content, $tag ) { return false !== strpos( (string) $content, '[' . $tag ); }
function shortcode_atts( $pairs, $atts ) { return array_merge( $pairs, array_intersect_key( (array) $atts, $pairs ) ); }
function add_menu_page( ...$a ) { return 'toplevel_page_' . $a[3]; }
function add_submenu_page( ...$a ) { return 'admin_page_' . $a[4]; }
function add_meta_box( ...$a ) {}
function add_settings_section( ...$a ) {}
function add_settings_field( ...$a ) {}
function wp_enqueue_style( ...$a ) {}
function wp_enqueue_script( ...$a ) {}
function wp_register_style( ...$a ) {}
function wp_register_script( ...$a ) {}
function wp_localize_script( $handle, $name, $data ) { $GLOBALS['stub_localized'][ $name ] = $data; }
function wp_next_scheduled( $hook ) { return $GLOBALS['stub_cron'][ $hook ] ?? false; }
function wp_schedule_event( $time, $recurrence, $hook ) { $GLOBALS['stub_cron'][ $hook ] = $time; return true; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['stub_cron'][ $hook ] ); return 0; }

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $v ) {
	return $v instanceof WP_Error;
}

/* ---------------------------------------------------------------------------------------------------
 * HTTP: only what a test's pre_http_request filter answers. Nothing is ever sent.
 * ------------------------------------------------------------------------------------------------- */
function wp_remote_request( $url, $args = array() ) {
	$args = array_merge( array( 'method' => 'GET', 'headers' => array(), 'body' => null, 'timeout' => 5 ), $args );
	$pre  = apply_filters( 'pre_http_request', false, $args, $url );
	if ( false === $pre ) {
		$GLOBALS['stub_unhandled_http'][] = strtoupper( (string) $args['method'] ) . ' ' . $url;
		return new WP_Error( 'http_request_failed', 'no network in tests' );
	}
	return $pre;
}
function wp_remote_get( $url, $args = array() ) {
	return wp_remote_request( $url, array_merge( $args, array( 'method' => 'GET' ) ) );
}
function wp_remote_post( $url, $args = array() ) {
	return wp_remote_request( $url, array_merge( $args, array( 'method' => 'POST' ) ) );
}
function wp_remote_retrieve_response_code( $r ) {
	return ( is_array( $r ) && isset( $r['response']['code'] ) ) ? $r['response']['code'] : '';
}
function wp_remote_retrieve_body( $r ) {
	return ( is_array( $r ) && isset( $r['body'] ) ) ? $r['body'] : '';
}
function wp_remote_retrieve_headers( $r ) {
	return ( is_array( $r ) && isset( $r['headers'] ) && is_object( $r['headers'] ) ) ? $r['headers'] : new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() );
}
eval( 'namespace WpOrg\Requests\Utility; class CaseInsensitiveDictionary { private $d; public function __construct( array $d = array() ) { $this->d = $d; } public function getAll() { return $this->d; } }' );

/* ---------------------------------------------------------------------------------------------------
 * REST
 * ------------------------------------------------------------------------------------------------- */
class WP_REST_Request implements ArrayAccess {
	private $method;
	private $route;
	private $headers = array();
	private $body    = '';
	private $query   = array();
	public $url_params = array();
	public function __construct( $method = 'GET', $route = '' ) {
		$this->method = strtoupper( $method );
		$this->route  = $route;
	}
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
	public function set_header( $k, $v ) { $this->headers[ strtolower( str_replace( '_', '-', $k ) ) ] = $v; }
	public function get_header( $k ) { return $this->headers[ strtolower( str_replace( '_', '-', $k ) ) ] ?? null; }
	public function get_headers() { return $this->headers; }
	public function set_body( $b ) { $this->body = (string) $b; }
	public function get_body() { return $this->body; }
	public function set_query_params( $p ) { $this->query = (array) $p; }
	public function get_query_params() { return $this->query; }
	public function get_json_params() {
		if ( false === strpos( (string) $this->get_header( 'content-type' ), 'json' ) ) {
			return null;
		}
		$json = json_decode( $this->body, true );
		return is_array( $json ) ? $json : null;
	}
	public function get_params() { return array_merge( $this->query, (array) $this->get_json_params(), $this->url_params ); }
	public function get_param( $k ) { $p = $this->get_params(); return $p[ $k ] ?? null; }
	public function offsetExists( $k ): bool { return null !== $this->get_param( $k ); }
	#[\ReturnTypeWillChange]
	public function offsetGet( $k ) { return $this->get_param( $k ); }
	public function offsetSet( $k, $v ): void { $this->url_params[ $k ] = $v; }
	public function offsetUnset( $k ): void { unset( $this->url_params[ $k ] ); }
}
class WP_REST_Response {
	public $data;
	public $status;
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
	public function set_status( $s ) { $this->status = $s; }
	public function is_error() { return $this->status >= 400; }
	public function as_error() {
		if ( ! $this->is_error() ) {
			return null;
		}
		$d = is_array( $this->data ) ? $this->data : array();
		return new WP_Error( $d['code'] ?? '', $d['message'] ?? '', $d['data'] ?? array( 'status' => $this->status ) );
	}
}
function rest_ensure_response( $r ) {
	return $r instanceof WP_REST_Response ? $r : ( is_wp_error( $r ) ? stub_rest_error( $r ) : new WP_REST_Response( $r, 200 ) );
}
function stub_rest_error( WP_Error $e ) {
	$data   = $e->get_error_data();
	$status = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 500;
	return new WP_REST_Response( array( 'code' => $e->get_error_code(), 'message' => $e->get_error_message(), 'data' => $data ), $status );
}
function register_rest_route( $namespace, $route, $args = array(), $override = false ) {
	$handlers = isset( $args['callback'] ) ? array( $args ) : $args;
	$GLOBALS['stub_routes'][ '/' . trim( $namespace, '/' ) . '/' . ltrim( $route, '/' ) ] = $handlers;
	return true;
}
function rest_do_request( $request ) {
	foreach ( $GLOBALS['stub_routes'] as $pattern => $handlers ) {
		if ( ! preg_match( '@^' . $pattern . '$@i', $request->get_route(), $m ) ) {
			continue;
		}
		foreach ( $m as $k => $v ) {
			if ( is_string( $k ) ) {
				$request->url_params[ $k ] = $v;
			}
		}
		foreach ( $handlers as $handler ) {
			$methods = array_map( 'strtoupper', array_map( 'trim', is_array( $handler['methods'] ?? 'GET' ) ? $handler['methods'] : explode( ',', (string) ( $handler['methods'] ?? 'GET' ) ) ) );
			if ( ! in_array( $request->get_method(), $methods, true ) ) {
				continue;
			}
			foreach ( (array) ( $handler['args'] ?? array() ) as $name => $arg ) {
				$value = $request->get_param( $name );
				if ( null === $value && ! empty( $arg['required'] ) ) {
					return new WP_REST_Response( array( 'code' => 'rest_missing_callback_param', 'message' => 'Missing parameter(s): ' . $name ), 400 );
				}
				if ( null !== $value && isset( $arg['validate_callback'] ) && ! call_user_func( $arg['validate_callback'], $value, $request, $name ) ) {
					return new WP_REST_Response( array( 'code' => 'rest_invalid_param', 'message' => 'Invalid parameter(s): ' . $name ), 400 );
				}
			}
			if ( isset( $handler['permission_callback'] ) ) {
				$allowed = call_user_func( $handler['permission_callback'], $request );
				if ( is_wp_error( $allowed ) ) {
					return stub_rest_error( $allowed );
				}
				if ( ! $allowed ) {
					return new WP_REST_Response( array( 'code' => 'rest_forbidden', 'message' => 'Sorry, you are not allowed to do that.', 'data' => array( 'status' => 401 ) ), is_user_logged_in() ? 403 : 401 );
				}
			}
			return rest_ensure_response( call_user_func( $handler['callback'], $request ) );
		}
		return new WP_REST_Response( array( 'code' => 'rest_no_route', 'message' => 'No route was found matching the URL and request method.' ), 404 );
	}
	return new WP_REST_Response( array( 'code' => 'rest_no_route', 'message' => 'No route was found matching the URL and request method.' ), 404 );
}

/* ---------------------------------------------------------------------------------------------------
 * Test helpers shared by the tests that run here
 * ------------------------------------------------------------------------------------------------- */

/** A fake HTTP answer in the shape WordPress returns. */
function stub_http_response( int $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}

/** Every line of the plugin's log files written so far (coinsnap-core's logger writes below the upload dir). */
function stub_log_lines(): string {
	$out = '';
	if ( is_dir( $GLOBALS['stub_upload_dir'] ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $GLOBALS['stub_upload_dir'], FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() && false !== strpos( $f->getFilename(), '.log' ) ) {
				$out .= file_get_contents( $f->getPathname() );
			}
		}
	}
	return $out;
}

/** Load the plugin as WordPress does on a site where it is active. */
function stub_boot(): void {
	if ( ! empty( $GLOBALS['stub_legacy_core'] ) ) {
		// Another plugin's coinsnap-core 1.0.0 was included first and one of its classes is already loaded.
		// The constants the old bootstrap defined (names put together here: tests/core-bundle-test.php
		// checks that no file of the plugin reads them).
		foreach ( array( 'VERSION' => '1.0.0', 'PLUGIN_FILE' => '/tmp/aaa-old-core/core/coinsnap-core.php', 'PLUGIN_DIR' => '/tmp/aaa-old-core/core/', 'PLUGIN_URL' => 'https://vote.test/wp-content/plugins/aaa-old-core/core/' ) as $stub_name => $stub_value ) {
			define( 'COINSNAP_CORE_' . $stub_name, $stub_value );
		}
		eval( 'namespace CoinsnapCore; class PluginInstance { public function __construct( array $c ) {} }' );
	}
	require_once dirname( __DIR__ ) . '/coinsnap-bitcoin-voting.php';
	if ( empty( $GLOBALS['stub_skip_activation'] ) && isset( $GLOBALS['stub_activation'] ) ) {
		call_user_func( $GLOBALS['stub_activation'] );
	}
	do_action( 'plugins_loaded' );
	do_action( 'init' );
	do_action( 'rest_api_init' );
}

register_shutdown_function( function () {
	$dir = $GLOBALS['stub_upload_dir'];
	if ( is_dir( $dir ) && 0 === strpos( $dir, sys_get_temp_dir() ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
		}
		rmdir( $dir );
	}
} );

if ( empty( $GLOBALS['stub_no_boot'] ) ) {
	stub_boot();
}
