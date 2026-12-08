<?php
declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;

/**
 * JWT parsing and signature verification for the two algorithms the protocol requires:
 * ES256 and PS384. Signature math is done by phpseclib.
 */
final class Jose {

	public static function b64urlDecode( string $in ): ?string {
		if ( '' === $in || ! preg_match( '/^[A-Za-z0-9_-]+$/', $in ) ) {
			return null;
		}
		$out = base64_decode( strtr( $in, '-_', '+/' ), true );
		return false === $out ? null : $out;
	}

	public static function b64urlEncode( string $in ): string {
		return rtrim( strtr( base64_encode( $in ), '+/', '-_' ), '=' );
	}

	/**
	 * Splits a compact JWT without verifying it.
	 *
	 * @return array{header:array<string,mixed>,payload:array<string,mixed>,signed:string,signature:string}|null
	 */
	public static function parse( string $jwt ): ?array {
		if ( strlen( $jwt ) > 16384 ) {
			return null;
		}
		$parts = explode( '.', $jwt );
		if ( 3 !== count( $parts ) ) {
			return null;
		}
		$header    = self::jsonObject( self::b64urlDecode( $parts[0] ) );
		$payload   = self::jsonObject( self::b64urlDecode( $parts[1] ) );
		$signature = self::b64urlDecode( $parts[2] );
		if ( null === $header || null === $payload || null === $signature ) {
			return null;
		}
		return array(
			'header'    => $header,
			'payload'   => $payload,
			'signed'    => $parts[0] . '.' . $parts[1],
			'signature' => $signature,
		);
	}

	/** @return array<string,mixed>|null */
	private static function jsonObject( ?string $json ): ?array {
		if ( null === $json ) {
			return null;
		}
		$value = json_decode( $json, true );
		return ( is_array( $value ) && ( array() === $value || ! array_is_list( $value ) ) ) ? $value : null;
	}

	/**
	 * Verifies a signature with a public JWK. The algorithm must fit the key:
	 * ES256 needs an EC P-256 key, PS384 an RSA key of at least 2048 bits.
	 *
	 * @param array<string,mixed> $jwk
	 */
	public static function verify( string $alg, array $jwk, string $signed, string $signature ): bool {
		try {
			if ( 'ES256' === $alg ) {
				if ( ! self::isP256( $jwk ) || 64 !== strlen( $signature ) ) {
					return false;
				}
				$key = PublicKeyLoader::load( (string) json_encode( self::publicEc( $jwk ) ) );
				if ( ! $key instanceof EC\PublicKey ) {
					return false;
				}
				return $key->withHash( 'sha256' )->withSignatureFormat( 'IEEE' )->verify( $signed, $signature );
			}
			if ( 'PS384' === $alg ) {
				if ( 'RSA' !== ( $jwk['kty'] ?? null ) || ! is_string( $jwk['n'] ?? null ) || ! is_string( $jwk['e'] ?? null ) ) {
					return false;
				}
				$key = PublicKeyLoader::load(
					(string) json_encode(
						array(
							'kty' => 'RSA',
							'n'   => $jwk['n'],
							'e'   => $jwk['e'],
						)
					)
				);
				if ( ! $key instanceof RSA\PublicKey || $key->getLength() < 2048 ) {
					return false;
				}
				return $key->withHash( 'sha384' )->withMGFHash( 'sha384' )->withSaltLength( 48 )
					->withPadding( RSA::SIGNATURE_PSS )->verify( $signed, $signature );
			}
		} catch ( \Throwable $e ) {
			return false;
		}
		return false;
	}

	/** @param array<string,mixed> $jwk */
	public static function isP256( array $jwk ): bool {
		return 'EC' === ( $jwk['kty'] ?? null ) && 'P-256' === ( $jwk['crv'] ?? null )
			&& is_string( $jwk['x'] ?? null ) && is_string( $jwk['y'] ?? null )
			&& 32 === strlen( (string) self::b64urlDecode( $jwk['x'] ) )
			&& 32 === strlen( (string) self::b64urlDecode( $jwk['y'] ) );
	}

	/**
	 * @param array<string,mixed> $jwk
	 * @return array<string,string>
	 */
	private static function publicEc( array $jwk ): array {
		return array(
			'kty' => 'EC',
			'crv' => 'P-256',
			'x'   => (string) $jwk['x'],
			'y'   => (string) $jwk['y'],
		);
	}

	/**
	 * RFC 7638 thumbprint of an EC P-256 key.
	 *
	 * @param array<string,mixed> $jwk
	 */
	public static function thumbprint( array $jwk ): string {
		$canonical = '{"crv":"P-256","kty":"EC","x":"' . $jwk['x'] . '","y":"' . $jwk['y'] . '"}';
		return self::b64urlEncode( hash( 'sha256', $canonical, true ) );
	}

	/** True if a JWK carries private key members. */
	public static function hasPrivateMembers( array $jwk ): bool {
		foreach ( array( 'd', 'p', 'q', 'dp', 'dq', 'qi', 'k' ) as $member ) {
			if ( array_key_exists( $member, $jwk ) ) {
				return true;
			}
		}
		return false;
	}
}
