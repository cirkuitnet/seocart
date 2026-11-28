<?php
/**
 * Tests the product blocks rendered as a page renders them
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Storefront;

use SEOCart\Catalog\Domain\GenerationState;
use SEOCart\Platform\Storefront\StorefrontAssets;
use SEOCart\Tests\Support\Catalog\ProductWriteTestCase;
use SEOCart\Tests\Support\Catalog\SavesVariantSets;
use SEOCart\Tests\Support\Catalog\VariantSets;

/**
 * The three blocks render a saved product from one state, printed once into the store
 * `seocart/product` under the post's id, with WordPress's block class on each root, the
 * storefront's stylesheet and the product's module loaded and the store's configuration printed;
 * on a post that is not a product's they show nothing and read nothing, and the editor's preview
 * shows a placeholder; a product that sells no variant says it is unavailable.
 *
 * The blocks render over a container of the test's own (RendersProductBlocks), as a request
 * builds one.
 *
 * @since 0.2.0
 */
final class ProductBlocksTest extends ProductWriteTestCase {

	use RendersProductBlocks;
	use SavesVariantSets;

	/**
	 * The blocks, in the order a product's page shows them.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private const BLOCKS = array( 'seocart/product-price', 'seocart/variant-picker', 'seocart/add-to-cart' );

	/**
	 * Puts the kernel's blocks back.
	 *
	 * @since 0.2.0
	 */
	public function tear_down(): void {
		remove_all_filters( 'wp_is_rest_endpoint' );
		$this->restoreProductBlocks();

		parent::tear_down();
	}

	/**
	 * Tests the three blocks of a saved product: their markup, the one state printed, what they load and the configuration printed.
	 *
	 * @since 0.2.0
	 */
	public function test_the_three_blocks_render_a_product_from_one_state(): void {
		$post = $this->saveSet( null, VariantSets::options(), VariantSets::variants( 'BLOCKS', VariantSets::SIZES, VariantSets::GRINDS, array(), false ) )->postId;

		$this->renderOver( $this->db, $this->reporter() );

		$markup = $this->renderBlocks( $post, ...self::BLOCKS );
		$state  = wp_interactivity_state( 'seocart/product' );

		$this->assertStringContainsString( '<div class="seocart-price wp-block-seocart-product-price"', $markup );
		$this->assertStringContainsString( '<div class="seocart-variant-picker wp-block-seocart-variant-picker"', $markup );
		$this->assertStringContainsString( '<form class="seocart-add-to-cart wp-block-seocart-add-to-cart"', $markup );
		$this->assertStringContainsString( 'data-wp-text="state.priceText">$12.00</span>', $markup, 'The first variant, in stock or not, priced 12.00 in US dollars.' );
		$this->assertSame( array( $post ), array_keys( $state['products'] ?? array() ), 'The state is printed once, under the post\'s id.' );
		$this->assertSame( array( 'uuid', 'name', 'axes', 'variants', 'selection', 'quantity' ), array_keys( $state['products'][ $post ] ) );
		$this->assertSame( 'Coffee', $state['products'][ $post ]['name'] );
		$this->assertCount( 6, $state['products'][ $post ]['variants'] );
		$this->assertSame(
			array(
				'minor' => 1200,
				'text'  => '$12.00',
			),
			$state['products'][ $post ]['variants'][0]['price']
		);
		$this->assertFalse( $state['products'][ $post ]['variants'][0]['inStock'], 'A variant with no unit at any location is not in stock.' );
		$this->assertTrue( wp_style_is( StorefrontAssets::STYLE, 'enqueued' ) );
		$this->assertContains( '@seocart/product', wp_script_modules()->get_queue() );
		$this->assertNotNull( wp_script_modules()->get_registered( '@seocart/store' ), 'The module the product module imports is registered for the import map.' );
		$this->assertSame( array( 'restRoot', 'nonceUrl', 'locale', 'currency', 'priceVersion', 'strings' ), array_keys( wp_interactivity_config( 'seocart/store' ) ) );
		$this->assertSame( 'USD', wp_interactivity_config( 'seocart/store' )['currency'] );
		$this->assertSame( 'en-US', wp_interactivity_config( 'seocart/store' )['locale'] );
		$this->assertStringEndsWith( 'admin-ajax.php?action=rest-nonce', wp_interactivity_config( 'seocart/store' )['nonceUrl'] );
	}

