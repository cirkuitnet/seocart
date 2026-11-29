<?php
/**
 * HtmlBody: the HTML rendering of a composed message
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure\Mail;

use SEOCart\Notification\Domain\Message;
use SEOCart\Notification\Domain\Note;
use SEOCart\Notification\Domain\Summary;
use SEOCart\Notification\Domain\SummaryRow;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a message as an HTML mail body: tables, inline styles and the system's fonts.
 *
 * Owns one fact: how a message looks in a mail client that shows HTML. It is a function of the
 * message and its locale: it reads nothing and adds no word of its own, so every sentence is the
 * message's and the plain-text rendering prints the same ones. Every value is escaped where it is
 * printed and has its control characters turned into spaces, so a shopper's text is never markup.
 * No remote image, no script, no style sheet, no tracking, and no link but the store's own
 * address in the footer. Each cell is on a line of its own, so the text of the body reads in the
 * order the plain-text rendering prints it.
 *
 * @since 0.2.0
 */
final class HtmlBody {

	/**
	 * The fonts: the reader's system's own.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const FONTS = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";

	/**
	 * The style of a paragraph.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const PARAGRAPH = 'margin:0 0 12px;font-size:15px;line-height:1.5;';

	/**
	 * The style of a cell of a table of the summary.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const CELL = 'padding:6px 0;font-size:14px;line-height:1.4;vertical-align:top;';

	/**
	 * Writes the body.
	 *
	 * @since 0.2.0
	 *
	 * @param Message $message The message.
	 * @param string  $locale  The locale it is written in, such as en_GB.
	 * @return string The HTML document.
	 */
	public static function render( Message $message, string $locale ): string {
		$html = array(
			'<!DOCTYPE html>',
			'<html lang="' . esc_attr( str_replace( '_', '-', $locale ) ) . '">',
			'<head>',
			'<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">',
			'<meta name="viewport" content="width=device-width, initial-scale=1">',
			'<title>' . self::text( $message->subject ) . '</title>',
			'</head>',
			'<body style="margin:0;padding:0;background-color:#f4f4f5;">',
			'<div style="display:none;max-height:0;overflow:hidden;">' . self::text( $message->preheader ) . '</div>',
			'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f4f5;">',
			'<tr>',
			'<td align="center" style="padding:24px 12px;">',
			'<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background-color:#ffffff;border-radius:8px;font-family:' . esc_attr( self::FONTS ) . ';color:#1e1e1e;">',
			'<tr>',
			'<td style="padding:32px 32px 8px;">',
			'<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;font-weight:600;">' . self::text( $message->heading ) . '</h1>',
		);

		foreach ( $message->intro as $paragraph ) {
			$html[] = '<p style="' . self::PARAGRAPH . '">' . self::text( $paragraph ) . '</p>';
		}

		$html[] = '</td>';
		$html[] = '</tr>';

		if ( null !== $message->summary ) {
			$html = array_merge( $html, self::summary( $message->summary ) );
		}

		foreach ( $message->notes as $note ) {
			$html = array_merge( $html, self::note( $note ) );
		}

		return implode(
			"\n",
			array_merge(
				$html,
				array(
					'<tr>',
					'<td style="padding:24px 32px 32px;border-top:1px solid #e4e4e7;font-size:13px;line-height:1.5;color:#52525b;">',
					self::text( $message->footer->storeName ),
					'<br>',
					'<a href="' . esc_url( $message->footer->address ) . '" style="color:#52525b;">' . self::text( $message->footer->address ) . '</a>',
					'</td>',
					'</tr>',
					'</table>',
					'</td>',
					'</tr>',
					'</table>',
					'</body>',
					'</html>',
				)
			)
		) . "\n";
	}

