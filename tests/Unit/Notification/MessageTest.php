<?php
/**
 * Tests a composed message's subject: one line, at most 200 characters, no control character
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Notification;

use PHPUnit\Framework\TestCase;
use SEOCart\Notification\Domain\Footer;
use SEOCart\Notification\Domain\Message;

/**
 * A subject is a header: whatever it was given, it is one line of at most Message::SUBJECT_MAX_LENGTH characters.
 *
 * @since 0.2.0
 */
final class MessageTest extends TestCase {

	/**
	 * Tests that line breaks, tabs and other control characters become one space each run, and the line is trimmed.
	 *
	 * @since 0.2.0
	 */
	public function test_a_subject_is_one_line_without_control_characters(): void {
		$this->assertSame( 'Order 1042 received Bcc: someone@example.com', self::message( " Order 1042 received\r\nBcc:\tsomeone@example.com\x00 " )->subject );
		$this->assertSame( 'New order 7 for the line separator', self::message( "New order 7\u{2028}for the line\u{2029}separator" )->subject );
	}

	/**
	 * Tests that a subject longer than the limit is cut at the limit, by characters and not bytes.
	 *
	 * @since 0.2.0
	 */
	public function test_a_subject_is_at_most_200_characters(): void {
		$subject = self::message( str_repeat( 'é', 250 ) )->subject;

		$this->assertSame( Message::SUBJECT_MAX_LENGTH, mb_strlen( $subject ) );
		$this->assertSame( str_repeat( 'é', 200 ), $subject );
	}

	/**
	 * Tests that a subject that is not valid UTF-8 is made valid before it is cut.
	 *
	 * @since 0.2.0
	 */
	public function test_a_subject_that_is_not_utf8_is_made_valid(): void {
		$this->assertSame( 1, preg_match( '//u', self::message( "Order \xC3\x28 received" )->subject ) );
	}

	/**
	 * Returns a message with a subject and nothing else of note.
	 *
	 * @since 0.2.0
	 *
	 * @param string $subject The subject.
	 * @return Message The message.
	 */
	private static function message( string $subject ): Message {
		return new Message( $subject, '', 'Heading', array(), null, array(), new Footer( 'Example Store', 'https://shop.example.com/' ) );
	}
}
