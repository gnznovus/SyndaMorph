<?php
/** Focused regression for Rooms capture inventory. No WordPress site or AI calls. */
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function syndamorph_production_reference_valid($archive, $url): bool { return true; }
function syndamorph_internal_configured($service): bool { return true; }
function wp_json_encode($value): string { return json_encode($value); }
function wp_remote_retrieve_response_code($response): int { return $response['status']; }
function wp_remote_retrieve_body($response): string { return $response['body']; }
class WP_Error {
    public function __construct(public string $code, public string $message, public array $data) {}
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function syndamorph_internal_request($service, $method, $route, $options): array {
    $GLOBALS['replayRequests'][]=json_decode($options['body'],true);
    return array('status'=>200,'body'=>'{"status":"unknown","reason":"compact_room_scroll_not_reproduced"}');
}
require __DIR__.'/../plugin/includes/production-scope-source.php';
require __DIR__.'/../plugin/includes/production-fonts.php';
require __DIR__.'/../plugin/includes/production-rooms.php';

function fixture(array $mobileControls): array {
    $out=array('variants'=>array());
    foreach(SYNDAMORPH_SOURCE_WIDTHS as $width){
        $desktop=$width===1440;
        $words=array_map(static fn($i)=>"word $i",range(1,$desktop?28:15));
        $controls=$desktop?array_map(static fn($type)=>array('type'=>$type),
            array_merge(array_fill(0,5,'button'),array_fill(0,4,'div'))):($width===375?$mobileControls:array());
        $out['variants'][$width]=array('kind'=>'content','sourceRef'=>'[id="fixture"]',
            'inventory'=>array('assets'=>array(),'links'=>array(),'text'=>$words,'controls'=>$controls),
            'facts'=>array('copy'=>implode(' ',$words),'flow'=>array('padding'=>$desktop?'96px 60px 120px':'56px 0px 56px 20px')));
    }
    return $out;
}
function check(bool $pass, string $name): void {
    if(!$pass) throw new RuntimeException($name);
    echo "PASS $name\n";
}
$scroll=array('type'=>'horizontal-scroll','name'=>'');
$source=fixture(array($scroll));
check(syndamorph_rooms_inventory(fixture(array()))!==null,'legacy capture still eligible');
check(syndamorph_rooms_inventory($source)!==null,'new 375px scroll inventory eligible for replay');
check(syndamorph_rooms_inventory(fixture(array($scroll,$scroll)))===null,'duplicate scroll containers stay blocked');
check(syndamorph_rooms_inventory(fixture(array($scroll,array('type'=>'button'))))===null,'extra mobile button stays blocked');
check(syndamorph_rooms_inventory(fixture(array($scroll,array('name'=>'unknown'))))===null,'malformed action stays blocked');
$wrong=$source;$wrong['variants'][768]['inventory']['controls']=array($scroll);
check(syndamorph_rooms_inventory($wrong)===null,'unexpected tablet scroll stays blocked');
$wrong=$source;$wrong['variants'][1440]['inventory']['controls'][]=array('type'=>'div');
check(syndamorph_rooms_inventory($wrong)===null,'unexpected desktop action stays blocked');
$wrong=$source;$wrong['variants'][375]['inventory']['text'][5]='unexpected';
check(syndamorph_rooms_inventory($wrong)===null,'unbound copy stays blocked');
$GLOBALS['replayRequests']=array();
$result=syndamorph_rooms_replay($source,array('id'=>'fixture','sourceUrl'=>'https://example.invalid','runtimeSha256'=>'stub','views'=>array()));
check(is_wp_error($result)&&$result->code==='sm_source_rooms_evidence'&&count($GLOBALS['replayRequests'])===1&&
    $GLOBALS['replayRequests'][0]['kind']==='room-showcase','eligible inventory invokes replay but invalid evidence still blocks');

$weights=array('Beausite Classic'=>array(400,600,700),'Beausite Fit'=>array(700));
$preset=static fn($name,$faces)=>array('name'=>$name,'faces'=>array_map(
    static fn($face)=>array('weight'=>$face[0],'style'=>$face[1]),$faces));
check(syndamorph_production_missing_font_weights($weights,array())===$weights,'missing source families are explicit');
check(syndamorph_production_missing_font_weights($weights,array(
    $preset('BEAUSITE CLASSIC',array(array('100 449','normal'),array('450 900','normal'))),
    $preset('Beausite Fit',array(array('700','normal'))),
))===array(),'installed static and variable faces meet strict requirements');
check(syndamorph_production_missing_font_weights($weights,array(
    $preset('Beausite Classic',array(array('400','normal'),array('700','normal'))),
    $preset('Beausite Fit',array(array('100 900','italic'))),
))===array('Beausite Classic'=>array(600),'Beausite Fit'=>array(700)),'synthetic or italic alternatives do not qualify');
$GLOBALS['replayRequests']=array();
$preflight=syndamorph_rooms_quality($source,array(),'');
check(is_wp_error($preflight)&&$preflight->code==='sm_rooms_font_dependencies'&&
    array_keys($preflight->data['missingFonts'])===array('Beausite Classic','Beausite Grand','Beausite Fit')&&
    $GLOBALS['replayRequests']===array(),'Rooms reports missing local faces before doing browser QA');
