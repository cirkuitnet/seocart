<?php
/**
 * Tests the two renderings of a composed message: the same sentences, escaped in HTML, plain in text
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Domain\Footer;
use SEOCart\Notification\Domain\Message;
use SEOCart\Notification\Domain\Note;
use SEOCart\Notification\Domain\Summary;
use SEOCart\Notification\Domain\SummaryBlock;
use SEOCart\Notification\Domain\SummaryLine;
use SEOCart\Notification\Domain\SummaryRow;
use SEOCart\Notification\Infrastructure\Mail\HtmlBody;
use SEOCart\Notification\Infrastructure\Mail\TextBody;
use SEOCart\Tests\Support\Notification\MailBodies;
use WP_UnitTestCase;

/**
 * HtmlBody and TextBody over one message holding what a shopper may type: markup, a quote, an ampersand and a line break.
 *
 * Planted violation: in HtmlBody::text(), return the value without esc_html(). The script tag of
 * the hostile name then reaches the HTML body as markup.
 *
 * @since 0.2.0
 */
final class MessageBodiesTest extends WP_UnitTestCase {

	/**
	 * What a shopper may type into a name, an address line or a note.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const HOSTILE = "Ada <script>alert(\"x\")</script> & O'Brien\nBcc: someone@example.com";

	/**
	 * Tests that every sentence of the text body is in the HTML body's text, in the same order.
	 *
	 * @since 0.2.0
	 */
	public function test_every_sentence_of_the_text_body_is_in_the_html_body(): void {
		$message = self::message();
		$html    = HtmlBody::render( $message, 'en_GB' );
		$text    = TextBody::render( $message, 'en_GB' );

		$this->assertSame( array(), MailBodies::sentencesMissingFromHtml( $text, $html ) );
		$this->assertStringStartsWith( "Thanks for your order\n\nWe have received your order 1042.", $text );
		$this->assertStringContainsString( '<html lang="en-GB">', $html );
	}

	/**
	 * Tests that a hostile value is escaped in HTML, printed as one line of text, and never markup.
	 *
	 * @since 0.2.0
	 */
	public function test_a_hostile_value_is_escaped_in_html_and_plain_in_text(): void {
		$message = self::message();
		$html    = HtmlBody::render( $message, 'en_GB' );
		$text    = TextBody::render( $message, 'en_GB' );

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( 'Ada &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; O&#039;Brien Bcc: someone@example.com', $html );
		$this->assertStringContainsString( 'Ada <script>alert("x")</script> & O\'Brien Bcc: someone@example.com', $text, 'The text body prints the value as text, its line break a space.' );
		$this->assertStringNotContainsString( "O'Brien\nBcc", $text );
		$this->assertSame( 'Order 1042 received Bcc: someone@example.com', $message->subject, 'A subject is one line.' );
	}

	/**
	 * Tests that neither body loads anything, runs anything or links anywhere but the store, and neither credits the plugin.
	 *
	 * @since 0.2.0
	 */
	public function test_the_bodies_load_nothing_and_link_only_to_the_store(): void {
		$message = self::message( 'Ada Lovelace' );

		foreach ( array( HtmlBody::render( $message, 'en_GB' ), TextBody::render( $message, 'en_GB' ) ) as $body ) {
			$this->assertSame( array(), MailBodies::forbiddenIn( $body, 'shop.example.com' ) );
		}

		$this->assertStringContainsString( '<a href="https://shop.example.com/"', HtmlBody::render( $message, 'en_GB' ) );
		$this->assertStringContainsString( 'display:none', HtmlBody::render( $message, 'en_GB' ), 'The preheader is hidden.' );
		$this->assertStringNotContainsString( 'Your order 1042 is on its way to us', TextBody::render( $message, 'en_GB' ), 'The text body does not print the preheader.' );
	}

	/**
	 * Returns a message with every part filled, a value in a name, an address line and a note.
	 *
	 * @since 0.2.0
	 *
	 * @param string $typed Optional. What the shopper typed into the name, the address line and the note. Default HOSTILE.
	 * @return Message The message.
	 */
	private static function message( string $typed = self::HOSTILE ): Message {
		return new Message(
			"Order 1042 received\nBcc: someone@example.com",
			'Your order 1042 is on its way to us',
			'Thanks for your order',
			array( 'We have received your order 1042.' ),
			new Summary(
				array( new SummaryRow( 'Order number', '1042' ), new SummaryRow( 'Order date', '28 November 2026' ), new SummaryRow( 'Payment method', 'Bank transfer' ) ),
				array( new SummaryLine( 'Mug — Blue', 'SKU 77', '× 2', '£39.98' ), new SummaryLine( 'Tea towel', '', '× 1', '£5.00' ) ),
				array( new SummaryRow( 'Subtotal', '£44.98' ), new SummaryRow( 'Shipping', '£3.00' ), new SummaryRow( 'Total', '£47.98' ) ),
				'Includes £8.00 tax',
				array( new SummaryBlock( 'Billing address', array( $typed, '12 St James\'s Square', 'London SW1Y 4JH', 'GB' ) ) ),
				array( new SummaryRow( 'Order note', $typed ) )
			),
			array( new Note( 'How to pay', array( 'Pay to sort code 00-00-00.', $typed ) ), new Note( null, array( 'We\'re bringing your items together before they ship. Allow 3 extra days.' ) ) ),
			new Footer( 'Example Store', 'https://shop.example.com/' )
		);
	}
}
