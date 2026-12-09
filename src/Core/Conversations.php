<?php
declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Personal Agent Protocol conversations (spec section 8): the six requests, the event log,
 * request ID deduplication, state, handoff, closing, and Direct Conversations.
 *
 * Every public method takes a verified Session (see SessionVerifier) and returns
 * `array{status:int, body:array|object}`, or throws PapError.
 */
final class Conversations {

	private const ID        = '/^[A-Za-z0-9_-]{1,256}$/';
	private const PAGE      = 200;
	private const LOCK_TIME = 120;

	/** @var callable(callable():void):void */
	private $defer;

	/**
	 * @param callable(callable():void):void $defer   Runs a job after the response is sent, or right away.
	 * @param array<string,mixed>            $options `max_wait` seconds, `no_person` text, `assistant_name`, `history` messages.
	 * @param Accounts|null                  $accounts The site's accounts, when Personal Agents can sign in.
	 */
	public function __construct( private Db $db, private Brain $brain, callable $defer, private array $options = array(), private ?Accounts $accounts = null ) {
		$this->defer = $defer;
	}

	// ---------------------------------------------------------------- requests

	/**
	 * `POST {endpoint}`: starts a conversation, or a Direct Conversation.
	 *
	 * @param array<string,mixed> $session
	 * @param array<string,mixed> $query
	 */
	public function start( array $session, string $raw_body, array $query ): array {
		list( $body, $object ) = self::decode( $raw_body );
		$request_id            = self::requestId( $body );
		$wait                  = self::wait( $query );
		$hash                  = self::bodyHash( $object );

		$previous = $this->findRequest( $session, $request_id );
		if ( $previous ) {
			return $this->retried( $session, $previous, '/', $hash, $query, $wait );
		}

		$parent = null;
		if ( array_key_exists( 'parent_conversation_id', $body ) ) {
			$parent_id = $body['parent_conversation_id'];
			if ( ! is_string( $parent_id ) || ! preg_match( self::ID, $parent_id ) ) {
				throw PapError::invalidRequest( 'parent_conversation_id is not a valid ID.' );
			}
			$parent = $this->owned( $session, $parent_id );
			if ( (int) $parent['closed'] ) {
				throw new PapError( 'conversation_closed', 409 );
			}
			if ( '' !== $parent['parent_id'] ) {
				throw PapError::invalidRequest( 'A Direct Conversation cannot be the parent of another.' );
			}
			$this->refuseIfDirectOpen( $parent );
			if ( array_key_exists( 'user_requested_event_id', $body ) ) {
				// This site never adds user_requested events, so no ID can name one.
				throw PapError::invalidRequest( 'user_requested_event_id does not name a user_requested event in the parent.' );
			}
		} elseif ( array_key_exists( 'user_requested_event_id', $body ) ) {
			throw PapError::invalidRequest( 'user_requested_event_id needs parent_conversation_id.' );
		}
		$message = self::parseMessage( $body, $object );

		$id  = 'cnv_' . self::randomId();
		$now = time();
		if ( ! $this->storeRequest( $session, $request_id, $id, '/', $hash, $message['kind'], 201 ) ) {
			// Another request with this ID got there first.
			$previous = $this->findRequest( $session, $request_id );
			if ( $previous ) {
				return $this->retried( $session, $previous, '/', $hash, $query, $wait );
			}
			throw new PapError( 'server_error', 500 );
		}
		$this->db->run(
			'INSERT INTO ' . $this->t( 'conversations' ) . ' (id, owner_key, client_id, client_name, version, parent_id, working, context, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			array( $id, $session['owner_key'], $session['client_id'], $session['client_name'], $session['version'], $parent ? $parent['id'] : '', 'message' === $message['kind'] ? 1 : 0, '{}', $now, $now )
		);
		$this->checkAccount( $session, $id ); // A conversation started signed in uses that account (8.2).
		$this->recordUserMessage( $id, $request_id, $message );
		if ( $parent ) {
			$this->addEvent( $parent['id'], 'direct_opened', array( 'conversation_id' => $id ) );
		}
		return $this->accepted( $id, 201, $query, $wait );
	}

