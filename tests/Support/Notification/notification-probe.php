<?php
/**
 * Queues a message in a process of its own, through the kernel's wiring, and reports how it ended
 *
 * Usage: php tests/Support/Notification/notification-probe.php <result-file> queue <request>
 *
 * The notification concurrency tests start this script through ChildProcessProbe::start(), so
 * that a message is queued on a connection of its own while the test's own connection holds a
 * lock. It boots WordPress against the installed test site with the plugin loaded, so Action
 * Scheduler is ready, and builds the container with KernelContainer over a Database whose guards
 * throw, as the tests' do; the transaction manager is the connection itself.
 *
 * - `queue`: the request is base64 of a JSON object: `message_key`, a key of the catalogue;
 *   `order_id`; `source_key`; and `occurred_at`, the deciding fact's instant, UTC, as
 *   `Y-m-d H:i:s.u`. The message is queued through Notifications::queue().
 *
 * The report names the row's id the queue answered (`id`), or any failure.
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Database\TransactionManager;
use SEOCart\Tests\Support\KernelContainer;

// phpcs:disable WordPress.WP.AlternativeFunctions -- The probe writes its report to the file its parent reads.

if ( 'cli' !== PHP_SAPI || ! isset( $argv[1], $argv[2], $argv[3] ) || 'queue' !== $argv[2] ) {
	fwrite( STDERR, 'Usage: php tests/Support/Notification/notification-probe.php <result-file> queue <request>' . PHP_EOL );

	exit( 2 );
}

/*
 * The WordPress test bootstrap deletes every post when it loads, and the products of the calling
 * test's orders are its own. Deletions are refused until WordPress has loaded. Hooks added before
 * WordPress loads are kept in this array shape until plugin.php builds them.
 */
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress is not loaded yet; this is how a hook is added before it is.
$GLOBALS['wp_filter']['pre_delete_post'][ PHP_INT_MIN ][] = array(
	'function'      => static fn(): bool => false,
	'accepted_args' => 1,
);

require dirname( __DIR__, 2 ) . '/bootstrap-integration.php';

remove_all_filters( 'pre_delete_post', PHP_INT_MIN );

global $wpdb;

$seocart_probe_request = (array) json_decode( (string) base64_decode( $argv[3], true ), true );
$seocart_probe_db      = new Database( $wpdb, true, static function (): void {} );
$seocart_probe_kernel  = KernelContainer::build(
	$seocart_probe_db,
	static function (): void {},
	array( TransactionManager::class => static fn(): TransactionManager => $seocart_probe_db )
);

try {
	$seocart_probe_definition = MessageCatalogue::find( MessageCatalogue::all(), (string) ( $seocart_probe_request['message_key'] ?? '' ) );

	if ( null === $seocart_probe_definition ) {
		throw new RuntimeException( 'The catalogue has no such message.' );
	}

	$seocart_probe_outcome = array(
		'id' => $seocart_probe_kernel->get( Notifications::class )->queue(
			$seocart_probe_definition,
			new MessageSubject( (int) ( $seocart_probe_request['order_id'] ?? 0 ) ),
			(string) ( $seocart_probe_request['source_key'] ?? '' ),
			new DateTimeImmutable( (string) ( $seocart_probe_request['occurred_at'] ?? 'now' ), new DateTimeZone( 'UTC' ) ),
			null
		),
	);
} catch ( Throwable $seocart_probe_failure ) {
	$seocart_probe_outcome = array( 'failure' => get_class( $seocart_probe_failure ) . ': ' . $seocart_probe_failure->getMessage() );
}

file_put_contents( $argv[1], (string) wp_json_encode( $seocart_probe_outcome ) );
