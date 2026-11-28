/**
 * The quantity of the store `seocart/product`, over the real `seocart/store` and a scripted Store
 * API: the most an add may ask for holds for the variant it was learned for and for no other, the
 * quantity is brought within the selected variant's most when the selection changes, and the box
 * shows the quantity an add sends.
 *
 * Planted violations, each shown red and removed: the most kept on the product rather than on its
 * variant (the other variant's case); `select` leaving the quantity as it was (the case of a
 * selection that brings it within the most); `setQuantity` leaving the box as typed (the box's
 * cases); the most put on the variant selected when the answer arrives rather than on the one the
 * add was for (the held add's case).
 */

/**
 * Internal dependencies
 */
import runtime from '../../test/fixtures/interactivity';
import { STRINGS } from '../../test/fixtures/strings';
import { createFakeStore, CONFIG } from '../../store/test/fixtures/fake-store';
import { beans } from './fixtures/product';

jest.mock(
	'@wordpress/interactivity',
	() => require( '../../test/fixtures/interactivity' ),
	{ virtual: true }
);
jest.mock( '@seocart/store', () => require( '../../store/index' ), {
	virtual: true,
} );

const POST = 52;

/**
 * The store `seocart/product`.
 *
 * @type {Object}
 */
let product;

/**
 * The scripted Store API.
 *
 * @type {Object}
 */
let api;

/**
 * Sets the context the next getter or action sees: the post's, and an axis and a value when given.
 *
 * @param {Object} more The axis and the value, when any.
 */
function within( more = {} ) {
	runtime.context = { postId: POST, ...more };
}

/**
 * Picks a size, as the shopper's radio button does.
 *
 * @param {string} value The size.
 */
function pick( value ) {
	within( { axis: 'size', value } );
	product.actions.select();
	within();
}

/**
 * Types a quantity into the box and leaves it, as the input's change does.
 *
 * @param {string} value What is typed.
 * @return {string} What the box then shows.
 */
function typed( value ) {
	const target = { value };

	within();
	product.actions.setQuantity( { target } );

	return target.value;
}

/**
 * Returns the lines the last write sent.
 *
 * @return {Array<Object>} The lines.
 */
function lastSent() {
	return JSON.parse( api.sent.at( -1 ).body ).lines;
}

beforeAll( () => {
	api = createFakeStore();
	window.fetch = ( ...request ) => api.fetch( ...request );
	runtime.config[ 'seocart/store' ] = {
		...CONFIG,
		currency: 'EUR',
		strings: STRINGS,
	};
	runtime.state[ 'seocart/product' ] = { products: { [ POST ]: beans() } };

	require( '../index' );
	product = runtime.stores[ 'seocart/product' ];
} );

afterAll( () => {
	delete window.fetch;
	delete window.dataLayer;
} );

test( 'with no most, a quantity typed below one or not a number shows 1 in the box', () => {
	within();

	expect( product.state.maxQuantity ).toBeNull();
	expect( typed( '0' ) ).toBe( '1' );
	expect( product.state.quantity ).toBe( 1 );
	expect( typed( '' ) ).toBe( '1' );
	expect( typed( '7' ) ).toBe( '7' );
	expect( product.state.quantity ).toBe( 7 );
	expect( typed( '1' ) ).toBe( '1' );
} );

test( 'the most learned from a flagged add holds for that variant, and not for another', async () => {
	api.unavailable = [
		{
			line_identity: 'line-21',
			variant_id: 21,
			reason: 'insufficient_stock',
			for_sale: 1,
		},
	];
	typed( '3' );
	within();

	await product.actions.add( { preventDefault: () => {} } );

	expect( lastSent() ).toEqual( [ { variant_id: 21, quantity: 3 } ] );
	expect( product.state.statusText ).toBe( '«insufficient» 1 3' );
	expect( product.state.maxQuantity ).toBe( 1 );
	expect( product.state.quantity ).toBe( 1 );

	api.unavailable = [];
	pick( '1kg' );

	expect( product.state.maxQuantity ).toBeNull();

	product.actions.increase();
	product.actions.increase();

	expect( product.state.quantity ).toBe( 3 );
} );

test( 'selecting a variant brings the quantity within its most', () => {
	pick( '250g' );

	expect( product.state.maxQuantity ).toBe( 1 );
	expect( product.state.quantity ).toBe( 1 );

	product.actions.increase();

	expect( product.state.quantity ).toBe( 1 );
} );

test( 'a quantity typed past the most shows the most in the box, and an add sends it', async () => {
	expect( typed( '5' ) ).toBe( '1' );
	expect( product.state.quantity ).toBe( 1 );

	within();
	await product.actions.add( { preventDefault: () => {} } );

	expect( lastSent() ).toEqual( [ { variant_id: 21, quantity: 1 } ] );

	pick( '1kg' );

	expect( typed( '5' ) ).toBe( '5' );

	within();
	await product.actions.add( { preventDefault: () => {} } );

	expect( lastSent() ).toEqual( [ { variant_id: 22, quantity: 5 } ] );
} );

test( 'the most an add learns holds for the variant it was for, though another is selected when the answer arrives', async () => {
	// A fresh product: the cases above left the most on the 250 g variant.
	runtime.state[ 'seocart/product' ].products[ POST ] = beans();
	api.unavailable = [
		{
			line_identity: 'line-21',
			variant_id: 21,
			reason: 'insufficient_stock',
			for_sale: 1,
		},
	];

	let release;

	api.hold = new Promise( ( resolve ) => {
		release = resolve;
	} );
	typed( '3' );
	within();

	const adding = product.actions.add( { preventDefault: () => {} } );

	pick( '1kg' );
	release();
	await adding;
	api.hold = null;
	api.unavailable = [];

	expect( lastSent() ).toEqual( [ { variant_id: 21, quantity: 3 } ] );
	expect( product.state.maxQuantity ).toBeNull();

	pick( '250g' );

	expect( product.state.maxQuantity ).toBe( 1 );
	expect( product.state.quantity ).toBe( 1 );
} );
