<?php
/**
 * Tests the notification settings: what the group declares, its switches built from the catalogue, and its checks
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Notification;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\NotificationError;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Platform\Settings\Setting;
use SEOCart\Platform\Settings\Settings;
use SEOCart\Platform\Settings\SettingValues;
use SEOCart\Support\Error\CodedException;
use SEOCart\Support\Schema\Privacy;
use SEOCart\Tests\Fixtures\Notification\FixtureMessage;

/**
 * The `notifications` group: the sender, the reply-to address, the staff recipients and a switch per message, none of it personal data; every value a header is written from is checked.
 *
 * Planted violation: list the message keys a second time in NotificationSettings::settings()
 * (a switch for `order_received` and `staff_new_order` written out by name instead of the loop
 * over the catalogue). The fixture's third entry then has no switch.
 *
 * @since 0.2.0
 */
final class NotificationSettingsTest extends TestCase {

	/**
	 * Sets up Brain Monkey, with gettext returning its text and `is_email()` answering as WordPress's does for the addresses used here.
	 *
	 * @since 0.2.0
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'is_email' )->alias( static fn( string $email ): string|false => false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ? false : $email );
	}

	/**
	 * Tears Brain Monkey down.
	 *
	 * @since 0.2.0
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Tests the group's settings: the four of the sender and the recipients, then one switch per message, every one exposed and public.
	 *
	 * @since 0.2.0
	 */
	public function test_the_group_holds_the_sender_the_recipients_and_one_switch_per_message(): void {
		$defaults = array();

		foreach ( NotificationSettings::settings() as $setting ) {
			$this->assertSame( NotificationSettings::GROUP, $setting->group() );
			$this->assertTrue( $setting->isExposed(), $setting->name() . ' is exposed to the settings operations.' );
			$this->assertSame( Privacy::Public, $setting->field()->privacy(), $setting->name() . ' is no personal data.' );

			$defaults[ $setting->name() ] = $setting->field()->defaultValue();
		}

		$this->assertSame(
			array(
				'from_name'               => '',
				'from_address'            => '',
				'reply_to'                => '',
				'staff_recipients'        => '',
				'order_received_enabled'  => 1,
				'staff_new_order_enabled' => 1,
			),
			$defaults
		);
		$this->assertSame( array_keys( $defaults ), array_map( static fn( Setting $setting ): string => $setting->name(), Settings::registry()->group( NotificationSettings::GROUP ) ), 'The settings registry holds the group.' );
	}

	/**
	 * Tests that a third message of the catalogue gains its switch with no other change, labelled after the message's name.
	 *
	 * @since 0.2.0
	 */
	public function test_a_third_message_gains_its_switch_from_the_catalogue(): void {
		$names = array_map( static fn( Setting $setting ): string => $setting->name(), NotificationSettings::settings( FixtureMessage::catalogue() ) );
		$last  = NotificationSettings::settings( FixtureMessage::catalogue() )[6];

		$this->assertSame( array( 'from_name', 'from_address', 'reply_to', 'staff_recipients', 'order_received_enabled', 'staff_new_order_enabled', 'fixture_packing_slip_enabled' ), $names );
		$this->assertSame( NotificationSettings::switchOf( FixtureMessage::KEY ), $last->name() );
		$this->assertSame( 'Send "Packing slip"', ( $last->field()->label() )() );
		$this->assertSame( 1, $last->field()->defaultValue() );
		$this->assertSame( 0, SettingValues::check( $last, 0 ) );
	}

	/**
	 * Tests that a line break or a control character in the sender's name is refused, and a plain name is kept as given.
	 *
	 * @since 0.2.0
	 */
	public function test_a_line_break_in_the_sender_name_is_refused(): void {
		$name = self::setting( NotificationSettings::FROM_NAME );

		$this->assertSame( 'Café & Co "Store"', SettingValues::check( $name, 'Café & Co "Store"' ) );

		foreach ( array( "Store\r\nBcc: someone@example.com", "Store\nX", "Store\x00", "Store\x7F" ) as $value ) {
			$this->assertRefused( static fn() => SettingValues::check( $name, $value ) );
		}
	}

