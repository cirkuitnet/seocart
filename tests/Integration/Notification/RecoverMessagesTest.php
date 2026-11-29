<?php
/**
 * Tests the recovery sweep: it wakes the messages no job can be waking, and only those
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Application\ReportCode;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Notification\Application\Mailer;
use SEOCart\Notification\Application\MailOutcome;
use SEOCart\Notification\Infrastructure\Jobs\RecoverMessages;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Platform\Kernel\Container;
use SEOCart\Tests\Support\Checkout\PlacementKernel;
use SEOCart\Tests\Support\Notification\ScriptedMailer;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

/**
 * Seven messages, each in a state of its own, and one run of the sweep.
 *
 * Planted violations, each shown red and removed:
 *
 * - write the sweep's lapsed-lease read without its status (MysqlMessageLog::LEASE_LAPSED,
 *   `WHERE claimed_at < …`): the message sent hours ago is woken;
 * - remove the first clause of the sweep (MysqlMessageLog::NEVER_TAKEN from toWake()): the message
 *   whose job was never queued is never woken;
 * - remove the stamp of `claimed_at` by a put-off run (MysqlMessageLog::PUT_OFF): a message put off
 *   minutes ago reads as never taken and is woken every run.
 *
 * @since 0.2.0
 */
final class RecoverMessagesTest extends NotificationTestCase {

	/**
	 * Tests that the sweep wakes a message never taken, one whose lease lapsed and one whose next run was lost, and neither one merely waiting nor one whose job still waits.
	 *
	 * @since 0.2.0
	 */
	public function test_the_sweep_wakes_what_no_job_can_be_waking(): void {
		$log   = new MysqlMessageLog( $this->db );
		$table = $this->db->table( NotificationTables::LOG );

		$neverTaken = $this->recorded( $log, 'outbox:1' );
		$lapsed     = $this->recorded( $log, 'outbox:2' );
		$lost       = $this->recorded( $log, 'outbox:3' );
		$waiting    = $this->recorded( $log, 'outbox:4' );
		$queued     = $this->kernel->get( Notifications::class )->queue( MessageCatalogue::all()[0], new MessageSubject( 42 ), 'outbox:5', $this->databaseNow(), null );
		$fresh      = $this->recorded( $log, 'outbox:6' );
		$sent       = $this->recorded( $log, 'outbox:7' );

		$this->db->execute( 'UPDATE %i SET created_at = UTC_TIMESTAMP(6) - INTERVAL 2 HOUR, expires_at = UTC_TIMESTAMP(6) + INTERVAL 3 DAY', $table );
		$this->db->execute( 'UPDATE %i SET created_at = UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE WHERE id = %d', $table, $fresh );
		$this->db->execute( "UPDATE %i SET status = 'sending', attempts = 1, claimed_at = UTC_TIMESTAMP(6) - INTERVAL 901 SECOND WHERE id = %d", $table, $lapsed );
		$this->db->execute( 'UPDATE %i SET attempts = 2, claimed_at = UTC_TIMESTAMP(6) - INTERVAL 66 MINUTE WHERE id = %d', $table, $lost );
		$this->db->execute( "UPDATE %i SET status = 'sent', attempts = 1, claimed_at = UTC_TIMESTAMP(6) - INTERVAL 2 HOUR, sent_at = UTC_TIMESTAMP(6) - INTERVAL 2 HOUR WHERE id = %d", $table, $sent );
		// The waiting message was put off by a run of a process whose transport refused already: a run touched it a moment ago.
		$this->kernelWithRefusedMailer()->get( SendMessage::class )->handle( array( 'id' => $waiting ) );

		$this->assertSame( array( 'notification:' . $queued ), $this->waitingSends(), 'Only the queued message has a job before the sweep.' );

		$this->kernel->get( RecoverMessages::class )->handle( array() );

		$woken = $this->waitingSends();

		sort( $woken );

		$expected = array_map( static fn( int $id ): string => 'notification:' . $id, array( $neverTaken, $lapsed, $lost, $queued ) );

		sort( $expected );

		$this->assertSame( $expected, $woken, 'The sweep wakes the three that nothing wakes, keeps the waiting job single, and leaves the waiting, the fresh and the sent messages alone.' );

		$lines = $this->logLines( ReportCode::Recovered->value );

		$this->assertCount( 1, $lines );
		$this->assertSame( array( 'count' => 3 ), $lines[0]['context'] );

		$this->kernel->get( RecoverMessages::class )->handle( array() );

		$this->assertCount( 4, $this->waitingSends(), 'A second run queues nothing more.' );
		$this->assertCount( 1, $this->logLines( ReportCode::Recovered->value ), 'A run that wakes nothing reports nothing.' );
	}

	/**
	 * Tests that the sweep's own declaration is a recurring job every five minutes, attempted once.
	 *
	 * @since 0.2.0
	 */
	public function test_the_sweep_runs_every_five_minutes_and_is_never_retried(): void {
		$this->assertSame( array( 'notification.recover', 300, 1 ), array( RecoverMessages::name(), RecoverMessages::recurrence(), RecoverMessages::maxAttempts() ) );
	}

	/**
	 * Builds a kernel whose mailer has had a send refused in this process, so its send job puts a message off.
	 *
	 * @since 0.2.0
	 *
	 * @return Container The container.
	 */
	private function kernelWithRefusedMailer(): Container {
		$mailer = new ScriptedMailer( MailOutcome::REFUSED );

		$mailer->send( new \SEOCart\Notification\Application\Mail( array( 'probe@example.com' ), new \SEOCart\Notification\Domain\Message( 'Probe', '', 'Probe', array(), null, array(), new \SEOCart\Notification\Domain\Footer( 'Example Store', 'https://shop.example.com/' ) ), '<probe@shop.example.com>', 'en_US' ) );

		return PlacementKernel::over( $this->db, $this->tokens, $this->identities, $this->wake, $this->reporter(), array( Mailer::class => static fn(): Mailer => $mailer ) );
	}

	/**
	 * Records a message of order 42, as a decision would, without its job.
	 *
	 * @since 0.2.0
	 *
	 * @param MysqlMessageLog $log       The statements.
	 * @param string          $sourceKey What decided it.
	 * @return int The row's id.
	 */
	private function recorded( MysqlMessageLog $log, string $sourceKey ): int {
		// The expiry is given its value from the database's clock by the caller.
		return $log->record( wp_generate_uuid4(), MessageCatalogue::ORDER_RECEIVED, $sourceKey, new MessageSubject( 42 ), null, new \DateTimeImmutable( '2026-01-01 00:00:00', new \DateTimeZone( 'UTC' ) ) );
	}
}
