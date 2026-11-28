<?php
/**
 * Tests that two connections queueing the same message at once end with one row and one waiting job
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Tests\Support\ChildProcessProbe;
use SEOCart\Tests\Support\Notification\NotificationTestCase;
use SEOCart\Tests\Support\RunningProbe;
use SEOCart\Tests\Support\SecondConnection;

/**
 * The keyed insert under contention: while connection B holds the row of a message in an open transaction, a process of its own queues the same message and waits on B's key; once B commits, it answers B's row, and the test's own queue does too.
 *
 * Planted violation: in MysqlMessageLog::INSERT, drop `ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID( id )`.
 * The waiting process then fails on the duplicate key once B commits.
 *
 * @since 0.2.0
 *
 * @group concurrency
 */
final class DecisionConcurrencyTest extends NotificationTestCase {

	/**
	 * How long the probe may take to boot and reach its insert, in milliseconds.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const PROBE_WAIT_MS = 30000;

	/**
	 * Tests that a message queued by two connections at once is one row and one waiting job.
	 *
	 * @since 0.2.0
	 */
	public function test_two_connections_queueing_one_message_record_one_row_and_one_job(): void {
		$table      = $this->db->table( NotificationTables::LOG );
		$occurredAt = '2026-11-28 12:00:00.000000';
		$b          = $this->secondConnection();

		$b->query( 'START TRANSACTION' );
		$b->query( sprintf( "INSERT INTO `%s` ( uuid, message_key, source_key, order_id, created_at, expires_at ) VALUES ( '018f4e2a-7b3c-7d1e-9a2b-0000000000b1', '%s', 'outbox:991', 42, UTC_TIMESTAMP(6), '2026-12-01 12:00:00.000000' )", $table, MessageCatalogue::ORDER_RECEIVED ) );

		$probe = ChildProcessProbe::start(
			dirname( __DIR__, 2 ) . '/Support/Notification/notification-probe.php',
			array(
				'queue',
				base64_encode(
					(string) wp_json_encode(
						array(
							'message_key' => MessageCatalogue::ORDER_RECEIVED,
							'order_id'    => 42,
							'source_key'  => 'outbox:991',
							'occurred_at' => $occurredAt,
						)
					)
				),
			)
		);

		$this->awaitInsertWaiting( $probe, $b, $table );

		$b->query( 'COMMIT' );

		$report = $probe->finish();
		$rows   = $this->messageRows();

		$this->assertCount( 1, $rows, 'One row for the message.' );
		$this->assertSame( (int) $rows[0]['id'], $report['id'] ?? null, 'The waiting process answers the row the first one wrote: ' . (string) wp_json_encode( $report ) );
		$this->assertSame( '018f4e2a-7b3c-7d1e-9a2b-0000000000b1', $rows[0]['uuid'] );

		$again = $this->kernel->get( Notifications::class )->queue( MessageCatalogue::all()[0], new MessageSubject( 42 ), 'outbox:991', new \DateTimeImmutable( $occurredAt, new \DateTimeZone( 'UTC' ) ), null );

		$this->assertSame( (int) $rows[0]['id'], $again );
		$this->assertCount( 1, $this->messageRows() );
		$this->assertSame( array( 'notification:' . $rows[0]['id'] ), $this->waitingSends(), 'One waiting job for the message.' );
	}

	/**
	 * Returns once the server shows the probe's insert into the record of messages waiting on a lock, and fails the test otherwise.
	 *
	 * The probe's statement is looked for among every thread of the MySQL user but B's, by its
	 * start, in the state an insert waiting on a row lock shows. Between two looks it waits on the
	 * probe's output, never on a pause; a probe that ends first was never blocked.
	 *
	 * @since 0.2.0
	 *
	 * @param RunningProbe     $probe The probe.
	 * @param SecondConnection $b     Connection B, which holds the lock.
	 * @param string           $table The record's full name.
	 */
	private function awaitInsertWaiting( RunningProbe $probe, SecondConnection $b, string $table ): void {
		$observer = $this->secondConnection();
		$deadline = hrtime( true ) + self::PROBE_WAIT_MS * 1000000;
		$query    = sprintf( "SELECT ID, STATE FROM information_schema.PROCESSLIST WHERE ID <> %d AND COMMAND = 'Query' AND INFO LIKE 'INSERT INTO `%s` %%'", $b->threadId(), $table );

		while ( true ) {
			$row = $observer->fetchRow( $query );

			if ( null !== $row && 0 === strcasecmp( 'update', (string) $row['STATE'] ) ) {
				return;
			}

			if ( $probe->watch( 100 ) ) {
				$this->fail( sprintf( "The probe ended before its insert waited on B's lock.\nIts report: %s\nIts output:\n%s", $probe->reportSoFar(), $probe->output() ) );
			}

			if ( hrtime( true ) >= $deadline ) {
				$this->fail( sprintf( 'The probe\'s insert did not wait on B\'s lock within %d ms; last seen: %s.', self::PROBE_WAIT_MS, (string) wp_json_encode( $row ) ) );
			}
		}
	}
}
