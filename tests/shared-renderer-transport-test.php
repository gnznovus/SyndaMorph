<?php
/** Offline exact renderer v2 WordPress transport + preflight contract test. */
declare(strict_types=1);
define('ABSPATH',__DIR__.'/');
define('SYNDAMORPH_RENDERER_TOKEN','');
define('SYNDAMORPH_BACKEND_TOKEN','');
define('SYNDAMORPH_SHARED_BACKEND_CAPTURE_ENABLED',true);
class WP_Error {
    public function __construct(private string $code,private string $message,
        private array $data=array()){}
    public function get_error_code(): string{return $this->code;}
    public function get_error_message(): string{return $this->message;}
    public function get_error_data(): array{return $this->data;}
}
function is_wp_error($x): bool {return $x instanceof WP_Error;}
function wp_parse_url(string $s): array|false {return parse_url($s);}
function get_option(string $key,$default=false){return $GLOBALS['sharedOptions'][$key]??$default;}
function syndamorph_ai_decrypt(string $value): string{return $value;}
function add_action(...$args): void {}
function wp_json_encode($value,int $flags=0){return json_encode($value,$flags);}
function wp_remote_retrieve_body(array $r): string {return $r['body'];}
function wp_remote_retrieve_response_code(array $r): int{return $r['status'];}
function wp_remote_retrieve_header(array $r,string $key){return $r['headers'][$key]??'';}
function check(bool $ok,string $label): void{if(!$ok){fwrite(STDERR,'FAIL: '.$label."\n");exit(1);}}
$GLOBALS['calls']=array();
$GLOBALS['sharedOptions']=array(
    'syndamorph_shared_backend_enabled'=>'1',
    'syndamorph_shared_backend_key'=>str_repeat('a',64),
);
function wp_remote_request(string $url,array $args): array {
    $GLOBALS['calls'][]=array('url'=>$url,'args'=>$args);
    check(($args['headers']['X-Consumer-Key']??'')===str_repeat('a',64),'uses scoped consumer key');
    check(!isset($args['headers']['X-SyndaMorph-Renderer-Token']),'does not expose internal renderer token');
    if (str_contains($url,'/api/capabilities/capture/')) {
        check(!isset($args['headers']['X-SyndaMorph-Token']),'does not expose the capture worker token');
        return array('status'=>200,'body'=>'{"archiveId":"fixture"}');
    }
    if (str_ends_with($url,'/compare')) {
        $request=json_decode($args['body'],true,512,JSON_THROW_ON_ERROR);
        check(array_column($request['reference'],'width')===array(1440,768,375),
            'visual QA preserves the requested viewport order');
        check($request['reference']===$request['native'],'visual QA preserves both screenshot sets');
        return array('status'=>200,'body'=>json_encode(array('comparison'=>array_map(
            static fn($sample)=>array('width'=>$sample['width']),$request['reference']))));
    }
    if (isset($GLOBALS['localReplay'])) {
        return $GLOBALS['localReplay'][str_ends_with($url,'/healthz')?'health':'inspection'];
    }
    $health=str_ends_with($url,'/healthz');
    $data=$health?array(
        'service'=>'syndamorph-renderer','inspectionProtocol'=>2,
        'build'=>str_repeat('b',64),'maxResponseBytes'=>3602048,
        'maxScreenshotBytes'=>400000,
    ):array('evidence'=>array());
    $body=json_encode($data);
    return array('status'=>200,'body'=>$body,
        'headers'=>array('content-length'=>strlen($body),
            'x-syndamorph-inspection-protocol'=>'2',
            'x-syndamorph-renderer-build'=>str_repeat('b',64)));
}
require_once dirname(__DIR__).'/plugin/includes/shared-backend-bridge.php';
require_once dirname(__DIR__).'/plugin/includes/production-inspection.php';
require_once dirname(__DIR__).'/plugin/includes/production-collaboration.php';
check(syndamorph_internal_configured('renderer'),'renderer readiness uses the shared consumer configuration');
$endpoint=syndamorph_inspection_endpoint();
check(is_string($endpoint)&&$endpoint==='https://poc.syndacast.com/api/capabilities/renderer/inspect',
    'inspection endpoint no longer depends on private Compose configuration');
