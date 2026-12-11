// Checks the add-to-cart payload the chat widget posts. node tests/widget-cart.test.mjs
// The widget has no build step and no exports, so this reads cartPayload() out of its source.
import { readFileSync } from 'node:fs';

const source = readFileSync( new URL( '../assets/widget.js', import.meta.url ), 'utf8' );
const found = source.match( /\tfunction cartPayload\( action \) \{\n[\s\S]*?\n\t\}\n/ );
if ( ! found ) {
	console.error( 'cartPayload() not found in assets/widget.js' );
	process.exit( 2 );
}
const cartPayload = new Function( `${ found[ 0 ] }; return cartPayload;` )();

const cases = [
	[ { product_id: 10, variation_id: 0, quantity: 1 }, { product_id: 10, variation_id: 0, quantity: 1 }, 'a simple product' ],
	[ { product_id: '11', variation_id: '4', quantity: '2' }, { product_id: 11, variation_id: 4, quantity: 2 }, 'numeric strings' ],
	[ { product_id: 10 }, { product_id: 10, variation_id: 0, quantity: 1 }, 'quantity defaults to 1' ],
	[ { product_id: 0, quantity: 1 }, null, 'a missing product id' ],
	[ { product_id: 10, quantity: 11 }, null, 'a quantity above 10' ],
	[ { product_id: 10, quantity: 0 }, null, 'a quantity of 0' ],
	[ { product_id: -3, variation_id: -1 }, null, 'negative ids' ],
	[ null, null, 'no action' ],
];

let failed = 0;
for ( const [ action, want, name ] of cases ) {
	const got = cartPayload( action );
	const ok = JSON.stringify( got ) === JSON.stringify( want );
	failed += ok ? 0 : 1;
	console.log( `${ ok ? 'ok  ' : 'FAIL' } ${ name }${ ok ? '' : ` (got ${ JSON.stringify( got ) })` }` );
}
console.log( `${ cases.length } checks, ${ failed } failed` );
process.exit( failed ? 1 : 0 );
