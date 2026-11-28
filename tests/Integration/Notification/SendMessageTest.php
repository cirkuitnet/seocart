<?php
/**
 * Tests one run of a message's send job: its claim, its close, its ladder of attempts, its expiry, and what a process does after a refusal
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\Mailer;
use SEOCart\Notification\Application\MailOutcome;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Application\ReportCode;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Notification\Infrastructure\Mail\WpMailer;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Platform\Events\Backoff;
use SEOCart\Platform\Jobs\JobQueue;
use SEOCart\Platform\Jobs\JobRunner;
use SEOCart\Platform\Kernel\Container;
use SEOCart\Tests\Support\Checkout\PlacementKernel;
use SEOCart\Tests\Support\Notification\NotificationTestCase;
use SEOCart\Tests\Support\Notification\ScriptedMailer;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The ladder is printed for the report.

/**
 * SendMessage over real orders and the record of messages, with the mailer each case needs.
 *
 * Planted violations, each shown red and removed:
 *
 * - remove `AND attempts = n` from the closing statements: a stale run marks the row of a message
 *   another run sent;
 * - leave `expires_at` out of the claim: a four-day-old message is sent;
 * - remove the throw on the last refusal: the ladder's last run is not counted by the queue;
 * - replace the row's attempts by the handler's attempts (maxAttempts() 5, rethrow on a refusal):
 *   the ladder's delays and the one-counter assertion fail;
 * - remove the process flag (the first step of handle()): three messages and a refusing transport
 *   cost three wp_mail() calls;
 * - do not restore the locale after a send: the next message is written in the last one's language.
 *
 * @since 0.2.0
 */
final class SendMessageTest extends NotificationTestCase {

	/**
	 * Tests that a message is sent once, through WordPress's mailer, ends `sent`, and a second run sends nothing.
	 *
	 * @since 0.2.0
	 */
	public function test_a_message_is_sent_once_and_ends_sent(): void {
		reset_phpmailer_instance();

		$id     = $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED );
		$sender = $this->kernel->get( SendMessage::class );

		$this->assertNull( $sender->handle( array( 'id' => $id ) ) );
		$this->assertNull( $sender->handle( array( 'id' => $id ) ), 'A second run of an ended message does nothing.' );

		$row  = $this->row( $id );
		$mock = tests_retrieve_phpmailer_instance();