	/**
	 * Tests that the server checks the radio buttons from the selection: the closure that answers `state.valueSelected` for the page's first paint.
	 *
	 * The picker is rendered, every `checked` it printed taken out, and its directives processed
	 * again: the selection's two values, and only they, are checked.
	 *
	 * @since 0.2.0
	 */
	public function test_the_server_checks_the_radio_buttons_from_the_selection(): void {
		$post = $this->saveSet( null, VariantSets::options(), VariantSets::variants( 'CHECKED', VariantSets::SIZES, VariantSets::GRINDS, array(), false ) )->postId;

		$this->renderOver( $this->db, $this->reporter() );

		$markup    = $this->renderBlocks( $post, 'seocart/variant-picker' );
		$selection = wp_interactivity_state( 'seocart/product' )['products'][ $post ]['selection'];
		$unchecked = str_replace( ' checked ', ' ', $markup );

		ksort( $selection );

		$this->assertCount( 2, $selection );
		$this->assertSame( $selection, self::checked( $markup ), 'The picker as rendered checks the selection\'s value of each axis.' );
		$this->assertSame( array(), self::checked( $unchecked ) );
		$this->assertSame( $selection, self::checked( wp_interactivity_process_directives( $unchecked ) ), 'The server\'s closure checks the selection\'s value of each axis, and no other.' );
	}

	/**
	 * Returns the values a picker's markup checks, by axis.
	 *
	 * @since 0.2.0
	 *
	 * @param string $markup The markup.
	 * @return array<string, string> The value checked on each axis, the axes sorted.
	 */
	private static function checked( string $markup ): array {
		$checked = array();

		preg_match_all( '/<input [^>]*>/', $markup, $inputs );

		foreach ( $inputs[0] as $input ) {
			if ( 1 === preg_match( '/\schecked(?=[\s>\/]|="")/', $input ) && 1 === preg_match( '/name="seocart-\d+-([^"]+)" value="([^"]+)"/', $input, $found ) ) {
				$checked[ $found[1] ] = $found[2];
			}
		}

		ksort( $checked );

		return $checked;
	}

	/**
	 * Tests that a product's name is the text of its title, whether the title was saved through kses or as typed, and that a hostile title reaches the page only escaped.
	 *
	 * An author without `unfiltered_html` has "Salt & Pepper" stored as `Salt &amp; Pepper`; an
	 * administrator has it stored as typed. Both are named "Salt & Pepper". A title holding a
	 * script, an encoded script, quotes and an ampersand is named by its text, and the state the
	 * page prints for the store holds no `<` and parses back to that text.
	 *
	 * @since 0.2.0
	 */
	public function test_the_name_is_the_text_of_the_title_however_it_was_saved(): void {
		$post = $this->saveSet( null, VariantSets::options(), VariantSets::variants( 'NAME', VariantSets::SIZES, VariantSets::GRINDS, array(), false ) )->postId;

		$saved = array(
			'Salt &amp; Pepper' => true,
			'Salt & Pepper'     => false,
		);

		foreach ( $saved as $stored => $kses ) {
			$kses ? kses_init_filters() : kses_remove_filters();
			wp_update_post(
				wp_slash(
					array(
						'ID'         => $post,
						'post_title' => 'Salt & Pepper',
					)
				)
			);

			$this->assertSame( $stored, get_post_field( 'post_title', $post, 'raw' ), 'The title as WordPress stored it.' );

			$this->renderOver( $this->db, $this->reporter() );
			$this->renderBlocks( $post, ...self::BLOCKS );

			$this->assertSame( 'Salt & Pepper', wp_interactivity_state( 'seocart/product' )['products'][ $post ]['name'], 'Stored as ' . $stored . '.' );
		}

		kses_remove_filters();
		wp_update_post(
			wp_slash(
				array(
					'ID'         => $post,
					'post_title' => '&lt;script&gt;alert("x")&lt;/script&gt;<script>alert(\'y\')</script> Tom\'s "Best" &amp; Co',
				)
			)
		);

		$this->renderOver( $this->db, $this->reporter() );

		$markup = $this->renderBlocks( $post, ...self::BLOCKS );
		$name   = '<script>alert("x")</script> Tom\'s "Best" & Co';

		// The page's own print of the store's data: core's modules registered, as on every request, and the data of the Interactivity API this render filled.
		wp_default_script_modules();
		add_filter( 'script_module_data_@wordpress/interactivity', array( wp_interactivity(), 'filter_script_module_interactivity_data' ) );
		ob_start();
		wp_script_modules()->print_script_module_data();
		$printed = (string) ob_get_clean();

		$this->assertSame( 1, preg_match( '#<script\b[^>]*\bid="wp-script-module-data-@wordpress/interactivity"[^>]*>(.*?)</script>#s', $printed, $data ), 'The page prints the store\'s state.' );
		$this->assertStringNotContainsString( '<', $data[1], 'The state\'s JSON holds no markup.' );
		$this->assertSame( $name, json_decode( $data[1], true )['state']['seocart/product']['products'][ $post ]['name'] );
		$this->assertStringNotContainsString( '<script', $markup );
		$this->assertStringNotContainsString( 'alert(', $markup, 'The name is printed in no markup.' );
	}

