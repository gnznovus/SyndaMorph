<?php
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
define( 'SYNDAMORPH_SHARED_BACKEND_ENABLED', true );
define( 'SYNDAMORPH_SHARED_BACKEND_URL', 'https://backend.example.test' );
define( 'SYNDAMORPH_SHARED_BACKEND_CONSUMER_KEY', str_repeat( 'a', 64 ) );
class WP_Error {
    public function __construct(private string $code, private string $message, private array $data = array()) {}
    public function get_error_code(): string {return $this->code;}
    public function get_error_message(): string {return $this->message;}
    public function get_error_data(): array {return $this->data;}
}
function is_wp_error($value): bool {return $value instanceof WP_Error;}
function wp_parse_url(string $url): array|false {return parse_url($url);}
function sanitize_key(string $s): string {return strtolower(preg_replace('/[^a-z0-9_-]/i','',$s));}
function sanitize_text_field(string $s): string {return strip_tags($s);}
function wp_generate_uuid4(): string {return '12345678-1234-4234-8234-123456789abc';}
function wp_json_encode($v): string|false {return json_encode($v);}
function add_action(...$args): void {}
function get_option(string $name,$default=false) {return $default;}
function wp_remote_retrieve_response_code(array $response): int {return $response['status'];}
function wp_remote_retrieve_body(array $response): string {return $response['body'];}
function check_bridge(bool $okay,string $label): void {
    if(!$okay){fwrite(STDERR,"FAIL: ".$label."\n");exit(1);}
}
$GLOBALS['backend_requests']=array();
function wp_remote_request(string $url,array $args): array {
    $GLOBALS['backend_requests'][]=array('url'=>$url,'args'=>$args);
    $path=parse_url($url,PHP_URL_PATH);
    if($path==='/api/capabilities/ai/settings'){
        $payload=array('provider'=>'anthropic','selectedModel'=>'claude-haiku-5-5',
            'enabled'=>true,'configured'=>true,'maxJobBudgetUsd'=>1,
            'pricing'=>array('input'=>0.1,'output'=>0.5));
    }elseif($path==='/api/capabilities/ai/catalog'){
        $payload=array('provider'=>'anthropic','models'=>array(array(
            'id'=>'claude-haiku-5-5','name'=>'Claude Haiku 5.5',
            'pricing'=>array('input'=>0.1,'output'=>0.5),'maxOutputTokens'=>128000)));
    }elseif($path==='/api/capabilities/ai/generate'){
        $request=json_decode($args['body'],true);
        check_bridge(($request['cachePrefix']??'')==='cache','cached context preserved');
        check_bridge(($request['images'][0]['media_type']??'')==='image/png','visual evidence preserved');
        $limited=($request['input']??'')==='partial';
        $payload=array('text'=>$limited?'partial':"Valid reply",'model'=>'claude-haiku-5-5',
            'stopReason'=>$limited?'max_tokens':'end_turn',
            'metering'=>'provider_reported',
            'usage'=>array('inputTokens'=>47,'outputTokens'=>$limited?128:12,
                'cacheReadTokens'=>3,'cacheWriteTokens'=>8));
    }else {throw new RuntimeException('Unexpected route');}
    return array('status'=>200,'body'=>json_encode($payload));
}
require_once dirname(__DIR__).'/plugin/includes/shared-backend-bridge.php';
require_once dirname(__DIR__).'/plugin/includes/ai-models.php';
$settings=syndamorph_models_settings();
check_bridge($settings['provider']==='anthropic','settings provider');
check_bridge($settings['model']==='claude-haiku-5-5','settings model');
check_bridge($settings['inputPrice']===0.1 && $settings['maxJobUsd']===1.0,'backend prices and budget');

$catalog=syndamorph_models_catalog('anthropic');
check_bridge(!is_wp_error($catalog),'catalog ready without local provider key');
check_bridge($catalog['models'][0]['id']===$settings['model'],'catalog model matches');

$img=array(array('media_type'=>'image/png','data'=>base64_encode('imagefixture')));
$answer=syndamorph_models_generate('anthropic','claude-haiku-5-5','system','complete',
    128,false,null,$img,'cache');
check_bridge(!is_wp_error($answer),'original model entry point routed to shared transport');
check_bridge($answer['text']==='Valid reply','original model output');
check_bridge($answer['metering']==='provider_reported','honest metering');
check_bridge($answer['usage']['inputTokens']===47 && $answer['usage']['cacheWriteTokens']===8,'full usage retained');

$partial=syndamorph_models_generate('anthropic','claude-haiku-5-5','system','partial',
    128,false,null,$img,'cache');
check_bridge(is_wp_error($partial),'token-limit rejected');
check_bridge($partial->get_error_code()==='sm_generation_token_limit','original error code');
check_bridge($partial->get_error_data()['usage']['outputTokens']===128,'incomplete billed usage retained');
foreach($GLOBALS['backend_requests'] as $request){
    check_bridge(!str_contains(json_encode($request), 'anthropic-api-key'), 'no provider key in WordPress requests');
    check_bridge($request['args']['headers']['X-Consumer-Key']===str_repeat('a',64),'consumer key only');
}
check_bridge(count($GLOBALS['backend_requests'])===4,'settings catalog and two generation calls');
echo "PASS: opt-in shared backend preserves original generation contract and isolated credentials\n";
