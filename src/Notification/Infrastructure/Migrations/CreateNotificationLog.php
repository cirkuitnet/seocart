<?php
/**
 * CreateNotificationLog: creates the record of the store's messages
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure\Migrations;

use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Platform\Database\SchemaMigration;
use SEOCart\Platform\Database\SchemaOperations;

defined( 'ABSPATH' ) || exit;

/**
 * Creates `notification_log`, in its final shape.
 *
 * Owns one fact: when the record of messages comes into existence.
 *
 * @since 0.2.0
 */
final class CreateNotificationLog implements SchemaMigration {

	/**
	 * The id.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ID = '20261129_0001_notification_log';

	/**
	 * Returns the id.
	 *
	 * @since 0.2.0
	 *
	 * @return string The id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Tells whether the store may trade without the table. It may not.
	 *
	 * A message is decided once, when the event of the order it is about is delivered, and an
	 * event is delivered once whatever its listeners did. An order accepted while the table does
	 * not exist would have its messages decided against no table, and they would be lost.
	 *
	 * @since 0.2.0
	 *
	 * @return bool False.
	 */
	public function canOperateHalfApplied(): bool {
		return false;
	}

	/**
	 * Returns the declaration of the table.
	 *
	 * @since 0.2.0
	 *
	 * @return list<\SEOCart\Platform\Database\Schema\TableDefinition> The record of messages.
	 */
	public function tables(): array {
		return NotificationTables::all();
	}

	/**
	 * Creates the table.
	 *
	 * @since 0.2.0
	 *
	 * @param SchemaOperations $operations The DDL operations.
	 */
	public function up( SchemaOperations $operations ): void {
		$operations->createTables( $this->tables() );
	}
}
