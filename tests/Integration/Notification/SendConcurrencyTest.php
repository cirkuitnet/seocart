<?php
/**
 * Tests a message's send under two processes at once, and under a runner killed at each point of its send window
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
use SEOCart\Notification\Infrastructure\Jobs\RecoverMessages;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Platform\Jobs\JobQueue;
use SEOCart\Platform\Jobs\JobRunner;
use SEOCart\Tests\Support\ChildProcessProbe;
use SEOCart\Tests\Support\Jobs\PluginActions;
use SEOCart\Tests\Support\Notification\NotificationTestCase;
use SEOCart\Tests\Support\RunningProbe;

// phpcs:disable WordPress.WP.AlternativeFunctions -- The test reads the headers a killed process wrote, and prints the sequences for the report.

/**
 * Two runs of one message's job at once send one mail; a runner killed after its claim, or after its send and before its close, leaves the message `sending` and its job running, and the message is sent again, with the same Message-ID, only once Action Scheduler's own queue runner has marked that job failed.
 *
 * Each other run is a process of its own (notification-probe.php), on its own connection; the
 * test's run is the test's process, under WordPress's mock mailer. A killed run is the plugin's
 * runner, as `wp seocart jobs run` runs it, so it leaves what a dead runner leaves: the message's
 * job `in-progress` under a claim nobody releases, holding the message's key. Recovery then takes
 * the path a store has: the plugin's runner and the sweep cannot queue the send again while that
 * job holds the key; Action Scheduler's queue runner, which WP-Cron runs (`wp cron event run
 * --due-now` on a store with a system cron), marks it failed once it has run past the library's
 * failure period; the sweep then queues the send, and the plugin's runner sends it.
 *
 * Planted violations, each shown red and removed:
 *
 * - write the claim as a read followed by an unconditional update: the two runs send two mails;
 * - remove the lapsed-lease clause from the claim: after either kill the message stays `sending`;
 * - leave the Message-ID out of `phpmailer_init`: the two mails of the second kill carry two ids;
 * - let a running job no longer hold its key in the job queue: the sweep queues the send while
 *   the killed runner's job still runs.
 *
 * @since 0.2.0
 *
 * @group concurrency
 */
final class SendConcurrencyTest extends NotificationTestCase {

