<?php
/**
 * Generators: the list of every generator of a committed document
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tools\Docs;

use SEOCart\Application\Operations\Operations;
use SEOCart\Checkout\Domain\Fields\BuiltInFields;
use SEOCart\Contracts\Payment\PaymentGateway;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Platform\Hooks\ActionDeclarations;
use SEOCart\Platform\Hooks\FilterDeclarations;
use SEOCart\Platform\Http\OutboundEndpoints;
use SEOCart\Platform\Kernel\Modules;

/**
 * Builds every generator from its source, in the order they run.
 *
 * This class owns one fact: which committed documents are generated, and from what. The
 * documentation command runs this list, and its test runs the same list, so a generator cannot be
 * dropped from the command while its document still passes the check. A new generated document
 * is added here and to nothing else.
 *
 * @since 0.1.0
 */
final class Generators {

	/**
	 * Builds the generators.
	 *
	 * @since 0.1.0
	 *
	 * @param string $root Absolute path of the repository root, whose src/ holds the error catalogs.
	 * @return list<Generator> The generators, in the order they run.
	 */
	public static function all( string $root ): array {
		$operations = Operations::registry();
		$errors     = ErrorCatalogs::table( rtrim( $root, '/' ) . '/src' );

		return array(
			new ExternalServicesSection( OutboundEndpoints::all() ),
			new OpenApiDocument( $operations, $errors ),
			new AbilitiesReference( $operations, $errors ),
			new CliReference( $operations, $errors ),
			new ErrorsReference( $errors ),
			new HooksReference( Modules::EVENT_CLASSES, FilterDeclarations::ALL, ActionDeclarations::ALL ),
			GatewayMatrixPage::forCore(),
			new CheckoutFieldsReference( BuiltInFields::all() ),
			new NotificationsReference( MessageCatalogue::all() ),
		);
	}

	/**
	 * Returns the generators of a SEOCart extension's own documents: the page of the payment gateways it registers.
	 *
	 * @since 0.2.0
	 *
	 * @param array $gateways The gateways the extension registers.
	 * @return list<Generator> The generators, in the order they run.
	 *
	 * @phpstan-param list<PaymentGateway> $gateways
	 */
	public static function forPlugin( array $gateways ): array {
		return array( GatewayMatrixPage::forPlugin( $gateways ) );
	}
}
