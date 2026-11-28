<?php
/**
 * Tests the store's mail on a network: a site's messages are its own, decided, queued and sent as that site
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Platform\Database\MigrationRunOptions;
use SEOCart\Platform\Database\Migrator;
use SEOCart\Platform\Events\OutboxDrainer;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

/**
 * An order accepted on a second site of a network, its event drained from a request of the first, has its messages in the second site's tables and jobs, and its staff mail goes to the second site's administration email, signed with its title.
 *
 * Runs on a network only: `WP_MULTISITE=1 composer test:integration`.
 *
 * @since 0.2.0
 */
final class NetworkMessageTest extends NotificationTestCase {

	/**
	 * The second site, while it exists.
	 *
	 * @since 0.2.0
	 *
	 * @var int|null
	 */
	private ?int $site = null;

	/**
	 * Skips on a single site.
	 *
	 * @since 0.2.0
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs on a network only: set WP_MULTISITE=1.' );
		}
	}

	/**
	 * Deletes the second site, and its tables with it.
	 *
	 * @since 0.2.0
	 */
	public function tear_down(): void {
		if ( null !== $this->site && null !== get_site( $this->site ) ) {
			wp_delete_site( $this->site );
		}

		parent::tear_down();
	}

	/**
	 * Tests that the second site's order is decided into the second site's record and jobs, from a drain of the first site's request, and sent as the second site.
	 *
	 * @since 0.2.0
	 */
	public function test_a_second_sites_messages_are_its_own(): void {
		$site = wp_insert_site(
			array(
				'domain' => get_network()->domain,
				'path'   => '/notifications-second/',
				'title'  => 'Second Store',
			)
		);

		$this->assertIsInt( $site, is_wp_error( $site ) ? $site->get_error_message() : 'The site was not created.' );

		$this->site = $site;

		switch_to_blog( $site );

		try {
			// What the site's first request does: Action Scheduler creates its tables, and the plugin installs its own.
			( new \ActionScheduler_StoreSchema() )->register_tables( true );
			( new \ActionScheduler_LoggerSchema() )->register_tables( true );
			$this->kernel->get( Migrator::class )->migrate( new MigrationRunOptions( 0 ) );
			update_option( 'admin_email', 'owner@second.example.com' );

			$order = $this->placeCartA();
		} finally {
			restore_current_blog();
		}

		$this->assertSame( array(), $this->messageRows(), 'Nothing is decided on the first site.' );

		// The first site's request drains what the second site stored, as the end of a request does.
		$this->kernel->get( OutboxDrainer::class )->drainAtEndOfRequest( array( $site ) );

		$this->assertSame( array(), $this->messageRows(), 'The first site\'s record holds none of the second site\'s messages.' );

		switch_to_blog( $site );

		try {
			reset_phpmailer_instance();

			$rows = $this->messageRows();

			$this->assertSame( array( MessageCatalogue::ORDER_RECEIVED, MessageCatalogue::STAFF_NEW_ORDER ), array_column( $rows, 'message_key' ) );
			$this->assertSame( array( $order['id'], $order['id'] ), array_map( 'intval', array_column( $rows, 'order_id' ) ) );
			$this->assertCount( 2, $this->waitingSends(), 'The second site\'s jobs are in its own queue.' );

			$this->kernel->get( SendMessage::class )->handle( array( 'id' => (int) $rows[1]['id'] ) );

			$sent = tests_retrieve_phpmailer_instance()->get_sent( 0 );

			$this->assertSame( array( 'owner@second.example.com' ), array_column( $sent->to, 0 ), 'The staff mail goes to the second site\'s administration email.' );
			$this->assertStringContainsString( 'Second Store', $sent->body, 'It is signed with the second site\'s title.' );
		} finally {
			restore_current_blog();
		}
	}
}
