<?php
// Rental Booking for WooCommerce — licensed under the GNU General Public License v2 or later.
// See LICENSE for the full license text.

/**
 * Slice B — Plain-PHP test runner (no PHPUnit, no WordPress).
 *
 * Usage: php tests/run-tests.php
 * Exits 0 only when every assertion passes.
 *
 * The runner defines ABSPATH, stubs the one WP function the pure files
 * need (__()), provides a fake $wpdb for the availability tests, loads the
 * pricing + availability files, then runs the test files in tests/.
 */

// ---------------------------------------------------------------------------
// Bootstrap
// ---------------------------------------------------------------------------

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

// Stub the WP i18n function used by rbfw_validate_dates() messages.
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

// Stub current_time() (used by rbfw_create_booking()).
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type ) {
		return '2026-12-07 02:30:00';
	}
}

// ---------------------------------------------------------------------------
// Fake $wpdb — simulates the bookings table for availability tests.
// ---------------------------------------------------------------------------

class RBFW_Fake_Wpdb {
	public $prefix = 'wp_';

	/** @var object[] Canned booking rows: id, product_id, start_date, end_date, status. */
	public static $rows = array();

	/** @var array|null Last row passed to insert(). */
	public static $last_insert = null;

	/** @var int Fake auto-increment value returned as insert_id. */
	public $insert_id = 0;

	public $last_query = '';

	/**
	 * Minimal $wpdb->insert(): records the row and pretends it succeeded.
	 */
	public function insert( $table, $data, $format = null ) {
		self::$last_insert = $data;
		$this->insert_id   = 42;
		return 1;
	}

	/**
	 * Minimal $wpdb->prepare(): replaces %d / %s placeholders in order.
	 */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[ds]/',
			function ( $m ) use ( $args, &$i ) {
				$v = $args[ $i++ ];
				return ( '%d' === $m[0] ) ? (int) $v : "'" . addslashes( (string) $v ) . "'";
			},
			$query
		);
	}

	/**
	 * Return canned rows, filtered the way the real query would:
	 * by product_id from the prepared query, by id = / id != when the
	 * query carries one, and — only when the query has a "status IN"
	 * clause (the availability queries) — by blocking status only.
	 * Plain rbfw_get_bookings() queries without a status clause return
	 * every matching row regardless of status.
	 */
	public function get_results( $query ) {
		$this->last_query = $query;
		$product_id       = 0;
		if ( preg_match( '/product_id\s*=\s*(\d+)/', $query, $m ) ) {
			$product_id = (int) $m[1];
		}
		$id_equals = null;
		if ( preg_match( '/\bid\s*=\s*(\d+)/', $query, $m ) ) {
			$id_equals = (int) $m[1];
		}
		$id_not_equals = null;
		if ( preg_match( '/\bid\s*!=\s*(\d+)/', $query, $m ) ) {
			$id_not_equals = (int) $m[1];
		}
		$filter_blocking_only = false !== strpos( $query, 'status IN' );
		$out = array();
		foreach ( self::$rows as $row ) {
			if ( $product_id > 0 && (int) $row->product_id !== $product_id ) {
				continue;
			}
			if ( null !== $id_equals && (int) ( $row->id ?? 0 ) !== $id_equals ) {
				continue;
			}
			if ( null !== $id_not_equals && (int) ( $row->id ?? 0 ) === $id_not_equals ) {
				continue;
			}
			// Mirror the availability query's status filter: only blocking statuses.
			if ( $filter_blocking_only && ! in_array( $row->status, array( 'confirmed', 'paid', 'processing' ), true ) ) {
				continue;
			}
			$out[] = $row;
		}
		// Mirror the real query's ORDER BY start_date ASC.
		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a->start_date, $b->start_date );
			}
		);
		return $out;
	}
}

/**
 * Fake $wpdb whose get_results() fails, to test fail-closed behaviour.
 */
class RBFW_Failing_Wpdb extends RBFW_Fake_Wpdb {
	public function get_results( $query ) {
		$this->last_query = $query;
		return false;
	}
}

$GLOBALS['wpdb'] = new RBFW_Fake_Wpdb();

// ---------------------------------------------------------------------------
// Load the code under test (pure files only — no WordPress needed).
// ---------------------------------------------------------------------------

require_once ABSPATH . 'includes/rbfw-pricing.php';
require_once ABSPATH . 'includes/rbfw-availability.php';
require_once ABSPATH . 'includes/rbfw-bookings-table.php';

// ---------------------------------------------------------------------------
// Tiny assertion harness.
// ---------------------------------------------------------------------------

$RBFW_RESULTS = array(
	'passed'   => 0,
	'failed'   => 0,
	'failures' => array(),
);

/**
 * Run one named test case.
 *
 * @param string   $name Test name.
 * @param callable $fn   Test body; calls rbfw_assert*().
 */
function rbfw_it( $name, $fn ) {
	global $RBFW_RESULTS;
	$before = $RBFW_RESULTS['failed'];
	try {
		$fn();
	} catch ( Throwable $e ) {
		$RBFW_RESULTS['failed']++;
		$RBFW_RESULTS['failures'][] = $name . ' — EXCEPTION: ' . $e->getMessage();
		echo 'FAIL: ' . $name . ' — EXCEPTION: ' . $e->getMessage() . PHP_EOL;
		return;
	}
	if ( $RBFW_RESULTS['failed'] === $before ) {
		$RBFW_RESULTS['passed']++;
		echo 'PASS: ' . $name . PHP_EOL;
	} else {
		echo 'FAIL: ' . $name . PHP_EOL;
	}
}

/**
 * Assert a condition is true.
 */
function rbfw_assert( $condition, $label ) {
	global $RBFW_RESULTS;
	if ( $condition ) {
		$RBFW_RESULTS['passed']++;
	} else {
		$RBFW_RESULTS['failed']++;
		$RBFW_RESULTS['failures'][] = $label . ' — expected true, got false';
		echo '  FAIL: ' . $label . PHP_EOL;
	}
}

/**
 * Assert strict equality (===).
 */
function rbfw_assert_same( $actual, $expected, $label ) {
	global $RBFW_RESULTS;
	if ( $actual === $expected ) {
		$RBFW_RESULTS['passed']++;
	} else {
		$RBFW_RESULTS['failed']++;
		$RBFW_RESULTS['failures'][] = $label . ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true );
		echo '  FAIL: ' . $label . ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . PHP_EOL;
	}
}

// ---------------------------------------------------------------------------
// Test files.
// ---------------------------------------------------------------------------

require_once __DIR__ . '/test-pricing.php';
require_once __DIR__ . '/test-availability.php';
require_once __DIR__ . '/test-bookings-table.php';

// ---------------------------------------------------------------------------
// Summary.
// ---------------------------------------------------------------------------

$total = $RBFW_RESULTS['passed'] + $RBFW_RESULTS['failed'];
echo PHP_EOL;
echo '----------------------------------------' . PHP_EOL;
echo 'Assertions: ' . $total . ' | Passed: ' . $RBFW_RESULTS['passed'] . ' | Failed: ' . $RBFW_RESULTS['failed'] . PHP_EOL;
if ( ! empty( $RBFW_RESULTS['failures'] ) ) {
	echo 'Failures:' . PHP_EOL;
	foreach ( $RBFW_RESULTS['failures'] as $failure ) {
		echo '  - ' . $failure . PHP_EOL;
	}
}
echo '----------------------------------------' . PHP_EOL;

exit( $RBFW_RESULTS['failed'] > 0 ? 1 : 0 );
