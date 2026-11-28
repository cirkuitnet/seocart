<?php
/**
 * Tests what deciding an accepted order's messages costs, statement by statement, cold and warm
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Performance;

use SEOCart\Notification\Application\MessageDecider;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The measurements are printed for the report.

/**
 * The plugin's statements of a decision, by step, pinned as measured on both servers.
 *
 * A decision is the listener's work when an order-placed event is delivered: the notification
 * settings, read once per site in a process (one statement cold, none warm), then for each of the
 * two messages one insert in a transaction of its own (retried on a deadlock), and the keyed
 * enqueue of its send. The enqueue's statements are the job queue's and Action Scheduler's,
 * printed beside the plugin's and pinned apart. Each step is printed with its statements, so a
 * run on each server shows what it cost.
 *
 * @since 0.2.0
 *
 * @group performance
 */
final class NotificationBudgetTest extends NotificationTestCase {

	/**
	 * A cold decision: the plugin's statements by step.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, int>
	 */
	private const DECISION_COLD = array(
		'settings'    => 1,
		'record'      => 2,
		'transaction' => 8,
	);

	/**
	 * A warm decision, in a process that has read the settings already.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, int>
	 */
	private const DECISION_WARM = array(
		'settings'    => 0,
		'record'      => 2,
		'transaction' => 8,
	);

	/**
	 * A decision's enqueue of its two sends, the job queue's own statements, cold and warm alike.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const DECISION_QUEUE = 10;

	/**
	 * Tests that a decision costs the settings read once per process and, per message, one insert in its own transaction, with the queue's statements beside.
	 *
	 * @since 0.2.0
	 */
	public function test_a_decision_costs_the_settings_once_and_one_insert_per_message(): void {
		$first  = $this->placeCartA( 'attempt-1' );
		$second = $this->placeCartA( 'attempt-2' );
		$cold   = $this->storedPlacement( $first['uuid'] );
		$warm   = $this->storedPlacement( $second['uuid'] );

		$this->assertNotNull( $cold );
		$this->assertNotNull( $warm );

		wp_cache_flush();

		$this->freshPlacement();

		$decider = $this->kernel->get( MessageDecider::class );

		$coldSteps = $this->steps( static fn() => $decider->on( $cold['event'], $cold['envelope'] ) );
		$warmSteps = $this->steps( static fn() => $decider->on( $warm['event'], $warm['envelope'] ) );

		fwrite( STDOUT, self::report( 'Deciding the messages of an accepted order, cold', $coldSteps ) . self::report( 'Deciding the messages of an accepted order, warm', $warmSteps ) );

		$this->assertCount( 4, $this->messageRows(), 'Both orders decided their two messages.' );
		$this->assertSame( self::DECISION_COLD, self::counts( $coldSteps, array_keys( self::DECISION_COLD ) ), 'A cold decision\'s plugin statements moved.' );
		$this->assertSame( self::DECISION_WARM, self::counts( $warmSteps, array_keys( self::DECISION_WARM ) ), 'A warm decision\'s plugin statements moved.' );
		$this->assertSame( self::DECISION_QUEUE, count( $coldSteps['queue'] ?? array() ), 'A cold decision\'s queue statements moved.' );
		$this->assertSame( self::DECISION_QUEUE, count( $warmSteps['queue'] ?? array() ), 'A warm decision\'s queue statements moved.' );
		$this->assertSame( array(), $coldSteps['other'] ?? array(), 'A decision sent a statement of no known step.' );
	}

	/**
	 * Runs work and returns the statements it sent, by step.
	 *
	 * @since 0.2.0
	 *
	 * @param callable $work The work.
	 * @return array<string, list<string>> The statements of each step.
	 */
	private function steps( callable $work ): array {
		$steps  = array();
		$listen = static function ( string $query ) use ( &$steps ): string {
			$steps[ self::stepOf( $query ) ][] = $query;

			return $query;
		};

		add_filter( 'query', $listen );

		try {
			$work();
		} finally {
			remove_filter( 'query', $listen );
		}

		return $steps;
	}

	/**
	 * Names the step a statement belongs to.
	 *
	 * @since 0.2.0
	 *
	 * @param string $query The statement.
	 * @return string The step.
	 */
	private static function stepOf( string $query ): string {
		if ( 1 === preg_match( '/^(START TRANSACTION|SAVEPOINT|RELEASE SAVEPOINT|COMMIT|ROLLBACK)\b/', $query ) ) {
			return 'transaction';
		}

		if ( str_contains( $query, 'seocart_notification_log' ) ) {
			return 'record';
		}

		if ( str_contains( $query, '_options' ) ) {
			return 'settings';
		}

		if ( 1 === preg_match( '/actionscheduler_|GET_LOCK|RELEASE_LOCK|IS_USED_LOCK|seocart_locks/', $query ) ) {
			return 'queue';
		}

		return 'other';
	}

	/**
	 * Counts the statements of some steps.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, list<string>> $steps The statements of each step.
	 * @param string[]                    $names The steps to count, in order.
	 * @return array<string, int> The counts.
	 */
	private static function counts( array $steps, array $names ): array {
		$counts = array();

		foreach ( $names as $name ) {
			$counts[ $name ] = count( $steps[ $name ] ?? array() );
		}

		return $counts;
	}

	/**
	 * Writes a measurement as a table of steps, then each statement.
	 *
	 * @since 0.2.0
	 *
	 * @param string                      $title What was measured.
	 * @param array<string, list<string>> $steps The statements of each step.
	 * @return string The table.
	 */
	private static function report( string $title, array $steps ): string {
		global $wpdb;

		$total = array_sum( array_map( 'count', $steps ) );
		$lines = array( '', sprintf( '%s on %s: %d statements.', $title, $wpdb->db_server_info(), $total ) );

		foreach ( $steps as $step => $statements ) {
			$lines[] = sprintf( '    %-12s %d', $step, count( $statements ) );
		}

		foreach ( $steps as $step => $statements ) {
			foreach ( $statements as $statement ) {
				$lines[] = sprintf( '  [%s] %s', $step, substr( (string) preg_replace( '/\s+/', ' ', $statement ), 0, 150 ) );
			}
		}

		return implode( "\n", $lines ) . "\n";
	}
}
