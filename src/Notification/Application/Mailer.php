<?php
/**
 * Mailer: the port a composed message is sent through
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

defined( 'ABSPATH' ) || exit;

/**
 * Hands one mail to the site's mail transport, never inside a transaction and never in Safe Mode.
 *
 * Owns one fact: what the module may ask of a transport. A send answers how it ended and never
 * throws for the transport's sake; and once a send in a process has been refused, the mailer
 * says so, so the sends after it in the same process put their messages off instead of each
 * waiting on a transport that is down.
 *
 * @since 0.2.0
 */
interface Mailer {

	/**
	 * Sends one mail.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException            When a transaction is open.
	 * @throws \InvalidArgumentException When a recipient is not a valid address.
	 *
	 * @param Mail $mail The mail.
	 * @return MailOutcome Sent, refused or paused.
	 */
	public function send( Mail $mail ): MailOutcome;

	/**
	 * Tells whether a send of this process was refused.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True once one was.
	 */
	public function hasRefused(): bool;
}
