<?php
/**
 * TextBody: the plain-text rendering of a composed message
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure\Mail;

use SEOCart\Notification\Domain\Message;
use SEOCart\Notification\Domain\SummaryRow;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a message as a plain-text mail body, the alternative a mail client shows when it shows no HTML.
 *
 * Owns one fact: how a message reads as text. It prints the same parts as HtmlBody, in the same
 * order, and adds no word of its own: the heading, the intro, the summary, the notes and the
 * footer. The preheader is not printed: it is the preview of the HTML body, and the first line
 * of this one is already what a client previews. Each value is printed as text, its control
 * characters and line breaks turned into spaces; a label and its value are separated by spaces.
 *
 * @since 0.2.0
 */
final class TextBody {

	/**
	 * The width a label is padded to before its value.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const LABEL_WIDTH = 24;

	/**
	 * Writes the body.
	 *
	 * @since 0.2.0
	 *
	 * @param Message $message The message.
	 * @param string  $locale  The locale it is written in; the text does not depend on it.
	 * @return string The text.
	 */
	public static function render( Message $message, string $locale ): string {
		unset( $locale );

		$blocks = array( array( self::line( $message->heading ) ) );

		foreach ( $message->intro as $paragraph ) {
			$blocks[] = array( self::line( $paragraph ) );
		}

		$summary = $message->summary;

		if ( null !== $summary ) {
			$blocks[] = self::rows( $summary->facts );

			$lines = array();

			foreach ( $summary->lines as $line ) {
				$lines[] = implode( '  ', array_filter( array( self::line( $line->item ), self::line( $line->detail ), self::line( $line->quantity ), self::line( $line->total ) ), static fn( string $part ): bool => '' !== $part ) );
			}

			$blocks[] = $lines;
			$totals   = self::rows( $summary->totals );

			if ( null !== $summary->taxNote ) {
				$totals[] = self::line( $summary->taxNote );
			}

			$blocks[] = $totals;

			foreach ( $summary->addresses as $block ) {
				$blocks[] = array_merge( array( self::line( $block->title ) ), array_map( static fn( string $line ): string => self::line( $line ), $block->lines ) );
			}

			$blocks[] = self::rows( $summary->fields );
		}

		foreach ( $message->notes as $note ) {
			$blocks[] = array_merge( null === $note->title ? array() : array( self::line( $note->title ) ), array_map( static fn( string $paragraph ): string => self::line( $paragraph ), $note->paragraphs ) );
		}

		$blocks[] = array( self::line( $message->footer->storeName ), self::line( $message->footer->address ) );

		$written = array();

		foreach ( $blocks as $block ) {
			$block = array_values( array_filter( $block, static fn( string $line ): bool => '' !== $line ) );

			if ( array() !== $block ) {
				$written[] = implode( "\n", $block );
			}
		}

		return implode( "\n\n", $written ) . "\n";
	}

	/**
	 * Writes rows of labels and values, each label padded so the values line up.
	 *
	 * @since 0.2.0
	 *
	 * @param SummaryRow[] $rows The rows.
	 * @return list<string> The lines.
	 *
	 * @phpstan-param list<SummaryRow> $rows
	 */
	private static function rows( array $rows ): array {
		$lines = array();

		foreach ( $rows as $row ) {
			$label   = self::line( $row->label );
			$lines[] = $label . str_repeat( ' ', max( 2, self::LABEL_WIDTH - mb_strlen( $label ) ) ) . self::line( $row->value );
		}

		return $lines;
	}

	/**
	 * Writes a value as one line of text.
	 *
	 * @since 0.2.0
	 *
	 * @param string $value The value.
	 * @return string The line.
	 */
	private static function line( string $value ): string {
		return Message::oneLine( $value, PHP_INT_MAX );
	}
}
