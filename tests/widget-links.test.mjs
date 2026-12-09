// Checks how the chat widget cuts a link out of a reply: node tests/widget-links.test.mjs
// The widget has no build step and no exports, so this reads trimUrl() out of its source.
import { readFileSync } from 'node:fs';

const source = readFileSync( new URL( '../assets/widget.js', import.meta.url ), 'utf8' );
const found = source.match( /\tfunction trimUrl\( url \) \{\n[\s\S]*?\n\t\}\n/ );
if ( ! found ) {
	console.error( 'trimUrl() not found in assets/widget.js' );
	process.exit( 2 );
}
const trimUrl = new Function( `${ found[ 0 ] }; return trimUrl;` )();
const link = ( text ) => trimUrl( text.match( /https?:\/\/[^\s<>"']+/ )[ 0 ] );

const cases = [
	[ 'https://en.wikipedia.org/wiki/Foo_(bar)', 'https://en.wikipedia.org/wiki/Foo_(bar)', 'a link with balanced parentheses keeps them' ],
	[ '(see https://x.test/a)', 'https://x.test/a', 'a link inside parentheses loses the closing one' ],
	[ '(see https://en.wikipedia.org/wiki/Foo_(bar))', 'https://en.wikipedia.org/wiki/Foo_(bar)', 'a balanced link inside parentheses keeps its own pair only' ],
	[ 'Book at https://x.test/book.', 'https://x.test/book', 'a full stop after a link is left out' ],
	[ '[https://x.test/a]', 'https://x.test/a', 'a closing bracket with no opening one is left out' ],
	[ 'https://x.test/a?q=[1]', 'https://x.test/a?q=[1]', 'balanced brackets in a link are kept' ],
];

let failed = 0;
for ( const [ text, want, name ] of cases ) {
	const got = link( text );
	const ok = got === want;
	failed += ok ? 0 : 1;
	console.log( `${ ok ? 'ok  ' : 'FAIL' } ${ name }${ ok ? '' : ` (got ${ got })` }` );
}
console.log( `${ cases.length } checks, ${ failed } failed` );
process.exit( failed ? 1 : 0 );