	/**
	 * Tests that an address setting takes an empty value or one valid address, without the space around it, and refuses anything else.
	 *
	 * @since 0.2.0
	 */
	public function test_an_address_setting_takes_one_valid_address(): void {
		foreach ( array( NotificationSettings::FROM_ADDRESS, NotificationSettings::REPLY_TO ) as $name ) {
			$setting = self::setting( $name );

			$this->assertSame( '', SettingValues::check( $setting, '' ) );
			$this->assertSame( 'orders@example.com', SettingValues::check( $setting, ' orders@example.com ' ) );

			foreach ( array( 'not an address', 'orders@example.com, packing@example.com', "orders@example.com\nBcc: x@example.com" ) as $value ) {
				$this->assertRefused( static fn() => SettingValues::check( $setting, $value ) );
			}
		}
	}

	/**
	 * Tests that the staff recipients are stored in one canonical form: in the order given, each once whatever its case, separated by a comma and a space.
	 *
	 * @since 0.2.0
	 */
	public function test_the_staff_recipients_are_stored_in_one_canonical_form(): void {
		$setting = self::setting( NotificationSettings::STAFF_RECIPIENTS );

		$this->assertSame( '', SettingValues::check( $setting, ' , ' ) );
		$this->assertSame( 'orders@example.com, packing@example.com', SettingValues::check( $setting, ' orders@example.com,packing@example.com ,ORDERS@example.com,' ) );
		$this->assertStringContainsString( 'carries the customer\'s name, addresses, email address and phone number to these mailboxes', $setting->field()->description() );
	}

	/**
	 * Tests that an eleventh staff address, or one address that is not valid among valid ones, is refused.
	 *
	 * @since 0.2.0
	 */
	public function test_an_eleventh_or_a_bad_staff_address_is_refused(): void {
		$setting = self::setting( NotificationSettings::STAFF_RECIPIENTS );
		$ten     = array();

		for ( $n = 1; $n <= NotificationSettings::MOST_STAFF_RECIPIENTS; $n++ ) {
			$ten[] = "staff{$n}@example.com";
		}

		$this->assertSame( implode( ', ', $ten ), SettingValues::check( $setting, implode( ',', $ten ) ) );
		$this->assertRefused( static fn() => SettingValues::check( $setting, implode( ',', $ten ) . ',staff11@example.com' ) );
		$this->assertRefused( static fn() => SettingValues::check( $setting, 'orders@example.com, not-an-address' ) );
		$this->assertRefused( static fn() => SettingValues::check( $setting, "orders@example.com\r\nBcc: x@example.com" ) );
	}

	/**
	 * Tests that every setting with a check names the one error it can raise.
	 *
	 * @since 0.2.0
	 */
	public function test_the_checks_raise_the_one_error_of_the_module(): void {
		foreach ( array( NotificationSettings::FROM_NAME, NotificationSettings::FROM_ADDRESS, NotificationSettings::REPLY_TO, NotificationSettings::STAFF_RECIPIENTS ) as $name ) {
			$this->assertSame( array( NotificationError::InvalidAddress ), self::setting( $name )->errors(), $name );
		}

		$this->assertSame( array( NotificationError::InvalidAddress ), NotificationError::cases() );
		$this->assertSame( 422, NotificationError::definitions()[0]->httpStatus() );
	}

	/**
	 * Returns one setting of the group.
	 *
	 * @since 0.2.0
	 *
	 * @param string $name The setting's name.
	 * @return Setting The setting.
	 */
	private static function setting( string $name ): Setting {
		foreach ( NotificationSettings::settings() as $setting ) {
			if ( $setting->name() === $name ) {
				return $setting;
			}
		}

		self::fail( 'The group has no setting ' . $name );
	}

	/**
	 * Asserts that a check refuses with `notification.invalid_address`.
	 *
	 * @since 0.2.0
	 *
	 * @param callable $check The check.
	 */
	private function assertRefused( callable $check ): void {
		try {
			$check();
			$this->fail( 'The value was accepted.' );
		} catch ( CodedException $refused ) {
			$this->assertSame( NotificationError::InvalidAddress, $refused->errorCode() );
		}
	}
}
