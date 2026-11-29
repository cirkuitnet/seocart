<?php
/**
 * Tests Safe Mode's three gates on the store's mail: no decision, no job, no send; and what follows when it ends
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\Composer;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Notification\Infrastructure\Mail\WpMailer;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Platform\Database\LockService;
use SEOCart\Platform\Events\DrainOptions;
use SEOCart\Platform\Events\EventCatalog;
use SEOCart\Platform\Events\HookBridge;
use SEOCart\Platform\Events\Outbox;
use SEOCart\Platform\Events\OutboxDrainer;
use SEOCart\Platform\Jobs\ActionSchedulerQueue;
use SEOCart\Platform\Jobs\JobHandlers;
use SEOCart\Platform\Jobs\JobRunner;
use SEOCart\Platform\Kernel\BootOption;
use SEOCart\Platform\Kernel\BootRecord;
use SEOCart\Platform\Logging\CorrelationId;
use SEOCart\Platform\Logging\Reporter;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Support\IdGenerator;
use SEOCart\Tests\Support\ChildProcessProbe;
use SEOCart\Tests\Support\Jobs\PluginActions;
use SEOCart\Tests\Support\KernelTestCase;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

/**
 * The drainer, the runner and the mailer each built as the kernel builds them, their pause switch the test's: Safe Mode on, then off; and the kernel's own wiring, Safe Mode turned on by another process in the middle of a run.
 *
 * In Safe Mode an accepted order's event waits in the outbox, so no message is decided; a job that
 * comes due waits; and a send that was already running when Safe Mode began hands nothing to the
 * transport and gives its attempt back. Once Safe Mode ends, the event is delivered, both messages
 * are decided, and the runner sends them. A run of the runner under way when another process turns
 * Safe Mode on goes on with the record it read when it began, and its sends, which read Safe Mode
 * afresh, hand nothing more to the transport.
 *
 * Planted violations, each shown red and removed:
 *
 * - remove the Safe Mode check from WpMailer::send(): the send that was running when Safe Mode
 *   began reaches wp_mail();
 * - give the mailer the request's Safe Mode, isActive(), as every other service has it: the run
 *   sends all three mails.
 *
 * @since 0.2.0
 */
final class SafeModeGatesTest extends NotificationTestCase {

	/**
	 * Tests the three gates, and that everything follows once Safe Mode ends.
	 *
	 * @since 0.2.0
	 */
	public function test_in_safe_mode_nothing_is_decided_run_or_sent_until_it_ends(): void {
		reset_phpmailer_instance();

		$paused  = true;
		$switch  = static function () use ( &$paused ): bool {
			return $paused;
		};
		$k       = $this->kernel;
		$drainer = new OutboxDrainer( $this->db, $k->get( Outbox::class ), $k->get( HookBridge::class ), $k->get( EventCatalog::class ), $k->get( LockService::class ), $k->get( CorrelationId::class ), $k->get( Reporter::class ), $switch );
		$runner  = new JobRunner( $k->get( JobHandlers::class ), $k->get( ActionSchedulerQueue::class ), $k->get( CorrelationId::class ), $k->get( IdGenerator::class ), $k->get( Reporter::class ), $switch );

		$this->placeCartA();

		$drainer->drain( DrainOptions::command( 30 ) );

		$this->assertSame( array(), $this->messageRows(), 'In Safe Mode the event waits: nothing is decided.' );

		$paused = false;

		$drainer->drain( DrainOptions::command( 30 ) );

		$rows = $this->messageRows();

		$this->assertCount( 2, $rows, 'Once Safe Mode ends, the event is delivered and both messages are decided.' );

		$paused = true;

		remove_all_actions( JobRunner::HOOK );

		$this->assertTrue( $runner->runDue( 30, 'test' )['paused'], 'In Safe Mode no job runs.' );
		$this->assertCount( 2, $this->waitingSends() );

		$running = new SendMessage(
			new MysqlMessageLog( $this->db ),
			MessageCatalogue::all(),
			static fn( string $composer ): Composer => $k->get( $composer ),
			new WpMailer( $this->db, $switch, new NotificationSettings( $k->get( SettingsStore::class ), MessageCatalogue::all() ), static fn(): string => 'Example Store' ),
			static fn(): string => 'shop.example.com',
			static function (): void {}
		);

		$this->assertSame( JobRunner::PAUSED_DELAY_SECONDS, $running->handle( array( 'id' => (int) $rows[0]['id'] ) ), 'A send running when Safe Mode began comes back later.' );
		$this->assertSame( array( 'queued', 0 ), array( $this->messageRows()[0]['status'], (int) $this->messageRows()[0]['attempts'] ), 'It gave its attempt back.' );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent, 'Nothing reached the transport.' );

		$paused = false;

		$runner->runDue( 30, 'test' );

		$this->assertSame( array( 'sent', 'sent' ), array_column( $this->messageRows(), 'status' ), 'Once Safe Mode ends, both are sent.' );
		$this->assertCount( 2, tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * Tests that a run of the plugin's runner, under way when another process turns Safe Mode on, hands no mail to the transport after the switch.
	 *
	 * @since 0.2.0
	 */
	public function test_a_run_under_way_sends_nothing_after_another_process_turns_safe_mode_on(): void {
		reset_phpmailer_instance();

		$order         = $this->placeCartA();
		$notifications = $this->kernel->get( Notifications::class );

		PluginActions::purge();

		foreach ( array( 71, 72, 73 ) as $outboxId ) {
			$notifications->queue( MessageCatalogue::all()[0], new MessageSubject( $order['id'] ), 'outbox:' . $outboxId, $this->databaseNow(), null );
		}

		( new BootOption( $this->db, $this->reporter() ) )->mutate( static fn(): BootRecord => KernelTestCase::installedRecord( KernelTestCase::codeHead() ) );

		$switched = null;
		$switch   = static function () use ( &$switched ): void {
			// The barrier: the first mail was handed over, and another process turns Safe Mode on, as `wp seocart safe-mode on` does.
			$switched ??= ChildProcessProbe::start( dirname( __DIR__, 2 ) . '/Support/Notification/notification-probe.php', array( 'safe-mode', base64_encode( '{}' ) ) )->finish();
		};

		try {
			add_action( 'wp_mail_succeeded', $switch );
			remove_all_actions( JobRunner::HOOK );

			$ran = $this->kernel->get( JobRunner::class )->runDue( 30, 'test' );
		} finally {
			remove_action( 'wp_mail_succeeded', $switch );
			$this->db->execute( 'DELETE FROM %i WHERE option_name = %s', $this->db->prefix() . 'options', BootOption::NAME );
			wp_cache_flush();
		}

		$rows    = $this->messageRows();
		$waiting = array_values( array_filter( $rows, static fn( array $row ): bool => 'queued' === $row['status'] ) );

		$this->assertSame( array( 'on' => true ), $switched, 'Another process turned Safe Mode on after the first mail.' );
		$this->assertSame( 3, $ran['ran'], 'The run went on to the other two messages.' );
		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent, 'Nothing was handed to the transport after Safe Mode began.' );
		$this->assertCount( 1, array_filter( $rows, static fn( array $row ): bool => 'sent' === $row['status'] ) );
		$this->assertSame( array( 0, 0 ), array_map( 'intval', array_column( $waiting, 'attempts' ) ), 'The other two wait, each with its attempt given back.' );
		$this->assertCount( 2, $this->waitingSends(), 'Both are sent when Safe Mode ends.' );
	}
}