	/**
	 * How long a probe may take to boot and end, in milliseconds.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const PROBE_WAIT_MS = 30000;

	/**
	 * How long ago the killed runner's job is made to have started, in seconds: past the failure period of Action Scheduler's queue runner, five minutes by default.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const PAST_FAILURE_PERIOD_SECONDS = 600;

	/**
	 * Tests that a second run started while the first holds its claim, between the claim and the send, sends nothing: one mail in all.
	 *
	 * @since 0.2.0
	 */
	public function test_two_runs_at_once_send_one_mail(): void {
		reset_phpmailer_instance();

		$id     = $this->queuedMessage();
		$other  = null;
		$second = function ( $shortCircuit ) use ( $id, &$other ) {
			// The barrier: the test's run has claimed and is about to hand its mail over.
			$other = self::probe(
				'send',
				array(
					'id' => $id,
				)
			)->finish();

			return $shortCircuit;
		};

		add_filter( 'pre_wp_mail', $second );

		$returned = $this->kernel->get( SendMessage::class )->handle( array( 'id' => $id ) );

		remove_filter( 'pre_wp_mail', $second );

		$this->assertNotNull( $other, 'The barrier ran.' );
		$this->assertSame( array(), $other['mails'] ?? null, 'The second run sent nothing: ' . (string) wp_json_encode( $other ) );
		$this->assertSame( 900, $other['returned'] ?? null, 'The second run comes back after a lease.' );
		$this->assertNull( $returned );
		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent, 'One mail.' );
		$this->assertSame( array( 'sent', 1 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
	}

	/**
	 * Tests a runner killed after its claim and before its send: the message stays `sending` and its job running until Action Scheduler's queue runner fails that job, and the sweep's job then sends it.
	 *
	 * @since 0.2.0
	 */
	public function test_a_runner_killed_after_its_claim_is_sent_once_its_job_is_failed(): void {
		reset_phpmailer_instance();

		$id = $this->queuedMessage();

		$this->awaitDeath(
			self::probe(
				'run',
				array(
					'die' => 'after_claim',
				)
			)
		);

		$sequence = array( 'killed after the claim: ' . $this->describe( $id ) );

		$this->assertSame( array( 'sending', 1 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
		$this->assertSame( 900, $this->kernel->get( SendMessage::class )->handle( array( 'id' => $id ) ), 'A run under the live lease waits for it.' );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );

		$sequence[] = 'a run under the live lease: ' . $this->describe( $id ) . ', nothing sent';
		$sequence   = array_merge( $sequence, $this->recover( $id ) );

		fwrite( STDOUT, "\nA runner killed after its claim and before its send:\n  " . implode( "\n  ", $sequence ) . "\n" );

		$this->assertSame( array( 'sent', 2 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * Tests a runner killed after the transport accepted its mail and before it closed the attempt: the message is sent again once Action Scheduler's queue runner fails the dead job, the second mail with the first one's Message-ID.
	 *
	 * @since 0.2.0
	 */
	public function test_a_runner_killed_after_its_send_sends_again_with_the_same_message_id(): void {
		reset_phpmailer_instance();

		$id      = $this->queuedMessage();
		$capture = (string) wp_tempnam( 'seocart-capture' );

		try {
			$this->awaitDeath(
				self::probe(
					'run',
					array(
						'die'     => 'after_send',
						'capture' => $capture,
					)
				)
			);

			$first    = (string) file_get_contents( $capture );
			$sequence = array( 'killed after the send, before the close: ' . $this->describe( $id ) . ', 1 mail accepted' );

			$this->assertSame( array( 'sending', 1 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
			$this->assertStringContainsString( 'Message-ID:', $first );

			$sequence = array_merge( $sequence, $this->recover( $id ) );
			$second   = (string) tests_retrieve_phpmailer_instance()->get_sent( 0 )->header;

			fwrite( STDOUT, "\nA runner killed after its send and before its close:\n  " . implode( "\n  ", $sequence ) . "\n  first:  " . self::messageId( $first ) . "\n  second: " . self::messageId( $second ) . "\n" );

			$this->assertSame( array( 'sent', 2 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
			$this->assertSame( self::messageId( $first ), self::messageId( $second ), 'Both mails carry the same Message-ID.' );
			$this->assertSame( '<' . $this->row( $id )['uuid'] . '@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>', self::messageId( $second ) );
		} finally {
			wp_delete_file( $capture );
		}
	}

	/**
	 * Queues the customer's message of a placed order, with its send job, and nothing else in the plugin's queue.
	 *
	 * @since 0.2.0
	 *
	 * @return int The row's id.
	 */
	private function queuedMessage(): int {
		$order = $this->placeCartA();

		PluginActions::purge();

		return $this->kernel->get( Notifications::class )->queue( MessageCatalogue::all()[0], new MessageSubject( $order['id'] ), 'outbox:61', $this->databaseNow(), null );
	}

	/**
	 * Recovers a message whose runner was killed, the way a store's runners do, and asserts each step.
	 *
	 * After the lease, the sweep cannot queue the send while the killed runner's job holds the
	 * message's key, and the plugin's runner leaves that job as it is; once the job has run past
	 * the failure period, Action Scheduler's queue runner, as WP-Cron fires it, marks it failed;
	 * then the sweep queues the send and the plugin's runner sends it.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 * @return list<string> The steps, described for the printed sequence.
	 */
	private function recover( int $id ): array {
		$job = $this->jobOf( $id );

		$this->assertSame( 'in-progress', $job['status'], 'The killed runner left the message\'s job running.' );

		$this->lapseLease( $id );
		$this->kernel->get( RecoverMessages::class )->handle( array() );

		$this->assertSame( array(), $this->waitingSends(), 'While the killed runner\'s job holds the message\'s key, the sweep cannot queue its send.' );

		$this->runPluginJobs();

		$this->assertSame( 'in-progress', $this->jobOf( $id )['status'], 'The plugin\'s runner leaves the killed runner\'s job as it is.' );
		$this->assertSame( 'sending', $this->row( $id )['status'] );

		$steps = array( 'after the lease, the sweep and `wp seocart jobs run`: ' . $this->describe( $id ) . ', nothing queued, nothing sent' );

		PluginActions::attempted( $job['id'], self::PAST_FAILURE_PERIOD_SECONDS );
		do_action( 'action_scheduler_run_queue', 'WP Cron' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's WP-Cron hook, fired as WP-Cron fires it.

		$this->assertSame( 'failed', $this->jobOf( $id )['status'], 'Action Scheduler\'s queue runner marked the killed runner\'s job failed.' );

		$steps[] = 'Action Scheduler\'s queue runner (WP-Cron), the job past its failure period: ' . $this->describe( $id );

		$this->kernel->get( RecoverMessages::class )->handle( array() );

		$this->assertSame( array( 'notification:' . $id ), $this->waitingSends(), 'The sweep queued the message\'s send.' );

		$this->runPluginJobs();

		$steps[] = 'the sweep, then `wp seocart jobs run`: ' . $this->describe( $id ) . ', ' . count( tests_retrieve_phpmailer_instance()->mock_sent ) . ' mail';

		return $steps;
	}

	/**
	 * Runs the plugin's due jobs in the test's process, as `wp seocart jobs run` does.
	 *
	 * @since 0.2.0
	 */
	private function runPluginJobs(): void {
		remove_all_actions( JobRunner::HOOK );

		$this->kernel->get( JobRunner::class )->runDue( 30, 'test' );
	}

	/**
	 * Moves a message's claim back past its lease, as if its process died a lease ago.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 */
	private function lapseLease( int $id ): void {
		$this->db->execute( 'UPDATE %i SET claimed_at = UTC_TIMESTAMP(6) - INTERVAL 901 SECOND WHERE id = %d', $this->db->table( NotificationTables::LOG ), $id );
	}

	/**
	 * Waits for a probe that kills itself to end, and fails the test when it ended on its own.
	 *
	 * @since 0.2.0
	 *
	 * @param RunningProbe $probe The probe.
	 */
	private function awaitDeath( RunningProbe $probe ): void {
		$deadline = hrtime( true ) + self::PROBE_WAIT_MS * 1000000;

		while ( ! $probe->watch( 100 ) ) {
			if ( hrtime( true ) >= $deadline ) {
				$this->fail( 'The probe did not end within ' . self::PROBE_WAIT_MS . ' ms.' );
			}
		}

		$this->assertSame( '', $probe->reportSoFar(), 'The probe was killed before it wrote its report: ' . $probe->output() );
	}

	/**
	 * Starts a probe in a process of its own: one attempt of a message's send, or a run of the plugin's runner.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $action  `send` or `run`.
	 * @param array<string, mixed> $request The probe's request.
	 * @return RunningProbe The running probe.
	 */
	private static function probe( string $action, array $request ): RunningProbe {
		return ChildProcessProbe::start( dirname( __DIR__, 2 ) . '/Support/Notification/notification-probe.php', array( $action, base64_encode( (string) wp_json_encode( $request ) ) ) );
	}

	/**
	 * Reads a message's row.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 * @return array<string, mixed> The row.
	 */
	private function row( int $id ): array {
		return (array) $this->db->fetchRow( 'SELECT * FROM %i WHERE id = %d', $this->db->table( NotificationTables::LOG ), $id );
	}

	/**
	 * Reads the latest job queued under a message's key.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 * @return array{id: int, status: string} The job's action id and its status in Action Scheduler.
	 */
	private function jobOf( int $id ): array {
		global $wpdb;

		$job = (array) $this->db->fetchRow(
			'SELECT a.action_id, a.status FROM %i a JOIN %i g ON g.group_id = a.group_id WHERE a.hook = %s AND g.slug = %s AND a.args LIKE %s ORDER BY a.action_id DESC LIMIT 1',
			$this->db->prefix() . 'actionscheduler_actions',
			$this->db->prefix() . 'actionscheduler_groups',
			JobRunner::HOOK,
			JobQueue::GROUP,
			'%' . $wpdb->esc_like( '"k":"' . Notifications::sendJob( $id )->uniqueKey . '"' ) . '%'
		);

		$this->assertArrayHasKey( 'action_id', $job, 'The message has a job.' );

		return array(
			'id'     => (int) $job['action_id'],
			'status' => (string) $job['status'],
		);
	}

	/**
	 * Describes a message's state, and its latest job's, for the printed sequence.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 * @return string Its status and attempts, and its job's status.
	 */
	private function describe( int $id ): string {
		$row = $this->row( $id );

		return sprintf( '%s, attempt %d, its job %s', $row['status'], $row['attempts'], $this->jobOf( $id )['status'] );
	}

	/**
	 * Reads the Message-ID of a mail's headers.
	 *
	 * @since 0.2.0
	 *
	 * @param string $headers The headers.
	 * @return string The Message-ID, or an empty string.
	 */
	private static function messageId( string $headers ): string {
		return 1 === preg_match( '/^Message-ID: (\S+)/mi', $headers, $match ) ? $match[1] : '';
	}
}
