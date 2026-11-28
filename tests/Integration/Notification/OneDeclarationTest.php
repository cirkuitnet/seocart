<?php
/**
 * Tests that a message is one catalogue entry and one composer: a third one is decided, switched, composed, sent and documented with no other change
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\Composer;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\MessageDecider;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Notification\Application\ReportCode;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Platform\Settings\SettingsRegistry;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Tests\Fixtures\Notification\FixtureComposer;
use SEOCart\Tests\Fixtures\Notification\FixtureMessage;
use SEOCart\Tests\Support\Notification\NotificationTestCase;
use SEOCart\Tests\Support\Notification\ScriptedMailer;
use SEOCart\Tools\Docs\NotificationsReference;

/**
 * The production catalogue with the fixture's third entry after it, handed to each consumer the kernel hands MessageCatalogue::all(): the settings, the listener, the send job and the reference page.
 *
 * Planted violation: list the message keys a second time in NotificationSettings::settings(), a
 * switch written out for `order_received` and `staff_new_order` instead of the loop over the
 * catalogue: the fixture's message has no switch, and is neither decided nor documented with one.
 *
 * @since 0.2.0
 */
final class OneDeclarationTest extends NotificationTestCase {

	/**
	 * Tests that the fixture's message is decided by the event, switched by its own setting, composed by its composer, sent, and documented.
	 *
	 * @since 0.2.0
	 */
	public function test_a_third_message_needs_one_entry_and_one_composer(): void {
		$catalogue = FixtureMessage::catalogue();
		$store     = new SettingsStore( new SettingsRegistry( NotificationSettings::settings( $catalogue ) ), $this->db );
		$switch    = NotificationSettings::switchOf( FixtureMessage::KEY );
		$report    = static function ( ReportCode $code, array $context ): void {
			unset( $code, $context );
		};

		$this->assertArrayHasKey( $switch, ( new NotificationSettings( $store, $catalogue ) )->values(), 'The fixture message is switched by a setting of its own.' );

		$order    = $this->placeCartA();
		$stored   = $this->storedPlacement( $order['uuid'] );
		$notifies = $this->kernel->get( Notifications::class );

		$this->assertNotNull( $stored );

		( new MessageDecider( $catalogue, new NotificationSettings( $store, $catalogue ), $notifies, $report ) )->on( $stored['event'], $stored['envelope'] );

		$rows = $this->messageRows();

		$this->assertSame( array( MessageCatalogue::ORDER_RECEIVED, MessageCatalogue::STAFF_NEW_ORDER, FixtureMessage::KEY ), array_column( $rows, 'message_key' ), 'The event decides the third message.' );
		$this->assertSame( (string) FixtureMessage::REFERENCE_ID, (string) $rows[2]['reference_id'] );

		$mailer = new ScriptedMailer();
		$sender = new SendMessage(
			new MysqlMessageLog( $this->db ),
			$catalogue,
			fn( string $composer ): Composer => FixtureComposer::class === $composer ? new FixtureComposer() : $this->kernel->get( $composer ),
			$mailer,
			static fn(): string => 'shop.example.com',
			$report
		);

		$this->assertNull( $sender->handle( array( 'id' => (int) $rows[2]['id'] ) ) );
		$this->assertCount( 1, $mailer->sent );
		$this->assertSame( array( FixtureComposer::TO ), $mailer->sent[0]['mail']->to );
		$this->assertSame( 'Packing slip 7 for order ' . $order['id'], $mailer->sent[0]['mail']->message->subject, 'Its own composer wrote it.' );
		$this->assertSame( 'sent', $this->messageRows()[2]['status'] );

		$this->assertStringContainsString( "## Packing slip\n", ( new NotificationsReference( $catalogue ) )->generate( '' )->content, 'The reference page documents it.' );

		$store->writeScalars( array( $switch => 0 ) );

		$second = $this->placeCartA( 'attempt-2' );
		$event  = $this->storedPlacement( $second['uuid'] );

		$this->assertNotNull( $event );

		( new MessageDecider( $catalogue, new NotificationSettings( $store, $catalogue ), $notifies, $report ) )->on( $event['event'], $event['envelope'] );

		$decided = array_column( array_filter( $this->messageRows(), static fn( array $row ): bool => (int) $row['order_id'] === $second['id'] ), 'message_key' );

		$this->assertSame( array( MessageCatalogue::ORDER_RECEIVED, MessageCatalogue::STAFF_NEW_ORDER ), array_values( $decided ), 'Its switch turned off, the third message is not decided.' );

		foreach ( NotificationSettings::settings( $catalogue ) as $setting ) {
			delete_option( $setting->optionName() );
		}
	}
}