$result=syndamorph_inspection_ready(array(1440,768,375));
check(!is_wp_error($result),'original strict v2 health gate accepted');
check($result['protocol']===2&&$result['build']===str_repeat('b',64),
    'protocol and renderer build are not invented');
$rejected = new WP_Error('sm_inspect_rejected','Renderer request was rejected.',array(
    'httpStatus'=>403,'rendererProtocol'=>null,'rendererCode'=>'capability_forbidden'));
$diag = syndamorph_inspection_diagnostic($rejected);
$dependencyFailure = array('status'=>503,'body'=>'{"error":"renderer_dependency_missing"}',
    'headers'=>array());
$mapped = syndamorph_inspection_envelope($dependencyFailure,2048,array(1440,768,375));
check(is_wp_error($mapped)&&$mapped->get_error_code()==='sm_inspect_unavailable',
    'renderer backend dependency failure remains a strict rejected preflight');
check(($mapped->get_error_data()['rendererCode']??null)==='renderer_dependency_missing',
    'non-secret upstream error category survives protocol validation');
check(($mapped->get_error_data()['backendError']??null)==='renderer_dependency_missing',
    'bounded backend JSON error survives diagnostic filtering');
$proxyFailure=array('status'=>503,'body'=>'<html>proxy unavailable</html>',
    'headers'=>array('content-type'=>'text/html'));
$proxyMapped=syndamorph_inspection_envelope($proxyFailure,2048,array(1440,768,375));
check(is_wp_error($proxyMapped)&&($proxyMapped->get_error_data()['responseType']??null)==='html',
    'proxy HTML failure is recognized without leaking its response body');
check(($proxyMapped->get_error_data()['gatewayMarker']??null)==='absent',
    'missing renderer gateway provenance is visible');
$gatewayFailure=array('status'=>503,'body'=>'{"error":"renderer_startup_failed"}',
    'headers'=>array('content-type'=>'application/json','x-syndamorph-gateway'=>'renderer-proxy-v2'));
$gatewayMapped=syndamorph_inspection_envelope($gatewayFailure,2048,array(1440,768,375));
check(($gatewayMapped->get_error_data()['gatewayMarker']??null)==='renderer-proxy-v2',
    'real backend renderer gateway response is distinguishable from a reverse proxy');
$exposed = array_intersect_key($diag,array_flip(array(
    'code','httpStatus','rendererCode','rendererProtocol','attempts')));
check($exposed['code']==='sm_inspect_rejected'&&$exposed['httpStatus']===403,
    'diagnostic exposes HTTP authorization failure without credentials');
check($GLOBALS['calls'][0]['url']==='https://poc.syndacast.com/api/capabilities/renderer/healthz',
    'health routed via scoped backend');
$post=syndamorph_internal_request('renderer','POST','/inspect',array(
    'body'=>'{"html":"<h1>test</h1>","viewports":[375]}',
    'limit_response_size'=>3602049,'timeout'=>75));
check(!is_wp_error($post),'post transport available');
check($GLOBALS['calls'][1]['url']==='https://poc.syndacast.com/api/capabilities/renderer/inspect',
    'render inspection route migrated');
check(($GLOBALS['calls'][1]['args']['body']??'')==='{"html":"<h1>test</h1>","viewports":[375]}',
    'original inspection payload unchanged');
check($GLOBALS['calls'][1]['args']['sslverify']===true,'TLS verified');
$screens=array_map(static fn($width)=>array('width'=>$width,'screenshot'=>'fixture'),array(1440,768,375));
$comparison=syndamorph_collab_compare($screens,$screens);
check(is_array($comparison)&&array_column($comparison,'width')===array(1440,768,375),
    'real comparison entry point reaches the shared renderer without a private renderer token');
check($GLOBALS['calls'][2]['url']==='https://poc.syndacast.com/api/capabilities/renderer/compare',
    'comparison is routed through the shared renderer');