	/** `POST {endpoint}/{id}/messages`. */
	public function message( array $session, string $id, string $raw_body, array $query ): array {
		list( $body, $object ) = self::decode( $raw_body );
		$request_id            = self::requestId( $body );
		$wait                  = self::wait( $query );
		$hash                  = self::bodyHash( $object );
		$conversation          = $this->owned( $session, $id );
		$path                  = "/{$id}/messages";

		$previous = $this->findRequest( $session, $request_id );
		if ( $previous ) {
			return $this->retried( $session, $previous, $path, $hash, $query, $wait );
		}
		$message = self::parseMessage( $body, $object );
		if ( (int) $conversation['closed'] ) {
			throw new PapError( 'conversation_closed', 409 );
		}
		$this->refuseIfDirectOpen( $conversation );

		if ( ! $this->storeRequest( $session, $request_id, $id, $path, $hash, $message['kind'], 202 ) ) {
			$previous = $this->findRequest( $session, $request_id );
			if ( $previous ) {
				return $this->retried( $session, $previous, $path, $hash, $query, $wait );
			}
			throw new PapError( 'server_error', 500 );
		}
		if ( 'message' === $message['kind'] ) {
			$this->db->run( 'UPDATE ' . $this->t( 'conversations' ) . ' SET working = 1, updated_at = ? WHERE id = ? AND closed = 0', array( time(), $id ) );
		}
		$this->recordUserMessage( $id, $request_id, $message );
		return $this->accepted( $id, 202, $query, $wait );
	}

	/** `POST {endpoint}/{id}/handoff`, `/handoff/cancel`, and `/close`. `$kind` is `handoff`, `cancel`, or `close`. */
	public function action( array $session, string $id, string $kind, string $raw_body, array $query ): array {
		list( $body, $object ) = self::decode( $raw_body );
		$request_id            = self::requestId( $body );
		$wait                  = self::wait( $query );
		$hash                  = self::bodyHash( $object );
		$conversation          = $this->owned( $session, $id );
		$path                  = "/{$id}/" . ( 'cancel' === $kind ? 'handoff/cancel' : $kind );

		$previous = $this->findRequest( $session, $request_id );
		if ( $previous ) {
			return $this->retried( $session, $previous, $path, $hash, $query, $wait );
		}
		if ( 'close' !== $kind ) {
			if ( (int) $conversation['closed'] ) {
				throw new PapError( 'conversation_closed', 409 );
			}
			$this->refuseIfDirectOpen( $conversation );
		}
		$stored = $this->storeRequest( $session, $request_id, $id, $path, $hash, $kind, 202, 'close' === $kind ? 1 : 0 );
		if ( ! $stored ) {
			$previous = $this->findRequest( $session, $request_id );
			if ( $previous ) {
				return $this->retried( $session, $previous, $path, $hash, $query, $wait );
			}
			throw new PapError( 'server_error', 500 );
		}
		if ( 'close' === $kind ) {
			// A close doesn't wait its turn (8.12).
			$this->close( $id );
		} else {
			$this->db->run( 'UPDATE ' . $this->t( 'conversations' ) . ' SET working = 1, updated_at = ? WHERE id = ? AND closed = 0', array( time(), $id ) );
		}
		return $this->accepted( $id, 202, $query, $wait );
	}

	/** `GET {endpoint}/{id}/events`. */
	public function events( array $session, string $id, array $query ): array {
		$wait = self::wait( $query );
		$this->owned( $session, $id );
		return array(
			'status' => 200,
			'body'   => $this->read( $id, $query, $wait ?? 0 ),
		);
	}

	// ---------------------------------------------------------------- reading

