<?php
/**
 * Mail: one message, ready for the transport
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Notification\Domain\Message;

defined( 'ABSPATH' ) || exit;

/**
 * The recipients, the composed message, its Message-ID and the locale it is written in.
 *
 * Owns one fact: what one send hands the transport. The Message-ID is the same for every attempt
 * of one message, built from the message's row, so a mail system that folds duplicates by it
 * folds a second send of a message after a crash.
 *
 * @since 0.2.0
 */
final readonly class Mail {

	/**
	 * Records the mail.
	 *
	 * @since 0.2.0
	 *
	 * @param string[] $to        The recipients' addresses.
	 * @param Message  $message   The composed message.
	 * @param string   $messageId Its Message-ID, angle brackets included.
	 * @param string   $locale    The locale it was written in, such as en_GB.
	 *
	 * @phpstan-param list<string> $to
	 */
	public function __construct(
		public array $to,
		public Message $message,
		public string $messageId,
		public string $locale
	) {
	}

	/**
	 * Returns the Message-ID of a message: its row's uuid at the store's host.
	 *
	 * @since 0.2.0
	 *
	 * @param string $uuid The row's uuid.
	 * @param string $host The store's host, such as shop.example.com.
	 * @return string The Message-ID, such as `<018f4e2a-…@shop.example.com>`.
	 */
	public static function messageId( string $uuid, string $host ): string {
		return '<' . $uuid . '@' . $host . '>';
	}
}
