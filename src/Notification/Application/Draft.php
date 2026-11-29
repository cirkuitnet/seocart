<?php
/**
 * Draft: a message read and ready to be written, or skipped
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Notification\Domain\Message;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception reports a caller's programming error to the developer; it is never HTML.

/**
 * The recipients, the locale a message wants to be written in, and the writer of its words; or the code it is skipped with.
 *
 * Owns one fact: what a composer hands the send job. A skipped draft names why there is nothing to
 * send: `order_missing`, `order_ended` or `no_recipient`.
 *
 * @since 0.2.0
 */
final readonly class Draft {

	/**
	 * The order the message is about no longer exists.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ORDER_MISSING = 'order_missing';

	/**
	 * The order the message is about was cancelled or failed before the message was sent.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ORDER_ENDED = 'order_ended';

	/**
	 * The message has no valid address left to go to.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const NO_RECIPIENT = 'no_recipient';

	/**
	 * Records the draft.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null   $skipped Why nothing is sent, or null for a message to send.
	 * @param string[]      $to      The recipients.
	 * @param string        $locale  The locale the message wants to be written in.
	 * @param \Closure|null $writer  Writes the message in the locale it is given, or null for a skipped draft.
	 *
	 * @phpstan-param list<string>                         $to
	 * @phpstan-param (\Closure(string): Message)|null     $writer
	 */
	private function __construct(
		public ?string $skipped,
		public array $to,
		public string $locale,
		private ?\Closure $writer
	) {
	}

	/**
	 * Returns a draft of a message to send.
	 *
	 * @since 0.2.0
	 *
	 * @param string[] $to     The recipients, each a valid address.
	 * @param string   $locale The locale the message wants to be written in, such as the order's.
	 * @param \Closure $writer Writes the message in the locale it is given.
	 * @return self The draft.
	 *
	 * @phpstan-param list<string>               $to
	 * @phpstan-param \Closure(string): Message $writer
	 */
	public static function to( array $to, string $locale, \Closure $writer ): self {
		return new self( null, $to, $locale, $writer );
	}

	/**
	 * Returns a skipped draft.
	 *
	 * @since 0.2.0
	 *
	 * @param string $code ORDER_MISSING, ORDER_ENDED or NO_RECIPIENT.
	 * @return self The draft.
	 */
	public static function skipped( string $code ): self {
		return new self( $code, array(), '', null );
	}

	/**
	 * Writes the message, in the locale the send job switched to.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException For a skipped draft.
	 *
	 * @param string $locale The locale it is written in.
	 * @return Message The message.
	 */
	public function write( string $locale ): Message {
		if ( null === $this->writer ) {
			throw new \LogicException( 'A skipped draft has no message to write.' );
		}

		return ( $this->writer )( $locale );
	}
}
