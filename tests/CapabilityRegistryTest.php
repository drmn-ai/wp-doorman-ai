<?php
/**
 * The capability registry: what is offered, and what an add-on can register.
 */

declare(strict_types=1);

use DoormanAi\Core\AbstractCapability;
use DoormanAi\Core\ActionList;
use DoormanAi\Core\CapabilityRegistry;
use DoormanAi\Core\Schema;
use DoormanAi\Core\ToolRunner;

final class SampleCapability extends AbstractCapability {

	/** @param array<int,string> $lines */
	public function __construct(
		private string $slug,
		private bool $on = true,
		private bool $ready = true,
		private array $lines = array(),
		private array $toolList = array(),
		private array $entry = array(),
		private array $widgetConfig = array()
	) {}

	public function id(): string {
		return $this->slug;
	}

	public function title(): string {
		return 'Sample ' . $this->slug;
	}

	public function description(): string {
		return 'A sample capability.';
	}

	public function available(): bool {
		return $this->ready;
	}

	/** Deliberately ignores availability, so the registry's own check is what excludes it. */
	public function enabled(): bool {
		return $this->on;
	}

	public function prompt( array $context ): array {
		return $this->lines;
	}

	public function tools( array $context ): array {
		return $this->toolList;
	}

	public function discovery(): array {
		return $this->entry ?: array( 'title' => $this->title() );
	}

	public function widget(): array {
		return $this->widgetConfig;
	}
}

$registry = new CapabilityRegistry();
$handler  = static fn( array $args ): array => array( 'echo' => $args['q'] ?? '' );
$tool     = array(
	'name'        => 'lookup_thing',
	'description' => 'Look something up',
	'parameters'  => array( 'type' => 'object' ),
	'channels'    => array( 'web', 'voice' ),
	'handle'      => $handler,
);

check( $registry->register( new SampleCapability( 'lead-capture', true, true, array( 'Offer a person.' ), array( $tool ), array(), array( 'leadCapture' => true ) ) ), 'a capability registers' );
check( ! $registry->register( new SampleCapability( 'lead-capture' ) ), 'a duplicate id is refused and the first stays' );
check( 'Offer a person.' === ( $registry->get( 'lead-capture' )->prompt( array() )[0] ?? '' ), 'the first registration is the one that stays' );
check( ! $registry->register( new SampleCapability( 'Lead' ) ), 'an id with a capital letter is refused' );
check( ! $registry->register( new SampleCapability( '9shop' ) ), 'an id that starts with a digit is refused' );
check( ! $registry->register( new SampleCapability( '' ) ), 'an empty id is refused' );
check( CapabilityRegistry::validId( 'woocommerce-orders' ) && CapabilityRegistry::validId( 'a' ), 'hyphens and a single letter are valid ids' );

$registry->register( new SampleCapability( 'woocommerce', false, true, array( 'Should stay hidden.' ) ) );
$registry->register( new SampleCapability( 'broken-shop', true, false, array( 'Dependency missing.' ) ) );
$registry->register( new SampleCapability( 'hours', true, true, array( 'We are open 9 to 5.' ), array(), array( 'description' => 'Opening hours' ), array( 'hours' => '9-5' ) ) );

$active = array_keys( $registry->active() );
check( array( 'lead-capture', 'hours' ) === $active, 'disabled and unavailable capabilities are left out' );
check( array( 'Offer a person.', 'We are open 9 to 5.' ) === $registry->prompts( array( 'channel' => 'web' ) ), 'prompts come from active capabilities, in registration order' );

$web   = $registry->tools( array( 'channel' => 'web' ) );
$agent = $registry->tools( array( 'channel' => 'agent' ) );
check( 1 === count( $web ) && 'lookup_thing' === $web[0]['name'], 'a tool is offered on a channel it lists' );
check( array() === $agent, 'a tool is not offered on a channel it does not list' );

$again = $tool;
$again['handle'] = static fn(): array => array( 'second' => true );
$registry->register( new SampleCapability( 'extra', true, true, array(), array( $again ) ) );
check( 1 === count( $registry->tools( array( 'channel' => 'web' ) ) ), 'the first capability to claim a tool name keeps it' );

$voice = $registry->voiceSchema( array( 'channel' => 'voice' ) );
check( 'lookup_thing' === ( $voice[0]['name'] ?? '' ) && ! isset( $voice[0]['handle'] ) && 'function' === ( $voice[0]['type'] ?? '' ), 'voice tools are the public schema, without the handler' );
$chat = CapabilityRegistry::chatSchema( $registry->tools( array( 'channel' => 'web' ) ) );
check( 'lookup_thing' === ( $chat[0]['function']['name'] ?? '' ), 'chat tools use the nested function schema' );

$ids = array_column( $registry->discovery(), 'id' );
check( in_array( 'lead-capture', $ids, true ) && in_array( 'hours', $ids, true ) && ! in_array( 'woocommerce', $ids, true ) && ! in_array( 'broken-shop', $ids, true ), 'discovery lists only active capabilities' );
check( true === ( $registry->widget()['leadCapture'] ?? false ) && '9-5' === ( $registry->widget()['hours'] ?? '' ), 'widget config is merged from active capabilities' );