	/**
	 * Writes the summary: the facts, the lines, the totals with the tax note, the addresses and the field values.
	 *
	 * @since 0.2.0
	 *
	 * @param Summary $summary The summary.
	 * @return list<string> The rows of the outer table.
	 */
	private static function summary( Summary $summary ): array {
		$html = array( '<tr>', '<td style="padding:8px 32px;">' );
		$html = array_merge( $html, self::rows( $summary->facts ) );

		if ( array() !== $summary->lines ) {
			$html[] = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0;border-top:1px solid #e4e4e7;border-bottom:1px solid #e4e4e7;">';

			foreach ( $summary->lines as $line ) {
				$html[] = '<tr>';
				$html[] = '<td style="' . self::CELL . '">';
				$html[] = self::text( $line->item );

				if ( '' !== $line->detail ) {
					$html[] = '<br>';
					$html[] = '<span style="font-size:12px;color:#52525b;">' . self::text( $line->detail ) . '</span>';
				}

				$html[] = '</td>';
				$html[] = '<td style="' . self::CELL . 'padding-left:12px;white-space:nowrap;">' . self::text( $line->quantity ) . '</td>';
				$html[] = '<td align="right" style="' . self::CELL . 'padding-left:12px;white-space:nowrap;">' . self::text( $line->total ) . '</td>';
				$html[] = '</tr>';
			}

			$html[] = '</table>';
		}

		$html = array_merge( $html, self::rows( $summary->totals, true ) );

		if ( null !== $summary->taxNote ) {
			$html[] = '<p style="margin:0 0 12px;font-size:13px;color:#52525b;text-align:right;">' . self::text( $summary->taxNote ) . '</p>';
		}

		foreach ( $summary->addresses as $block ) {
			$html[] = '<h2 style="margin:16px 0 4px;font-size:15px;font-weight:600;">' . self::text( $block->title ) . '</h2>';

			foreach ( $block->lines as $line ) {
				$html[] = '<p style="margin:0;font-size:14px;line-height:1.5;">' . self::text( $line ) . '</p>';
			}
		}

		if ( array() !== $summary->fields ) {
			$html[] = '<div style="height:12px;"></div>';
			$html   = array_merge( $html, self::rows( $summary->fields ) );
		}

		$html[] = '</td>';
		$html[] = '</tr>';

		return $html;
	}

	/**
	 * Writes rows of labels and values as a table.
	 *
	 * @since 0.2.0
	 *
	 * @param SummaryRow[] $rows   The rows.
	 * @param bool         $strong Optional. Whether the last row is the total, in bold. Default false.
	 * @return list<string> The table, or nothing for no row.
	 *
	 * @phpstan-param list<SummaryRow> $rows
	 */
	private static function rows( array $rows, bool $strong = false ): array {
		if ( array() === $rows ) {
			return array();
		}

		$html = array( '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:4px 0;">' );
		$last = count( $rows ) - 1;

		foreach ( $rows as $index => $row ) {
			$weight = $strong && $index === $last ? 'font-weight:600;' : '';

			$html[] = '<tr>';
			$html[] = '<td style="' . self::CELL . $weight . '">' . self::text( $row->label ) . '</td>';
			$html[] = '<td align="right" style="' . self::CELL . $weight . 'padding-left:12px;">' . self::text( $row->value ) . '</td>';
			$html[] = '</tr>';
		}

		$html[] = '</table>';

		return $html;
	}

	/**
	 * Writes a note: its title, when it has one, and its paragraphs.
	 *
	 * @since 0.2.0
	 *
	 * @param Note $note The note.
	 * @return list<string> The row of the outer table.
	 */
	private static function note( Note $note ): array {
		$html = array( '<tr>', '<td style="padding:8px 32px;">' );

		if ( null !== $note->title ) {
			$html[] = '<h2 style="margin:8px 0 8px;font-size:15px;font-weight:600;">' . self::text( $note->title ) . '</h2>';
		}

		foreach ( $note->paragraphs as $paragraph ) {
			$html[] = '<p style="' . self::PARAGRAPH . '">' . self::text( $paragraph ) . '</p>';
		}

		$html[] = '</td>';
		$html[] = '</tr>';

		return $html;
	}

	/**
	 * Escapes a value for HTML, its control characters and line breaks turned into spaces.
	 *
	 * @since 0.2.0
	 *
	 * @param string $value The value.
	 * @return string The escaped text.
	 */
	private static function text( string $value ): string {
		return esc_html( Message::oneLine( $value, PHP_INT_MAX ) );
	}
}
