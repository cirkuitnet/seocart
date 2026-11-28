<?php
/**
 * NotificationSettings: the store's sender, its staff recipients and each message's switch
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Platform\Settings\Setting;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Support\Error\CodedException;
use SEOCart\Support\Schema\FieldSpec;
use SEOCart\Support\Schema\FieldType;

defined( 'ABSPATH' ) || exit;

/**
 * Declares the settings of the `notifications` group, and reads them once per site in a process.
 *
 * Owns one fact: which choices about the store's mail are the merchant's. `from_name` and
 * `from_address` are the sender, used only when the address is set, so that until then WordPress's
 * own sender and its filters stand, as they do for every other mail of the site; `reply_to` is
 * where replies go; `staff_recipients` is the staff messages' mailboxes, the site's administration
 * email when it is empty. Each message of the catalogue has a switch, `{key}_enabled`, built here
 * from the catalogue and never listed: a message switched off is not decided, and one decided
 * before is still sent. Every setting is an option of its own, exposed to the settings
 * operations, so REST, the abilities and WP-CLI read and change them with no operation of the
 * module's.
 *
 * The addresses are the store's own contact points: no setting here is personal data. A check
 * refuses an address `is_email()` does not accept, an eleventh staff address and a line break or a
 * control character in any value, with `notification.invalid_address`, so nothing a header is
 * written from can carry a second header.
 *
 * @since 0.2.0
 */
final class NotificationSettings {

	/**
	 * The group.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const GROUP = 'notifications';

	/**
	 * The name of the setting of the sender's name.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FROM_NAME = 'from_name';

	/**
	 * The name of the setting of the sender's address.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FROM_ADDRESS = 'from_address';

	/**
	 * The name of the setting of the reply-to address.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REPLY_TO = 'reply_to';

	/**
	 * The name of the setting of the staff messages' mailboxes.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const STAFF_RECIPIENTS = 'staff_recipients';

	/**
	 * The most staff recipients.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const MOST_STAFF_RECIPIENTS = 10;

	/**
	 * The longest sender's name, in characters.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const NAME_MAX_LENGTH = 100;

	/**
	 * The longest address, in characters.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const ADDRESS_MAX_LENGTH = 254;

	/**
	 * What separates two staff recipients in the canonical form they are stored in.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const SEPARATOR = ', ';

	/**
	 * What a message's key is followed by in the name of its switch.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const SWITCH_SUFFIX = '_enabled';

	/**
	 * The settings store.
	 *
	 * @since 0.2.0
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $store;

	/**
	 * The messages whose switches are read.
	 *
	 * @since 0.2.0
	 *
	 * @var list<MessageDefinition>
	 */
	private array $catalogue;

	/**
	 * The values read, by site.
	 *
	 * @since 0.2.0
	 *
	 * @var array<int, array<string, int|string|null>>
	 */
	private array $read = array();

	/**
	 * Creates the reader. Reads nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param SettingsStore       $store     The settings store, whose registry holds the group.
	 * @param MessageDefinition[] $catalogue The messages whose switches are read, MessageCatalogue::all() in production.
	 *
	 * @phpstan-param list<MessageDefinition> $catalogue
	 */
	public function __construct( SettingsStore $store, array $catalogue ) {
		$this->store     = $store;
		$this->catalogue = $catalogue;
	}

