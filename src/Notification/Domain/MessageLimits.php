<?php
/**
 * MessageLimits: how often, how long and for how long a message is tried
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The three limits every message is sent within.
 *
 * Owns one fact: the bounds of a message's life. The statements that claim and wake a message,
 * the recovery sweep and doctor read them here, and nothing states them again.
 *
 * @since 0.2.0
 */
final class MessageLimits {

	/**
	 * How many sends of one message are started at most; the last refusal ends it `failed`.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const ATTEMPTS = 5;

	/**
	 * How long a claim holds a message, in seconds: a `sending` row older than this was left by a process that died.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const LEASE_SECONDS = 900;

	/**
	 * How long after its event a message may still be sent, in hours; past it the message ends `expired`.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const LIFETIME_HOURS = 72;
}
