<?php
/**
 * Message: a composed message, as parts its two renderings share
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A message's words, in parts: its subject, preheader, heading, intro, summary, notes and footer.
 *
 * Owns one fact: what a composed message says. A composer fills the parts once, and the HTML and
 * plain-text renderings print the same parts in the same order, so no sentence is written twice.
 * Every value is text, never markup; each rendering escapes it for itself. The subject is a
 * header: it is kept to one line of at most SUBJECT_MAX_LENGTH characters, with control
 * characters and line breaks turned into spaces.
 *
 * @since 0.2.0
 */
final readonly class Message {

	/**
	 * The longest subject, in characters.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const SUBJECT_MAX_LENGTH = 200;

	/**
	 * The subject, one line.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public string $subject;

	/**
	 * Records the parts.
	 *
	 * @since 0.2.0
	 *
	 * @param string       $subject   The subject; kept to one line.
	 * @param string       $preheader The line a mail client previews beside the subject; the HTML rendering's hidden first line.
	 * @param string       $heading   The heading.
	 * @param string[]     $intro     The paragraphs under the heading.
	 * @param Summary|null $summary   The order's summary, or null for a message without one.
	 * @param Note[]       $notes     The notes after the summary, in order.
	 * @param Footer       $footer    Who sends it.
	 *
	 * @phpstan-param list<string> $intro
	 * @phpstan-param list<Note>   $notes
	 */
	public function __construct(
		string $subject,
		public string $preheader,
		public string $heading,
		public array $intro,
		public ?Summary $summary,
		public array $notes,
		public Footer $footer
	) {
		$this->subject = self::oneLine( $subject, self::SUBJECT_MAX_LENGTH );
	}

	/**
	 * Returns a text as one line: every control character and line break a space, the spaces collapsed, at most a length.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text      The text.
	 * @param int    $maxLength The most characters kept.
	 * @return string The line.
	 */
	public static function oneLine( string $text, int $maxLength ): string {
		$valid = 1 === preg_match( '//u', $text ) ? $text : mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		$line  = trim( (string) preg_replace( '/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', $valid ) );

		return mb_substr( $line, 0, $maxLength );
	}
}
