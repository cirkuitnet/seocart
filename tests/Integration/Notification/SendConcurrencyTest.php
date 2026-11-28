<?php
/**
 * Tests a message's send under two processes at once, and under a process killed at each point of its send window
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
use SEOCart\Tests\Support\ChildProcessProbe;
use SEOCart\Tests\Support\Notification\NotificationTestCase;
use SEOCart\Tests\Support\RunningProbe;

// phpcs:disable WordPress.WP.AlternativeFunctions -- The test reads the headers a killed process wrote, and prints the sequences for the report.

/**
 * Two runs of one message's job at once send one mail; a process killed after its claim, or after its send and before its close, leaves the message `sending` until its lease lapses, and the sweep's job then sends it, with the same Message-ID.
 *
 * Each other run is a process of its own (notification-probe.php), on its own connection; the
 * test's run is the test's process, under WordPress's mock mailer.
 *
 * Planted violations, each shown red and removed:
 *
 * - write the claim as a read followed by an unconditional update: the two runs send two mails;
 * - remove the lapsed-lease clause from the claim: after either kill the message stays `sending`;
 * - leave the Message-ID out of `phpmailer_init`: the two mails of the second kill carry two ids.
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
	 * Tests a process killed after its claim and before its send: the message stays `sending` until its lease lapses, and the sweep's job sends it then.
	 *
	 * @since 0.2.0
	 */
	public function test_a_process_killed_after_its_claim_is_sent_after_the_lease(): void {
		reset_phpmailer_instance();

		$id = $this->queuedMessage();

		$this->awaitDeath(
			self::probeRunning(
				array(
					'id'  => $id,
					'die' => 'after_claim',
				)
			)
		);

		$sequence = array( 'killed after the claim: ' . self::describe( $this->row( $id ) ) );

		$this->assertSame( array( 'sending', 1 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
		$this->assertSame( 900, $this->kernel->get( SendMessage::class )->handle( array( 'id' => $id ) ), 'A run under the live lease waits for it.' );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );

		$sequence[] = 'a run under the live lease: ' . self::describe( $this->row( $id ) ) . ', nothing sent';

		$this->lapseLease( $id );
		$this->recoverAndSend( $id );

		$sequence[] = 'the sweep\'s job after the lease: ' . self::describe( $this->row( $id ) ) . ', ' . count( tests_retrieve_phpmailer_instance()->mock_sent ) . ' mail';

		fwrite( STDOUT, "\nA process killed after its claim and before its send:\n  " . implode( "\n  ", $sequence ) . "\n" );

		$this->assertSame( array( 'sent', 2 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * Tests a process killed after the transport accepted its mail and before it closed the attempt: the message is sent again after the lease, the second mail with the first one's Message-ID.
	 *
	 * @since 0.2.0
	 */
	public function test_a_process_killed_after_its_send_sends_again_with_the_same_message_id(): void {
		reset_phpmailer_instance();

		$id      = $this->queuedMessage();
		$capture = (string) wp_tempnam( 'seocart-capture' );

		try {
			$this->awaitDeath(
				self::probeRunning(
					array(
						'id'      => $id,
						'die'     => 'after_send',
						'capture' => $capture,
					)
				)
			);

			$first    = (string) file_get_contents( $capture );
			$sequence = array( 'killed after the send, before the close: ' . self::describe( $this->row( $id ) ) . ', 1 mail accepted' );

			$this->assertSame( array( 'sending', 1 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
			$this->assertStringContainsString( 'Message-ID:', $first );

			$this->lapseLease( $id );
			$this->recoverAndSend( $id );

			$second     = (string) tests_retrieve_phpmailer_instance()->get_sent( 0 )->header;
			$sequence[] = 'the sweep\'s job after the lease: ' . self::describe( $this->row( $id ) ) . ', the mail sent again';

			fwrite( STDOUT, "\nA process killed after its send and before its close:\n  " . implode( "\n  ", $sequence ) . "\n  first:  " . self::messageId( $first ) . "\n  second: " . self::messageId( $second ) . "\n" );

			$this->assertSame( array( 'sent', 2 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
			$this->assertSame( self::messageId( $first ), self::messageId( $second ), 'Both mails carry the same Message-ID.' );
			$this->assertSame( '<' . $this->row( $id )['uuid'] . '@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>', self::messageId( $second ) );
		} finally {
			wp_delete_file( $capture );
		}
	}

	/**
	 * Queues the customer's message of a placed order, and empties the jobs, so only the sweep queues its send.
	 *
	 * @since 0.2.0
	 *
	 * @return int The row's id.
	 */
	private function queuedMessage(): int {
		$order = $this->placeCartA();
		$id    = $this->kernel->get( Notifications::class )->queue( MessageCatalogue::all()[0], new MessageSubject( $order['id'] ), 'outbox:61', $this->databaseNow(), null );

		\SEOCart\Tests\Support\Jobs\PluginActions::purge();

		return $id;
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
	 * Runs the sweep, then the send job it queued.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 */
	private function recoverAndSend( int $id ): void {
		$this->kernel->get( RecoverMessages::class )->handle( array() );

		$this->assertSame( array( 'notification:' . $id ), $this->waitingSends(), 'The sweep queued the message\'s send.' );

		$this->kernel->get( SendMessage::class )->handle( array( 'id' => $id ) );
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
	 * Runs one attempt of a message's send in a process of its own and waits for its report.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $request The probe's request.
	 * @return RunningProbe The probe, finished by the caller.
	 */
	private static function probe( array $request ): RunningProbe {
		return self::probeRunning( $request );
	}

	/**
	 * Starts one attempt of a message's send in a process of its own.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $request The probe's request.
	 * @return RunningProbe The running probe.
	 */
	private static function probeRunning( array $request ): RunningProbe {
		return ChildProcessProbe::start( dirname( __DIR__, 2 ) . '/Support/Notification/notification-probe.php', array( 'send', base64_encode( (string) wp_json_encode( $request ) ) ) );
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
	 * Describes a row's state for the printed sequence.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $row The row.
	 * @return string Its status and attempts.
	 */
	private static function describe( array $row ): string {
		return sprintf( '%s, attempt %d', $row['status'], $row['attempts'] );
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
