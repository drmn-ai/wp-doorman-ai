<?php
declare(strict_types=1);

use DoormanAi\Core\CanonicalHost;

$path = '/.well-known/poppy.json';

// The canonical host serves the document itself, however its Host header is written.
check( null === CanonicalHost::redirect( 'www.lenassecrets.com', 'www.lenassecrets.com', $path ), 'canonical host is served' );
check( null === CanonicalHost::redirect( 'WWW.LenasSecrets.com', 'www.lenassecrets.com', $path ), 'host compared ignoring case' );
check( null === CanonicalHost::redirect( 'www.lenassecrets.com:443', 'www.lenassecrets.com', $path ), 'default port ignored' );
check( null === CanonicalHost::redirect( 'www.lenassecrets.com.', 'www.lenassecrets.com', $path ), 'trailing dot ignored' );
check( null === CanonicalHost::redirect( 'localhost:8443', 'localhost:8443', $path ), 'non-default port kept' );

// Any other host redirects to the canonical one, so organization.domain matches the serving host (spec 3.1).
check( 'https://www.lenassecrets.com/.well-known/poppy.json' === CanonicalHost::redirect( 'lenassecrets.com', 'www.lenassecrets.com', $path ), 'bare domain redirects to www' );
check( 'https://example.com/.well-known/poppy.json' === CanonicalHost::redirect( 'www.example.com', 'example.com', $path ), 'www redirects to bare domain' );
check( 'https://localhost:8443/.well-known/poppy.json' === CanonicalHost::redirect( 'localhost', 'localhost:8443', $path ), 'other port redirects' );
check( 'https://example.com/.well-known/poppy.json' === CanonicalHost::redirect( '', 'example.com', $path ), 'missing Host redirects' );
check( 'https://example.com/.well-known/poppy.json' === CanonicalHost::redirect( 'evil.test/x?y', 'example.com', $path ), 'malformed Host redirects' );

check( null === CanonicalHost::normalize( 'a b' ), 'space rejected' );
check( '[::1]:8443' === CanonicalHost::normalize( '[::1]:8443' ), 'IPv6 literal kept' );