		$this->assertSame( array( 'sent', 1 ), array( $row['status'], (int) $row['attempts'] ) );
		$this->assertNotNull( $row['sent_at'] );
		$this->assertCount( 1, $mock->mock_sent, 'One mail.' );
		$this->assertStringContainsString( 'Message-ID: <' . $row['uuid'] . '@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>', $mock->get_sent( 0 )->header );
		$this->assertSame( array( 'ada@example.com' ), array_column( $mock->get_sent( 0 )->to, 0 ) );
	}

	/**
	 * Tests the ladder of a transport that refuses every time: four continuations at 1, 4, 16 and 60 minutes, each a new process, then `failed`, the job recorded failed and counted.
	 *
	 * @since 0.2.0
	 */
	public function test_five_refusals_climb_the_ladder_and_end_failed_counted(): void {
		$id     = $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED );
		$ladder = array();

		for ( $attempt = 1; $attempt < 5; $attempt++ ) {
			$delay = $this->senderWith( new ScriptedMailer( MailOutcome::REFUSED ) )->handle( array( 'id' => $id ) );
			$row   = $this->row( $id );

			$ladder[] = array( $attempt, $row['status'], $delay );

			$this->assertSame( Backoff::seconds( $attempt ), $delay );
			$this->assertSame( array( 'queued', $attempt, 'transport_refused' ), array( $row['status'], (int) $row['attempts'], $row['error_code'] ), 'The row counts the attempts, and nothing else does.' );
		}

		$kernel = $this->kernelWithMailer( new ScriptedMailer( MailOutcome::REFUSED ) );

		// The job runs through the library's runner, on this kernel's handler: the plugin's own kernel steps aside.
		remove_all_actions( JobRunner::HOOK );
		$kernel->get( JobRunner::class )->runDue( 30, 'test' );

		$row      = $this->row( $id );
		$ladder[] = array( 5, $row['status'], null );

		fwrite( STDOUT, "\nThe ladder of a transport that refuses every attempt:\n  attempt  state    next run in\n" . implode( "\n", array_map( static fn( array $step ): string => sprintf( '  %-8d %-8s %s', $step[0], $step[1], null === $step[2] ? '(none: failed, the job counted)' : $step[2] . ' s' ), $ladder ) ) . "\n" );

		$this->assertSame( array( 'failed', 5, 'transport_refused' ), array( $row['status'], (int) $row['attempts'], $row['error_code'] ) );
		$this->assertSame( 1, $kernel->get( JobQueue::class )->report()->failed, 'The last refusal is a failed job the queue counts.' );
		$this->assertSame( array( 'transport_refused' ), $this->failedJobMessages(), 'The failed job says the row\'s code and nothing else.' );
		$this->assertSame( array( ReportCode::SendRefused->value, ReportCode::SendRefused->value, ReportCode::SendRefused->value, ReportCode::SendRefused->value, ReportCode::GaveUp->value, 'jobs.failed' ), array_column( $this->logLines(), 'code' ), 'Four refusals, the message given up, and the runner\'s own line for the failed job.' );
	}

	/**
	 * Tests that a run whose lease another claim took changes nothing when it closes, while the second run still holds the message, and that the second run then closes it.
	 *
	 * @since 0.2.0
	 */
	public function test_a_run_whose_lease_was_taken_changes_nothing_when_it_closes(): void {
		$id    = $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED );
		$log   = new MysqlMessageLog( $this->db );
		$first = new ScriptedMailer(
			MailOutcome::REFUSED,
			function () use ( $id, $log ): void {
				// The first run's lease lapses while it waits on its transport, and a second run claims the message and is still sending it.
				$this->db->execute( 'UPDATE %i SET claimed_at = UTC_TIMESTAMP(6) - INTERVAL 901 SECOND WHERE id = %d', $this->db->table( NotificationTables::LOG ), $id );
				$this->assertTrue( $log->claim( $id ), 'A second run takes the lapsed lease.' );
			}
		);

		$this->assertNull( $this->senderWith( $first )->handle( array( 'id' => $id ) ), 'The stale run ends without a continuation.' );

		$row = $this->row( $id );

		$this->assertSame( array( 'sending', 2, null ), array( $row['status'], (int) $row['attempts'], $row['error_code'] ), 'The stale run\'s close changed nothing: the second run still holds the message.' );
		$this->assertTrue( $log->closeSent( $id, 2 ), 'The second run closes its own attempt.' );
		$this->assertSame( 'sent', $this->row( $id )['status'] );
	}

	/**
	 * Tests that each close of an attempt whose lease another claim took changes nothing.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider provide_closes
	 *
	 * @param string $close The close.
	 *
	 * @throws \InvalidArgumentException When the provider names a close the test does not know.
	 */
	public function test_each_close_of_a_taken_attempt_changes_nothing( string $close ): void {
		$id  = $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED );
		$log = new MysqlMessageLog( $this->db );

		$this->assertTrue( $log->claim( $id ) );
		$this->db->execute( 'UPDATE %i SET claimed_at = UTC_TIMESTAMP(6) - INTERVAL 901 SECOND WHERE id = %d', $this->db->table( NotificationTables::LOG ), $id );
		$this->assertTrue( $log->claim( $id ), 'A second run takes the lapsed lease.' );

		$closed = match ( $close ) {
			'sent'       => $log->closeSent( $id, 1 ),
			'refused'    => $log->closeRefused( $id, 1, 'transport_refused' ),
			'ended'      => $log->closeEnded( $id, 1, 'failed', 'transport_refused' ),
			'given back' => $log->giveBack( $id, 1 ),
			default      => throw new \InvalidArgumentException( 'No close is named ' . $close . '.' ),
		};

		$row = $this->row( $id );

		$this->assertFalse( $closed, 'The close of attempt 1 finds no row.' );
		$this->assertSame( array( 'sending', 2, null, null ), array( $row['status'], (int) $row['attempts'], $row['error_code'], $row['sent_at'] ), 'The second run still holds the message, unchanged.' );
	}

	/**
	 * Provides the four closes of an attempt.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{0: string}> The closes.
	 */
	public static function provide_closes(): array {
		return array(
			'sent'       => array( 'sent' ),
			'refused'    => array( 'refused' ),
			'ended'      => array( 'ended' ),
			'given back' => array( 'given back' ),
		);
	}

	/**
	 * Tests that a message past its expiry is never claimed, ends `expired`, and is not sent.
	 *
	 * @since 0.2.0
	 */
	public function test_a_message_past_its_expiry_ends_expired_unsent(): void {
		$id     = $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED );
		$mailer = new ScriptedMailer();

		$this->db->execute( 'UPDATE %i SET created_at = UTC_TIMESTAMP(6) - INTERVAL 4 DAY, expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 DAY WHERE id = %d', $this->db->table( NotificationTables::LOG ), $id );

		$this->assertNull( $this->senderWith( $mailer )->handle( array( 'id' => $id ) ) );
		$this->assertSame( array( 'expired', 0 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
		$this->assertSame( array(), $mailer->sent, 'A four-day-old message is not sent.' );
	}

	/**
	 * Tests that a message whose last attempt never closed, its lease lapsed, ends `failed` with its attempts spent, and the run throws so the job is counted.
	 *
	 * @since 0.2.0
	 */
	public function test_a_lapsed_last_attempt_ends_failed_with_its_attempts_spent(): void {
		$id = $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED );

		$this->db->execute( "UPDATE %i SET status = 'sending', attempts = 5, claimed_at = UTC_TIMESTAMP(6) - INTERVAL 901 SECOND WHERE id = %d", $this->db->table( NotificationTables::LOG ), $id );

		try {
			$this->senderWith( new ScriptedMailer() )->handle( array( 'id' => $id ) );
			$this->fail( 'A message whose attempts were spent was not counted.' );
		} catch ( \RuntimeException $failed ) {
			$this->assertSame( SendMessage::ATTEMPTS_SPENT, $failed->getMessage() );
		}

		$this->assertSame( array( 'failed', 'attempts_spent' ), array( $this->row( $id )['status'], $this->row( $id )['error_code'] ) );
	}

	/**
	 * Tests that a transport that refuses costs one wp_mail() call per process: the messages after it are put off, their attempts untouched.
	 *
	 * @since 0.2.0
	 */
	public function test_after_one_refusal_a_process_sends_no_more_mail(): void {
		$ids    = array( $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED, 'outbox:91' ), $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED, 'outbox:92' ), $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED, 'outbox:93' ) );
		$calls  = 0;
		$count  = static function ( $atts ) use ( &$calls ) {
			++$calls;

			return $atts;
		};
		$refuse = static fn() => false;
		$sender = $this->kernel->get( SendMessage::class );

		add_filter( 'wp_mail', $count );
		add_filter( 'pre_wp_mail', $refuse );

		$delays = array_map( static fn( int $id ): ?int => $sender->handle( array( 'id' => $id ) ), $ids );

		remove_filter( 'pre_wp_mail', $refuse );
		remove_filter( 'wp_mail', $count );

		$this->assertSame( 1, $calls, 'One probe of the transport in the process.' );
		$this->assertTrue( $this->kernel->get( WpMailer::class )->hasRefused() );
		$this->assertSame( array( Backoff::seconds( 1 ), JobRunner::PAUSED_DELAY_SECONDS, JobRunner::PAUSED_DELAY_SECONDS ), $delays );
		$this->assertSame( array( 1, 0, 0 ), array_map( fn( int $id ): int => (int) $this->row( $id )['attempts'], $ids ) );
		$this->assertSame( array( 'queued', 'queued', 'queued' ), array_map( fn( int $id ): string => $this->row( $id )['status'], $ids ) );
		$this->assertNotNull( $this->row( $ids[2] )['claimed_at'], 'A message put off is stamped, so the sweep leaves it alone.' );
	}

	/**
	 * Tests that a send in Safe Mode gives its attempt back and comes again after the runner's paused delay.
	 *
	 * @since 0.2.0
	 */
	public function test_a_paused_send_gives_its_attempt_back(): void {
		$id = $this->queuedMessage( MessageCatalogue::ORDER_RECEIVED );

		$this->assertSame( JobRunner::PAUSED_DELAY_SECONDS, $this->senderWith( new ScriptedMailer( MailOutcome::PAUSED ) )->handle( array( 'id' => $id ) ) );
		$this->assertSame( array( 'queued', 0 ), array( $this->row( $id )['status'], (int) $this->row( $id )['attempts'] ) );
	}

	/**
	 * Tests that an order cancelled before its message was sent ends the message `skipped`, with its code, and nothing is mailed.
	 *
	 * @since 0.2.0
	 */
	public function test_an_order_ended_before_its_send_is_skipped(): void {
		$order  = $this->placeCartA();
		$id     = (int) $this->kernel->get( Notifications::class )->queue( MessageCatalogue::all()[0], new MessageSubject( $order['id'] ), 'outbox:81', $this->databaseNow(), null );
		$mailer = new ScriptedMailer();

		$this->db->execute( "UPDATE %i SET status = 'failed' WHERE id = %d", $this->db->table( OrderTables::ORDERS ), $order['id'] );

		$this->assertNull( $this->senderWith( $mailer )->handle( array( 'id' => $id ) ) );
		$this->assertSame( array( 'skipped', 'order_ended' ), array( $this->row( $id )['status'], $this->row( $id )['error_code'] ) );
		$this->assertSame( array(), $mailer->sent );
		$this->assertSame( array( ReportCode::Skipped->value ), array_column( $this->logLines(), 'code' ) );
	}

	/**
	 * Tests the locale: a customer's message for an order placed in an installed locale is written in it, the staff message of the same order in the site's, and the locale after each send is the one before it.
	 *
	 * The site is given German as an installed language, with one fixture translation, and a
	 * locale switcher that knows it.
	 *
	 * @since 0.2.0
	 */
	public function test_each_message_is_written_in_its_readers_locale_and_the_locale_put_back(): void {
		$order    = $this->placeCartA();
		$switcher = $GLOBALS['wp_locale_switcher'];

		add_filter( 'get_available_languages', static fn( $languages ): array => array_values( array_unique( array_merge( (array) $languages, array( 'de_DE' ) ) ) ) );
		add_filter( 'gettext', static fn( $translation, $text, $domain ) => 'seocart' === $domain && 'Order number' === $text && 'de_DE' === determine_locale() ? 'Bestellnummer' : $translation, 10, 3 );

		$GLOBALS['wp_locale_switcher'] = new \WP_Locale_Switcher(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a switcher that knows the fixture language; put back below.
		$GLOBALS['wp_locale_switcher']->init();

		try {
			$this->db->execute( "UPDATE %i SET locale = 'de_DE' WHERE id = %d", $this->db->table( OrderTables::ORDERS ), $order['id'] );

			$before   = determine_locale();
			$mailer   = new ScriptedMailer();
			$sender   = $this->senderWith( $mailer );
			$customer = (int) $this->kernel->get( Notifications::class )->queue( MessageCatalogue::all()[0], new MessageSubject( $order['id'] ), 'outbox:71', $this->databaseNow(), null );
			$staff    = (int) $this->kernel->get( Notifications::class )->queue( MessageCatalogue::all()[1], new MessageSubject( $order['id'] ), 'outbox:71', $this->databaseNow(), null );

			$sender->handle( array( 'id' => $customer ) );

			$this->assertSame( $before, determine_locale(), 'The locale after the customer\'s send is the one before it.' );

			$sender->handle( array( 'id' => $staff ) );

			$this->assertSame( $before, determine_locale(), 'The locale after the staff send is the one before it.' );
			$this->assertSame( array( 'de_DE', $before ), array_column( $mailer->sent, 'locale' ) );
			$this->assertSame( 'Bestellnummer', $mailer->sent[0]['mail']->message->summary?->facts[0]->label, 'The customer reads the fixture translation.' );
			$this->assertSame( 'Order number', $mailer->sent[1]['mail']->message->summary?->facts[0]->label, 'Staff read the site\'s language.' );
			$this->assertSame( 'de_DE', $mailer->sent[0]['mail']->locale );

			$this->db->execute( "UPDATE %i SET locale = 'fr_FR' WHERE id = %d", $this->db->table( OrderTables::ORDERS ), $order['id'] );

			$french = (int) $this->kernel->get( Notifications::class )->queue( MessageCatalogue::all()[0], new MessageSubject( $order['id'] ), 'outbox:72', $this->databaseNow(), null );

			$sender->handle( array( 'id' => $french ) );

			$this->assertSame( $before, $mailer->sent[2]['locale'], 'An order placed in a locale that is not installed is written in the site\'s.' );
			$this->assertSame( 'Order number', $mailer->sent[2]['mail']->message->summary?->facts[0]->label );
		} finally {
			$GLOBALS['wp_locale_switcher'] = $switcher; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- puts back the site's own switcher.
		}
	}

	/**
	 * Queues a message of a placed order, as a decision does, and returns its row's id.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key       The message key.
	 * @param string $sourceKey Optional. What decided it. Default `outbox:90`.
	 * @return int The row's id.
	 */
	private function queuedMessage( string $key, string $sourceKey = 'outbox:90' ): int {
		$order      = $this->placeCartA( 'attempt-' . $sourceKey );
		$definition = MessageCatalogue::find( MessageCatalogue::all(), $key );

		$this->assertNotNull( $definition );

		return $this->kernel->get( Notifications::class )->queue( $definition, new MessageSubject( $order['id'] ), $sourceKey, $this->databaseNow(), null );
	}

	/**
	 * Returns a send job over the test's kernel, with a mailer of the test's.
	 *
	 * @since 0.2.0
	 *
	 * @param Mailer $mailer The mailer.
	 * @return SendMessage The handler.
	 */
	private function senderWith( Mailer $mailer ): SendMessage {
		return $this->kernelWithMailer( $mailer )->get( SendMessage::class );
	}

	/**
	 * Builds a kernel over the test's connection whose mailer is the test's: a new process, as far as the mailer's flag goes.
	 *
	 * @since 0.2.0
	 *
	 * @param Mailer $mailer The mailer.
	 * @return Container The container.
	 */
	private function kernelWithMailer( Mailer $mailer ): Container {
		return PlacementKernel::over( $this->db, $this->tokens, $this->identities, $this->wake, $this->reporter(), array( Mailer::class => static fn(): Mailer => $mailer ) );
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
	 * Returns the last log message Action Scheduler kept for each failed plugin job, without the runner's prefix.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The failure's own message, as the handler threw it.
	 */
	private function failedJobMessages(): array {
		global $wpdb;

		$messages = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test reads what the job library logged.
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT l.message FROM %i l JOIN %i a ON a.action_id = l.action_id WHERE a.status = 'failed' AND a.hook = %s ORDER BY l.log_id", $wpdb->prefix . 'actionscheduler_logs', $wpdb->prefix . 'actionscheduler_actions', JobRunner::HOOK ) ) as $message ) {
			if ( 1 === preg_match( '/RuntimeException: (.*)$/', (string) $message, $match ) ) {
				$messages[] = $match[1];
			}
		}

		return $messages;
	}
}
