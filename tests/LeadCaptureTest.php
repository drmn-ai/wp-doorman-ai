<?php
/**
 * Lead capture: validation, the reply marker, and the daily limits.
 */

declare(strict_types=1);

use DoormanAi\Core\Cache;
use DoormanAi\Core\Lead;
use DoormanAi\WordPress\Capabilities\LeadCapture;
use DoormanAi\WordPress\Limits;

require_once dirname( __DIR__ ) . '/src/WordPress/Adapters.php';

final class MemoryCache implements Cache {

	/** @var array<string,mixed> */
	public array $data = array();

	public function get( string $key ) {
		return $this->data[ $key ] ?? null;
	}

	public function set( string $key, $value, int $ttl ): void {
		$this->data[ $key ] = $value;
	}
}

$line  = '[[lead: {"name":"Ada Lovelace","email":"ada@example.com","summary":"A quote for two shirts"}]]';
$split = Lead::extract( "Thanks Ada, the team will email you.\n" . $line );
check( 'Thanks Ada, the team will email you.' === $split['text'], 'the lead line is removed from the reply' );
check( 'Ada Lovelace' === ( $split['lead']['name'] ?? '' ) && 'A quote for two shirts' === ( $split['lead']['summary'] ?? '' ), 'the lead details are read' );
check( 'ada@example.com' === ( $split['lead']['email'] ?? '' ), 'the email is kept' );

$split = Lead::extract( 'Done. [[lead: {"name":"Ada","email":"not-an-email","summary":"Hello"}]]' );
check( null === $split['lead'] && 'Done.' === $split['text'] && $split['marker'], 'a lead with a bad email is dropped, and its line is still noticed' );

$split = Lead::extract( 'Done. [[lead: {broken]]' );
check( null === $split['lead'] && 'Done.' === $split['text'] && $split['marker'], 'a malformed lead line is removed' );

$cut = Lead::extract( "I've passed it on. [[lead: {\"name\":\"Ada\"" );
check( $cut['marker'] && null === $cut['lead'] && "I've passed it on." === $cut['text'], 'a lead line cut off by the length cap is removed' );
check( null === Lead::extract( 'No lead here.' )['lead'] && ! Lead::extract( 'No lead here.' )['marker'], 'a plain reply has no lead' );

$long = Lead::clean(
	array(
		'name'    => str_repeat( 'a', 300 ) . "\r\nBcc: evil@example.com",
		'email'   => 'ada@example.com',
		'summary' => "Needs a quote\nBcc: evil@example.com",
		'page'    => 'javascript:alert(1)',
		'channel' => 'voice',
	)
);
check( null !== $long && 100 === mb_strlen( $long['name'] ) && ! str_contains( $long['name'], "\n" ) && ! str_contains( $long['summary'], "\n" ), 'name and summary are capped and lose line breaks' );
check( '' === $long['page'] && 'voice' === $long['channel'], 'a javascript page is dropped and the channel is kept' );

check( null === Lead::clean( array( 'name' => 'Ada', 'email' => 'ada@example.com', 'summary' => '' ) ), 'a lead needs a summary' );
check( null === Lead::clean( array( 'name' => '', 'email' => 'ada@example.com', 'summary' => 'Hi' ) ), 'a lead needs a name' );
check( null === Lead::clean( 'nope' ), 'a lead that is not an object is dropped' );
check( Lead::email( 'ada@example.com' ) && ! Lead::email( 'not-an-email' ) && ! Lead::email( 'ada@' ) && ! Lead::email( "ada@example.com\nBcc: evil@example.com" ), 'only a normal email address is accepted' );

check( 'https://shop.example/shirts' === Lead::page( 'https://shop.example/shirts' ), 'an https page is kept' );
check( 'https://shop.example/checkout/order-received/12/' === Lead::page( 'https://shop.example/checkout/order-received/12/?key=wc_order_secret#thanks' ), 'an order key and a fragment are not kept with a lead' );
check( '' === Lead::page( 'http://user:secret@shop.example/' ) && '' === Lead::page( 'javascript:alert(1)' ) && '' === Lead::page( '/shirts' ), 'credentials, other schemes, and relative urls are dropped' );

