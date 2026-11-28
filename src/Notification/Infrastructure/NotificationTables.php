<?php
/**
 * NotificationTables: the declaration of the record of the store's messages
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure;

use SEOCart\Platform\Database\Schema\Classification;
use SEOCart\Platform\Database\Schema\ColumnSpec;
use SEOCart\Platform\Database\Schema\IndexSpec;
use SEOCart\Platform\Database\Schema\MutationPattern;
use SEOCart\Platform\Database\Schema\TableDefinition;

defined( 'ABSPATH' ) || exit;

/**
 * Declares `notification_log`: one row for each message the store decided to send.
 *
 * Owns one fact: the shape of the record of messages. The migration that creates the table and
 * the data registry that lists it call the same factory.
 *
 * A row is a message's state, not its content: what decided it, which message it is, the order it
 * is about, how many sends were started and how the last one ended. Its recipient, its words and
 * its figures are read from the order when the mail is written, so no column holds anything about
 * a person, and an erased order's rows describe nobody.
 *
 * @since 0.2.0
 */
final class NotificationTables {

	/**
	 * The unprefixed name of the record of messages.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const LOG = 'notification_log';

	/**
	 * The retention policy of the record: a row is deleted the period after it was decided.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const RETENTION = 'notification_log';

	/**
	 * Returns the declarations.
	 *
	 * @since 0.2.0
	 *
	 * @return list<TableDefinition> The record of messages.
	 */
	public static function all(): array {
		return array( self::log() );
	}

	/**
	 * Returns the unprefixed names of the tables.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The names, in the order of all().
	 */
	public static function names(): array {
		return array( self::LOG );
	}

	/**
	 * Declares `notification_log`.
	 *
	 * @since 0.2.0
	 *
	 * @return TableDefinition The declaration.
	 */
	public static function log(): TableDefinition {
		return new TableDefinition(
			self::LOG,
			'Notification',
			'Records each message the store decided to send, by what decided it: its state, its attempts and the code of its last failure. Never its recipient, its words or its figures, which are read from the order when the mail is written.',
			MutationPattern::Queue,
			array(
				new ColumnSpec( 'id', 'bigint unsigned', Classification::Public, 'Surrogate key, internal only: the id the message\'s send job carries.', autoIncrement: true ),
				new ColumnSpec( 'uuid', 'char(36)', Classification::Public, 'The message\'s public identifier, for staff surfaces, and the left part of its mail\'s Message-ID; never in a URL.', collation: 'ascii_bin' ),
				new ColumnSpec( 'message_key', 'varchar(48)', Classification::Public, 'The message, as its catalogue entry names it, such as order_received.', collation: 'ascii_bin' ),
				new ColumnSpec( 'source_key', 'varchar(64)', Classification::Public, 'What decided the message, such as outbox:42 for a stored event; with message_key, one row per message decided.', collation: 'ascii_bin' ),
				new ColumnSpec( 'order_id', 'bigint unsigned', Classification::Public, 'The order the message is about, by its internal id.' ),
				new ColumnSpec( 'reference_id', 'bigint unsigned', Classification::Public, 'The one record a message needs beside its order, such as a refund; NULL for a message that needs none.', nullable: true ),
				new ColumnSpec( 'status', 'varchar(12)', Classification::Public, 'queued, sending, sent, failed, skipped or expired; changed only by conditional updates.', defaultValue: 'queued', collation: 'ascii_bin' ),
				new ColumnSpec( 'attempts', 'smallint unsigned', Classification::Public, 'How many sends were started, one per claim: the one count of the message\'s attempts.', defaultValue: '0' ),
				new ColumnSpec( 'error_code', 'varchar(48)', Classification::Public, 'The code of the last failed send or of the skip, such as transport_refused; never the transport\'s words. NULL when there is none.', nullable: true, collation: 'ascii_bin' ),
				new ColumnSpec( 'correlation_id', 'char(36)', Classification::Public, 'The correlation id of the event that decided the message, for support; NULL when it carried none.', nullable: true, collation: 'ascii_bin' ),
				new ColumnSpec( 'created_at', 'datetime(6)', Classification::Public, 'When the message was decided, UTC, from the database clock; what retention measures.' ),
				new ColumnSpec( 'expires_at', 'datetime(6)', Classification::Public, 'After when the message is no longer sent, UTC: the deciding event\'s instant plus the lifetime of a message.' ),
				new ColumnSpec( 'claimed_at', 'datetime(6)', Classification::Public, 'On a sending row, when its lease began; on a queued row, when a run last took or put off the message. UTC, from the database clock; NULL until a run first takes it.', nullable: true ),
				new ColumnSpec( 'sent_at', 'datetime(6)', Classification::Public, 'When the transport accepted the mail, UTC, from the database clock; NULL until then.', nullable: true ),
			),
			array( 'id' ),
			array(
				IndexSpec::unique( 'uuid', array( 'uuid' ), 'One row per public identifier.' ),
				IndexSpec::unique( 'source_message', array( 'source_key', 'message_key' ), 'One row per message decided: an event delivered twice, or by two drainers at once, finds the row the first delivery wrote.' ),
			),
			array(
				IndexSpec::key( 'order_id', array( 'order_id' ), 'An order\'s messages.' ),
				IndexSpec::key( 'status_created', array( 'status', 'created_at' ), 'The rows in one state, oldest first: the recovery sweep, doctor and the list of failures.' ),
				IndexSpec::key( 'created_at', array( 'created_at' ), 'The retention sweep, oldest first.' ),
			),
			self::RETENTION,
			array(
				'orders -> notification_log' => 'Retain: a row names its order by id only, so the rows of an erased order describe nobody; they leave with retention.',
			)
		);
	}
}