	/**
	 * Tests that the price block alone loads the stylesheet and no module: a shopper does not act on it.
	 *
	 * @since 0.2.0
	 */
	public function test_the_price_alone_loads_no_module(): void {
		$post = $this->saveSet( null, VariantSets::options(), VariantSets::variants( 'PRICE', VariantSets::SIZES, VariantSets::GRINDS, array(), false ) )->postId;

		$this->renderOver( $this->db, $this->reporter() );
		$this->renderBlocks( $post, 'seocart/product-price' );

		$this->assertTrue( wp_style_is( StorefrontAssets::STYLE, 'enqueued' ) );
		$this->assertSame( array(), wp_script_modules()->get_queue() );
		$this->assertSame( array(), wp_interactivity_config( 'seocart/store' ) );
	}

	/**
	 * Tests that a block on a post that is not a product's shows nothing, reads no product and loads nothing.
	 *
	 * @since 0.2.0
	 */
	public function test_a_block_on_another_post_shows_nothing_and_reads_nothing(): void {
		$post = self::factory()->post->create();

		$this->renderOver( $this->db, $this->reporter() );

		$log = $this->captureQueries( fn() => $this->assertSame( '', $this->renderBlocks( $post, ...self::BLOCKS ) ) );

		$this->assertSame( 0, $log->matching( '/seocart_/' )->count(), 'A block read the plugin\'s tables for a post that is not a product\'s: ' . $log->describe() );
		$this->assertFalse( wp_style_is( StorefrontAssets::STYLE, 'registered' ) );
	}

	/**
	 * Tests that the editor's preview, which WordPress renders over the REST API, shows a placeholder where there is no product.
	 *
	 * @since 0.2.0
	 */
	public function test_the_editor_preview_shows_a_placeholder_where_there_is_no_product(): void {
		$post = self::factory()->post->create();

		add_filter( 'wp_is_rest_endpoint', '__return_true' );
		$this->renderOver( $this->db, $this->reporter() );

		$this->assertSame( '<p class="seocart-placeholder wp-block-seocart-product-price">Product price: shown on the page of a product.</p>', $this->renderBlocks( $post, 'seocart/product-price' ) );
	}

	/**
	 * Tests that a product whose generation is not complete sells no variant: no price, no picker, and the sentence that it is unavailable.
	 *
	 * @since 0.2.0
	 */
	public function test_a_product_that_sells_no_variant_says_it_is_unavailable(): void {
		$product = $this->boundProduct( 'BLOCKS-INCOMPLETE', null );

		$this->products->save( $product );
		$this->products->leaveUpdating( (int) $product->id(), GenerationState::Incomplete );
		$this->renderOver( $this->db, $this->reporter() );

		$this->assertSame( '<p class="seocart-notice wp-block-seocart-add-to-cart">This product is unavailable right now.</p>', $this->renderBlocks( (int) $product->sourcePostId(), ...self::BLOCKS ) );
	}
}
