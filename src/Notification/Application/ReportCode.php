<?php
/**
 * ReportCode: the codes the notification module logs without throwing
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Platform\Logging\Level;

defined( 'ABSPATH' ) || exit;

/**
 * Machine codes that reach the log and doctor, never a client, each with how serious it is and the fixed sentence of its line.
 *
 * Owns one fact: the vocabulary of what the store's mail reports. A message is decided and sent
 * after the request that caused it has answered, so none of these is a client's error: none has a
 * row in the error table, and none may spell a code the error table or another module's reporter
 * uses; a test composes them and checks it.
 *
 * A line's context holds ids and codes only: the row's uuid or id, the message key, the attempt,
 * the code, a count, and for a refusal the transport's own words as `detail`, which the logger's
 * redactor strips of addresses like every logged string. Never a recipient, a name, a subject or
 * a body.
 *
 * @since 0.2.0
 */
enum ReportCode: string {

	/**
	 * A message could not be recorded when its event was delivered: it is lost, since an event is delivered once.
	 *
	 * @since 0.2.0
	 */
	case DecisionFailed = 'notification.decision_failed';

	/**
	 * A message was recorded but its send job could not be queued; the recovery sweep queues it.
	 *
	 * @since 0.2.0
	 */
	case QueueFailed = 'notification.queue_failed';

	/**
	 * The mail transport refused a send; the message is tried again after the retry delay.
	 *
	 * @since 0.2.0
	 */
	case SendRefused = 'notification.send_refused';

	/**
	 * A message's last attempt was refused, or its attempts were spent by sends that never closed; it ended `failed`.
	 *
	 * @since 0.2.0
	 */
	case GaveUp = 'notification.gave_up';

	/**
	 * A message had nobody or nothing to write to when its send came, and ended `skipped`.
	 *
	 * @since 0.2.0
	 */
	case Skipped = 'notification.skipped';

	/**
	 * A message was not sent within the lifetime of a message after its event, and ended `expired`.
	 *
	 * @since 0.2.0
	 */
	case Expired = 'notification.expired';

	/**
	 * The recovery sweep queued the send of messages no job was waking.
	 *
	 * @since 0.2.0
	 */
	case Recovered = 'notification.recovered';

	/**
	 * Returns how serious the report is.
	 *
	 * @since 0.2.0
	 *
	 * @return Level The level of its line.
	 */
	public function level(): Level {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- an enum's method has its case as $this; the sniff predates enums.
		return match ( $this ) {
			self::DecisionFailed, self::GaveUp                 => Level::Error,
			self::QueueFailed, self::SendRefused, self::Recovered => Level::Warning,
			self::Skipped, self::Expired                       => Level::Info,
		};
	}

	/**
	 * Returns the fixed sentence of the report's line; the values are in its context.
	 *
	 * @since 0.2.0
	 *
	 * @return string The sentence.
	 */
	public function message(): string {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- an enum's method has its case as $this; the sniff predates enums.
		return match ( $this ) {
			self::DecisionFailed => 'A message could not be recorded when its event was delivered, so it is lost.',
			self::QueueFailed    => 'A message was recorded but its send could not be queued; the recovery sweep queues it.',
			self::SendRefused    => 'The mail transport refused a message; it is tried again later.',
			self::GaveUp         => 'A message was not sent after its last attempt and ended failed.',
			self::Skipped        => 'A message had nobody or nothing to write to and ended skipped.',
			self::Expired        => 'A message was not sent in time and ended expired.',
			self::Recovered      => 'The recovery sweep queued the send of messages no job was waking.',
		};
	}
}