$saved = $registry->sanitize(
	array( 'hours' => array( 'enabled' => '1', 'note' => "hello\r\n" ) ),
	array( 'retired-addon' => array( 'enabled' => 1, 'token' => 'keep' ) )
);
check( 1 === ( $saved['hours']['enabled'] ?? 0 ), 'a posted toggle is saved' );
check( 'keep' === ( $saved['retired-addon']['token'] ?? '' ), 'settings for an add-on that is not loaded are kept' );

$badTool = array( 'name' => 'Bad Name', 'handle' => $handler );
$noHandle = array( 'name' => 'orphan' );
$registry->register( new SampleCapability( 'messy', true, true, array( '  ', '' ), array( $badTool, $noHandle ) ) );
check( array() === array_filter( $registry->prompts( array() ), static fn( $line ) => '' === trim( $line ) ), 'blank prompt lines are dropped' );
check( 1 === count( $registry->tools( array( 'channel' => 'web' ) ) ), 'a tool with a bad name or no handler is skipped' );

$actions = new ActionList();
$actions->add( array( 'type' => 'add_to_cart', 'label' => 'Add Shirt', 'product_id' => 5, 'variation_id' => 0, 'quantity' => 1, 'url' => 'https://shop.example/?add-to-cart=5' ) );
$actions->add( array( 'type' => 'add_to_cart', 'label' => 'Again', 'product_id' => 5, 'variation_id' => 0, 'quantity' => 1, 'url' => 'https://shop.example/?add-to-cart=5' ) );
$actions->add( array( 'type' => 'add_to_cart', 'label' => 'Nope', 'url' => 'javascript:alert(1)' ) );
$actions->add( array( 'type' => 'Not a type' ) );
$listed = $actions->all();
check( 2 === count( $listed ), 'a repeated product is one button, and a javascript url is still an action only if the type is valid' );
check( 'https://shop.example/?add-to-cart=5' === $listed[0]['url'] && ! isset( $listed[1]['url'] ), 'only an http(s) url is kept' );
check( ! isset( $actions->all()[2] ), 'a type that is not a slug is dropped' );

$args = ToolRunner::arguments( (string) json_encode( array( 'q' => 'hats', 'big' => str_repeat( 'a', 1500 ), 'skip' => array( 'nested' => true ) ) ) );
check( 'hats' === ( $args['q'] ?? '' ) && 1000 === strlen( (string) ( $args['big'] ?? '' ) ) && true === ( $args['skip']['nested'] ?? false ), 'tool arguments are capped and nested values are kept' );
$ran = ToolRunner::call( array( $tool ), 'lookup_thing', $args, array( 'channel' => 'web' ), $actions );
check( 'hats' === ( $ran['echo'] ?? '' ), 'a tool receives its arguments' );
check( null === ToolRunner::call( array( $tool ), 'other', array(), array(), $actions ), 'an unknown tool name runs nothing' );
$boom = $tool;
$boom['name'] = 'explode_tool';
$boom['handle'] = static function (): void {
	throw new RuntimeException( 'boom' );
};
$failed = ToolRunner::call( array( $boom ), 'explode_tool', array(), array(), $actions );
check( 'The tool failed.' === ( $failed['error'] ?? '' ), 'a tool that throws becomes an error result, not an exception' );
$withAction = $tool;
$withAction['name'] = 'with_action';
$withAction['handle'] = static fn(): array => array(
	'message' => 'Button added.',
	'action'  => array( 'type' => 'add_to_cart', 'product_id' => 9, 'label' => 'Add Hat', 'url' => 'https://shop.example/?add-to-cart=9' ),
);
$bag = new ActionList();
ToolRunner::call( array( $withAction ), 'with_action', array(), array(), $bag );
check( 9 === ( $bag->all()[0]['product_id'] ?? 0 ), 'an action on a tool result is collected for the widget' );

$found = array();
foreach ( Schema::COLUMNS as $table => $columns ) {
	$found[ $table ] = $columns;
}
check( array() === Schema::problems( $found ), 'the schema, including leads, is complete' );
check( in_array( 'leads', Schema::TABLES, true ) && ! in_array( 'leads', Schema::EPHEMERAL, true ), 'leads is a real table, not one that can be dropped' );
unset( $found['leads'] );
check( array_key_exists( 'leads', Schema::problems( $found ) ) && null === Schema::problems( $found )['leads'], 'a missing leads table is reported' );
$found['leads'] = array( 'id', 'name' );
check( in_array( 'email', Schema::problems( $found )['leads'], true ) && in_array( 'summary', Schema::problems( $found )['leads'], true ), 'a leads table missing columns is reported' );
check( str_contains( implode( "\n", Schema::statements( 'wp_doormanai_' ) ), 'wp_doormanai_leads' ), 'install creates the leads table' );
