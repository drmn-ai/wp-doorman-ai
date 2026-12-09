<?php
declare(strict_types=1);

use DoormanAi\Core\ChatBrain;
use DoormanAi\Core\VisitorRequest;

$line  = '[[request: {"name":"Ana Lopez","contact":"ana@example.com","topic":"Style consultation","when":"Weekday mornings","notes":"Online"}]]';
$split = VisitorRequest::extract( "Thanks Ana, I've passed it on.\n" . $line );
check( "Thanks Ana, I've passed it on." === $split['text'], 'the request line is removed from the reply' );
check( 'Ana Lopez' === ( $split['request']['name'] ?? null ) && 'Online' === $split['request']['notes'], 'the request details are read' );

$split = VisitorRequest::extract( 'Done. [[request: {"name":"Ana","contact":"not a contact"}]]' );
check( null === $split['request'] && 'Done.' === $split['text'], 'a request with no email or phone is dropped, and its line removed' );

$split = VisitorRequest::extract( 'Done. [[request: {broken json]]' );
check( null === $split['request'] && 'Done.' === $split['text'], 'a malformed request line is removed' );

check( null === VisitorRequest::extract( 'No request here.' )['request'], 'a plain reply has no request' );
check( VisitorRequest::contactable( '+1 (408) 555-0100' ), 'a phone number is a way to reply' );
check( ! VisitorRequest::contactable( '12345' ), 'too few digits is not a phone number' );

$long = VisitorRequest::clean( array( 'name' => str_repeat( 'a', 300 ), 'contact' => 'a@b.co', 'topic' => "x\r\nBcc: evil@example.com" ) );
check( 100 === mb_strlen( $long['name'] ) && ! str_contains( $long['topic'], "\n" ), 'fields are capped and lose line breaks' );

$brain = new ChatBrain( new FakeProvider( array() ), new NoKnowledge(), array( 'requests' => true, 'requests_ask' => 'which service' ) );
$web   = $brain->system( array( 'channel' => 'web' ) );
check( str_contains( $web, '[[request:' ) && str_contains( $web, 'which service' ), 'the web chat is told how to take requests' );
check( ! str_contains( $brain->system( array( 'channel' => 'voice' ) ), '[[request:' ), 'voice is not' );
check( ! str_contains( $brain->system( array( 'channel' => 'agent' ) ), '[[request:' ), 'personal agents are not' );
$off = new ChatBrain( new FakeProvider( array() ), new NoKnowledge(), array() );
check( ! str_contains( $off->system( array( 'channel' => 'web' ) ), '[[request:' ), 'with requests off, nothing changes' );
check( VisitorRequest::extract( 'Done. [[request: {broken json]]' )['marker'] && ! VisitorRequest::extract( 'No request here.' )['marker'], 'a request line that could not be read is still noticed' );
$cut = VisitorRequest::extract( "I've passed it on. [[request: {\"name\":\"Ana\"" );
check( $cut['marker'] && null === $cut['request'] && "I've passed it on." === $cut['text'], 'a request line cut off by the length cap is removed and noticed' );
