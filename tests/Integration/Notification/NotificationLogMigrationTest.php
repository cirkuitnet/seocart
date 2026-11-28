<?php
/**
 * Tests the migration of the record of messages, and what the table declares
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Infrastructure\Migrations\CreateNotificationLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Order\Infrastructure\Migrations\CreateOrderFieldValues;
use SEOCart\Platform\Database\LockMode;
use SEOCart\Platform\Database\LockService;
use SEOCart\Platform\Database\Migration;
use SEOCart\Platform\Database\MigrationRunOptions;
use SEOCart\Platform\Database\Migrations\PlatformBootstrapMigration;
use SEOCart\Platform\Database\MigrationsTableState;
use SEOCart\Platform\Database\Migrator;
use SEOCart\Platform\Database\Schema\Classification;
use SEOCart\Platform\Database\Schema\DdlGenerator;
use SEOCart\Platform\Database\Schema\MutationPattern;
use SEOCart\Platform\Database\Schema\SchemaVerifier;
use SEOCart\Platform\Database\SchemaOperations;
use SEOCart\Platform\DataRegistry\OwnedData;
use SEOCart\Platform\DataRegistry\RetentionCatalog;
use SEOCart\Tests\Support\DatabaseTestCase;
use SEOCart\Tests\Support\Doubles\FrozenClock;

/**
 * The record of messages is created exactly as written below, by a migration the store cannot trade without, and a second run changes nothing.
 *
 * The statement, as it reaches WordPress's `query` filter, is compared byte for byte with the one
 * the table was designed with, its prefix and the site's character set filled in, and printed, so a
 * run on each server shows the DDL it got.
 *
 * Planted violation: at the end of CreateNotificationLog::up(), drop the `source_message` unique
 * key directly. The migrator's post-condition then fails the migration.
 *
 * @since 0.2.0
 *
 * @group migration
 */
final class NotificationLogMigrationTest extends DatabaseTestCase {

	/**
	 * The statement the table was designed with: `{table}` is its full name and `{charset_collate}` the site's clause.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const DDL = "CREATE TABLE `{table}` (
	`id` bigint unsigned NOT NULL AUTO_INCREMENT,
	`uuid` char(36) COLLATE ascii_bin NOT NULL,
	`message_key` varchar(48) COLLATE ascii_bin NOT NULL,
	`source_key` varchar(64) COLLATE ascii_bin NOT NULL,
	`order_id` bigint unsigned NOT NULL,
	`reference_id` bigint unsigned NULL,
	`status` varchar(12) COLLATE ascii_bin NOT NULL DEFAULT 'queued',
	`attempts` smallint unsigned NOT NULL DEFAULT '0',
	`error_code` varchar(48) COLLATE ascii_bin NULL,
	`correlation_id` char(36) COLLATE ascii_bin NULL,
	`created_at` datetime(6) NOT NULL,
	`expires_at` datetime(6) NOT NULL,
	`claimed_at` datetime(6) NULL,
	`sent_at` datetime(6) NULL,
	PRIMARY KEY  (`id`),
	UNIQUE KEY `uuid` (`uuid`),
	UNIQUE KEY `source_message` (`source_key`,`message_key`),
	KEY `order_id` (`order_id`),
	KEY `status_created` (`status`,`created_at`),
	KEY `created_at` (`created_at`)
) ENGINE=InnoDB {charset_collate}";

	/**
	 * Tests that the table is created by the designed statement, byte for byte, the head moves to the migration, and running again sends no DDL.
	 *
	 * @since 0.2.0
	 */
	public function test_the_table_is_created_by_the_designed_statement_and_a_second_run_sends_no_ddl(): void {
		$chain  = array( new PlatformBootstrapMigration(), new CreateNotificationLog() );
		$table  = $this->db->table( NotificationTables::LOG );
		$sent   = array();
		$record = static function ( string $query ) use ( $table, &$sent ): string {
			if ( str_starts_with( $query, 'CREATE TABLE' ) && str_contains( $query, $table ) ) {
				$sent[] = $query;
			}

			return $query;
		};

		add_filter( 'query', $record );

		try {
			$report = $this->migrator( $chain )->migrate( new MigrationRunOptions( 0 ) );
		} finally {
			remove_filter( 'query', $record );
		}

		$this->assertSame( array( PlatformBootstrapMigration::ID, CreateNotificationLog::ID ), array_column( $report->applied(), 'id' ) );
		$this->assertSame( CreateNotificationLog::ID, ( new MigrationsTableState( $this->db ) )->schemaHead() );
		$this->assertSame( array(), ( new SchemaVerifier( $this->db ) )->diff( NotificationTables::log() ), 'notification_log matches its declaration exactly.' );
		$this->assertCount( 1, $sent, 'The table is created by one statement.' );

		fwrite(
			STDOUT,
			sprintf(
				'
The DDL CreateNotificationLog sent on %s:
%s
',
				$this->db->server()->label(),
				$sent[0]
			)
		);

		$this->assertSame(
			strtr(
				self::DDL,
				array(
					'{table}'           => $table,
					'{charset_collate}' => $this->db->charsetCollate(),
				)
			),
			$sent[0],
			'The statement sent is the one the table was designed with, byte for byte.'
		);

		$again = $this->captureQueries( fn() => $this->migrator( $chain )->migrate( new MigrationRunOptions( 0 ) ) );

		$this->assertQueryCount( 0, $again->ofType( 'CREATE', 'ALTER', 'DROP' ), 'DDL on a second run' );

		$rerun = $this->captureQueries( fn() => ( new CreateNotificationLog() )->up( new SchemaOperations( $this->db, new DdlGenerator(), new SchemaVerifier( $this->db ) ) ) );

		$this->assertQueryCount( 0, $rerun->ofType( 'CREATE', 'ALTER', 'DROP' ), 'DDL when up() runs again on the existing table' );
	}