check( Lead::emailWasGiven( 'ada@example.com', 'please use ADA@example.com' ), 'an email the visitor typed is accepted in any letter case' );
check( ! Lead::emailWasGiven( 'ada@example.com', 'please call me back' ) && ! Lead::emailWasGiven( '', 'anything' ), 'an email the visitor never typed is refused' );

$web   = LeadCapture::instructions( 'web' );
$voice = LeadCapture::instructions( 'voice' );
check( str_contains( implode( "\n", $web ), '[[lead:' ) && str_contains( implode( "\n", $web ), 'capture_lead' ), 'the website chat is told how to pass on a lead' );
check( str_contains( implode( "\n", $voice ), 'capture_lead' ) && ! str_contains( implode( "\n", $voice ), '[[lead:' ), 'voice uses the tool and is not told to speak the marker' );
check( array() === LeadCapture::instructions( 'agent' ), 'personal agents are not asked to collect leads' );

$day    = '20261211';
$cache  = new MemoryCache();
$limits = new Limits( $cache );
$saved  = 0;
for ( $i = 0; $i < Lead::PER_VISITOR; $i++ ) {
	if ( LeadCapture::withinLimit( $limits, 'ada', $day ) ) {
		++$saved;
	}
}
check( Lead::PER_VISITOR === $saved && ! LeadCapture::withinLimit( $limits, 'ada', $day ), 'a visitor can pass on 5 leads in a day, and not a sixth' );

$site = new MemoryCache();
$site->set( 'lim_lead_' . $day, Lead::PER_SITE, 86400 );
check( ! LeadCapture::withinLimit( new Limits( $site ), 'someone-new', $day ), 'the site-wide cap stops a lead before it counts against that visitor' );
check( null === $site->get( 'lim_lead_' . $day . '_someone-new' ), 'a refused site-wide lead does not increment the visitor bucket' );
check( array( 'lead_' . $day . '_ada', Lead::PER_VISITOR ) === Lead::buckets( 'ada', $day )[0], 'the visitor bucket name is the one the limit uses' );

check( '4a448d5' === LeadCapture::contactFormId( '4a448d5' ), 'a contact form 7 hash id is kept' );
check( '4a448d5' === LeadCapture::contactFormId( '  4A448D5 ' ), 'a hash id is trimmed and lowercased' );
check( '4a448d5' !== LeadCapture::contactFormId( '44485' ) && '44485' !== LeadCapture::contactFormId( '4a448d5' ), 'hex letters in a hash id are not stripped' );
check( '42' === LeadCapture::contactFormId( ' 42 ' ), 'a numeric contact form 7 id is kept' );
check( '42' === LeadCapture::contactFormId( '0042' ), 'a short numeric id drops leading zeros' );
check( '0123456' === LeadCapture::contactFormId( ' 0123456 ' ), 'a digit-only hash keeps its leading zero' );
check( '10000000' === LeadCapture::contactFormId( '10000001' ), 'a numeric id stays inside the existing cap' );
check( '' === LeadCapture::contactFormId( '' ) && '' === LeadCapture::contactFormId( '   ' ) && '' === LeadCapture::contactFormId( '0' ), 'an empty, blank, or zero form id is dropped' );
check( '' === LeadCapture::contactFormId( '4a448d5!' ) && '' === LeadCapture::contactFormId( 'form-1' ) && '' === LeadCapture::contactFormId( '4a448g5' ), 'a form id with invalid characters is rejected' );
check( null === LeadCapture::contactForm( '4a448d5' ) && null === LeadCapture::contactForm( '42' ) && null === LeadCapture::contactForm( 'nope' ), 'form lookup does nothing when contact form 7 is not loaded' );
