<?php
/**
 * MessageDecider: the listener that decides which messages a delivered event calls for
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Platform\Events\EventEnvelope;
use SEOCart\Support\Events\DomainEvent;

defined( 'ABSPATH' ) || exit;

/**
 * Hears the events the catalogue names, and queues each message an event calls for.
 *
 * Owns one fact: when a message is decided. It is one of the plugin's own listeners, so it runs
 * only when the outbox delivers an event, after the transaction that stored it has committed: an
 * order rolled back has no event, and so no message. Nothing in the modules that change an order
 * calls it. For each message of the catalogue the event's class decides, whose decision answers
 * a subject and whose switch is on, it queues the message under the source key of the stored
 * event, `outbox:{id}`, so a second delivery finds the first one's row. An event that was not
 * stored decides nothing.
 *
 * The outbox marks an event delivered whatever its listeners did, so a message that fails to be
 * recorded is lost: each such failure is reported, with the event's id and the message's key
 * and nothing else, and the other messages of the event are still decided.
 *
 * @since 0.2.0
 */
final class MessageDecider {

	/**
	 * The messages, by which the events are judged.
	 *
	 * @since 0.2.0
	 *
	 * @var list<MessageDefinition>
	 */
	private array $catalogue;

	/**
	 * The messages' switches.
	 *
	 * @since 0.2.0
	 *
	 * @var NotificationSettings
	 */
	private NotificationSettings $settings;

	/**
	 * Records and queues a message.
	 *
	 * @since 0.2.0
	 *
	 * @var Notifications
	 */
	private Notifications $notifications;

	/**
	 * Receives a report code and its context.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(ReportCode, array<string, mixed>): void
	 */
	private \Closure $report;

	/**
	 * Creates the listener. Reads nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param MessageDefinition[]  $catalogue     The messages, MessageCatalogue::all() in production.
	 * @param NotificationSettings $settings      The messages' switches.
	 * @param Notifications        $notifications Records and queues a message.
	 * @param \Closure             $report        Receives a report code (ReportCode) and its context (array).
	 *
	 * @phpstan-param list<MessageDefinition>                         $catalogue
	 * @phpstan-param \Closure(ReportCode, array<string, mixed>): void $report
	 */
	public function __construct( array $catalogue, NotificationSettings $settings, Notifications $notifications, \Closure $report ) {
		$this->catalogue     = $catalogue;
		$this->settings      = $settings;
		$this->notifications = $notifications;
		$this->report        = $report;
	}

	/**
	 * Decides the messages a delivered event calls for.
	 *
	 * @since 0.2.0
	 *
	 * @param DomainEvent   $event    The event.
	 * @param EventEnvelope $envelope Its delivery: the stored event's id and correlation id.
	 */
	public function on( DomainEvent $event, EventEnvelope $envelope ): void {
		if ( null === $envelope->outboxId ) {
			return;
		}

		foreach ( MessageCatalogue::decidedBy( $this->catalogue, get_class( $event ) ) as $definition ) {
			try {
				$subject = ( $definition->decides )( $event );

				if ( null === $subject || ! $this->settings->sends( $definition->key ) ) {
					continue;
				}

				$this->notifications->queue( $definition, $subject, 'outbox:' . $envelope->outboxId, $envelope->occurredAt, $envelope->correlationId );
			} catch ( \Throwable $failed ) {
				unset( $failed );

				( $this->report )(
					ReportCode::DecisionFailed,
					array(
						'outbox_id'   => $envelope->outboxId,
						'message_key' => $definition->key,
					)
				);
			}
		}
	}
}
