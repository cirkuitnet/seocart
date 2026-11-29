<?php
/**
 * Tests what the two messages of an accepted order say, written from real orders
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\Composers\OrderReceived;
use SEOCart\Notification\Application\Composers\StaffNewOrder;
use SEOCart\Notification\Application\Draft;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Notification\Domain\Message;
use SEOCart\Notification\Infrastructure\Mail\HtmlBody;
use SEOCart\Notification\Infrastructure\Mail\TextBody;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Payment\Domain\OfflineMethod;
use SEOCart\Payment\Infrastructure\PaymentTables;
use SEOCart\Platform\Settings\Settings;
use SEOCart\Platform\Settings\SettingsService;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Tests\Support\CreatesUsers;
use SEOCart\Tests\Support\GrantsCapabilities;
use SEOCart\Tests\Support\Notification\MailBodies;
use SEOCart\Tests\Support\Notification\NotificationTestCase;
use SEOCart\Tests\Support\Payment\GatewayCommandRecorder;
use SEOCart\Tests\Support\Payment\GatewayKernel;

// phpcs:disable WordPress.WP.AlternativeFunctions -- The test writes the offline method's settings file, as `wp seocart gateway configure` reads it.

/**
 * "Order received" and the staff "New order", each drafted from an order placed through the production wiring and written in en_US.
 *
 * Each case changes one thing of the order as its own rows keep it, where the placement has no
 * switch for it (the tax basis of its lines, the extra days of a transfer, a value of a field, an
 * address a shopper typed), and reads what the message says.
 *
 * Planted violations, each shown red and removed:
 *
 * - remove the status check from OrderSummaries::read(): an order cancelled before its message is
 *   sent is mailed;
 * - put the billing first name in OrderReceived's subject: the subject carries a shopper's text.
 *
 * @since 0.2.0
 */
final class CompositionTest extends NotificationTestCase {

	use CreatesUsers;
	use GrantsCapabilities;

	/**
	 * The settings files the test wrote.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * Removes the users, the methods' settings, the files and the notification settings the test wrote.
	 *
	 * @since 0.2.0
	 */
	public function tear_down(): void {
		$this->deleteCreatedUsers();
		GatewayKernel::deleteOptions();

		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}

		foreach ( NotificationSettings::settings() as $setting ) {
			delete_option( $setting->optionName() );
		}