	/**
	 * Returns the group's settings: the sender, the reply-to address, the staff recipients, and one switch per message of a catalogue.
	 *
	 * @since 0.2.0
	 *
	 * @param MessageDefinition[]|null $catalogue Optional. The messages. Default null, MessageCatalogue::all().
	 * @return list<Setting> The settings.
	 *
	 * @phpstan-param list<MessageDefinition>|null $catalogue
	 */
	public static function settings( ?array $catalogue = null ): array {
		$settings = array(
			self::textSetting(
				self::FROM_NAME,
				'The name the store\'s messages are sent from when from_address is set; empty for the site\'s title. At most 100 characters, with no line break or control character.',
				static fn(): string => __( 'Sender name', 'seocart' ),
				'Example Store',
				self::NAME_MAX_LENGTH,
				static fn( int|string $value ): string => self::name( (string) $value )
			),
			self::textSetting(
				self::FROM_ADDRESS,
				'The email address the store\'s messages are sent from; empty to leave WordPress\'s own sender and its filters in place.',
				static fn(): string => __( 'Sender email address', 'seocart' ),
				'orders@example.com',
				self::ADDRESS_MAX_LENGTH,
				static fn( int|string $value ): string => self::address( (string) $value )
			),
			self::textSetting(
				self::REPLY_TO,
				'The email address replies to the store\'s messages go to; empty for none.',
				static fn(): string => __( 'Reply-to address', 'seocart' ),
				'help@example.com',
				self::ADDRESS_MAX_LENGTH,
				static fn( int|string $value ): string => self::address( (string) $value )
			),
			self::textSetting(
				self::STAFF_RECIPIENTS,
				'Up to ten email addresses, separated by commas, that the staff messages are sent to; empty for the site\'s administration email. The staff new order message carries the customer\'s name, addresses, email address and phone number to these mailboxes.',
				static fn(): string => __( 'Staff recipients', 'seocart' ),
				'orders@example.com, packing@example.com',
				self::MOST_STAFF_RECIPIENTS * ( self::ADDRESS_MAX_LENGTH + strlen( self::SEPARATOR ) ),
				static fn( int|string $value ): string => implode( self::SEPARATOR, self::recipients( (string) $value ) )
			),
		);

		foreach ( $catalogue ?? MessageCatalogue::all() as $definition ) {
			$settings[] = self::switchFor( $definition );
		}

		return $settings;
	}

	/**
	 * Returns the name of a message's switch.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key The message key.
	 * @return string The setting's name, such as `order_received_enabled`.
	 */
	public static function switchOf( string $key ): string {
		return $key . self::SWITCH_SUFFIX;
	}

	/**
	 * Returns the group's values on the current site: one read of the store the first time a process asks on that site.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, int|string|null> Each value, by setting name.
	 */
	public function values(): array {
		$site = get_current_blog_id();

		if ( ! isset( $this->read[ $site ] ) ) {
			$this->read[ $site ] = $this->store->values( self::settings( $this->catalogue ) );
		}

		return $this->read[ $site ];
	}

	/**
	 * Tells whether a message is switched on.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key The message key.
	 * @return bool True when it is.
	 */
	public function sends( string $key ): bool {
		return 1 === (int) ( $this->values()[ self::switchOf( $key ) ] ?? 0 );
	}

	/**
	 * Returns the staff recipients the store set.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The addresses, in the order they were given; none when the setting is empty. Each is still
	 *                      checked where it is used: an option written past the settings' check is not trusted.
	 */
	public function staffRecipients(): array {
		$stored = (string) ( $this->values()[ self::STAFF_RECIPIENTS ] ?? '' );

		return array_values( array_filter( array_map( 'trim', explode( ',', $stored ) ), static fn( string $address ): bool => '' !== $address ) );
	}

	/**
	 * Returns a sender or reply-to setting as stored.
	 *
	 * @since 0.2.0
	 *
	 * @param string $name FROM_NAME, FROM_ADDRESS or REPLY_TO.
	 * @return string The value; empty when it is not set.
	 */
	public function text( string $name ): string {
		return (string) ( $this->values()[ $name ] ?? '' );
	}

	/**
	 * Tells whether a value holds a line break or another control character.
	 *
	 * @since 0.2.0
	 *
	 * @param string $value The value.
	 * @return bool True when it does, or when it is not valid UTF-8.
	 */
	public static function holdsControl( string $value ): bool {
		return 1 !== preg_match( '//u', $value ) || 1 === preg_match( '/\p{Cc}/u', $value );
	}

