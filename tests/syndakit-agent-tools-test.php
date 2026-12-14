<?php
define( 'ABSPATH', __DIR__ );
class WP_Error {
    public function __construct( private string $code, private string $message, private array $data = array() ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
class WP_Block_Type_Registry {
    public static function get_instance() { return new self(); }
    public function is_registered( $name ) { return $GLOBALS['provider'] && $name === 'ccb/post-carousel'; }
}
function add_action( $name, $callback ) {}
function apply_filters( $name, $value ) { return $value; }
function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function get_transient( $name ) { return $GLOBALS['cache'][ $name ] ?? false; }
function get_post_types( $args, $format ) {
    return array_map( static fn($name) => (object) array('name'=>$name,'public'=>true), $GLOBALS['models'] ?? array() );
}
function get_posts( $args ) { return in_array($args['post_type'],$GLOBALS['populated']??array(),true)?array(42):array(); }
class CCB_Content {
    public static function post_type( $name ) {
        return $name === 'restaurant' ? array('fields'=>array('cuisine'=>array('type'=>'text'))) :
            array('fields'=>array('beds'=>array('type'=>'text'),'max_guests'=>array('type'=>'number')));
    }
}

function get_post_type_object( $name ) { return $name === 'destination_room' ? (object) array('_builtin'=>false,'public'=>true) : null; }
function sanitize_key( $name ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $name ) ); }
function is_post_type_viewable( $type ) { return $type->public; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function syndamorph_native_json_text( $value ) { return $value; }

require __DIR__ . '/../plugin/includes/production-tools.php';
function verify_synda_tool( bool $ok, string $label ): void {
    if ( ! $ok ) { throw new RuntimeException( $label ); }
}
$GLOBALS['provider'] = true;
$GLOBALS['options'] = array();
verify_synda_tool( ! syndamorph_syndakit_agent_snapshot(), 'Feature is off by default' );
verify_synda_tool( ! isset( syndamorph_production_tool_catalog( 'boss' )['syndakit.match'] ), 'Historical catalog unchanged without artifact' );
$GLOBALS['options'][ SYNDAMORPH_SYNDAKIT_AGENT_OPTION ] = 'destination_room';
$snapshot = syndamorph_syndakit_agent_snapshot();
$artifacts = array( 'syndaKitRegistry' => $snapshot );
foreach ( array( 'boss', 'designer', 'developer' ) as $role ) {
    verify_synda_tool( isset( syndamorph_production_tool_catalog( $role, $artifacts )['syndakit.match'] ), 'Tool visible to eligible role' );
}
verify_synda_tool( ! isset( syndamorph_production_tool_catalog( 'validator', $artifacts )['syndakit.match'] ), 'Validator cannot invoke pilot' );
$q = array( 'name'=>'syndakit.match', 'target'=>'destination', 'reason'=>'Check the complete room behavior',
    'required'=>array('dynamic-room-cards','responsive-card-carousel') );
$record = array();
$emit = static function( $kind, $receipt ) use ( &$record ): void { $record[] = array( $kind, $receipt ); };
$result = syndamorph_production_tool_request( 'developer', $q, $artifacts, $emit );
verify_synda_tool( $result['evidence']['recommendation'] === 'prefer-adapter', 'Compatible card carousel preferred' );
verify_synda_tool( $result['evidence']['adapter']['postType'] === 'destination_room', 'Uses admin mapping, not a guessed slug' );
verify_synda_tool( !$result['evidence']['deliveryVerified'], 'Recommendation never counts as QA' );
verify_synda_tool( count( $record ) === 1 && strlen( $record[0][1]['registrySha256'] ) === 64, 'Audit receipt bound to saved mapping' );
$q['required'][] = 'linked-room-gallery';
$q['required'][] = 'room-details';
$result = syndamorph_production_tool_request( 'designer', $q, $artifacts );
verify_synda_tool( $result['evidence']['recommendation'] === 'generate-native' &&
    $result['evidence']['unsupported'] === array('linked-room-gallery','room-details'), 'Stay cannot silently degrade to cards' );
$followed = syndamorph_production_tool_followup( json_encode( array( 'action'=>'tool_request','toolRequest'=>$q ) ), 'designer',
    'design', 'Complete the design.', array(), 2048, array(), 0, array(1440,768,375), null,
    static function( $role, $instruction, $context ) {
        verify_synda_tool( $role === 'designer' && str_contains( $instruction, 'Complete the design' ), 'Same assignment resumes' );
        verify_synda_tool( $context['toolEvidence']['evidence']['recommendation'] === 'generate-native', 'Actual follow-up carries fallback decision' );
        return 'mocked design continues';
    }, $artifacts );
verify_synda_tool( $followed === 'mocked design continues', 'No provider required for the agent tool loop proof' );
verify_synda_tool( is_wp_error( syndamorph_production_tool_request( 'validator', $q, $artifacts ) ), 'Unauthorized role rejected' );
verify_synda_tool( is_wp_error( syndamorph_production_tool_request( 'developer', $q + array('postType'=>'forged'), $artifacts ) ), 'Agent cannot override destination' );
$q['required'] = array('unknown');
verify_synda_tool( is_wp_error( syndamorph_production_tool_request( 'developer', $q, $artifacts ) ), 'Unknown behavior rejected' );
$GLOBALS['provider'] = false;
verify_synda_tool( ! syndamorph_syndakit_agent_snapshot(), 'Absent provider means future jobs remain native' );
echo "PASS: SyndaKit registry, agent calls, Stay fallback and immutable QA boundary.\n";

// Unambiguous populated provider model is detected, even with a non-room slug.
$GLOBALS['provider'] = true;
$GLOBALS['options'] = array();
$GLOBALS['models'] = array('destination_room','restaurant','other_room');
$GLOBALS['populated'] = array('destination_room','restaurant');
verify_synda_tool( syndamorph_syndakit_detect_rooms() === 'destination_room', 'Detect one populated SyndaKit Rooms model' );
$GLOBALS['cache'][ SYNDAMORPH_SYNDAKIT_AUTO_CACHE ] = 'destination_room';
verify_synda_tool( syndamorph_syndakit_agent_snapshot()['postType'] === 'destination_room', 'Use cached model with no manual setup' );
$GLOBALS['options'][ SYNDAMORPH_SYNDAKIT_AGENT_OPTION ] = ':off';
verify_synda_tool( ! syndamorph_syndakit_agent_snapshot(), 'Off overrides automatic mapping' );
$GLOBALS['populated'][] = 'other_room';
verify_synda_tool( syndamorph_syndakit_detect_rooms() === '', 'Multiple plausible room models stay native' );
$GLOBALS['populated'] = array('restaurant');
verify_synda_tool( syndamorph_syndakit_detect_rooms() === '', 'No published rooms stays native' );
$legacy = array('name'=>'syndakit.match','target'=>'destination','reason'=>'Check the complete room behavior',
    'arguments'=>array('required'=>array('dynamic-room-cards','responsive-card-carousel')));
$result=syndamorph_production_tool_request('designer',$legacy,$artifacts);
verify_synda_tool( $result['evidence']['recommendation'] === 'prefer-adapter', 'Repair the exact nested shape from GEN-000006' );
$corrections=0;
$result=syndamorph_production_tool_step('designer','design_correction',$legacy,$artifacts,array(),$corrections);
verify_synda_tool( $result['result']['evidence']['recommendation'] === 'prefer-adapter' && $corrections===0, 'Same registered capability in the late-stage tool runner' );
verify_synda_tool( is_wp_error(syndamorph_production_tool_request('designer',$legacy+array('required'=>array('other')),$artifacts)), 'Conflicting argument locations rejected' );
verify_synda_tool( is_wp_error(syndamorph_production_tool_request('designer',$legacy,array())), 'No capability scope cannot execute' );
$missing=$legacy;unset($missing['arguments']);
verify_synda_tool( syndamorph_production_tool_request('boss',$missing,$artifacts)->get_error_code()==='sm_tool_input', 'Reason-only attempt gets concrete correction' );
echo "PASS: setup-free detection, archived request recovery, late-stage dispatch and failure cases.\n";
