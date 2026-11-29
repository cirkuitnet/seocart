<?php
/**
 * MailOutcome: how one send ended
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

defined( 'ABSPATH' ) || exit;

/**
 * Sent, refused with a code and the transport's words, or paused.
 *
 * Owns one fact: what a send can answer. `refused` carries a code a row may keep and the
 * transport's own words, which go to the log line only: they may quote an address.
 *
 * @since 0.2.0
 */
final readonly class MailOutcome {

	/**
	 * The transport accepted the mail.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const SENT = 'sent';

	/**
	 * The transport refused the mail, or failed while sending it.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUSED = 'refused';

	/**
	 * Nothing was handed to the transport: the store is in Safe Mode.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const PAUSED = 'paused';

	/**
	 * The code of a mail the transport refused.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const TRANSPORT_REFUSED = 'transport_refused';

	/**
	 * Records the outcome.
	 *
	 * @since 0.2.0
	 *
	 * @param string      $state  SENT, REFUSED or PAUSED.
	 * @param string|null $code   For a refusal, its code; null otherwise.
	 * @param string      $detail For a refusal, the transport's words; empty otherwise.
	 */
	private function __construct(
		public string $state,
		public ?string $code,
		public string $detail
	) {
	}

	/**
	 * Returns the outcome of a mail the transport accepted.
	 *
	 * @since 0.2.0
	 *
	 * @return self The outcome.
	 */
	public static function sent(): self {
		return new self( self::SENT, null, '' );
	}

	/**
	 * Returns the outcome of a mail the transport refused.
	 *
	 * @since 0.2.0
	 *
	 * @param string $code   The code, such as TRANSPORT_REFUSED.
	 * @param string $detail The transport's words.
	 * @return self The outcome.
	 */
	public static function refused( string $code, string $detail ): self {
		return new self( self::REFUSED, $code, $detail );
	}

	/**
	 * Returns the outcome of a send that handed nothing to the transport because the store is in Safe Mode.
	 *
	 * @since 0.2.0
	 *
	 * @return self The outcome.
	 */
	public static function paused(): self {
		return new self( self::PAUSED, null, '' );
	}
}
