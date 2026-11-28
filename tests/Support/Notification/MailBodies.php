<?php
/**
 * MailBodies: what the notification tests read in a mail's two bodies
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Support\Notification;

/**
 * Reads a mail's bodies as a reader would: the HTML body's text, each sentence of the text body, and what a body must never hold.
 *
 * Owns one fact: how the tests judge a rendering. A sentence is a line of the text body, its runs of
 * whitespace collapsed; the HTML body's text is the document with its tags removed, its entities
 * decoded and its whitespace collapsed the same way. A body must hold no image, no script, no
 * link to a host but the store's, and no word of the plugin's name.
 *
 * @since 0.2.0
 */
final class MailBodies {

	/**
	 * Returns the sentences of a text body that are not in an HTML body's text.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text The text body.
	 * @param string $html The HTML body.
	 * @return list<string> The missing sentences; none when every one is there.
	 */
	public static function sentencesMissingFromHtml( string $text, string $html ): array {
		$read    = self::collapsed( html_entity_decode( wp_strip_all_tags( $html, false ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$missing = array();

		foreach ( explode( "\n", $text ) as $line ) {
			$sentence = self::collapsed( $line );

			if ( '' !== $sentence && ! str_contains( $read, $sentence ) ) {
				$missing[] = $sentence;
			}
		}

		return $missing;
	}

	/**
	 * Lists what a body holds that no body may: an image, a script, a link to another host, the plugin's name.
	 *
	 * The store's own name is the site's title, whatever words it holds, so it is not read for the
	 * plugin's name.
	 *
	 * @since 0.2.0
	 *
	 * @param string $body      The body.
	 * @param string $host      The store's host, the one a link may name.
	 * @param string $storeName Optional. The store's name, as the footer signs with it. Default none.
	 * @return list<string> What was found.
	 */
	public static function forbiddenIn( string $body, string $host, string $storeName = '' ): array {
		$found = array();
		$body  = '' === $storeName ? $body : str_replace( array( $storeName, esc_html( $storeName ) ), '', $body );

		if ( 1 === preg_match( '/<img\b/i', $body ) ) {
			$found[] = 'an image';
		}

		if ( 1 === preg_match( '/<script\b/i', $body ) ) {
			$found[] = 'a script';
		}

		preg_match_all( '#https?://([^/\s"\'<>]+)#i', $body, $links );

		foreach ( $links[1] as $linked ) {
			if ( strtolower( $linked ) !== strtolower( $host ) ) {
				$found[] = 'a link to ' . $linked;
			}
		}

		if ( 1 === preg_match( '/seo\s*cart/i', $body ) ) {
			$found[] = 'the plugin\'s name';
		}

		return $found;
	}

	/**
	 * Collapses every run of whitespace, the non-breaking space included, to one space.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text The text.
	 * @return string The text, trimmed.
	 */
	private static function collapsed( string $text ): string {
		return trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
	}
}
