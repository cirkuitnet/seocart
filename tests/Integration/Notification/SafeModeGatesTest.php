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
use SEOCart\Notification\Application\NotificationSettings;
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
use SEOCart\Platform\Logging\CorrelationId;
use SEOCart\Platform\Logging\Reporter;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Support\IdGenerator;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

/**
 * The drainer, the runner and the mailer each built as the kernel builds them, their pause switch the test's: Safe Mode on, then off.
 *
 * In Safe Mode an accepted order's event waits in the outbox, so no message is decided; a job that
 * comes due waits; and a send that was already running when Safe Mode began hands nothing to the
 * transport and gives its attempt back. Once Safe Mode ends, the event is delivered, both messages
 * are decided, and the runner sends them.
 *
 * Planted violation: remove the Safe Mode check from WpMailer::send(): the send that was running
 * when Safe Mode began reaches wp_mail().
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
}