		parent::tear_down();
	}

	/**
	 * Tests the confirmation of a card order: to the address given at checkout, its number, date, lines, totals, method and addresses, no note, and the store's name and address.
	 *
	 * @since 0.2.0
	 */
	public function test_a_card_order_is_confirmed_to_the_address_given_at_checkout(): void {
		$order   = $this->placeCartA();
		$draft   = $this->kernel->get( OrderReceived::class )->draft( $order['id'], null );
		$message = $draft->write( 'en_US' );
		$summary = $message->summary;

		$this->assertNull( $draft->skipped );
		$this->assertSame( array( 'ada@example.com' ), $draft->to );
		$this->assertSame( 'en_US', $draft->locale, 'A customer\'s message wants the order\'s locale.' );
		$this->assertSame( 'Order ' . $order['number'] . ' received', $message->subject );
		$this->assertSame( 'Thanks for your order', $message->heading );
		$this->assertSame( array( 'We have received your order ' . $order['number'] . '.' ), $message->intro );
		$this->assertNotNull( $summary );
		$this->assertSame( array( 'Order number', 'Order date', 'Payment method' ), array_column( $summary->facts, 'label' ) );
		$this->assertSame( $order['number'], $summary->facts[0]->value );
		$this->assertSame( 'Mug', $summary->lines[0]->item );
		$this->assertSame( '× 1', $summary->lines[0]->quantity );
		$this->assertSame( '', $summary->lines[0]->detail, 'A customer is not shown the SKU.' );
		$this->assertSame( 'Total', $summary->totals[ count( $summary->totals ) - 1 ]->label );
		$this->assertSame( array( 'Shipping address', 'Billing address' ), array_column( $summary->addresses, 'title' ) );
		$this->assertSame( array( 'Ada Lovelace', '12 St James\'s Square', 'London SW1Y 4JH', 'US' ), $summary->addresses[1]->lines );
		$this->assertSame( array(), $message->notes, 'A card order has no note.' );
		$this->assertSame( array( get_bloginfo( 'name' ), home_url( '/' ) ), array( $message->footer->storeName, $message->footer->address ) );
		$this->assertBodiesAreClean( $message, $order['uuid'] );
	}

	/**
	 * Tests that an offline order's confirmation says how to pay, in the merchant's words, and names the method by the merchant's label.
	 *
	 * @since 0.2.0
	 */
	public function test_an_offline_order_says_how_to_pay(): void {
		$this->configureBankTransfer(
			array(
				OfflineMethod::LABEL        => 'Pay by bank',
				OfflineMethod::INSTRUCTIONS => "Pay into account 00000000, quoting your order number.\nWe ship once the money arrives.",
			)
		);

		$order   = $this->placeOffline();
		$message = $this->kernel->get( OrderReceived::class )->draft( $order['id'], null )->write( 'en_US' );

		$this->assertSame( 'Pay by bank', $message->summary?->facts[2]->value );
		$this->assertCount( 1, $message->notes );
		$this->assertSame( 'How to pay', $message->notes[0]->title );
		$this->assertSame( array( 'Pay into account 00000000, quoting your order number.', 'We ship once the money arrives.' ), $message->notes[0]->paragraphs );
		$this->assertBodiesAreClean( $message, $order['uuid'] );
	}

	/**
	 * Tests that an order with no intent, which had nothing to pay, has no method line.
	 *
	 * @since 0.2.0
	 */
	public function test_an_order_with_nothing_due_has_no_method_line(): void {
		$order = $this->placeCartA();

		$this->db->execute( 'DELETE FROM %i WHERE order_id = %d', $this->db->table( PaymentTables::INTENTS ), $order['id'] );

		$message = $this->kernel->get( OrderReceived::class )->draft( $order['id'], null )->write( 'en_US' );

		$this->assertSame( array( 'Order number', 'Order date' ), array_column( $message->summary->facts ?? array(), 'label' ) );
	}

	/**
	 * Tests the delivery note of an order that waits for a transfer: none at null or 0 days, the locale's singular at 1, its plural at 3, and no title.
	 *
	 * @since 0.2.0
	 */
	public function test_the_delivery_note_follows_the_extra_days_in_the_locales_plural(): void {
		$order    = $this->placeCartA();
		$composer = $this->kernel->get( OrderReceived::class );

		foreach ( array(
			'null' => null,
			'0'    => 0,
			'1'    => 1,
			'3'    => 3,
		) as $label => $days ) {
			$this->db->execute( 'UPDATE %i SET transfer_lead_days = ' . ( null === $days ? 'NULL' : '%d' ) . ' WHERE id = %d', ...array_merge( array( $this->db->table( OrderTables::ORDERS ) ), null === $days ? array() : array( $days ), array( $order['id'] ) ) );

			$notes = $composer->draft( $order['id'], null )->write( 'en_US' )->notes;

			if ( null === $days || 0 === $days ) {
				$this->assertSame( array(), $notes, "No delivery note at {$label} days." );

				continue;
			}

			$this->assertCount( 1, $notes );
			$this->assertNull( $notes[0]->title, 'The delivery note is information, not a warning: it has no title.' );
			$this->assertSame( array( 1 === $days ? 'We\'re bringing your items together before they ship. Allow 1 extra day.' : 'We\'re bringing your items together before they ship. Allow 3 extra days.' ), $notes[0]->paragraphs );
		}
	}

	/**
	 * Tests that an order's note and a select's value are written as the order kept their labels and values.
	 *
	 * @since 0.2.0
	 */
	public function test_field_values_are_written_as_the_order_kept_them(): void {
		$order = $this->placeCartA();
		$table = $this->db->table( OrderTables::FIELD_VALUES );

		$this->db->execute( 'DELETE FROM %i WHERE order_id = %d', $table, $order['id'] );
		$this->db->execute( "INSERT INTO %i ( order_id, field_key, field_source, section, type, label_snapshot, field_value, value_label_snapshot, locale_snapshot, position ) VALUES ( %d, 'order_note', 'core', 'order', 'textarea', 'Order note', 'Leave it by the door.', NULL, 'en_US', 1 )", $table, $order['id'] );
		$this->db->execute( "INSERT INTO %i ( order_id, field_key, field_source, section, type, label_snapshot, field_value, value_label_snapshot, locale_snapshot, position ) VALUES ( %d, 'acme_gift_wrap', 'acme', 'order', 'select', 'Gift wrap', 'red', 'Red paper', 'en_US', 2 )", $table, $order['id'] );

		$message = $this->kernel->get( OrderReceived::class )->draft( $order['id'], null )->write( 'en_US' );

		$this->assertSame( array( array( 'Order note', 'Leave it by the door.' ), array( 'Gift wrap', 'Red paper' ) ), array_map( static fn( $row ): array => array( $row->label, $row->value ), $message->summary->fields ?? array() ) );
	}

	/**
	 * Tests the tax by the mode the order recorded: a row above the total without tax, a sentence under it with tax.
	 *
	 * @since 0.2.0
	 */
	public function test_the_tax_is_a_row_without_tax_and_a_sentence_with_it(): void {
		$order    = $this->placeCartA();
		$composer = $this->kernel->get( OrderReceived::class );
		$net      = $composer->draft( $order['id'], null )->write( 'en_US' )->summary;

		$this->assertNotNull( $net );
		$this->assertContains( 'Tax', array_column( $net->totals, 'label' ) );
		$this->assertNull( $net->taxNote );

		$this->db->execute( "UPDATE %i SET tax_display_mode_snapshot = 'incl' WHERE id = %d", $this->db->table( OrderTables::ORDERS ), $order['id'] );
		$this->db->execute( "UPDATE %i SET tax_display_mode = 'incl' WHERE order_id = %d", $this->db->table( OrderTables::TOTALS ), $order['id'] );

		$gross = $composer->draft( $order['id'], null )->write( 'en_US' )->summary;

		$this->assertNotNull( $gross );
		$this->assertNotContains( 'Tax', array_column( $gross->totals, 'label' ) );
		$this->assertMatchesRegularExpression( '/^Includes .+ tax$/', (string) $gross->taxNote );
		$this->assertSame( array( 'Subtotal', 'Shipping', 'Total' ), array_column( $gross->totals, 'label' ), 'No discount or fee row for an order with none.' );
	}

	/**
	 * Tests the three skips: an order gone, an order cancelled before its message was sent, and an address that is no address.
	 *
	 * @since 0.2.0
	 */
	public function test_a_message_with_nothing_to_write_to_is_skipped_with_its_code(): void {
		$composer = $this->kernel->get( OrderReceived::class );

		$this->assertSame( Draft::ORDER_MISSING, $composer->draft( 999999, null )->skipped );

		$order = $this->placeCartA();

		$this->db->execute( "UPDATE %i SET email = 'erased' WHERE id = %d", $this->db->table( OrderTables::ORDERS ), $order['id'] );

		$this->assertSame( Draft::NO_RECIPIENT, $composer->draft( $order['id'], null )->skipped );

		$this->db->execute( "UPDATE %i SET status = 'cancelled' WHERE id = %d", $this->db->table( OrderTables::ORDERS ), $order['id'] );

		$this->assertSame( Draft::ORDER_ENDED, $composer->draft( $order['id'], null )->skipped );
		$this->assertSame( Draft::ORDER_ENDED, $this->kernel->get( StaffNewOrder::class )->draft( $order['id'], null )->skipped );
	}

	/**
	 * Tests the staff message: one mail to both staff recipients, in the site's locale, each line's SKU, where the order ships from and the customer's contact.
	 *
	 * @since 0.2.0
	 */
	public function test_the_staff_message_goes_to_the_staff_recipients_with_what_packing_needs(): void {
		( new SettingsStore( Settings::registry(), $this->db ) )->writeScalars( array( NotificationSettings::STAFF_RECIPIENTS => 'orders@example.com, packing@example.com' ) );

		$order   = $this->placeCartA();
		$draft   = $this->kernel->get( StaffNewOrder::class )->draft( $order['id'], null );
		$message = $draft->write( 'en_US' );
		$summary = $message->summary;

		$this->assertSame( array( 'orders@example.com', 'packing@example.com' ), $draft->to, 'One mail to both recipients.' );
		$this->assertSame( get_locale(), $draft->locale );
		$this->assertSame( 'New order ' . $order['number'], $message->subject );
		$this->assertNotNull( $summary );
		$this->assertStringStartsWith( 'SKU SKU-', $summary->lines[0]->detail );
		$this->assertContains( 'Ships from', array_column( $summary->facts, 'label' ), 'A single-location order names its location.' );
		$this->assertSame( array( 'Shipping address', 'Billing address', 'Customer' ), array_column( $summary->addresses, 'title' ) );
		$this->assertSame( array( 'ada@example.com' ), $summary->addresses[2]->lines );
		$this->assertBodiesAreClean( $message, $order['uuid'] );
	}

	/**
	 * Tests that an empty staff setting sends to the site's administration email, and an administration email that is no address leaves nobody.
	 *
	 * @since 0.2.0
	 */
	public function test_an_empty_staff_setting_sends_to_the_administration_email(): void {
		$order    = $this->placeCartA();
		$composer = $this->kernel->get( StaffNewOrder::class );

		$this->assertSame( array( (string) get_option( 'admin_email' ) ), $composer->draft( $order['id'], null )->to );

		$nobody = static fn(): string => 'nobody';

		add_filter( 'pre_option_admin_email', $nobody );

		try {
			$this->assertSame( Draft::NO_RECIPIENT, $composer->draft( $order['id'], null )->skipped );
		} finally {
			remove_filter( 'pre_option_admin_email', $nobody );
		}
	}

	/**
	 * Tests that what a shopper typed into a name, an address line and a note is escaped in HTML, plain in text, and reaches no header.
	 *
	 * @since 0.2.0
	 */
	public function test_what_a_shopper_typed_is_escaped_and_reaches_no_header(): void {
		$order   = $this->placeCartA();
		$typed   = "Ada <script>alert(1)</script> & \"Co\"\nBcc: someone@example.com";
		$address = $this->db->table( OrderTables::ADDRESSES );

		$this->db->execute( 'UPDATE %i SET first_name = %s, line1 = %s WHERE order_id = %d', $address, $typed, $typed, $order['id'] );
		$this->db->execute( "INSERT INTO %i ( order_id, field_key, field_source, section, type, label_snapshot, field_value, value_label_snapshot, locale_snapshot, position ) VALUES ( %d, 'order_note', 'core', 'order', 'textarea', 'Order note', %s, NULL, 'en_US', 9 )", $this->db->table( OrderTables::FIELD_VALUES ), $order['id'], $typed );

		foreach ( array( OrderReceived::class, StaffNewOrder::class ) as $class ) {
			$draft   = $this->kernel->get( $class )->draft( $order['id'], null );
			$message = $draft->write( 'en_US' );
			$html    = HtmlBody::render( $message, 'en_US' );

			$this->assertStringNotContainsString( '<script', $html, $class );
			$this->assertStringContainsString( 'Ada &lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;Co&quot; Bcc: someone@example.com', $html, $class );
			$this->assertStringNotContainsString( 'script', $message->subject, $class );
			$this->assertStringNotContainsString( 'Ada', $message->subject, $class . ': no shopper-typed value in a subject.' );
			$this->assertSame( array(), array_filter( $draft->to, static fn( string $to ): bool => str_contains( $to, 'someone' ) ), $class );
			$this->assertSame( array(), MailBodies::sentencesMissingFromHtml( TextBody::render( $message, 'en_US' ), $html ), $class );
		}
	}

	/**
	 * Asserts what both bodies of a message must hold and must not: every sentence of the text in the HTML, no image, script, foreign link or plugin name, and no identifier of the order but its number.
	 *
	 * @since 0.2.0
	 *
	 * @param Message $message   The message.
	 * @param string  $orderUuid The order's uuid.
	 */
	private function assertBodiesAreClean( Message $message, string $orderUuid ): void {
		$html = HtmlBody::render( $message, 'en_US' );
		$text = TextBody::render( $message, 'en_US' );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$this->assertSame( array(), MailBodies::sentencesMissingFromHtml( $text, $html ) );

		foreach ( array( $html, $text ) as $body ) {
			$this->assertSame( array(), MailBodies::forbiddenIn( $body, $host, $message->footer->storeName ) );
			$this->assertStringNotContainsString( $orderUuid, $body, 'A body names the order by its uuid.' );
			$this->assertDoesNotMatchRegularExpression( '/[0-9a-f]{32}/i', $body, 'A body holds what reads as a key or a token.' );
		}
	}

	/**
	 * Configures the bank transfer method as `wp seocart gateway configure` does, from a file only its owner can read.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, string> $values The method's settings.
	 */
	private function configureBankTransfer( array $values ): void {
		$operator = $this->userGranted( SettingsService::SECRETS_CAPABILITY );
		$command  = new GatewayCommandRecorder( $this->kernel );
		$file     = (string) wp_tempnam( 'seocart-offline' );

		$this->files[] = $file;

		file_put_contents( $file, (string) wp_json_encode( $values ) );
		chmod( $file, 0600 );

		$this->assertSame(
			0,
			$command->run(
				array( 'configure', OfflineMethod::BankTransfer->value ),
				array(
					'mode'      => 'live',
					'from-file' => $file,
				),
				$operator->userId()
			),
			$command->printed()
		);
	}

	/**
	 * Places one unit of a product by bank transfer, with no payment data.
	 *
	 * @since 0.2.0
	 *
	 * @return array{id: int, uuid: string, number: string} The order.
	 */
	private function placeOffline(): array {
		$cart = $this->readyCart( array( $this->sellable() => 1 ) );

		$this->writeCheckout( $cart->version, OfflineMethod::BankTransfer->value );

		$input = $this->placeInput( 'offline-1' );

		unset( $input['payment_data'] );

		$answer = $this->freshPlacement()->place( $input, self::guest() );

		$this->assertSame( 'approved', $answer['outcome'] ?? null, (string) wp_json_encode( $answer ) );

		return $this->order( (string) $answer['order_uuid'] );
	}
}