	/**
	 * Tests the migration's place after the latest migration before it, that the store cannot trade without it, and that the production registry lists the table in the notification module.
	 *
	 * @since 0.2.0
	 */
	public function test_the_migration_sorts_last_and_the_store_cannot_trade_without_it(): void {
		$migration = new CreateNotificationLog();

		$this->assertMatchesRegularExpression( '/^\d{8}_0001_notification_log$/', $migration->id() );
		$this->assertGreaterThan( CreateOrderFieldValues::ID, $migration->id(), 'The migration sorts after the latest one before it.' );
		$this->assertFalse( $migration->canOperateHalfApplied(), 'An order accepted before the table exists would lose its messages.' );
		$this->assertEquals( NotificationTables::all(), $migration->tables() );

		$registered = array();

		foreach ( OwnedData::registry()->tables() as $table ) {
			if ( 'Notification' === $table->module() ) {
				$registered[] = $table->name();
			}
		}

		$ids = array_map( static fn( Migration $registered ): string => $registered->id(), OwnedData::registry()->migrations() );

		$this->assertSame( array( NotificationTables::LOG ), $registered );
		$this->assertContains( CreateNotificationLog::ID, $ids, 'The registry runs the migration.' );
		$this->assertSame( CreateNotificationLog::ID, end( $ids ), 'The migration is the registry\'s last.' );
	}

	/**
	 * Tests what the table declares: every column public, a queue, its own retention policy, the relationship with orders, and its two unique keys.
	 *
	 * @since 0.2.0
	 */
	public function test_no_column_holds_personal_data_and_the_rows_leave_with_retention(): void {
		$log     = NotificationTables::log();
		$classes = array();

		foreach ( $log->columns() as $column ) {
			$classes[ $column->name() ] = $column->classification();
		}

		$this->assertSame( array( 'id', 'uuid', 'message_key', 'source_key', 'order_id', 'reference_id', 'status', 'attempts', 'error_code', 'correlation_id', 'created_at', 'expires_at', 'claimed_at', 'sent_at' ), array_keys( $classes ), 'No recipient, subject, body or name is stored.' );
		$this->assertSame( array( Classification::Public ), array_values( array_unique( $classes, SORT_REGULAR ) ), 'Every column is public.' );
		$this->assertSame( array( MutationPattern::Queue, NotificationTables::RETENTION ), array( $log->mutationPattern(), $log->retention() ) );
		$this->assertSame( array( 'all' => 'P90D' ), ( new RetentionCatalog() )->defaults( NotificationTables::RETENTION ) );
		$this->assertSame( array( 'orders -> notification_log' ), array_keys( $log->orphanPolicy() ) );

		$unique = array();

		foreach ( $log->uniqueKeys() as $key ) {
			$unique[ $key->name() ] = array_column( $key->columns(), 'name' );
		}

		$this->assertSame(
			array(
				'uuid'           => array( 'uuid' ),
				'source_message' => array( 'source_key', 'message_key' ),
			),
			$unique
		);
	}

	/**
	 * Builds a migrator in table lock mode that records its reports.
	 *
	 * @since 0.2.0
	 *
	 * @param Migration[] $migrations The chain.
	 * @return Migrator The migrator.
	 */
	private function migrator( array $migrations ): Migrator {
		return new Migrator( $this->db, new LockService( $this->db, LockMode::Table, $this->sleeper() ), new MigrationsTableState( $this->db ), $migrations, FrozenClock::at( '2026-11-28 12:00:00' ), $this->reporter() );
	}
}
