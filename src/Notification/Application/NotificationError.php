<?php
/**
 * NotificationError: the errors a change of the notification settings can end in
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Support\Error\ErrorCode;
use SEOCart\Support\Error\ErrorDefinition;

defined( 'ABSPATH' ) || exit;

/**
 * The errors of the notification module.
 *
 * Owns one fact: how a refused change of the notification settings is reported. Sending a
 * message refuses nothing a client asked for: it runs in the background, and what goes wrong
 * there is reported to the log and doctor, never raised. A caller's programming error, such as a
 * message queued inside a transaction, is a \LogicException, never a row here.
 *
 * @since 0.2.0
 */
enum NotificationError: string implements ErrorCode {

	/**
	 * A sender or recipient setting holds an address that is not valid, more staff addresses than are allowed, or a line break or a control character.
	 *
	 * @since 0.2.0
	 */
	case InvalidAddress = 'notification.invalid_address';

	/**
	 * Returns the catalog's rows.
	 *
	 * @since 0.2.0
	 *
	 * @return list<ErrorDefinition> One row per case.
	 */
	public static function definitions(): array {
		return array(
			new ErrorDefinition(
				self::InvalidAddress,
				422,
				static fn(): string => __( 'The notification settings take valid email addresses only, at most ten staff addresses, and no line break or control character in any value. Nothing was changed.', 'seocart' )
			),
		);
	}
}
