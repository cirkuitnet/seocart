<?php
/**
 * Tests doctor's check of the store's messages: its three failures and its note in Safe Mode
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Notification\Infrastructure\Doctor\MessagesCheck;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Platform\Cli\Doctor\Doctor;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Doctor's output in each state is printed for the report.

/**
 * MessagesCheck over planted rows, each state on its own, with Safe Mode off and on, and in the list doctor runs.
 *
 * @since 0.2.0
 */
final class MessagesCheckTest extends NotificationTestCase {

	/**
	 * Tests that a store whose messages are all sent, or waiting within their due time, passes.
	 *
	 * @since 0.2.0
	 */
	public function test_a_store_whose_messages_flow_passes(): void {
		$this->planted( 'sent', 'created_at = UTC_TIMESTAMP(6) - INTERVAL 1 DAY' );
		$this->planted( 'queued', 'created_at = UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE' );
		$this->planted( 'queued', 'attempts = 4, created_at = UTC_TIMESTAMP(6) - INTERVAL 90 MINUTE, claimed_at = UTC_TIMESTAMP(6) - INTERVAL 61 MINUTE' );

		$result = $this->check( false )->run();

		$this->assertTrue( $result->passed, $result->summary );
	}

	/**
	 * Tests each failure on its own: a message that failed lately, one waiting past due, one sending past its lease; each says a count and an age.
	 *
	 * @since 0.2.0
	 */
	public function test_each_state_a_person_must_see_fails_the_check(): void {
		$cases = array(
			'failed'  => array( 'failed', 'error_code = \'transport_refused\', attempts = 5, created_at = UTC_TIMESTAMP(6) - INTERVAL 2 DAY', '/^1 message decided in the last 7 days ended failed; the oldest was decided \d+ seconds ago\.$/' ),
			'overdue' => array( 'queued', 'created_at = UTC_TIMESTAMP(6) - INTERVAL 20 MINUTE', '/^1 waiting message is more than 900 seconds past due; the oldest by \d+ seconds\. No runner is taking the store\'s jobs, or a runner that died still holds them until Action Scheduler\'s queue runner frees them\.$/' ),
			'lapsed'  => array( 'sending', 'attempts = 1, created_at = UTC_TIMESTAMP(6) - INTERVAL 30 MINUTE, claimed_at = UTC_TIMESTAMP(6) - INTERVAL 16 MINUTE', '/^1 message is being sent past the lease; the oldest was claimed \d+ seconds ago\. A send whose runner died is queued again only once Action Scheduler\'s queue runner, run by WP-Cron or `wp cron event run --due-now`, has marked its job failed\.$/' ),
		);

		foreach ( $cases as $name => $case ) {
			$this->db->execute( 'DELETE FROM %i', $this->db->table( NotificationTables::LOG ) );
			$this->planted( $case[0], $case[1] );

			$result = $this->check( false )->run();

			fwrite( STDOUT, sprintf( "\ndoctor, notifications, %s: %s %s\n", $name, $result->passed ? 'PASS' : 'FAIL', $result->summary ) );

			$this->assertFalse( $result->passed, $name );
			$this->assertMatchesRegularExpression( $case[2], $result->summary, $name );
			$this->assertDoesNotMatchRegularExpression( '/@|example/', $result->summary, $name . ': a finding names no one.' );
		}
	}

	/**
	 * Tests that in Safe Mode the messages waiting are a note, not a failure, while a failed message still fails.
	 *
	 * @since 0.2.0
	 */
	public function test_in_safe_mode_the_waiting_messages_are_a_note(): void {
		$this->planted( 'queued', 'created_at = UTC_TIMESTAMP(6) - INTERVAL 3 HOUR' );
		$this->planted( 'queued', 'created_at = UTC_TIMESTAMP(6) - INTERVAL 2 HOUR' );

		$result = $this->check( true )->run();

		fwrite( STDOUT, sprintf( "\ndoctor, notifications, in Safe Mode: %s %s %s\n", $result->passed ? 'PASS' : 'FAIL', $result->summary, implode( ' ', $result->findings ) ) );

		$this->assertTrue( $result->passed, $result->summary );
		$this->assertSame( array( 'Note: Safe Mode is on, so nothing is sent: 2 messages wait, sent when Safe Mode ends unless they expire first.' ), $result->findings );
		$this->assertFalse( $this->check( false )->run()->passed, 'The same messages fail the check once Safe Mode is off.' );

		$this->planted( 'failed', 'error_code = \'transport_refused\', attempts = 5, created_at = UTC_TIMESTAMP(6) - INTERVAL 1 HOUR' );

		$this->assertFalse( $this->check( true )->run()->passed, 'A failed message fails the check in Safe Mode too.' );
	}

	/**
	 * Tests that doctor, as the kernel builds it, runs the check.
	 *
	 * @since 0.2.0
	 */
	public function test_doctor_runs_the_check(): void {
		$names = array_map( static fn( $check ): string => $check->name(), $this->kernel->get( Doctor::class )->checks() );

		$this->assertContains( MessagesCheck::NAME, $names );
	}

	/**
	 * Builds the check over the test's connection.
	 *
	 * @since 0.2.0
	 *
	 * @param bool $paused Whether the store is in Safe Mode.
	 * @return MessagesCheck The check.
	 */
	private function check( bool $paused ): MessagesCheck {
		return new MessagesCheck( new MysqlMessageLog( $this->db ), static fn(): bool => $paused );
	}

	/**
	 * Plants a message of order 42 in a state, its times set by the database's clock.
	 *
	 * @since 0.2.0
	 *
	 * @param string $status The status.
	 * @param string $set    The rest of the row, as SET clauses with no value from outside the test.
	 */
	private function planted( string $status, string $set ): void {
		static $source = 0;

		++$source;

		$id = ( new MysqlMessageLog( $this->db ) )->record( wp_generate_uuid4(), MessageCatalogue::ORDER_RECEIVED, 'doctor:' . $source, new MessageSubject( 42 ), null, new \DateTimeImmutable( '2026-01-01 00:00:00', new \DateTimeZone( 'UTC' ) ) );

		$this->db->execute( 'UPDATE %i SET status = %s, expires_at = UTC_TIMESTAMP(6) + INTERVAL 1 DAY, ' . $set . ' WHERE id = %d', $this->db->table( NotificationTables::LOG ), $status, $id ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the SET clauses are the test's own literals.
	}
}
