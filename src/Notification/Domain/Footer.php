<?php
/**
 * Footer: who a message is from
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The store's name and its address on the web.
 *
 * Owns one fact: how a message signs. The address is the store's own and the one link a message
 * carries; no message credits the plugin.
 *
 * @since 0.2.0
 */
final readonly class Footer {

	/**
	 * Records the footer.
	 *
	 * @since 0.2.0
	 *
	 * @param string $storeName The store's name: the site's title.
	 * @param string $address   The store's address on the web: the site's home page.
	 */
	public function __construct(
		public string $storeName,
		public string $address
	) {
	}
}
