<?php
/**
 * Audience: whom a message is written for
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The two readers a message can have.
 *
 * Owns one fact: whom a message is for. A customer's message goes to the order's own address and
 * is written in the order's language; a staff message goes to the store's staff recipients and is
 * written in the site's language.
 *
 * @since 0.2.0
 */
enum Audience: string {

	/**
	 * The customer who placed the order, at the address given at checkout.
	 *
	 * @since 0.2.0
	 */
	case Customer = 'customer';

	/**
	 * The store's staff recipients.
	 *
	 * @since 0.2.0
	 */
	case Staff = 'staff';
}
