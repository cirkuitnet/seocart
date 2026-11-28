<?php
/**
 * Tests that every read of the notification module, and the payment module's read of an order's gateway, keeps the query-plan rule
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Performance;

use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Payment\Infrastructure\MysqlPaymentRepository;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\DataRegistry\OwnedData;
use SEOCart\Support\SystemClock;
use SEOCart\Support\SystemIdGenerator;
use SEOCart\Tests\Support\Notification\NotificationTestCase;
use SEOCart\Tests\Support\QueryPlan\PlanRecorder;
use SEOCart\Tests\Support\QueryPlan\QueryPlan;
use SEOCart\Tests\Support\QueryPlan\ReadInventory;
use SEOCart\Tests\Support\QueryPlan\Statement;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The plans are printed for the report.

/**
 * The record of messages seeded past the size the rule judges, every SELECT the module's source writes sent through a recording connection, each judged by QueryPlan, and the module's reads held to what its source writes, both ways.
 *
 * It belongs to the `performance` group but runs only when SEOCART_QUERY_PLANS is 1, as
 * `composer test:query-plans` sets it. The seeded rows go with the table after the test.
 *
 * Planted violations, each shown red and removed:
 *
 * - write doctor's count of lapsed leases without its status (MysqlMessageLog::LAPSED_COUNT,
 *   `WHERE claimed_at < …`): no key serves it, and the rule names it. The sweep's read written so
 *   is not one the rule names: under its `ORDER BY created_at LIMIT` the server walks the
 *   `created_at` key and estimates no more rows than the limit, so RecoverMessagesTest catches it;
 * - add a SELECT to MysqlMessageLog that exercise() does not send: the inventory names it.
 *
 * @since 0.2.0
 *
 * @group performance
 */
final class NotificationQueryPlanTest extends NotificationTestCase {

	/**
	 * The environment variable that turns the run on.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const SWITCH = 'SEOCART_QUERY_PLANS';

	/**
	 * How many rows the record is seeded with: past QueryPlan::LARGE_TABLE.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const SEEDED = 12000;

	/**
	 * Skips the test unless the run is switched on.
	 *
	 * @since 0.2.0
	 */
	public function set_up(): void {
		parent::set_up();

		if ( '1' !== getenv( self::SWITCH ) ) {
			$this->markTestSkipped( 'The query-plan run seeds the record of messages; run it with `composer test:query-plans`.' );
		}
	}

	/**
	 * Tests that every SELECT of the module and the gateway read keep the rule, and that the module's reads are exactly what its source writes.
	 *
	 * @since 0.2.0
	 */
	public function test_every_select_of_the_module_keeps_the_query_plan_rule(): void {
		global $wpdb;

		$this->seed();

		$recorder = PlanRecorder::open();

		try {
			$this->exercise( new Database( $recorder, true, $this->reporter() ) );
		} finally {
			$recorder->close();
		}

		$counts  = array();
		$counter = static function ( string $table ) use ( $wpdb, &$counts ): int {
			$counts[ $table ] ??= (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the rule weighs a plan by its table's size.

			return $counts[ $table ];
		};

		$report   = array();
		$breaking = array();
		$sent     = $recorder->statements();

		foreach ( $sent as $statement ) {
			$plan    = QueryPlan::explain( $wpdb, $statement, $counter );
			$verdict = array() === $plan->breaches ? 'ok' : 'BREAKS THE RULE';

			if ( array() !== $plan->breaches ) {
				$breaking = array_merge( $breaking, $plan->lines( $verdict ) );
			}

			$report = array_merge( $report, $plan->lines( $verdict ) );
		}

		fwrite( STDOUT, sprintf( "\nThe plans of the %d SELECTs of the notification module and the gateway read on %s, the record seeded with %d rows:\n%s\n", count( $sent ), $this->db->server()->label(), self::SEEDED, implode( "\n", $report ) ) );

		$this->assertGreaterThanOrEqual( QueryPlan::LARGE_TABLE, $counter( $this->db->table( NotificationTables::LOG ) ), 'The record is too small for its reads to be judged.' );
		$this->assertSame( array(), $this->inventoryGaps( $recorder->allSent() ), 'The run and the reads src/Notification writes differ. Send each read in exercise(), so its plan is judged; a read of the record belongs in its source.' );
		$this->assertSame( array(), $breaking, "These SELECTs break the query-plan rule:\n" . implode( "\n", $breaking ) );
	}

	/**
	 * Sends every read of the module, and the gateway read, through the recording connection.
	 *
	 * @since 0.2.0
	 *
	 * @param Database $db The Database over the recorder.
	 */
	private function exercise( Database $db ): void {
		$log = new MysqlMessageLog( $db );

		$log->row( 5000 );
		$log->toWake( 300, 3900, 100 );
		$log->failedLately( 7 );
		$log->waiting( 900, 1000 );
		$log->lapsedLeases();
		$log->waitingCount();

		( new MysqlPaymentRepository( $db, new SystemIdGenerator( new SystemClock() ) ) )->gatewayOf( 42 );
	}

	/**
	 * Seeds the record: most messages sent long ago, some waiting, some being sent, some failed, as a store that has run a while has them.
	 *
	 * @since 0.2.0
	 */
	private function seed(): void {
		$table = $this->db->table( NotificationTables::LOG );

		for ( $start = 0; $start < self::SEEDED; $start += 1000 ) {
			$values = array();

			for ( $n = $start; $n < $start + 1000; $n++ ) {
				$status   = 0 === $n % 97 ? 'queued' : ( 0 === $n % 89 ? 'sending' : ( 0 === $n % 83 ? 'failed' : 'sent' ) );
				$values[] = sprintf( "( '%s', 'order_received', 'seed:%d', %d, '%s', 1, UTC_TIMESTAMP(6) - INTERVAL %d MINUTE, UTC_TIMESTAMP(6) + INTERVAL 1 DAY, UTC_TIMESTAMP(6) - INTERVAL %d MINUTE )", wp_generate_uuid4(), $n, $n + 1, $status, self::SEEDED - $n, self::SEEDED - $n );
			}

			$this->db->execute( 'INSERT INTO %i ( uuid, message_key, source_key, order_id, status, attempts, created_at, expires_at, claimed_at ) VALUES ' . implode( ', ', $values ), $table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the test's own literals.
		}

		$this->db->execute( 'ANALYZE TABLE %i', $table );
	}

	/**
	 * Compares the SELECTs src/Notification writes with those the run sent, both ways.
	 *
	 * @since 0.2.0
	 *
	 * @param Statement[] $sent Every SELECT the run sent.
	 * @return list<string> One line per read not sent, and per read of the module's tables from outside its source.
	 *
	 * @phpstan-param list<Statement> $sent
	 */
	private function inventoryGaps( array $sent ): array {
		$heads  = ReadInventory::of( dirname( __DIR__, 3 ) . '/src/Notification' );
		$tables = array();
		$gaps   = array();

		foreach ( OwnedData::registry()->tables() as $table ) {
			if ( 'Notification' === $table->module() ) {
				$tables[] = $this->db->table( $table->name() );
			}
		}

		$this->assertNotSame( array(), $heads, 'The inventory read no SELECT of src/Notification, so it would prove nothing.' );

		foreach ( ReadInventory::unsent( $heads, $sent ) as $read ) {
			$gaps[] = "not sent: {$read}";
		}

		foreach ( ReadInventory::unknown( $heads, $sent, $tables ) as $read ) {
			$gaps[] = "sent from outside src/Notification: {$read}";
		}

		return $gaps;
	}
}
