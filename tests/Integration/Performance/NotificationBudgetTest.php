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

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\MessageDecider;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Platform\Jobs\JobQueue;
use SEOCart\Tests\Support\Jobs\PluginActions;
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
	 * A decision's enqueue of its two sends, the job queue's own statements and Action Scheduler's, cold and warm: cold reads the group once more.
	 *
	 * @since 0.2.0
	 *
	 * @var array{cold: int, warm: int}
	 */
	private const DECISION_QUEUE = array(
		'cold' => 11,
		'warm' => 10,
	);

	/**
	 * The most plugin statements one send of a message may cost.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const SEND_CEILING = 16;

	/**
	 * A send of each message, cold (a new process) and warm (the same process's second send of that message): its plugin statements in all.
	 *
	 * Each counts one read of the boot record, the mailer's Safe Mode, which it reads afresh at every
	 * send so that a run under way stops sending as soon as Safe Mode begins.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, int>
	 */
	private const SEND = array(
		'order_received cold'  => 12,
		'order_received warm'  => 11,
		'staff_new_order cold' => 14,
		'staff_new_order warm' => 12,
	);

	/**
	 * Tests that a decision costs the settings read once per process and, per message, one insert in its own transaction, with the queue's statements beside.
	 *
	 * @since 0.2.0
	 */
	public function test_a_decision_costs_the_settings_once_and_one_insert_per_message(): void {
		self::ensureJobGroup();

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
		$this->assertSame( self::DECISION_QUEUE['cold'], count( $coldSteps['queue'] ?? array() ), 'A cold decision\'s queue statements moved.' );
		$this->assertSame( self::DECISION_QUEUE['warm'], count( $warmSteps['queue'] ?? array() ), 'A warm decision\'s queue statements moved.' );
		$this->assertSame( array(), $coldSteps['other'] ?? array(), 'A decision sent a statement of no known step.' );
	}

	/**
	 * Tests that a send of each message costs its measured statements, cold and warm, by step, and never more than SEND_CEILING.
	 *
	 * Cold is a new process with an empty object cache; warm is the same process's send of the same
	 * message of a second order. The mail goes to WordPress's mock mailer.
	 *
	 * @since 0.2.0
	 */
	public function test_a_send_of_each_message_costs_its_measured_statements(): void {
		$orders = array( $this->placeCartA( 'attempt-1' ), $this->placeCartA( 'attempt-2' ) );
		$rows   = array();

		foreach ( MessageCatalogue::all() as $definition ) {
			foreach ( $orders as $index => $order ) {
				$rows[ $definition->key ][ $index ] = $this->kernel->get( Notifications::class )->queue( $definition, new MessageSubject( $order['id'] ), 'outbox:' . ( 500 + $order['id'] ), $this->databaseNow(), null );
			}
		}

		PluginActions::purge();
		reset_phpmailer_instance();

		$measured = array();
		$report   = '';

		foreach ( MessageCatalogue::all() as $definition ) {
			wp_cache_flush();
			$this->freshPlacement();

			$sender = $this->kernel->get( SendMessage::class );

			foreach ( array(
				'cold' => 0,
				'warm' => 1,
			) as $mode => $index ) {
				$id    = $rows[ $definition->key ][ $index ];
				$steps = $this->steps( static fn() => $sender->handle( array( 'id' => $id ) ) );
				$name  = $definition->key . ' ' . $mode;

				$measured[ $name ] = array_sum( array_map( 'count', array_diff_key( $steps, array( 'queue' => true ) ) ) );
				$report           .= self::report( 'Sending ' . $name, $steps );

				$this->assertSame( array(), $steps['other'] ?? array(), $name . ' sent a statement of no known step.' );
			}
		}

		fwrite( STDOUT, $report );

		$this->assertCount( 4, tests_retrieve_phpmailer_instance()->mock_sent, 'Every send sent its mail.' );
		$this->assertSame( self::SEND, $measured, 'A send\'s plugin statements moved.' );
		$this->assertLessThanOrEqual( self::SEND_CEILING, max( $measured ), 'A send costs more than its ceiling.' );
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
			return match ( true ) {
				str_starts_with( $query, 'INSERT' )                   => 'record',
				str_contains( $query, "SET status = 'sending'" )      => 'claim',
				str_starts_with( $query, 'SELECT' )                   => 'row',
				default                                               => 'close',
			};
		}

		if ( str_contains( $query, 'fulfilment_location_id' ) || str_contains( $query, 'seocart_locations' ) ) {
			return 'location';
		}

		if ( str_contains( $query, 'seocart_order_field_values' ) ) {
			return 'field values';
		}

		if ( 1 === preg_match( '/seocart_(orders|order_lines|order_line_options|order_addresses|order_totals|order_tax_components|order_adjustments)`/', $query ) ) {
			return 'order';
		}

		if ( str_contains( $query, 'seocart_payment_intents' ) ) {
			return 'method';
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

	/**
	 * Creates the plugin's job group when the site has none yet, as the first job a site ever queues does, so a decision is measured on a store that has queued a job before.
	 *
	 * Whether an earlier test left the group in place depends on the order the suite runs in; the
	 * pin does not.
	 *
	 * @since 0.2.0
	 */
	private static function ensureJobGroup(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'actionscheduler_groups';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test plants the job library's own group row.
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE slug = %s', $table, JobQueue::GROUP ) ) ) {
			$wpdb->insert( $table, array( 'slug' => JobQueue::GROUP ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the same.
		}
	}
}
