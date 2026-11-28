<?php
/**
 * MessageDefinition: one message of the catalogue, as it is declared
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Notification\Domain\Audience;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A declaration error is a message for the developer, never HTML.

/**
 * A message's one declaration: its key, its reader, the event that decides it, how, its name and sentence, and the class that writes it.
 *
 * Owns one fact: what a message is. Every surface reads it from here: the events the listener
 * hears, the message's switch among the settings, the composer a send runs, the reference page,
 * and the key a row records. Pure data: constructing one calls no WordPress function and loads
 * no other class; the name and the sentence are translated only when called.
 *
 * @since 0.2.0
 */
final readonly class MessageDefinition {

	/**
	 * A message key: lowercase snake_case, short enough that its switch's name is a setting name too.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const KEY_PATTERN = '/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*\z/';

	/**
	 * The longest message key.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const KEY_MAX_LENGTH = 40;

	/**
	 * Records the declaration.
	 *
	 * @since 0.2.0
	 *
	 * @throws \InvalidArgumentException When the key is not lowercase snake_case of at most KEY_MAX_LENGTH characters.
	 *
	 * @param string   $key         The message's key, which its row and its switch carry, such as `order_received`.
	 * @param Audience $audience    Whom it is for.
	 * @param string   $event       The event class that decides it.
	 * @param \Closure $decides     Answers what one event of that class makes the message about (a MessageSubject), or null for no message.
	 * @param \Closure $label       Answers the message's name, translated.
	 * @param \Closure $description Answers the sentence that says when it is sent, translated.
	 * @param string   $composer    The class that writes the message from its row: a Composer.
	 *
	 * @phpstan-param class-string<\SEOCart\Support\Events\DomainEvent>                                $event
	 * @phpstan-param \Closure(\SEOCart\Support\Events\DomainEvent): (\SEOCart\Notification\Domain\MessageSubject|null) $decides
	 * @phpstan-param \Closure(): string                                                               $label
	 * @phpstan-param \Closure(): string                                                               $description
	 * @phpstan-param class-string<Composer>                                                           $composer
	 */
	public function __construct(
		public string $key,
		public Audience $audience,
		public string $event,
		public \Closure $decides,
		public \Closure $label,
		public \Closure $description,
		public string $composer
	) {
		if ( strlen( $key ) > self::KEY_MAX_LENGTH || 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
			throw new \InvalidArgumentException( sprintf( 'The message key "%s" is not lowercase snake_case of at most %d characters.', $key, self::KEY_MAX_LENGTH ) );
		}
	}
}
