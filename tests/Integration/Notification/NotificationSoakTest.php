<?php
/**
 * Measures how many messages the job runner sends a minute, over two thousand queued messages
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
use SEOCart\Platform\Jobs\JobQueue;
use SEOCart\Platform\Jobs\JobRunner;
use SEOCart\Tests\Support\Jobs\PluginActions;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The figure is printed for the report.

/**
 * Two thousand messages queued over ten placed orders, both messages of each, run by the plugin's runner through the library's queue with WordPress's mock mailer: the messages completed a minute and the failed ratio, printed.
 *
 * The mock mailer accepts every mail, so the run measures the job queue, the database and the
 * writing of each message, not delivery. A message's outcome is its row's: every message must end,
 * none left waiting or being sent; one that failed is counted once, from its row, and the jobs the
 * queue counted failed are printed beside it, since a message that fails also fails its job. The
 * rate is a trend; the failed ratio fails the test above FAILED_RATIO_LIMIT. It runs only when
 * SEOCART_SOAK is 1, in the `soak` group: `SEOCART_SOAK=1 composer test:soak`.
 *
 * @since 0.2.0
 *
 * @group soak
 */
final class NotificationSoakTest extends NotificationTestCase {

	/**
	 * How many messages are queued.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const MESSAGES = 2000;

	/**
	 * How many orders they are spread over.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const ORDERS = 10;

	/**
	 * The longest the run may take, in seconds.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const BUDGET_SECONDS = 900;

	/**
	 * The most messages that may end failed, in percent of those queued.
	 *
	 * @since 0.2.0
	 *
	 * @var float
	 */
	private const FAILED_RATIO_LIMIT = 0.5;

	/**
	 * Skips the test unless the soak is switched on.
	 *
	 * @since 0.2.0
	 */
	public function set_up(): void {
		parent::set_up();

		if ( '1' !== getenv( 'SEOCART_SOAK' ) ) {
			$this->markTestSkipped( 'The soak queues two thousand messages; run it with SEOCART_SOAK=1 composer test:soak.' );
		}
	}

	/**
	 * Tests that two thousand queued messages all end, few enough of them failed, and prints how fast.
	 *
	 * @since 0.2.0
	 */
	public function test_two_thousand_messages_end_and_the_rate_is_printed(): void {
		$orders = array();

		for ( $n = 0; $n < self::ORDERS; $n++ ) {
			$orders[] = $this->placeCartA( 'soak-' . $n );
		}

		PluginActions::purge();
		reset_phpmailer_instance();

		$notifications = $this->kernel->get( Notifications::class );
		$catalogue     = MessageCatalogue::all();
		$now           = $this->databaseNow();

		for ( $n = 0; $n < self::MESSAGES; $n++ ) {
			$notifications->queue( $catalogue[ $n % 2 ], new MessageSubject( $orders[ $n % self::ORDERS ]['id'] ), 'soak:' . intdiv( $n, 2 ), $now, null );
		}

		$this->assertCount( self::MESSAGES, $this->waitingSends() );

		remove_all_actions( JobRunner::HOOK );

		$runner  = $this->kernel->get( JobRunner::class );
		$started = hrtime( true );

		while ( array() !== PluginActions::pending() && hrtime( true ) - $started < self::BUDGET_SECONDS * 1000000000 ) {
			$runner->runDue( 60, 'soak' );
		}

		$seconds = ( hrtime( true ) - $started ) / 1e9;
		$states  = array_count_values( array_column( $this->messageRows(), 'status' ) );
		$sent    = (int) ( $states['sent'] ?? 0 );
		$failed  = (int) ( $states['failed'] ?? 0 );
		$active  = (int) ( $states['queued'] ?? 0 ) + (int) ( $states['sending'] ?? 0 );
		$ratio   = $failed / self::MESSAGES * 100;

		fwrite(
			STDOUT,
			sprintf(
				"\nThe soak on %s with WordPress's mock mailer (the queue, the database and the writing of each message, not delivery): %d messages over %d orders, %d sent, %d failed, %d still waiting or being sent; %d failed jobs; in %.1f s: %.0f completed a minute, failed ratio %.2f %% (limit %.2f %%).\n",
				$this->db->server()->label(),
				self::MESSAGES,
				self::ORDERS,
				$sent,
				$failed,
				$active,
				$this->kernel->get( JobQueue::class )->report()->failed,
				$seconds,
				( self::MESSAGES - $active ) / max( $seconds, 0.001 ) * 60,
				$ratio,
				self::FAILED_RATIO_LIMIT
			)
		);

		$this->assertSame( self::MESSAGES, array_sum( $states ), 'Every message has its row.' );
		$this->assertSame( 0, $active, 'Every message ended: none is left waiting or being sent.' );
		$this->assertLessThanOrEqual( self::FAILED_RATIO_LIMIT, $ratio, 'More messages failed than the limit allows.' );
		$this->assertCount( $sent, tests_retrieve_phpmailer_instance()->mock_sent, 'Each message sent is one mail.' );
	}
}
