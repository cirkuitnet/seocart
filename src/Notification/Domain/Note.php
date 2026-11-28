<?php
/**
 * Note: a block of a message after its summary, such as how to pay
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A titled or untitled block of paragraphs.
 *
 * Owns one fact: what one note of a message says. An offline method's instructions are a titled
 * note; the delivery note of an order that waits for a transfer has no title, since it is
 * information and not a warning.
 *
 * @since 0.2.0
 */
final readonly class Note {

	/**
	 * Records the note.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $title      The title, or null for none.
	 * @param string[]    $paragraphs The paragraphs, each one line.
	 *
	 * @phpstan-param list<string> $paragraphs
	 */
	public function __construct(
		public ?string $title,
		public array $paragraphs
	) {
	}
}
