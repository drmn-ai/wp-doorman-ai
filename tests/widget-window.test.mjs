// Checks that the widget cuts long chats the same way as ChatBrain::window( 16, 6 ): node tests/widget-window.test.mjs
// The widget has no build step and no exports, so this reads chatWindow() out of its source.
import { readFileSync } from 'node:fs';

const source = readFileSync( new URL( '../assets/widget.js', import.meta.url ), 'utf8' );
const found = source.match( /\tfunction chatWindow\( history \) \{\n[\s\S]*?\n\t\}\n/ );
if ( ! found ) {
	console.error( 'chatWindow() not found in assets/widget.js' );
	process.exit( 2 );
}
const chatWindow = new Function( `${ found[ 0 ] }; return chatWindow;` )();
const range = ( a, b ) => Array.from( { length: b - a + 1 }, ( _, i ) => a + i );
const same = ( x, y ) => JSON.stringify( x ) === JSON.stringify( y );

const cases = [
	[ range( 1, 16 ), range( 1, 16 ), 'up to 16 messages, everything is kept' ],
	[ range( 1, 17 ), range( 7, 17 ), 'one past the limit drops a whole step of 6' ],
	[ range( 1, 22 ), range( 7, 22 ), 'the start stays put until the window is full again' ],
	[ range( 1, 23 ), range( 13, 23 ), 'then it moves by another step' ],
];
let failed = 0;
for ( const [ input, want, name ] of cases ) {
	const ok = same( chatWindow( input ), want );
	failed += ok ? 0 : 1;
	console.log( `${ ok ? 'ok  ' : 'FAIL' } ${ name }` );
}
console.log( `${ cases.length } checks, ${ failed } failed` );
process.exit( failed ? 1 : 0 );