	/** @return array<string,mixed> */
	private function read( string $id, array $query, int $wait ): array {
		$cursor     = null;
		$cursor_seq = 0;
		if ( isset( $query['cursor'] ) && '' !== $query['cursor'] ) {
			$cursor = $query['cursor'];
			$rows   = is_string( $cursor ) && preg_match( self::ID, $cursor )
				? $this->db->all( 'SELECT seq FROM ' . $this->t( 'events' ) . ' WHERE event_id = ? AND conversation_id = ?', array( $cursor, $id ) )
				: array();
			if ( ! $rows ) {
				throw new PapError( 'invalid_cursor', 400 );
			}
			$cursor_seq = (int) $rows[0]['seq'];
		}

		$deadline    = microtime( true ) + min( $wait, (int) ( $this->options['max_wait'] ?? 25 ) );
		$was_working = null;
		while ( true ) {
			$conversation = $this->load( $id );
			if ( null === $conversation ) {
				throw PapError::notFound();
			}
			if ( (int) $conversation['working'] && (int) $conversation['lock_until'] < time() ) {
				// A turn was accepted but nothing is acting on it, so act on it now.
				$this->act( $id );
				$conversation = $this->load( $id );
			}
			$rows = $this->db->all(
				'SELECT event_id, body FROM ' . $this->t( 'events' ) . ' WHERE conversation_id = ? AND seq > ? ORDER BY seq ASC LIMIT ' . ( self::PAGE + 1 ),
				array( $id, $cursor_seq )
			);
			$working     = (bool) (int) $conversation['working'];
			$was_working = $was_working ?? $working;
			if ( $rows || microtime( true ) >= $deadline || ( $was_working && ! $working ) ) {
				break;
			}
			usleep( 250000 );
		}

		$has_more = count( $rows ) > self::PAGE;
		$events   = array();
		foreach ( array_slice( $rows, 0, self::PAGE ) as $row ) {
			$events[] = json_decode( (string) $row['body'] );
			$cursor   = $row['event_id'];
		}
		return array(
			'conversation_id' => $id,
			'events'          => $events,
			'cursor'          => $cursor,
			'has_more'        => $has_more,
			'working'         => $working,
			'handoff'         => (string) $conversation['handoff'],
			'responder'       => (string) $conversation['responder'],
			'closed'          => (bool) (int) $conversation['closed'],
		);
	}

	/** The response to an accepted POST: just the ID, or a read when `wait` was sent (8.3). */
	private function accepted( string $id, int $status, array $query, ?int $wait ): array {
		if ( null === $wait ) {
			( $this->defer )(
				function () use ( $id ): void {
					$this->act( $id );
				}
			);
			return array(
				'status' => $status,
				'body'   => array( 'conversation_id' => $id ),
			);
		}
		$this->act( $id );
		return array(
			'status' => $status,
			'body'   => $this->read( $id, $query, $wait ),
		);
	}

	private function retried( array $session, array $previous, string $path, string $hash, array $query, ?int $wait ): array {
		if ( $previous['path'] !== $path || ! hash_equals( (string) $previous['body_hash'], $hash ) ) {
			throw new PapError( 'request_id_conflict', 409 );
		}
		$id = (string) $previous['conversation_id'];
		$this->checkAccount( $session, $id );
		$status = (int) $previous['status'];
		if ( null === $wait ) {
			return array(
				'status' => $status,
				'body'   => array( 'conversation_id' => $id ),
			);
		}
		return array(
			'status' => $status,
			'body'   => $this->read( $id, $query, $wait ),
		);
	}

	// ---------------------------------------------------------------- acting

	/** Acts on a conversation's accepted requests, in the order they were accepted (8.3). */
	public function act( string $id ): void {
		$conversations = $this->t( 'conversations' );
		for ( $round = 0; $round < 5; $round++ ) {
			$now  = time();
			$lock = $this->db->run( "UPDATE {$conversations} SET lock_until = ? WHERE id = ? AND lock_until < ?", array( $now + self::LOCK_TIME, $id, $now ) );
			if ( ! $lock ) {
				return; // Another request is acting on this conversation.
			}
			try {
				while ( $this->actOnNext( $id ) ) {
					continue;
				}
			} finally {
				$this->db->run( "UPDATE {$conversations} SET lock_until = 0, working = 0, updated_at = ? WHERE id = ?", array( time(), $id ) );
			}
			// A request may have been accepted between the last look and the unlock.
			if ( ! $this->pending( $id ) ) {
				return;
			}
			$this->db->run( "UPDATE {$conversations} SET working = 1 WHERE id = ? AND closed = 0", array( $id ) );
		}
	}

	/** @return array<int,array<string,mixed>> */
	private function pending( string $id ): array {
		return $this->db->all( 'SELECT seq, kind FROM ' . $this->t( 'requests' ) . ' WHERE conversation_id = ? AND acted = 0 ORDER BY seq ASC LIMIT 50', array( $id ) );
	}

