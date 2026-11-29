<?php
/**
 * Tests that nothing the module stores, queues or logs holds a person's address, name, or a message's words
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\Composer;
use SEOCart\Notification\Application\Mailer;
use SEOCart\Notification\Application\MailOutcome;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\ReportCode;
use SEOCart\Notification\Infrastructure\Jobs\RecoverMessages;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Order\Domain\Event\OrderPlaced;
use SEOCart\Platform\Events\OutboxTable;
use SEOCart\Platform\Jobs\JobRunner;
use SEOCart\Platform\Kernel\Container;
use SEOCart\Platform\Logging\Logger;
use SEOCart\Tests\Support\Checkout\PlacementKernel;
use SEOCart\Tests\Support\Jobs\PluginActions;
use SEOCart\Tests\Support\Notification\NotificationTestCase;
use SEOCart\Tests\Support\Notification\ScriptedMailer;

/**
 * A placed order's messages are decided, refused five times, skipped, expired and recovered; then every row, job, event and log line, and the failed job's own message, is searched for the order's email address, its names and the messages' subjects.
 *
 * The refusing transport's words quote the customer's address, as a real one may: the log line
 * keeps them as its `detail`, and the logger's redactor removes the address.
 *
 * Planted violations, each shown red and removed:
 *
 * - add the recipients to the context of `notification.send_refused` in SendMessage::close();
 * - throw the transport's words, not the row's code, on the last refusal.
 *
 * @since 0.2.0
 */
final class PrivacyTest extends NotificationTestCase {

	/**
	 * Every report the send jobs made, as they made it.
	 *
	 * @since 0.2.0
	 *
	 * @var list<array{0: ReportCode, 1: array<string, mixed>}>
	 */
	private array $reported = array();

	/**
	 * Tests that the job's payload, the row and the outbox row of a placed order hold no address and no name.
	 *
	 * @since 0.2.0
	 */
	public function test_what_is_stored_and_queued_names_no_one(): void {
		$order = $this->placeCartA();

		$this->drain();

		$stored = array(
			'rows'   => $this->messageRows(),
			'jobs'   => PluginActions::pending(),
			'events' => $this->db->fetchAll( 'SELECT payload_json FROM %i WHERE event_name = %s', $this->db->table( OutboxTable::NAME ), OrderPlaced::eventName() ),
		);

		$this->assertCount( 2, $stored['rows'] );
		$this->assertNotSame( array(), $stored['jobs'] );
		$this->assertSame( array(), self::personal( (string) wp_json_encode( $stored ), $order ) );
	}