$key=$GLOBALS['sharedOptions']['syndamorph_shared_backend_key'];
$GLOBALS['sharedOptions']['syndamorph_shared_backend_key']='';
check(!syndamorph_internal_configured('renderer'),'invalid shared credentials fail the readiness check');
$invalid=syndamorph_internal_request('renderer','GET','/healthz');
check(is_wp_error($invalid)&&$invalid->get_error_code()==='sm_shared_config',
    'invalid shared configuration fails before sending a request');
$GLOBALS['sharedOptions']['syndamorph_shared_backend_enabled']='0';
check(!syndamorph_internal_configured('renderer'),'opting out requires the original private renderer credentials');
check(count($GLOBALS['calls'])===3,'invalid or disabled configuration sent no requests');
$GLOBALS['sharedOptions']['syndamorph_shared_backend_enabled']='1';
$GLOBALS['sharedOptions']['syndamorph_shared_backend_key']=$key;
echo "PASS: original renderer Protocol v2 WP preflight and request transport preserved\n";

check(syndamorph_internal_configured('backend'),'capture is configured without a private token');
check(!syndamorph_internal_configured('backend','/purr/communication-poc'),'Purr still needs the private service');
check(!syndamorph_internal_configured('gateway'),'Gateway administration remains separate');
$sourceBody=wp_json_encode(array('url'=>'https://www.syndacast.com/2026/BKKGOPrototype1/index.html','sectionId'=>null));
foreach (array('/production-source'=>$sourceBody,'/production-touch'=>'{"archiveId":"fixture","width":375}') as $route=>$body) {
    $reply=syndamorph_internal_request('backend','POST',$route,array('body'=>$body,'limit_response_size'=>64000));
    $call=end($GLOBALS['calls']);
    check(!is_wp_error($reply)&&$call['url']==='https://poc.syndacast.com/api/capabilities/capture'.$route,
        'exact capture and replay routes use the shared service');
    check($call['args']['body']===$body&&$call['args']['limit_response_size']===64000&&
        $call['args']['headers']['Accept-Encoding']==='identity','capture preserves request and evidence limits');
}
$rejected=syndamorph_internal_request('backend','POST','/mvp/analyze',array('body'=>'{}'));
check(is_wp_error($rejected)&&$rejected->get_error_code()==='sm_shared_capture_route'&&count($GLOBALS['calls'])===5,
    'shared capture cannot dispatch a legacy AI route');
echo "PASS: opt-in capture and source replay transport preserves the original source contract\n";

if (isset($argv[1])) {
    $record=file_get_contents($argv[1],false,null,0,4*1024*1024+1);
    check(is_string($record)&&strlen($record)<=4*1024*1024,'bounded local Docker response recording');
    $GLOBALS['localReplay']=json_decode($record,true,512,JSON_THROW_ON_ERROR);
    $widths=array(1440,768,375);
    $ready=syndamorph_inspection_ready($widths);
    check(!is_wp_error($ready),'WordPress strict health gate accepts the actual Docker response');
    $raw=syndamorph_internal_request('renderer','POST','/inspect',array('body'=>'{}'));
    check(wp_remote_retrieve_header($raw,'x-syndamorph-renderer-build')===$ready['build'],'matching build across real health and inspection');
    $samples=syndamorph_inspection_validate($raw,$widths);
    check(!is_wp_error($samples)&&array_column($samples,'width')===$widths,
        'original WordPress gate validates all three real JPEGs, DOM and accessibility evidence');
    $partial=json_decode($raw['body'],true,512,JSON_THROW_ON_ERROR);
    array_pop($partial['evidence']);
    $raw['body']=json_encode($partial,JSON_THROW_ON_ERROR);
    $raw['headers']['content-length']=strlen($raw['body']);
    $rejected=syndamorph_inspection_validate($raw,$widths);
    check(is_wp_error($rejected)&&$rejected->get_error_code()==='sm_inspect_missing_evidence',
        'valid real thumbnails cannot approve an inspection missing a required viewport');
    echo "PASS: captured Docker GEN-000002 health and evidence accepted by WordPress Protocol v2 validation\n";
}