	/**
	 * Declares one text setting of the group.
	 *
	 * @since 0.2.0
	 *
	 * @param string   $name        The setting's name.
	 * @param string   $description What it holds.
	 * @param \Closure $label       Its label, translated when called.
	 * @param string   $example     An example value.
	 * @param int      $maxLength   Its longest value, in characters.
	 * @param \Closure $check       Its own check.
	 * @return Setting The setting.
	 *
	 * @phpstan-param \Closure(): string                    $label
	 * @phpstan-param \Closure(int|string): (int|string)    $check
	 */
	private static function textSetting( string $name, string $description, \Closure $label, string $example, int $maxLength, \Closure $check ): Setting {
		return Setting::scalar(
			group: self::GROUP,
			field: new FieldSpec(
				name: $name,
				type: FieldType::String,
				description: $description,
				label: $label,
				example: $example,
				default_value: '',
				max_length: $maxLength
			),
			exposed: true,
			check: $check,
			errors: array( NotificationError::InvalidAddress )
		);
	}

	/**
	 * Declares a message's switch: 1 sends it, 0 decides none of it.
	 *
	 * @since 0.2.0
	 *
	 * @param MessageDefinition $definition The message.
	 * @return Setting The setting.
	 */
	private static function switchFor( MessageDefinition $definition ): Setting {
		$name = $definition->label;

		return Setting::scalar(
			group: self::GROUP,
			field: new FieldSpec(
				name: self::switchOf( $definition->key ),
				type: FieldType::Integer,
				description: sprintf( 'Whether the store sends the %s message: 1 decides one for each event that calls for it, 0 decides none; one already decided is still sent.', $definition->key ),
				label: static fn(): string => sprintf(
					/* translators: %s: A message's name, such as Order received. */
					__( 'Send "%s"', 'seocart' ),
					$name()
				),
				example: 1,
				default_value: 1,
				minimum: 0,
				maximum: 1
			),
			exposed: true
		);
	}

	/**
	 * Checks a sender's name: any text without a line break or a control character.
	 *
	 * @since 0.2.0
	 *
	 * @throws CodedException `notification.invalid_address` for a name that holds one.
	 *
	 * @param string $value The value given.
	 * @return string The value, as given.
	 */
	private static function name( string $value ): string {
		if ( self::holdsControl( $value ) ) {
			CodedException::raise( NotificationError::InvalidAddress );
		}

		return $value;
	}

	/**
	 * Checks an address setting: empty, or one address `is_email()` accepts.
	 *
	 * @since 0.2.0
	 *
	 * @throws CodedException `notification.invalid_address` for anything else.
	 *
	 * @param string $value The value given.
	 * @return string The address, without the space around it.
	 */
	private static function address( string $value ): string {
		$address = trim( $value );

		if ( '' !== $address && ( self::holdsControl( $address ) || false === is_email( $address ) ) ) {
			CodedException::raise( NotificationError::InvalidAddress );
		}

		return $address;
	}

	/**
	 * Reads staff recipients as given: addresses separated by commas, each one `is_email()` accepts, at most MOST_STAFF_RECIPIENTS.
	 *
	 * The canonical form keeps the addresses in the order given, each once whatever its case, without
	 * the space around it, separated by SEPARATOR.
	 *
	 * @since 0.2.0
	 *
	 * @throws CodedException `notification.invalid_address` for an address `is_email()` refuses, a control character, or too many addresses.
	 *
	 * @param string $value The value given.
	 * @return list<string> The addresses.
	 */
	private static function recipients( string $value ): array {
		if ( self::holdsControl( $value ) ) {
			CodedException::raise( NotificationError::InvalidAddress );
		}

		$addresses = array();

		foreach ( explode( ',', $value ) as $part ) {
			$address = trim( $part );

			if ( '' === $address ) {
				continue;
			}

			if ( false === is_email( $address ) ) {
				CodedException::raise( NotificationError::InvalidAddress );
			}

			$addresses[ strtolower( $address ) ] ??= $address;
		}

		if ( count( $addresses ) > self::MOST_STAFF_RECIPIENTS ) {
			CodedException::raise( NotificationError::InvalidAddress );
		}

		return array_values( $addresses );
	}
}
