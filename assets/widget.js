/* Doorman.ai widget: chat and voice for website visitors. No dependencies. */
( function () {
	'use strict';
	const cfg = window.DoormanAi;
	if ( ! cfg || document.querySelector( 'doorman-ai-widget' ) ) {
		return;
	}
	const t = cfg.text;
	const RATE = 24000;
	const POSITIONS = [ 'bottom-right', 'bottom-left', 'bottom-center', 'middle-right', 'middle-left' ];
	const position = POSITIONS.indexOf( cfg.position ) === -1 ? 'bottom-right' : cfg.position;

	const css = `
:host { all: initial; position: fixed; right: 20px; bottom: 20px; z-index: 2147483000;
	font: 15px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #111827; }
:host(.bottom-left) { right: auto; left: 20px; }
:host(.bottom-center) { right: auto; left: 50%; transform: translateX(-50%); }
:host(.middle-right) { bottom: auto; top: 50%; transform: translateY(-50%); }
:host(.middle-left) { right: auto; bottom: auto; left: 20px; top: 50%; transform: translateY(-50%); }
* { box-sizing: border-box; }
button { font: inherit; cursor: pointer; border: 0; }
button:focus-visible, textarea:focus-visible { outline: 2px solid var(--fd); outline-offset: 2px; }
.launch { width: 56px; height: 56px; border-radius: 50%; background: var(--fd); color: #fff;
	display: grid; place-items: center; box-shadow: 0 6px 20px rgba(0,0,0,.22); margin-left: auto; }
:host(.bottom-left) .launch { margin-left: 0; margin-right: auto; }
:host(.bottom-center) .launch { margin-left: auto; margin-right: auto; }
:host(.middle-right) .wrap { display: flex; flex-direction: row; align-items: center; }
:host(.middle-left) .wrap { display: flex; flex-direction: row-reverse; align-items: center; }
:host(.middle-right) .launch, :host(.middle-left) .launch { margin-left: 0; margin-right: 0; flex: none; }
.launch svg { width: 26px; height: 26px; }
.panel { display: none; flex-direction: column; width: min(380px, calc(100vw - 40px));
	height: min(560px, calc(100vh - 110px)); margin-bottom: 12px; background: #fff; border-radius: 16px;
	box-shadow: 0 12px 40px rgba(0,0,0,.24); overflow: hidden; }
/* 108px: 20px edges, the 56px launcher, and the 12px gap, so a side panel stays on screen. */
:host(.middle-right) .panel, :host(.middle-left) .panel {
	width: min(380px, calc(100vw - 108px)); height: min(560px, calc(100vh - 40px)); margin-bottom: 0; }
:host(.middle-right) .panel { margin-right: 12px; }
:host(.middle-left) .panel { margin-left: 12px; }
.open .panel { display: flex; }
header { background: var(--fd); color: #fff; padding: 14px 16px; display: flex; align-items: center; gap: 10px; }
header div { flex: 1; min-width: 0; }
header strong { display: block; font-size: 16px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
header small { opacity: .85; font-size: 12px; }
header button { background: transparent; color: #fff; font-size: 22px; line-height: 1; padding: 4px 8px; border-radius: 8px; }
.log { flex: 1; overflow-y: auto; padding: 14px; display: flex; flex-direction: column; gap: 8px; background: #f9fafb; }
.msg { max-width: 85%; padding: 9px 12px; border-radius: 14px; white-space: pre-wrap; overflow-wrap: anywhere; }
.msg a { color: inherit; }
.bot a { color: var(--fd); text-decoration: underline; }
.bot { background: #fff; border: 1px solid #e5e7eb; align-self: flex-start; border-bottom-left-radius: 4px; }
.me { background: var(--fd); color: #fff; align-self: flex-end; border-bottom-right-radius: 4px; }
.note { align-self: center; font-size: 12.5px; color: #6b7280; text-align: center; }
.typing { color: #6b7280; }
.actions { align-self: flex-start; }
.actions button { background: var(--fd); color: #fff; border-radius: 999px; padding: 8px 14px; font-weight: 600; }
.actions button:disabled { opacity: .55; cursor: default; }
form { display: flex; gap: 8px; padding: 10px; border-top: 1px solid #e5e7eb; background: #fff; align-items: flex-end; }
textarea { flex: 1; resize: none; border: 1px solid #d1d5db; border-radius: 12px; padding: 9px 12px;
	font: inherit; color: inherit; background: #fff; max-height: 110px; min-height: 40px; }
/* A live call adds End call, Mute, and Send beside the field. Give the textarea its own row. */
form.in-call, form:has(.mute:not([hidden])) { flex-wrap: wrap; }
form.in-call textarea, form:has(.mute:not([hidden])) textarea { flex-basis: 100%; min-width: 0; }
form.in-call button, form:has(.mute:not([hidden])) button { flex: none; }
form button { height: 40px; padding: 0 14px; border-radius: 12px; background: var(--fd); color: #fff; font-weight: 600; }
form button.ghost { background: #f3f4f6; color: #111827; display: inline-flex; align-items: center; gap: 6px; }
form button.live, form button.muted { background: #b91c1c; color: #fff; }
form button[hidden] { display: none; }
form button:disabled { opacity: .55; cursor: default; }
form svg { width: 18px; height: 18px; }
@media (max-width: 520px) {
	:host(.middle-right), :host(.middle-left) { top: auto; bottom: 20px; transform: none; }
	:host(.middle-right) .wrap, :host(.middle-left) .wrap { flex-direction: column; align-items: stretch; }
	:host(.middle-right) .panel, :host(.middle-left) .panel {
		width: min(380px, calc(100vw - 40px)); height: min(560px, calc(100vh - 110px)); margin: 0 0 12px; }
	:host(.middle-right) .launch { margin-left: auto; }
	:host(.middle-left) .launch { margin-left: 0; margin-right: auto; }
}
@media (prefers-reduced-motion: no-preference) { .panel { animation: fd-in .16s ease-out; } }
@keyframes fd-in { from { opacity: 0; transform: translateY(8px); } }
`;
	const icon = {
		chat: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/></svg>',
		mic: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg>',
	};

	class Widget extends HTMLElement {
		connectedCallback() {
			this.classList.add( position );
			const root = this.attachShadow( { mode: 'open' } );
			this.style.setProperty( '--fd', cfg.color );
			root.innerHTML = `<style>${ css }</style>
<div class="wrap">
	<section class="panel" role="dialog" aria-label="${ esc( t.title ) }">
		<header><div><strong>${ esc( t.title ) }</strong><small>${ esc( t.subtitle ) }</small></div>
			<button type="button" class="x" aria-label="${ esc( t.close ) }">&times;</button></header>
		<div class="log" aria-live="polite"></div>
		<form>
			${ cfg.chat ? `<textarea rows="1" maxlength="2000" aria-label="${ esc( t.input ) }" placeholder="${ esc( t.input ) }"></textarea>` : '' }
			${ cfg.voice ? `<button type="button" class="ghost talk">${ icon.mic }<span>${ esc( t.talk ) }</span></button>` : '' }
			${ cfg.voice ? `<button type="button" class="ghost mute" hidden><span>${ esc( t.mute || 'Mute' ) }</span></button>` : '' }
			${ cfg.chat ? `<button type="submit">${ esc( t.send ) }</button>` : '' }
		</form>
	</section>
	<button type="button" class="launch" aria-label="${ esc( t.open ) }" aria-expanded="false">${ icon.chat }</button>
</div>`;
			this.wrap = root.querySelector( '.wrap' );
			this.log = root.querySelector( '.log' );
			this.form = root.querySelector( 'form' );
			this.input = root.querySelector( 'textarea' );
			this.talk = root.querySelector( '.talk' );
			this.mute = root.querySelector( '.mute' );
			this.history = [];
			this.chatId = chatId();
			this.call = null;

			const launch = root.querySelector( '.launch' );
			const toggle = ( open ) => {
				this.wrap.classList.toggle( 'open', open );
				launch.setAttribute( 'aria-expanded', String( open ) );
				if ( open ) {
					if ( ! this.log.children.length ) {
						this.add( 'bot', t.greeting );
					}
					( this.input || this.talk ).focus();
				} else if ( this.call ) {
					this.endCall();
				}
			};
			launch.addEventListener( 'click', () => toggle( ! this.wrap.classList.contains( 'open' ) ) );
			root.querySelector( '.x' ).addEventListener( 'click', () => { toggle( false ); launch.focus(); } );
			root.addEventListener( 'keydown', ( e ) => {
				if ( e.key === 'Escape' ) { toggle( false ); launch.focus(); }
			} );
			this.form.addEventListener( 'submit', ( e ) => { e.preventDefault(); this.send(); } );
			if ( this.input ) {
				this.input.addEventListener( 'keydown', ( e ) => {
					if ( e.key === 'Enter' && ! e.shiftKey && ! e.isComposing ) { e.preventDefault(); this.send(); }
				} );
			}
			if ( this.talk ) {
				this.talk.addEventListener( 'click', () => ( this.call ? this.endCall() : this.startCall() ) );
			}
			if ( this.mute ) {
				this.mute.addEventListener( 'click', () => this.toggleMute() );
			}

			// Any link to #doorman-chat on this page, or any element with the class
			// doorman-ai-open, opens the chat. Capture phase, so a theme's own handler
			// for # links (smooth scrolling, say) can't swallow the click first.
			// A link can also ask a question for the visitor: #doorman-chat=Your question,
			// or a data-doorman-ask attribute. With the "send the link's text" setting on,
			// a plain #doorman-chat link sends its own text.
			document.addEventListener( 'click', ( e ) => {
				const el = e.target && e.target.closest ? e.target.closest( 'a[href*="#doorman-chat"], .doorman-ai-open' ) : null;
				if ( ! el || this.contains( el ) ) {
					return;
				}
				let question = null;
				if ( el.tagName === 'A' ) {
					const url = new URL( el.href, location.href );
					question = fromHash( url.hash );
					if ( url.origin + url.pathname !== location.origin + location.pathname ) {
						return; // A link to another page: let it go there; the hash opens the chat on arrival.
					}
					if ( null === question && ! el.classList.contains( 'doorman-ai-open' ) ) {
						return;
					}
				}
				e.preventDefault();
				toggle( true );
				const attr = el.getAttribute( 'data-doorman-ask' );
				if ( attr && attr.trim() ) {
					question = attr;
				} else if ( ! question && cfg.askLinkText ) {
					question = ( el.textContent || el.getAttribute( 'aria-label' ) || '' ).replace( /\s+/g, ' ' );
				}
				this.ask( question );
			}, true );
			const arrival = fromHash( location.hash );
			if ( null !== arrival ) {
				toggle( true );
				if ( arrival ) {
					// Drop the question from the address, so a reload doesn't ask it again.
					history.replaceState( null, '', location.pathname + location.search + '#doorman-chat' );
					this.ask( arrival );
				}
			}
		}

		/** Sends a question for the visitor, once per page view, if chat is on and nothing is in flight. */
		ask( question ) {
			const text = ( question || '' ).trim().slice( 0, 500 );
			if ( ! text || ! this.input || this.busy ) {
				return;
			}
			this.asked = this.asked || new Set();
			if ( this.asked.has( text ) ) {
				return; // The same button clicked again: the answer is already in the chat.
			}
			this.asked.add( text );
			this.input.value = text;
			this.send();
		}

		add( kind, text ) {
			const el = document.createElement( 'div' );
			el.className = kind === 'note' ? 'note' : 'msg ' + kind;
			if ( kind === 'bot' ) {
				linkify( el, text );
			} else {
				el.textContent = text;
			}
			this.log.appendChild( el );
			this.log.scrollTop = this.log.scrollHeight;
			return el;
		}

		// ------------------------------------------------------------ chat

		async send() {
			const text = this.input ? this.input.value.trim() : '';
			if ( ! text || this.busy ) {
				return;
			}
			this.input.value = '';
			this.add( 'me', text );
			this.history.push( { role: 'user', content: text } );
			if ( this.call && this.call.ws && this.call.ws.readyState === 1 && ( this.call.provider !== 'deepgram' || this.call.streaming ) ) {
				// During a call, typed text goes to the voice agent.
				voiceTextInput( this.call.provider || 'xai', text ).forEach( ( message ) => this.call.ws.send( JSON.stringify( message ) ) );
				return;
			}
			this.busy = true;
			const typing = this.add( 'bot typing', '…' );
			try {
				const res = await fetch( cfg.rest + 'chat', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { messages: chatWindow( this.history ), conversation: this.chatId, page: location.href } ),
				} );
				const data = await res.json();
				const reply = data.reply || data.message || t.error;
				typing.className = 'msg bot';
				typing.textContent = '';
				linkify( typing, reply );
				if ( data.reply && ! data.unavailable ) {
					this.history.push( { role: 'assistant', content: reply } );
				}
				if ( data.request && t.sent ) {
					this.add( 'note', t.sent );
				}
				if ( data.lead && t.lead ) {
					this.add( 'note', t.lead );
				}
				if ( Array.isArray( data.actions ) ) {
					this.actions( data.actions );
				}
			} catch ( err ) {
				typing.className = 'note';
				typing.textContent = t.error;
			}
			this.busy = false;
			this.log.scrollTop = this.log.scrollHeight;
		}

		// ------------------------------------------------------------ voice

		async startCall() {
			const call = ( this.call = { nodes: [], playing: [], playAt: 0, muted: false, cancelled: new Set(), streaming: false, welcomed: false, provider: 'xai' } );
			setComposerCall( this.form, true );
			this.talk.classList.add( 'live' );
			this.talk.querySelector( 'span' ).textContent = t.stop;
			const status = this.add( 'note', t.connecting );
			try {
				call.stream = await navigator.mediaDevices.getUserMedia( { audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } } );
			} catch ( err ) {
				status.textContent = t.mic;
				return this.endCall( true );
			}
			try {
				const res = await fetch( cfg.rest + 'voice/session', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' } );
				const data = await res.json();
				if ( ! res.ok ) {
					status.textContent = data.message || t.error;
					return this.endCall( true );
				}
				if ( this.call !== call ) {
					return;
				}
				call.provider = voiceProvider( data );
				call.settings = data.settings || null;
				call.maxSeconds = data.max_seconds;
				call.ctx = new AudioContext( { sampleRate: RATE } );
				await call.ctx.audioWorklet.addModule( cfg.worklet );
				if ( this.call !== call ) {
					return;
				}
				const ws = ( call.ws = new WebSocket( data.url, voiceProtocols( data ) ) );
				if ( call.provider === 'deepgram' ) {
					ws.binaryType = 'arraybuffer';
					call.keepAlive = setInterval( () => this.pumpKeepAlive( call ), 8000 );
					call.setupTimer = setTimeout( () => {
						if ( this.call === call && ! call.streaming ) {
							status.textContent = t.error;
							this.endCall( true );
						}
					}, 15000 );
				}
				ws.onopen = () => {
					if ( this.call !== call || call.provider === 'deepgram' ) {
						return; // Deepgram waits for Welcome before any message.
					}
					ws.send( JSON.stringify( { type: 'session.update', session: data.session } ) );
					this.attachMic( call );
					this.markLive( call, status );
				};
				ws.onmessage = ( e ) => this.onVoiceEvent( call, e, status );
				ws.onerror = () => { status.textContent = t.error; };
				ws.onclose = () => { if ( this.call === call ) { this.endCall(); } };
			} catch ( err ) {
				status.textContent = t.error;
				this.endCall( true );
			}
		}

		attachMic( call ) {
			if ( call.mic || ! call.ctx || ! call.stream ) {
				return;
			}
			call.mic = true;
			const source = call.ctx.createMediaStreamSource( call.stream );
			const mic = new AudioWorkletNode( call.ctx, 'doorman-ai-mic' );
			mic.port.onmessage = ( e ) => {
				if ( call.muted || ! call.ws || call.ws.readyState !== 1 ) {
					return;
				}
				const frame = voiceAudioFrame( call.provider, e.data, call.provider === 'deepgram' ? '' : toBase64( e.data ) );
				call.ws.send( frame.payload );
			};
			source.connect( mic );
			call.nodes.push( source, mic );
		}

		markLive( call, status ) {
			if ( call.streaming ) {
				return;
			}
			call.streaming = true;
			status.textContent = t.listening;
			call.timer = setTimeout( () => this.endCall(), ( call.maxSeconds || 0 ) * 1000 );
			if ( this.mute ) {
				this.mute.hidden = false;
				this.mute.classList.remove( 'muted' );
				this.mute.setAttribute( 'aria-pressed', 'false' );
				this.mute.querySelector( 'span' ).textContent = t.mute || 'Mute';
			}
		}

		toggleMute() {
			const call = this.call;
			if ( ! call ) {
				return;
			}
			call.muted = ! call.muted;
			if ( call.stream ) {
				call.stream.getAudioTracks().forEach( ( track ) => { track.enabled = ! call.muted; } );
			}
			if ( this.mute ) {
				this.mute.classList.toggle( 'muted', call.muted );
				this.mute.setAttribute( 'aria-pressed', String( call.muted ) );
				this.mute.querySelector( 'span' ).textContent = call.muted ? ( t.unmute || 'Unmute' ) : ( t.mute || 'Mute' );
			}
			if ( call.muted ) {
				this.pumpKeepAlive( call );
			}
		}

		pumpKeepAlive( call ) {
			if ( ! call.welcomed || ! call.ws || call.ws.readyState !== 1 ) {
				return;
			}
			if ( ! voiceNeedsKeepAlive( call.provider, call.streaming, call.muted ) ) {
				return;
			}
			call.ws.send( JSON.stringify( voiceKeepAlive() ) );
		}

		onVoiceEvent( call, e, status ) {
			const binary = typeof e.data !== 'string';
			const step = voiceInterpret( call.provider, binary ? '' : e.data, binary );
			if ( step.action === 'audio' ) {
				if ( binary ) {
					this.playPcm( call, new Uint8Array( e.data ) );
				} else {
					this.play( call, step.delta );
				}
			} else if ( step.action === 'barge' ) {
				this.bargeIn( call );
			} else if ( step.action === 'transcript' ) {
				if ( call.provider === 'deepgram' ) {
					if ( step.content ) {
						this.add( step.role === 'user' ? 'me' : 'bot', step.content );
					}
				} else if ( typeof step.delta === 'string' ) {
					if ( ! call.bubble ) {
						call.bubble = this.add( 'bot', '' );
					}
					call.bubble.textContent += step.delta;
					this.log.scrollTop = this.log.scrollHeight;
				}
			} else if ( step.action === 'turn' ) {
				call.bubble = null;
			} else if ( step.action === 'settings' ) {
				if ( ! call.welcomed && call.ws && call.ws.readyState === 1 && call.settings ) {
					call.welcomed = true;
					call.ws.send( JSON.stringify( call.settings ) );
				}
			} else if ( step.action === 'listen' ) {
				this.attachMic( call );
				this.markLive( call, status );
			} else if ( step.action === 'tools' ) {
				if ( call.provider === 'deepgram' ) {
					this.deepgramTools( call, step.functions );
				} else if ( step.name === 'search_site' ) {
					this.searchSite( call, step.event );
				} else {
					this.capabilityTool( call, step.event );
				}
			} else if ( step.action === 'cancel' ) {
				voiceCancelledIds( { functions: step.functions } ).forEach( ( id ) => call.cancelled.add( id ) );
			} else if ( step.action === 'error' ) {
				if ( call.provider === 'deepgram' && ! call.streaming ) {
					status.textContent = t.error;
					this.endCall( true );
				} else {
					this.add( 'note', t.error );
				}
			}
		}

		bargeIn( call ) {
			// The visitor started talking: stop what the assistant is saying.
			call.playing.forEach( ( n ) => { try { n.stop(); } catch ( err ) {} } );
			call.playing = [];
			call.playAt = 0;
		}

		actions( list ) {
			list.forEach( ( action ) => {
				if ( ! action || action.type !== 'add_to_cart' || ! cartPayload( action ) ) {
					return;
				}
				const row = document.createElement( 'div' );
				row.className = 'actions';
				const button = document.createElement( 'button' );
				button.type = 'button';
				button.textContent = action.label || t.addToCart || 'Add to cart';
				button.addEventListener( 'click', () => this.addToCart( button, action ) );
				row.appendChild( button );
				this.log.appendChild( row );
			} );
			this.log.scrollTop = this.log.scrollHeight;
		}

		async addToCart( button, action ) {
			const body = cartPayload( action );
			if ( ! body ) {
				this.add( 'note', t.error );
				return;
			}
			button.disabled = true;
			const headers = { 'Content-Type': 'application/json' };
			if ( cfg.nonce ) {
				headers[ 'X-WP-Nonce' ] = cfg.nonce;
			}
			try {
				const res = await fetch( cfg.rest + 'cart/add', {
					method: 'POST',
					headers: headers,
					body: JSON.stringify( body ),
				} );
				const data = await res.json().catch( () => ( {} ) );
				if ( res.ok ) {
					this.add( 'note', data.message || t.added );
					return;
				}
				// A refused add stays in the chat. The link is used only when the cart code did not run.
				const link = data.code === 'cart_unavailable' ? httpUrl( data.url ) : ( data.code === 'rest_cookie_invalid_nonce' ? httpUrl( action.url ) : '' );
				if ( link ) {
					window.location.assign( link );
					return;
				}
				button.disabled = false;
				this.add( 'note', data.message || t.error );
			} catch ( err ) {
				button.disabled = false;
				this.add( 'note', t.error );
			}
		}

		async capabilityTool( call, ev ) {
			const output = await this.toolResult( ev );
			this.sendToolResult( call, 'xai', ev, output );
		}

		async searchSite( call, ev ) {
			const output = await this.searchResult( ev.arguments );
			this.sendToolResult( call, 'xai', ev, output );
		}

		async deepgramTools( call, functions ) {
			const list = Array.isArray( functions ) ? functions : [];
			for ( let i = 0; i < list.length; i++ ) {
				if ( this.call !== call ) {
					return;
				}
				const fn = list[ i ];
				if ( ! fn || fn.client_side === false || ! fn.name || call.cancelled.has( fn.id ) ) {
					continue;
				}
				const output = fn.name === 'search_site' ? await this.searchResult( fn.arguments ) : await this.toolResult( fn, false );
				if ( this.call !== call || call.cancelled.has( fn.id ) ) {
					continue;
				}
				if ( output && output.action ) {
					this.actions( [ output.action ] );
				}
				this.sendToolResult( call, 'deepgram', fn, output );
			}
		}

		async toolResult( ev, showAction ) {
			let output = { error: 'That tool is unavailable.' };
			try {
				const res = await fetch( cfg.rest + 'tool', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { name: ev.name, arguments: ev.arguments || '{}', channel: 'voice', page: location.href } ),
				} );
				if ( res.ok ) {
					output = await res.json();
				}
			} catch ( err ) {}
			if ( showAction !== false && output && output.action ) {
				this.actions( [ output.action ] );
			}
			return output;
		}

		async searchResult( args ) {
			let output = { pages: [] };
			try {
				const q = JSON.parse( args || '{}' ).query || '';
				const res = await fetch( cfg.rest + 'search?q=' + encodeURIComponent( q ) );
				if ( res.ok ) { output = await res.json(); }
			} catch ( err ) {}
			return output;
		}

		sendToolResult( call, provider, ev, output ) {
			if ( ! call.ws || call.ws.readyState !== 1 ) {
				return;
			}
			voiceFunctionResponse( provider, ev, output ).forEach( ( message ) => call.ws.send( JSON.stringify( message ) ) );
		}

		play( call, base64 ) {
			if ( ! base64 || ! call.ctx ) {
				return;
			}
			const bytes = Uint8Array.from( atob( base64 ), ( c ) => c.charCodeAt( 0 ) );
			this.playPcm( call, bytes );
		}

		playPcm( call, bytes ) {
			if ( ! call.ctx || ! bytes || bytes.length < 2 ) {
				return;
			}
			const length = bytes.length - ( bytes.length % 2 );
			const copy = new ArrayBuffer( length );
			new Uint8Array( copy ).set( bytes.subarray( 0, length ) );
			const pcm = new Int16Array( copy );
			const buffer = call.ctx.createBuffer( 1, pcm.length, RATE );
			const out = buffer.getChannelData( 0 );
			for ( let i = 0; i < pcm.length; i++ ) { out[ i ] = pcm[ i ] / 0x8000; }
			const node = call.ctx.createBufferSource();
			node.buffer = buffer;
			node.connect( call.ctx.destination );
			call.playAt = Math.max( call.playAt, call.ctx.currentTime + 0.03 );
			node.start( call.playAt );
			call.playAt += buffer.duration;
			call.playing.push( node );
			node.onended = () => { call.playing = call.playing.filter( ( n ) => n !== node ); };
		}

		endCall( quiet ) {
			const call = this.call;
			if ( ! call ) {
				return;
			}
			this.call = null;
			clearTimeout( call.timer );
			clearTimeout( call.setupTimer );
			clearInterval( call.keepAlive );
			if ( call.ws && call.ws.readyState < 2 ) { call.ws.close(); }
			if ( call.stream ) { call.stream.getTracks().forEach( ( track ) => track.stop() ); }
			call.nodes.forEach( ( n ) => { try { n.disconnect(); } catch ( err ) {} } );
			if ( call.ctx ) { call.ctx.close(); }
			this.talk.classList.remove( 'live' );
			this.talk.querySelector( 'span' ).textContent = t.talk;
			setComposerCall( this.form, false );
			if ( this.mute ) {
				this.mute.hidden = true;
				this.mute.classList.remove( 'muted' );
				this.mute.setAttribute( 'aria-pressed', 'false' );
				this.mute.querySelector( 'span' ).textContent = t.mute || 'Mute';
			}
			if ( ! quiet ) { this.add( 'note', t.ended ); }
		}
	}

	// Puts the composer textarea on its own row while a call is up. Cleared when the call ends.
	function setComposerCall( form, active ) {
		if ( form && form.classList ) {
			form.classList.toggle( 'in-call', !! active );
		}
	}

	// The chat sent to the AI: the most recent messages, cut from the start 6 at a time once there are more
	// than 16, so the start of each request stays the same for a few turns and the provider reads it from its
	// cache. Same numbers as Rest::CHAT_HISTORY and Rest::CHAT_STEP.
	function chatWindow( history ) {
		const max = 16;
		const step = 6;
		if ( history.length <= max ) {
			return history.slice();
		}
		return history.slice( Math.ceil( ( history.length - max ) / step ) * step );
	}

	// A missing provider is xAI, so a session from an older server still opens the realtime socket.
	function voiceProvider( data ) {
		return data && data.provider === 'deepgram' ? 'deepgram' : 'xai';
	}

	function voiceProtocols( data ) {
		if ( data && Array.isArray( data.protocols ) && data.protocols.length ) {
			return data.protocols.slice();
		}
		const token = data && typeof data.token === 'string' ? data.token : '';
		if ( voiceProvider( data ) === 'deepgram' ) {
			return [ 'bearer', token ];
		}
		return [ 'xai-client-secret.' + token ];
	}

	function voiceAudioFrame( provider, buffer, base64 ) {
		if ( provider === 'deepgram' ) {
			return { binary: true, payload: buffer };
		}
		return { binary: false, payload: JSON.stringify( { type: 'input_audio_buffer.append', audio: base64 } ) };
	}

	function voiceTextInput( provider, text ) {
		if ( provider === 'deepgram' ) {
			return [ { type: 'InjectUserMessage', content: text } ];
		}
		return [
			{ type: 'conversation.item.create', item: { type: 'message', role: 'user', content: [ { type: 'input_text', text: text } ] } },
			{ type: 'response.create' },
		];
	}

	function voiceKeepAlive() {
		return { type: 'KeepAlive' };
	}

	function voiceNeedsKeepAlive( provider, streaming, muted ) {
		return provider === 'deepgram' && streaming && muted;
	}

	function voiceFunctionResponse( provider, call, output ) {
		const spoken = Object.assign( {}, output || {} );
		delete spoken.action;
		const body = JSON.stringify( spoken );
		if ( provider === 'deepgram' ) {
			const message = { type: 'FunctionCallResponse', id: call.id, name: call.name, content: body };
			if ( typeof call.thought_signature === 'string' && call.thought_signature ) {
				message.thought_signature = call.thought_signature;
			}
			return [ message ];
		}
		return [
			{ type: 'conversation.item.create', item: { type: 'function_call_output', call_id: call.call_id, output: body } },
			{ type: 'response.create' },
		];
	}

	function voiceCancelledIds( event ) {
		const list = event && Array.isArray( event.functions ) ? event.functions : [];
		const ids = [];
		for ( let i = 0; i < list.length; i++ ) {
			if ( list[ i ] && typeof list[ i ].id === 'string' && list[ i ].id ) {
				ids.push( list[ i ].id );
			}
		}
		return ids;
	}

	function voiceInterpret( provider, raw, isBinary ) {
		if ( isBinary ) {
			return { action: provider === 'deepgram' ? 'audio' : 'ignore' };
		}
		let ev;
		try {
			ev = JSON.parse( raw );
		} catch ( err ) {
			return { action: 'ignore' };
		}
		if ( ! ev || typeof ev !== 'object' ) {
			return { action: 'ignore' };
		}
		const type = ev.type || '';
		if ( provider === 'deepgram' ) {
			if ( type === 'Welcome' ) {
				return { action: 'settings' };
			}
			if ( type === 'SettingsApplied' ) {
				return { action: 'listen' };
			}
			if ( type === 'UserStartedSpeaking' ) {
				return { action: 'barge' };
			}
			if ( type === 'ConversationText' ) {
				const behavior = ev.conversational_behavior || 'default';
				if ( behavior !== 'default' ) {
					return { action: 'ignore' };
				}
				const content = typeof ev.content === 'string' ? ev.content : '';
				if ( ! content ) {
					return { action: 'ignore' };
				}
				return { action: 'transcript', role: ev.role === 'user' ? 'user' : 'assistant', content: content };
			}
			if ( type === 'FunctionCallRequest' ) {
				return { action: 'tools', functions: Array.isArray( ev.functions ) ? ev.functions : [] };
			}
			if ( type === 'FunctionCallCancelled' ) {
				return { action: 'cancel', functions: Array.isArray( ev.functions ) ? ev.functions : [] };
			}
			if ( type === 'AgentAudioDone' ) {
				return { action: 'turn' };
			}
			if ( type === 'Error' ) {
				return { action: 'error' };
			}
			return { action: 'ignore' };
		}
		if ( type === 'response.output_audio.delta' || type === 'response.audio.delta' ) {
			return { action: 'audio', delta: ev.delta };
		}
		if ( type === 'input_audio_buffer.speech_started' ) {
			return { action: 'barge' };
		}
		if ( /^response\.(output_)?audio_transcript\.delta$/.test( type ) && typeof ev.delta === 'string' ) {
			return { action: 'transcript', delta: ev.delta };
		}
		if ( type === 'response.done' ) {
			return { action: 'turn' };
		}
		if ( type === 'response.function_call_arguments.done' ) {
			return { action: 'tools', name: ev.name, event: ev };
		}
		if ( type === 'error' ) {
			return { action: 'error' };
		}
		return { action: 'ignore' };
	}

	// A random id for this chat, so each request in it reaches the provider's cache for it.
	function chatId() {
		if ( crypto.randomUUID ) {
			return crypto.randomUUID();
		}
		const bytes = new Uint8Array( 16 );
		crypto.getRandomValues( bytes );
		return Array.from( bytes, ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
	}

	function esc( s ) {
		return String( s ).replace( /[&<>"']/g, ( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ] ) );
	}
	/**
	 * Reads a #doorman-chat hash. Returns null when it isn't one, '' for a plain
	 * #doorman-chat, or the question in #doorman-chat=Your%20question.
	 */
	function fromHash( hash ) {
		if ( hash === '#doorman-chat' ) {
			return '';
		}
		if ( ! hash.startsWith( '#doorman-chat=' ) ) {
			return null;
		}
		const raw = hash.slice( 14 ).replace( /\+/g, ' ' );
		try {
			return decodeURIComponent( raw ).trim();
		} catch ( err ) {
			return raw.trim();
		}
	}
	/**
	 * Puts text in an element, with each http(s) address as a link that opens in a new tab.
	 * Built from text nodes and anchors, never HTML, so a reply can't inject markup.
	 */
	/**
	 * Drops sentence punctuation from the end of an address, and closing brackets that have no
	 * opening one in it: "(see https://x.com/a_(b))." keeps "https://x.com/a_(b)".
	 */
	/**
	 * The body for POST /cart/add. Null when the ids or quantity are not a real add-to-cart.
	 */
	function httpUrl( url ) {
		return typeof url === 'string' && /^https?:\/\//i.test( url ) ? url : '';
	}

	function cartPayload( action ) {
		const product = parseInt( action && action.product_id, 10 );
		const variation = parseInt( action && action.variation_id, 10 );
		const quantity = parseInt( action && action.quantity, 10 );
		const variationId = Number.isFinite( variation ) && variation > 0 ? variation : 0;
		const qty = Number.isFinite( quantity ) ? quantity : 1;
		if ( ! product || product < 1 || variation < 0 || qty < 1 || qty > 10 ) {
			return null;
		}
		return { product_id: product, variation_id: variationId, quantity: qty };
	}

	function trimUrl( url ) {
		for ( ;; ) {
			const end = url.slice( -1 );
			if ( /[.,;:!?'"]/.test( end ) ) {
				url = url.slice( 0, -1 );
				continue;
			}
			const pair = { ')': '(', ']': '[' }[ end ];
			if ( pair && url.split( pair ).length - 1 < url.split( end ).length - 1 ) {
				url = url.slice( 0, -1 );
				continue;
			}
			return url;
		}
	}
	function linkify( el, text ) {
		const re = /https?:\/\/[^\s<>"']+/g;
		let last = 0;
		let m;
		while ( ( m = re.exec( text ) ) ) {
			let url = trimUrl( m[ 0 ] );
			if ( url.length < 9 ) {
				continue;
			}
			el.appendChild( document.createTextNode( text.slice( last, m.index ) ) );
			const a = document.createElement( 'a' );
			a.href = url;
			a.target = '_blank';
			a.rel = 'noopener';
			a.textContent = url.replace( /^https?:\/\/(www\.)?/, '' ).replace( /\/$/, '' );
			el.appendChild( a );
			last = m.index + url.length;
			re.lastIndex = last;
		}
		el.appendChild( document.createTextNode( text.slice( last ) ) );
	}
	function toBase64( buffer ) {
		const bytes = new Uint8Array( buffer );
		let s = '';
		for ( let i = 0; i < bytes.length; i += 0x8000 ) {
			s += String.fromCharCode.apply( null, bytes.subarray( i, i + 0x8000 ) );
		}
		return btoa( s );
	}

	customElements.define( 'doorman-ai-widget', Widget );
	const mount = () => document.body.appendChild( document.createElement( 'doorman-ai-widget' ) );
	if ( document.body ) { mount(); } else { document.addEventListener( 'DOMContentLoaded', mount ); }
} )();
