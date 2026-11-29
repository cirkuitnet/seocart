<?php
/**
 * Tests the reference page of the store's messages, generated from the catalogue
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tools\Docs\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Tests\Fixtures\Notification\FixtureMessage;
use SEOCart\Tools\Docs\NotificationsReference;

/**
 * Each message of the catalogue is documented as a heading and a short list, and a message added to the catalogue is documented with no other change.
 *
 * @since 0.2.0
 */
final class NotificationsReferenceTest extends TestCase {

	/**
	 * Sets up Brain Monkey: gettext returns its text, as it does when no translation is loaded.
	 *
	 * @since 0.2.0
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	/**
	 * Tears Brain Monkey down.
	 *
	 * @since 0.2.0
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Tests the page of the production catalogue: a heading per message, with its sentence, key, reader, event and switch.
	 *
	 * @since 0.2.0
	 */
	public function test_each_message_is_a_heading_and_a_short_list(): void {
		$page = ( new NotificationsReference( MessageCatalogue::all() ) )->generate( '' )->content;

		$this->assertStringContainsString( "## Order received\n\nSent when an order is placed and accepted.\n\n- Key: `order_received`\n- To: the customer, at the email address given at checkout\n- Decided by: `seocart_order_placed`\n- Switch: `order_received_enabled`\n", $page );
		$this->assertStringContainsString( "## New order\n\n", $page );
		$this->assertStringContainsString( "- Switch: `staff_new_order_enabled`\n", $page );
		$this->assertStringContainsString( 'tried again after 1, 4, 16 and 60 minutes, 5 attempts in all', $page );
		$this->assertStringContainsString( 'within 72 hours of its event', $page );
		$this->assertStringNotContainsString( '|', $page, 'The page lists, it does not tabulate.' );
	}

	/**
	 * Tests that a message added to the catalogue is documented from its entry alone.
	 *
	 * @since 0.2.0
	 */
	public function test_a_third_message_is_documented_with_no_other_change(): void {
		$page = ( new NotificationsReference( FixtureMessage::catalogue() ) )->generate( '' )->content;

		$this->assertStringContainsString( "## Packing slip\n\nA third message a test adds, to prove that a message is one catalogue entry and one composer.\n\n- Key: `fixture_packing_slip`\n", $page );
		$this->assertStringContainsString( "- Switch: `fixture_packing_slip_enabled`\n", $page );
	}
}