	/**
	 * Tests that every log line of the sends, the refusals, the skip, the expiry and the sweep, and the failed job's message, name no one and quote no message.
	 *
	 * @since 0.2.0
	 */
	public function test_no_log_line_or_failed_job_names_anyone(): void {
		$order = $this->placeCartA();

		$this->drain();

		$rows     = $this->messageRows();
		$customer = (int) $rows[0]['id'];
		$staff    = (int) $rows[1]['id'];

		for ( $attempt = 1; $attempt < 5; $attempt++ ) {
			$this->kernelWithMailer( new ScriptedMailer( MailOutcome::REFUSED ) )->get( SendMessage::class )->handle( array( 'id' => $customer ) );
		}

		$this->assertCount( 4, $this->reported, 'The four refusals were reported.' );

		// The customer's fifth attempt runs through the library's runner and fails; in that process the staff message is then put off.
		remove_all_actions( JobRunner::HOOK );
		$this->kernelWithMailer( new ScriptedMailer( MailOutcome::REFUSED ) )->get( JobRunner::class )->runDue( 30, 'test' );

		$jobs = (string) wp_json_encode( $this->failedJobMessages() );

		$nobody = static fn(): string => 'nobody';

		add_filter( 'pre_option_admin_email', $nobody );

		try {
			$this->kernelWithMailer( new ScriptedMailer() )->get( SendMessage::class )->handle( array( 'id' => $staff ) );
		} finally {
			remove_filter( 'pre_option_admin_email', $nobody );
		}

		$second = $this->placeCartA( 'attempt-2' );

		$this->drain();

		$this->db->execute( 'UPDATE %i SET created_at = UTC_TIMESTAMP(6) - INTERVAL 4 DAY, expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 DAY WHERE order_id = %d', $this->db->table( NotificationTables::LOG ), $second['id'] );
		PluginActions::purge();
		$this->kernel->get( RecoverMessages::class )->handle( array() );
		$this->db->execute( 'UPDATE %i SET created_at = UTC_TIMESTAMP(6) - INTERVAL 4 DAY WHERE order_id = %d', $this->db->table( NotificationTables::LOG ), $second['id'] );

		foreach ( $this->messageRows() as $row ) {
			if ( (int) $row['order_id'] === $second['id'] ) {
				$this->kernelWithMailer( new ScriptedMailer() )->get( SendMessage::class )->handle( array( 'id' => (int) $row['id'] ) );
			}
		}

		$codes = array_values( array_unique( array_column( $this->logLines(), 'code' ) ) );

		sort( $codes );

		$this->assertSame( array( 'jobs.failed', 'notification.expired', 'notification.gave_up', 'notification.recovered', 'notification.send_refused', 'notification.skipped' ), $codes, 'The run wrote a line of each code it searches: ' . (string) wp_json_encode( array_map( static fn( array $row ): array => array( $row['message_key'], $row['status'], $row['attempts'], $row['error_code'] ), $this->messageRows() ) ) );

		$contexts = array();

		foreach ( $this->reported as $report ) {
			unset( $report[1]['detail'] );

			$contexts[] = $report[1];
		}

		$this->assertSame( array(), self::personal( (string) wp_json_encode( $contexts ), $order ), 'A report\'s context, before the logger redacts it, names someone or quotes a message; only a refusal\'s `detail` carries the transport\'s own words.' );

		$lines = (string) wp_json_encode( array_column( $this->logLines(), 'raw' ) );

		$this->assertNotSame( '[]', $jobs, 'A job failed, so its message is searched.' );
		$this->assertSame( array(), self::personal( $lines, $order ), 'A log line names someone or quotes a message.' );
		$this->assertSame( array(), self::personal( $jobs, $order ), 'A failed job\'s message names someone or quotes a message.' );
		$this->assertStringContainsString( '[redacted]', $lines, 'The transport\'s words reached the line, their address removed.' );
	}

	/**
	 * Lists what of a person or a message a text holds: the order's email address, the names on it, the subjects of its messages.
	 *
	 * @since 0.2.0
	 *
	 * @param string                                       $text  The text.
	 * @param array{id: int, uuid: string, number: string} $order The order.
	 * @return list<string> What was found.
	 */
	private static function personal( string $text, array $order ): array {
		$found = array();

		foreach ( array( 'ada@example.com', 'Ada', 'Lovelace', 'St James', 'Order ' . $order['number'] . ' received', 'New order ' . $order['number'] ) as $needle ) {
			if ( str_contains( $text, $needle ) ) {
				$found[] = $needle;
			}
		}

		return $found;
	}

	/**
	 * Builds a kernel over the test's connection whose mailer is the test's, and whose send job's reports are kept as they were made, before the logger writes them.
	 *
	 * @since 0.2.0
	 *
	 * @param Mailer $mailer The mailer.
	 * @return Container The container.
	 */
	private function kernelWithMailer( Mailer $mailer ): Container {
		return PlacementKernel::over(
			$this->db,
			$this->tokens,
			$this->identities,
			$this->wake,
			$this->reporter(),
			array(
				Mailer::class      => static fn(): Mailer => $mailer,
				SendMessage::class => fn( Container $c ): SendMessage => new SendMessage(
					$c->get( MysqlMessageLog::class ),
					MessageCatalogue::all(),
					static fn( string $composer ): Composer => $c->get( $composer ),
					$mailer,
					static fn(): string => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
					function ( ReportCode $code, array $context ) use ( $c ): void {
						$this->reported[] = array( $code, $context );

						$c->get( Logger::class )->log( $code->level(), $code->value, $code->message(), $context );
					}
				),
			)
		);
	}

	/**
	 * Returns every message Action Scheduler logged for the plugin's failed jobs.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The messages.
	 */
	private function failedJobMessages(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test reads what the job library logged.
		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT l.message FROM %i l JOIN %i a ON a.action_id = l.action_id WHERE a.status = 'failed' AND a.hook = %s ORDER BY l.log_id", $wpdb->prefix . 'actionscheduler_logs', $wpdb->prefix . 'actionscheduler_actions', JobRunner::HOOK ) ) );
	}
}
