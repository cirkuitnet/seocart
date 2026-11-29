<?php
/**
 * NotificationsReference: generates docs/reference/notifications.md from the message catalogue
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tools\Docs;

use SEOCart\Notification\Application\MessageDefinition;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Notification\Domain\Audience;
use SEOCart\Notification\Domain\MessageLimits;
use SEOCart\Platform\Events\Backoff;
use SEOCart\Platform\Events\EventEnvelope;

/**
 * Documents every message the store sends: its name and sentence, its key, whom it goes to, the event that decides it, and its switch.
 *
 * This generator owns docs/reference/notifications.md whole, written from the catalogue it is
 * given, MessageCatalogue::all(), in catalogue order: a heading and a short list per message.
 * Nothing is skipped.
 *
 * @since 0.2.0
 */
final class NotificationsReference implements Generator {

	/**
	 * Builds the generator.
	 *
	 * @since 0.2.0
	 *
	 * @param MessageDefinition[] $catalogue The messages to document, in catalogue order.
	 *
	 * @phpstan-param list<MessageDefinition> $catalogue
	 */
	public function __construct( private array $catalogue ) {
	}

	/**
	 * Returns the generator's stable identifier.
	 *
	 * @since 0.2.0
	 *
	 * @return string The identifier.
	 */
	public function id(): string {
		return 'reference-notifications';
	}

	/**
	 * Returns the file this generator owns.
	 *
	 * @since 0.2.0
	 *
	 * @return string Path relative to the repository root.
	 */
	public function target(): string {
		return 'docs/reference/notifications.md';
	}

	/**
	 * Returns the source items this generator may leave out: none.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> Always empty.
	 */
	public function expectedSkips(): array {
		return array();
	}

	/**
	 * Renders the document.
	 *
	 * @since 0.2.0
	 *
	 * @param string $current The current content. Ignored: the file is generated whole.
	 * @return GenerationResult The document. Nothing is skipped.
	 */
	public function generate( string $current ): GenerationResult {
		$waits = array();

		for ( $attempt = 1; $attempt < MessageLimits::ATTEMPTS; $attempt++ ) {
			$waits[] = (string) intdiv( Backoff::seconds( $attempt ), 60 );
		}

		$lines = array(
			'# Notifications',
			'',
			FieldDocs::generatedNotice( 'the message catalogue in `src/Notification/Application/MessageCatalogue.php`' ),
			'',
			'These are the messages the store sends. Each is declared once, in the message catalogue. A message is decided when the event that calls for it is delivered, after the transaction that recorded the event has committed: one record per message, then one background job sends it through `wp_mail()`, written from the order\'s own rows, in the order\'s language for a customer\'s message and the site\'s for staff. A send the mail transport refuses is tried again after ' . implode( ', ', array_slice( $waits, 0, -1 ) ) . ' and ' . end( $waits ) . ' minutes, ' . MessageLimits::ATTEMPTS . ' attempts in all; a message not sent within ' . MessageLimits::LIFETIME_HOURS . ' hours of its event is never sent. Nothing is sent while the store is in Safe Mode, which each send reads afresh, so a run of jobs under way stops at its next message; a mail already handed to the mail transport when Safe Mode begins cannot be recalled. No message carries a link to the order or any key.',
			'',
			'Each message has a switch in the `' . NotificationSettings::GROUP . '` settings group, read and changed with `settings.get_settings` and `settings.update_settings`: a message switched off is not decided, and one decided before is still sent. The same group holds the sender (`' . NotificationSettings::FROM_NAME . '`, `' . NotificationSettings::FROM_ADDRESS . '`), the reply-to address (`' . NotificationSettings::REPLY_TO . '`) and the staff recipients (`' . NotificationSettings::STAFF_RECIPIENTS . '`).',
		);

		foreach ( $this->catalogue as $definition ) {
			array_push(
				$lines,
				'',
				'## ' . ( $definition->label )(),
				'',
				( $definition->description )(),
				'',
				'- Key: `' . $definition->key . '`',
				'- To: ' . self::audience( $definition->audience ),
				'- Decided by: `' . EventEnvelope::hookFor( $definition->event::eventName() ) . '`',
				'- Switch: `' . NotificationSettings::switchOf( $definition->key ) . '`'
			);
		}

		return new GenerationResult( implode( "\n", $lines ) . "\n" );
	}

	/**
	 * Says whom a message goes to.
	 *
	 * @since 0.2.0
	 *
	 * @param Audience $audience The message's reader.
	 * @return string The sentence.
	 */
	private static function audience( Audience $audience ): string {
		return match ( $audience ) {
			Audience::Customer => 'the customer, at the email address given at checkout',
			Audience::Staff    => 'the staff recipients (`' . NotificationSettings::STAFF_RECIPIENTS . '`), or the site\'s administration email when none is set, in one mail',
		};
	}
}
