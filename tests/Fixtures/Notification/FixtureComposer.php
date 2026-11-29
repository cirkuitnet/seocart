<?php
/**
 * FixtureComposer: the composer of the fixture's third message
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Fixtures\Notification;

use SEOCart\Notification\Application\Composer;
use SEOCart\Notification\Application\Draft;
use SEOCart\Notification\Domain\Footer;
use SEOCart\Notification\Domain\Message;

/**
 * Writes the fixture message: to the packing desk, in the site's locale, naming the order and the record beside it.
 *
 * @since 0.2.0
 */
final class FixtureComposer implements Composer {

	/**
	 * Where the fixture message goes.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const TO = 'packing@example.com';

	/**
	 * Drafts the message.
	 *
	 * @since 0.2.0
	 *
	 * @param int      $orderId     The order's internal id.
	 * @param int|null $referenceId The record beside it.
	 * @return Draft The draft.
	 */
	public function draft( int $orderId, ?int $referenceId ): Draft {
		return Draft::to(
			array( self::TO ),
			get_locale(),
			static fn(): Message => new Message( sprintf( 'Packing slip %d for order %d', (int) $referenceId, $orderId ), 'Packing slip', 'Packing slip', array( 'Pack the order.' ), null, array(), new Footer( 'Example Store', 'https://shop.example.com/' ) )
		);
	}
}
