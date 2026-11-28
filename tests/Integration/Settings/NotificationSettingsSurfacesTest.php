<?php
/**
 * Tests the notification settings through the settings operations, on the route and the command
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Settings;

use SEOCart\Application\Operations\OperationRegistry;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Platform\Authorization\Authorizer;
use SEOCart\Platform\Authorization\CapabilityDeclaration;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Secrets\EncryptionKey;
use SEOCart\Platform\Secrets\SecretKeys;
use SEOCart\Platform\Secrets\SecretVault;
use SEOCart\Platform\Settings\Settings;
use SEOCart\Platform\Settings\SettingsOperations;
use SEOCart\Platform\Settings\SettingsService;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Tests\Support\OperationSurfaces;
use WP_UnitTestCase;

/**
 * Each notification setting is written and read through `settings.update_settings` and `settings.get_settings`, on REST and by the command's flags, and refused the same way on both.
 *
 * The group has no operation of its own: the settings operations serve it because its settings
 * are exposed scalars of the one registry.
 *
 * @since 0.2.0
 */
final class NotificationSettingsSurfacesTest extends WP_UnitTestCase {

	/**
	 * The surfaces, wired for the settings operations.
	 *
	 * @since 0.2.0
	 *
	 * @var OperationSurfaces
	 */
	private OperationSurfaces $surfaces;

	/**
	 * Wires the settings operations on every surface.
	 *
	 * @since 0.2.0
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		$database       = new Database(
			$wpdb,
			true,
			static function ( string $code ): void {
				throw new \LogicException( 'The database wrapper reported ' . $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test failure, never rendered.
			}
		);
		$store          = new SettingsStore( Settings::registry(), $database );
		$keys           = new SecretKeys( Settings::registry(), $store, $database, EncryptionKey::fromValue( null ) );
		$service        = new SettingsService( Settings::registry(), $store, new Authorizer( new CapabilityDeclaration() ), new SecretVault( Settings::registry(), $store, $keys ), $database );
		$this->surfaces = new OperationSurfaces( self::registry(), $service );
	}

	/**
	 * Discards the REST server and the Abilities registries.
	 *
	 * @since 0.2.0
	 */
	public function tear_down(): void {
		OperationSurfaces::discard();

		parent::tear_down();
	}

	/**
	 * Tests that each setting of the group is written on the route, read back on the route and the command, and written by the command's flag.
	 *
	 * @since 0.2.0
	 */
	public function test_each_setting_is_written_and_read_on_the_route_and_the_command(): void {
		wp_set_current_user( self::user( array( 'seocart_manage_settings' ) ) );

		$written = array(
			NotificationSettings::FROM_NAME        => 'Example Store',
			NotificationSettings::FROM_ADDRESS     => 'orders@example.com',
			NotificationSettings::REPLY_TO         => 'help@example.com',
			NotificationSettings::STAFF_RECIPIENTS => 'orders@example.com, packing@example.com',
			'order_received_enabled'               => 0,
			'staff_new_order_enabled'              => 0,
		);

		$response = $this->surfaces->rest( 'PATCH', '/settings', $written );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $written, array_intersect_key( $response->get_data(), $written ) );
		$this->assertSame( $written, array_intersect_key( $this->surfaces->rest( 'GET', '/settings' )->get_data(), $written ) );
		$this->assertSame( 'orders@example.com', self::stored( 'seocart_notifications_from_address' ) );

		$read = $this->surfaces->cli( 'seocart settings get', array(), array() );

		$this->assertNull( $read['failure'] );
		$this->assertSame( $written, array_intersect_key( (array) ( $read['printed']['item'] ?? array() ), $written ) );

		$command = $this->surfaces->cli(
			'seocart settings update',
			array(),
			array(
				NotificationSettings::STAFF_RECIPIENTS => 'Packing@example.com,orders@example.com,packing@example.com',
				'order_received_enabled'               => '1',
				NotificationSettings::FROM_NAME        => '',
			)
		);

