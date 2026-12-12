// The composer layout while a voice call is up: node tests/widget-composer.test.mjs
// The widget has no build step and no exports, so this reads setComposerCall() and the CSS out of its source.
import { readFileSync } from 'node:fs';

const source = readFileSync( new URL( '../assets/widget.js', import.meta.url ), 'utf8' );
const found = source.match( /\tfunction setComposerCall\( form, active \) \{\n[\s\S]*?\n\t\}\n/ );
if ( ! found ) {
	console.error( 'setComposerCall() not found in assets/widget.js' );
	process.exit( 2 );
}
const setComposerCall = new Function( `${ found[ 0 ] }; return setComposerCall;` )();

const cssMatch = source.match( /const css = `([\s\S]*?)`;/ );
if ( ! cssMatch ) {
	console.error( 'widget css not found in assets/widget.js' );
	process.exit( 2 );
}
const css = cssMatch[ 1 ];

function form() {
	const classes = new Set();
	return {
		classList: {
			toggle( name, on ) {
				if ( on ) {
					classes.add( name );
				} else {
					classes.delete( name );
				}
				return classes.has( name );
			},
			contains( name ) {
				return classes.has( name );
			},
		},
	};
}

let failed = 0;
function check( ok, name ) {
	failed += ok ? 0 : 1;
	console.log( `${ ok ? 'ok  ' : 'FAIL' } ${ name }` );
}

const composer = form();
setComposerCall( composer, true );
check( composer.classList.contains( 'in-call' ), 'starting a call marks the composer' );
setComposerCall( composer, false );
check( ! composer.classList.contains( 'in-call' ), 'ending a call clears the composer' );
setComposerCall( composer, 1 );
check( composer.classList.contains( 'in-call' ), 'a truthy flag turns the call layout on' );
setComposerCall( composer, 0 );
check( ! composer.classList.contains( 'in-call' ), 'a falsy flag turns the call layout off' );
check( ( setComposerCall( null, true ), setComposerCall( {}, true ), true ), 'a missing form is ignored' );

const start = source.indexOf( 'async startCall()' );
const end = source.indexOf( 'endCall( quiet )' );
const on = source.indexOf( 'setComposerCall( this.form, true )' );
const off = source.indexOf( 'setComposerCall( this.form, false )' );
check( start !== -1 && start < on && on < end, 'startCall adds the call layout class' );
check( end !== -1 && end < off, 'endCall removes the call layout class' );

const resting = css.match( /form \{[^}]+\}/ );
check( !! resting && resting[ 0 ].includes( 'display: flex' ) && ! resting[ 0 ].includes( 'flex-wrap' ), 'the resting composer stays on one row' );
check( css.includes( 'form.in-call, form:has(.mute:not([hidden])) { flex-wrap: wrap; }' ), 'an active call wraps the composer' );
check( css.includes( 'form.in-call textarea, form:has(.mute:not([hidden])) textarea { flex-basis: 100%; min-width: 0; }' ), 'the textarea takes its own full row and can shrink' );
check( css.includes( 'form.in-call button, form:has(.mute:not([hidden])) button { flex: none; }' ), 'the call buttons keep their width on the row below' );

console.log( `${ failed ? failed + ' failed' : 'checks passed' }` );
process.exit( failed ? 1 : 0 );