	private function actOnNext( string $id ): bool {
		$pending = $this->pending( $id );
		if ( ! $pending ) {
			return false;
		}
		$conversation = $this->load( $id );
		$requests     = $this->t( 'requests' );
		if ( null === $conversation || (int) $conversation['closed'] ) {
			$this->db->run( "UPDATE {$requests} SET acted = 2 WHERE conversation_id = ? AND acted = 0", array( $id ) );
			return false;
		}
		$first = $pending[0];
		switch ( $first['kind'] ) {
			case 'message':
				// Answer a run of messages with one reply.
				$last = (int) $first['seq'];
				foreach ( $pending as $request ) {
					if ( 'message' !== $request['kind'] ) {
						break;
					}
					$last = (int) $request['seq'];
				}
				$this->reply( $conversation );
				$this->db->run( "UPDATE {$requests} SET acted = 1 WHERE conversation_id = ? AND acted = 0 AND seq <= ?", array( $id, $last ) );
				return true;

			case 'handoff':
				if ( 'none' === $conversation['handoff'] && 'agent' === $conversation['responder'] ) {
					// No live-agent desk is connected yet: look, find no one, and say so (8.9).
					$this->setState( $id, array( 'handoff' => 'pending' ) );
					$this->setState( $id, array( 'handoff' => 'none' ) );
					$this->addCompanyMessage(
						$id,
						(string) ( $this->options['no_person'] ?? 'No one is available to join this conversation right now. I can keep helping here.' ),
						null
					);
				}
				break;

			case 'cancel':
				if ( 'pending' === $conversation['handoff'] ) {
					$this->setState( $id, array( 'handoff' => 'none' ) );
				}
				break;
		}
		$this->db->run( "UPDATE {$requests} SET acted = 1 WHERE seq = ?", array( (int) $first['seq'] ) );
		return true;
	}

	/** The fixed answer to a protocol validator's test message. */
	public const TEST_REPLY = 'Test message received. This is an automatic reply.';

	/**
	 * Whether a message is one of the protocol validator's test messages: "Validator test message. Please ignore.",
	 * or a message with no text whose structured data is marked validator_test.
	 *
	 * @param mixed $data The message's structured data, if any.
	 */
	public static function isTestMessage( string $text, $data = null ): bool {
		if ( '' === trim( $text ) ) {
			return is_array( $data ) && array_key_exists( 'validator_test', $data );
		}
		return 1 === preg_match( '/^\s*Validator test message\b[^\n]{0,40}\bPlease ignore\.?\s*$/i', $text );
	}