		$this->assertNull( $command['failure'] );
		$this->assertSame( 'Packing@example.com, orders@example.com', $command['printed']['item'][ NotificationSettings::STAFF_RECIPIENTS ] ?? null, 'The command stores the canonical form.' );
		$this->assertSame( 1, $command['printed']['item']['order_received_enabled'] ?? null );
		$this->assertSame( '', $command['printed']['item'][ NotificationSettings::FROM_NAME ] ?? null );
	}

	/**
	 * Tests that a line break in the sender's name, an eleventh staff address and an address that is not valid are refused with `notification.invalid_address` on the route and the command, and nothing is stored.
	 *
	 * @since 0.2.0
	 */
	public function test_a_value_a_header_must_not_carry_is_refused_everywhere(): void {
		wp_set_current_user( self::user( array( 'seocart_manage_settings' ) ) );

		$eleven = array();

		for ( $n = 1; $n <= NotificationSettings::MOST_STAFF_RECIPIENTS + 1; $n++ ) {
			$eleven[] = "staff{$n}@example.com";
		}

		$refused = array(
			array( NotificationSettings::FROM_NAME => "Example Store\r\nBcc: someone@example.com" ),
			array( NotificationSettings::STAFF_RECIPIENTS => implode( ',', $eleven ) ),
			array( NotificationSettings::FROM_ADDRESS => 'not an address' ),
			array( NotificationSettings::REPLY_TO => 'help@example.com, other@example.com' ),
			array( NotificationSettings::STAFF_RECIPIENTS => 'orders@example.com, nobody' ),
		);

		foreach ( $refused as $change ) {
			$response = $this->surfaces->rest( 'PATCH', '/settings', $change );

			$this->assertSame( 422, $response->get_status(), (string) wp_json_encode( $change ) );
			$this->assertSame( 'notification.invalid_address', $response->as_error()->get_error_code() );

			$command = $this->surfaces->cli( 'seocart settings update', array(), $change );

			$this->assertNull( $command['printed'] );
			$this->assertStringStartsWith( 'notification.invalid_address: ', (string) $command['failure'] );
		}

		foreach ( array( 'from_name', 'from_address', 'reply_to', 'staff_recipients' ) as $name ) {
			$this->assertNull( self::stored( 'seocart_notifications_' . $name ), 'A refused change was stored: ' . $name );
		}

		$this->assertSame( array(), $this->surfaces->reported, 'A refusal the client caused was reported as an internal failure.' );
	}

	/**
	 * Tests that a switch outside 0 and 1 is refused by the route's schema.
	 *
	 * @since 0.2.0
	 */
	public function test_a_switch_takes_0_or_1(): void {
		wp_set_current_user( self::user( array( 'seocart_manage_settings' ) ) );

		$response = $this->surfaces->rest( 'PATCH', '/settings', array( 'order_received_enabled' => 2 ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->as_error()->get_error_code() );
		$this->assertNull( self::stored( 'seocart_notifications_order_received_enabled' ) );
	}

	/**
	 * Tests that a user without the settings capability neither reads nor changes the group, on the route or the command.
	 *
	 * @since 0.2.0
	 */
	public function test_the_group_is_refused_without_the_settings_capability(): void {
		wp_set_current_user( self::user( array( 'seocart_manage_inventory' ) ) );

		$this->assertSame( 403, $this->surfaces->rest( 'GET', '/settings' )->get_status() );
		$this->assertSame( 403, $this->surfaces->rest( 'PATCH', '/settings', array( NotificationSettings::FROM_ADDRESS => 'orders@example.com' ) )->get_status() );
		$this->assertStringStartsWith( 'rest_forbidden: ', (string) $this->surfaces->cli( 'seocart settings get', array(), array() )['failure'] );
		$this->assertStringStartsWith( 'rest_forbidden: ', (string) $this->surfaces->cli( 'seocart settings update', array(), array( NotificationSettings::FROM_ADDRESS => 'orders@example.com' ) )['failure'] );
		$this->assertNull( self::stored( 'seocart_notifications_from_address' ) );
	}

	/**
	 * Returns a registry holding the two settings operations, as the production list adds them.
	 *
	 * @since 0.2.0
	 *
	 * @return OperationRegistry The registry.
	 */
	private static function registry(): OperationRegistry {
		$registry = new OperationRegistry();

		$registry->add( SettingsOperations::GET, array( SettingsOperations::class, 'get' ) );
		$registry->add( SettingsOperations::UPDATE, array( SettingsOperations::class, 'update' ) );

		return $registry;
	}

	/**
	 * Reads what an option stores from the options table, bypassing every cache.
	 *
	 * @since 0.2.0
	 *
	 * @param string $option The option.
	 * @return string|null The stored value, or null when none is stored.
	 */
	private static function stored( string $option ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test reads what was really stored.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Creates a user holding exactly the given capabilities.
	 *
	 * @since 0.2.0
	 *
	 * @param string[] $capabilities The capabilities.
	 * @return int The user id.
	 */
	private static function user( array $capabilities ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = get_user_by( 'id', $user_id );

		foreach ( $capabilities as $capability ) {
			$user->add_cap( $capability );
		}

		return $user_id;
	}
}