	/** Asks the brain for a reply to the conversation so far, and records it. */
	private function reply( array $conversation ): void {
		$id       = (string) $conversation['id'];
		$history  = array();
		$latest   = null;
		$test     = false;
		$human    = false;
		$sources  = '' !== $conversation['parent_id'] ? array( (string) $conversation['parent_id'], $id ) : array( $id );
		foreach ( $sources as $source ) {
			$rows = $this->db->all( 'SELECT body FROM ' . $this->t( 'events' ) . " WHERE conversation_id = ? AND type = 'message' ORDER BY seq ASC", array( $source ) );
			foreach ( $rows as $row ) {
				$message = json_decode( (string) $row['body'], true )['message'] ?? null;
				if ( ! is_array( $message ) ) {
					continue;
				}
				$text = isset( $message['text'] ) && is_string( $message['text'] ) ? $message['text'] : '';
				if ( isset( $message['data'] ) ) {
					$text .= ( '' === $text ? '' : "\n" ) . 'Structured details: ' . json_encode( $message['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				}
				if ( 'user' === ( $message['role'] ?? '' ) ) {
					if ( $source === $id ) {
						$latest = $message['id'] ?? $latest;
						$human  = 'human' === ( $message['author']['type'] ?? '' );
					}
					if ( '' === $text ) {
						continue; // A context-only message.
					}
					if ( $source === $id ) {
						$test = self::isTestMessage( is_string( $message['text'] ?? null ) ? $message['text'] : '', $message['data'] ?? null );
					}
					$who       = 'human' === ( $message['author']['type'] ?? '' ) ? "[The user's own words]" : "[The user's personal agent]";
					$history[] = array(
						'role'    => 'user',
						'content' => $who . ' ' . $text,
					);
				} elseif ( '' !== $text ) {
					$history[] = array(
						'role'    => 'assistant',
						'content' => $text,
					);
				}
			}
		}
		if ( ! $history || 'user' !== end( $history )['role'] ) {
			return;
		}
		if ( $test ) {
			// The protocol validator's test messages get a fixed answer: no AI call, no spend, no daily budget.
			$current = $this->load( $id );
			if ( null !== $current && ! (int) $current['closed'] ) {
				$this->addCompanyMessage( $id, self::TEST_REPLY, is_string( $latest ) ? $latest : null );
			}
			return;
		}
		$max     = max( 2, (int) ( $this->options['history'] ?? 30 ) );
		$history = ChatBrain::window( $history, $max, max( 1, intdiv( $max, 3 ) ) );
		$account = $this->account( $conversation );
		$context = array(
			'channel' => 'agent',
			'agent'   => (string) $conversation['client_name'],
			'human'   => $human,
			'direct'  => '' !== $conversation['parent_id'],
			// A direct conversation repeats its parent's messages, so both share one cache name.
			'conversation' => 'pap-' . substr( hash( 'sha256', $sources[0] ), 0, 32 ),
			'context' => json_decode( (string) $conversation['context'], true ) ?: array(),
		);
		$offered = $this->accounts ? $this->accounts->scopes() : array();
		if ( $offered ) {
			$context['scopes']  = array_map( static fn( $scope ) => $scope['description'], $offered );
			$context['granted'] = $account ? $account['scopes'] : array();
			if ( $account && $account['scopes'] ) {
				try {
					$context['account'] = $this->accounts->facts( $account['account'], $account['scopes'], (string) end( $history )['content'] );
				} catch ( \Throwable $e ) {
					$context['account'] = 'The account information could not be read just now.';
				}
			}
		}

		try {
			$text = trim( $this->brain->reply( $history, $context ) );
		} catch ( \Throwable $e ) {
			$text = '';
		}
		// The brain asks for sign-in with a last line like [[sign-in: orders:read]] (8.11).
		$needed = array();
		if ( preg_match_all( '/\[\[\s*sign[- ]?in\s*:?\s*([^\]]*)\]\]/i', $text, $matches ) ) {
			foreach ( $matches[1] as $list ) {
				foreach ( preg_split( '/[\s,]+/', $list ) ?: array() as $scope ) {
					if ( isset( $offered[ $scope ] ) && ! in_array( $scope, $context['granted'] ?? array(), true ) ) {
						$needed[] = $scope;
					}
				}
			}
			$text = trim( (string) preg_replace( '/\s*\[\[\s*sign[- ]?in\s*:?\s*[^\]]*\]\]\s*/i', "\n", $text ) );
		}
		if ( '' === $text && $needed ) {
			$text = (string) ( $this->options['sign_in'] ?? 'I need access to your account on this site to answer that. Please connect it, and I\'ll look it up.' );
		}
		if ( '' === $text ) {
			$text = $this->options['unavailable'] ?? 'Sorry, I can\'t answer right now. Please try again later.';
			$text = (string) ( ! is_string( $text ) && is_callable( $text ) ? $text() : $text );
		}
		// The conversation may have closed while the reply was being written (8.12).
		$current = $this->load( $id );
		if ( null === $current || (int) $current['closed'] ) {
			return;
		}
		$this->addCompanyMessage( $id, $text, is_string( $latest ) ? $latest : null );
		if ( $needed ) {
			$this->addEvent(
				$id,
				'authorization',
				array(
					'error' => 'insufficient_scope',
					'scope' => implode( ' ', array_values( array_unique( $needed ) ) ),
				)
			);
		}
	}

	private function close( string $id ): void {
		$changed = $this->db->run(
			'UPDATE ' . $this->t( 'conversations' ) . " SET closed = 1, handoff = 'none', working = 0, updated_at = ? WHERE id = ? AND closed = 0",
			array( time(), $id )
		);
		if ( ! $changed ) {
			return;
		}
		$this->db->run( 'UPDATE ' . $this->t( 'requests' ) . ' SET acted = 2 WHERE conversation_id = ? AND acted = 0', array( $id ) );
		$this->addStateEvent( $id );
		$conversation = $this->load( $id );
		if ( $conversation && '' !== $conversation['parent_id'] ) {
			$this->addEvent( (string) $conversation['parent_id'], 'direct_closed', array( 'conversation_id' => $id ) );
		}
		foreach ( $this->db->all( 'SELECT id FROM ' . $this->t( 'conversations' ) . ' WHERE parent_id = ? AND closed = 0', array( $id ) ) as $child ) {
			$this->close( (string) $child['id'] );
		}
	}

	/** Closes conversations with no activity for `$idle` seconds, and deletes those older than `$keep` seconds. */
	public function tidy( int $idle, int $keep ): void {
		$now = time();
		foreach ( $this->db->all( 'SELECT id FROM ' . $this->t( 'conversations' ) . ' WHERE closed = 0 AND updated_at < ? LIMIT 200', array( $now - $idle ) ) as $row ) {
			$this->addCompanyMessage( (string) $row['id'], 'Closing this conversation because it has been inactive.', null );
			$this->close( (string) $row['id'] );
		}
		foreach ( $this->db->all( 'SELECT id FROM ' . $this->t( 'conversations' ) . ' WHERE closed = 1 AND updated_at < ? LIMIT 200', array( $now - $keep ) ) as $row ) {
			foreach ( array( 'events', 'requests', 'bindings' ) as $table ) {
				$this->db->run( 'DELETE FROM ' . $this->t( $table ) . ' WHERE conversation_id = ?', array( (string) $row['id'] ) );
			}
			$this->db->run( 'DELETE FROM ' . $this->t( 'conversations' ) . ' WHERE id = ?', array( (string) $row['id'] ) );
		}
		$this->db->run( 'DELETE FROM ' . $this->t( 'sessions' ) . ' WHERE created_at < ?', array( $now - $keep ) );
	}

	// ---------------------------------------------------------------- events and state

	private function recordUserMessage( string $id, string $request_id, array $message ): void {
		$record       = $message['object'];
		$record->id   = $request_id;
		$record->role = 'user';
		$this->addEvent( $id, 'message', array( 'message' => $record ) );

		if ( $message['context'] ) {
			$conversation = $this->load( $id );
			$context      = json_decode( (string) ( $conversation['context'] ?? '{}' ), true ) ?: array();
			foreach ( $message['context'] as $key => $value ) {
				if ( null === $value ) {
					unset( $context[ $key ] );
				} else {
					$context[ $key ] = $value;
				}
			}
			$this->db->run( 'UPDATE ' . $this->t( 'conversations' ) . ' SET context = ? WHERE id = ?', array( json_encode( (object) $context ), $id ) );
		}
	}

	private function addCompanyMessage( string $id, string $text, ?string $as_of_request ): void {
		$message = array(
			'id'     => 'msg_' . self::randomId(),
			'role'   => 'company',
			'author' => array( 'type' => 'agent' ),
		);
		$name    = (string) ( $this->options['assistant_name'] ?? '' );
		if ( '' !== $name ) {
			$message['author']['name'] = $name;
		}
		if ( null !== $as_of_request ) {
			$message['as_of_request'] = $as_of_request;
		}
		$message['text'] = $text;
		$this->addEvent( $id, 'message', array( 'message' => $message ) );
	}

	/** @param array<string,string> $changes */
	private function setState( string $id, array $changes ): void {
		foreach ( $changes as $field => $value ) {
			$this->db->run( 'UPDATE ' . $this->t( 'conversations' ) . " SET {$field} = ? WHERE id = ?", array( $value, $id ) );
		}
		$this->addStateEvent( $id );
	}

	private function addStateEvent( string $id ): void {
		$conversation = $this->load( $id );
		if ( $conversation ) {
			$this->addEvent(
				$id,
				'state',
				array(
					'handoff'   => (string) $conversation['handoff'],
					'responder' => (string) $conversation['responder'],
					'closed'    => (bool) (int) $conversation['closed'],
				)
			);
		}
	}

	/** @param array<string,mixed> $fields */
	private function addEvent( string $id, string $type, array $fields ): void {
		$event_id = 'evt_' . self::randomId();
		$now      = time();
		$body     = array(
			'id'         => $event_id,
			'type'       => $type,
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
		) + $fields;
		$this->db->run(
			'INSERT INTO ' . $this->t( 'events' ) . ' (conversation_id, event_id, type, body, created_at) VALUES (?, ?, ?, ?, ?)',
			array( $id, $event_id, $type, (string) json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), $now )
		);
		$this->db->run( 'UPDATE ' . $this->t( 'conversations' ) . ' SET updated_at = ? WHERE id = ?', array( $now, $id ) );
	}

	// ---------------------------------------------------------------- lookups

	/** @return array<string,mixed>|null */
	private function load( string $id ): ?array {
		$rows = $this->db->all( 'SELECT * FROM ' . $this->t( 'conversations' ) . ' WHERE id = ?', array( $id ) );
		return $rows[0] ?? null;
	}

	/** The conversation, if it belongs to this Personal Agent and User (8.2). */
	private function owned( array $session, string $id ): array {
		$conversation = preg_match( self::ID, $id ) && strlen( $id ) <= 64 ? $this->load( $id ) : null;
		if ( null === $conversation || ! hash_equals( (string) $conversation['owner_key'], (string) $session['owner_key'] ) ) {
			throw PapError::notFound();
		}
		$this->checkAccount( $session, $id );
		return $conversation;
	}

	/**
	 * The account rules of 8.2: a signed-in request makes the conversation use its account; once it
	 * does, a signed-out request gets a challenge, and a request for another account is refused as
	 * if the conversation didn't exist.
	 */
	private function checkAccount( array $session, string $id ): void {
		$account = $session['account'] ?? null;
		$scopes  = implode( ' ', (array) ( $session['scopes'] ?? array() ) );
		$table   = $this->t( 'bindings' );
		$rows    = $this->db->all( "SELECT account, scopes FROM {$table} WHERE conversation_id = ?", array( $id ) );
		if ( ! $rows ) {
			if ( null === $account ) {
				return;
			}
			if ( $this->db->run( "INSERT INTO {$table} (conversation_id, account, scopes, created_at) VALUES (?, ?, ?, ?)", array( $id, (int) $account, $scopes, time() ) ) ) {
				return;
			}
			$rows = $this->db->all( "SELECT account, scopes FROM {$table} WHERE conversation_id = ?", array( $id ) );
			if ( ! $rows ) {
				throw PapError::serverError( 'The site could not record the account this conversation uses.' );
			}
		}
		if ( null === $account ) {
			$needed = '' !== (string) $rows[0]['scopes'] ? (string) $rows[0]['scopes'] : implode( ' ', array_keys( $this->accounts ? $this->accounts->scopes() : array() ) );
			throw new PapError(
				'insufficient_scope',
				401,
				'This conversation uses the User\'s account. Continue it with an access token for that account.',
				array( 'scope' => $needed ),
				array( 'WWW-Authenticate' => 'Bearer scope="' . $needed . '"' )
			);
		}
		if ( (int) $rows[0]['account'] !== (int) $account ) {
			throw PapError::notFound();
		}
		if ( (string) $rows[0]['scopes'] !== $scopes ) {
			$this->db->run( "UPDATE {$table} SET scopes = ? WHERE conversation_id = ?", array( $scopes, $id ) );
		}
	}

	/**
	 * The account a conversation uses, and the scopes of the latest request that continued it.
	 *
	 * @return array{account:int,scopes:array<int,string>}|null
	 */
	private function account( array $conversation ): ?array {
		$rows = $this->db->all( 'SELECT account, scopes FROM ' . $this->t( 'bindings' ) . ' WHERE conversation_id = ?', array( (string) $conversation['id'] ) );
		if ( ! $rows ) {
			return null;
		}
		$offered = $this->accounts ? array_keys( $this->accounts->scopes() ) : array();
		return array(
			'account' => (int) $rows[0]['account'],
			'scopes'  => array_values( array_intersect( AuthServer::split( (string) $rows[0]['scopes'] ), $offered ) ),
		);
	}

	private function refuseIfDirectOpen( array $conversation ): void {
		$open = $this->db->all( 'SELECT id FROM ' . $this->t( 'conversations' ) . ' WHERE parent_id = ? AND closed = 0 LIMIT 1', array( (string) $conversation['id'] ) );
		if ( $open ) {
			throw new PapError( 'direct_conversation_open', 409, '', array( 'conversation_id' => (string) $open[0]['id'] ) );
		}
	}

	/** @return array<string,mixed>|null */
	private function findRequest( array $session, string $request_id ): ?array {
		$rows = $this->db->all( 'SELECT * FROM ' . $this->t( 'requests' ) . ' WHERE rkey = ?', array( self::requestKey( $session, $request_id ) ) );
		return $rows[0] ?? null;
	}

	private function storeRequest( array $session, string $request_id, string $id, string $path, string $hash, string $kind, int $status, ?int $acted = null ): bool {
		// Only messages that say something, handoffs, and cancels wait for a turn.
		$acted = $acted ?? ( 'context' === $kind ? 1 : 0 );
		return (bool) $this->db->run(
			'INSERT INTO ' . $this->t( 'requests' ) . ' (rkey, conversation_id, path, body_hash, kind, status, acted) VALUES (?, ?, ?, ?, ?, ?, ?)',
			array( self::requestKey( $session, $request_id ), $id, $path, $hash, $kind, $status, $acted )
		);
	}

	private static function requestKey( array $session, string $request_id ): string {
		// Request IDs are unique for the User, across all conversations (8.3).
		return hash( 'sha256', $session['owner_key'] . "\n" . $request_id );
	}

	private function t( string $table ): string {
		return $this->db->prefix() . $table;
	}

	// ---------------------------------------------------------------- parsing

	/** @return array{0:array<string,mixed>,1:object} The body as arrays, and as objects to store unchanged. */
	private static function decode( string $raw ): array {
		$object = json_decode( $raw, false, 64 );
		if ( ! $object instanceof \stdClass ) {
			throw PapError::invalidRequest( 'The body must be a JSON object.' );
		}
		return array( (array) json_decode( $raw, true, 64 ), $object );
	}

	private static function requestId( array $body ): string {
		$id = $body['id'] ?? null;
		if ( ! is_string( $id ) || ! preg_match( self::ID, $id ) ) {
			throw PapError::invalidRequest( 'The body needs a request id of 1 to 256 URL-safe base64 characters.' );
		}
		return $id;
	}

	private static function wait( array $query ): ?int {
		if ( ! array_key_exists( 'wait', $query ) ) {
			return null;
		}
		$wait = $query['wait'];
		if ( ! is_string( $wait ) || ! preg_match( '/^[0-9]{1,9}$/', $wait ) ) {
			throw PapError::invalidRequest( 'wait must be a whole number of seconds.' );
		}
		return (int) $wait;
	}

	/**
	 * Checks a message (8.4).
	 *
	 * @return array{kind:string,object:object,context:array<string,mixed>} `kind` is `message`, or `context` when it says nothing to answer.
	 */
	private static function parseMessage( array $body, object $object ): array {
		$message = $body['message'] ?? null;
		if ( ! is_array( $message ) || ! isset( $object->message ) || ! $object->message instanceof \stdClass ) {
			throw PapError::invalidRequest( 'The body needs a message.' );
		}
		if ( ! is_array( $message['author'] ?? null ) || ! is_string( $message['author']['type'] ?? null ) || '' === $message['author']['type'] ) {
			throw PapError::invalidRequest( 'The message needs author.type.' );
		}
		$has_text = array_key_exists( 'text', $message );
		if ( $has_text && ! is_string( $message['text'] ) ) {
			throw PapError::invalidRequest( 'text must be a string.' );
		}
		foreach ( array( 'data', 'context', 'extensions' ) as $field ) {
			if ( array_key_exists( $field, $message ) && ! $object->message->$field instanceof \stdClass ) {
				throw PapError::invalidRequest( "{$field} must be a JSON object." );
			}
		}
		if ( ! $has_text && ! isset( $message['data'] ) && ! isset( $message['context'] ) && ! isset( $message['extensions'] ) ) {
			throw PapError::invalidRequest( 'A message needs text, data, context, or extensions.' );
		}
		if ( strlen( (string) json_encode( $message ) ) > 65536 ) {
			throw PapError::invalidRequest( 'The message is too long.' );
		}
		$says_something = ( $has_text && '' !== trim( $message['text'] ) ) || isset( $message['data'] );
		return array(
			'kind'    => $says_something ? 'message' : 'context',
			'object'  => clone $object->message,
			'context' => isset( $message['context'] ) ? $message['context'] : array(),
		);
	}

	private static function bodyHash( object $body ): string {
		return hash( 'sha256', (string) json_encode( self::canonical( $body ) ) );
	}

	/** @param mixed $value */
	private static function canonical( $value ) {
		if ( $value instanceof \stdClass ) {
			$fields = get_object_vars( $value );
			ksort( $fields, SORT_STRING );
			return (object) array_map( array( self::class, 'canonical' ), $fields );
		}
		return is_array( $value ) ? array_map( array( self::class, 'canonical' ), $value ) : $value;
	}

	private static function randomId(): string {
		return Jose::b64urlEncode( random_bytes( 15 ) );
	}
}
