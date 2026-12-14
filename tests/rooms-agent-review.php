<?php
declare(strict_types=1);
define('ABSPATH',__DIR__.'/');
define('MINUTE_IN_SECONDS',60);
define('SYNDAMORPH_SOURCE_WIDTHS',[1440,768,375]);
class WP_Error {
    public function __construct(private string $code, private string $message,private mixed $data=null){}
    public function get_error_code(){return $this->code;}
    public function get_error_message(){return $this->message;}
    public function get_error_data(){return $this->data;}
}
function is_wp_error($value){return $value instanceof WP_Error;}
function wp_json_encode($value){return json_encode($value);}
function sanitize_text_field($value){return trim(strip_tags($value));}
function syndamorph_native_json_text($value){return $value;}
function wp_generate_uuid4(){return '10000000-0000-4000-8000-000000000000';}
function get_transient($key){return $GLOBALS['test_lock'];}
function set_transient($key,$value,$length){$GLOBALS['test_lock']=$value;}
function delete_transient($key){$GLOBALS['test_lock']=false;}
function syndamorph_rooms_fingerprint(){return str_repeat('c',64);}
function syndamorph_shared_backend_enabled(){return $GLOBALS['shared'];}
function syndamorph_shared_backend_settings(){return ['model'=>'fixture-model','maxJobUsd'=>1.0,'inputPrice'=>1.0,'outputPrice'=>5.0];}
function syndamorph_collab_allowance($bytes,$images,$cap,$in,$out){return ($bytes/3*1.25*$in+$cap*$out)/1000000;}
function syndamorph_collab_budget_output_cap($bytes,$images,$rem,$in,$out,$limit){return max(0,min($limit,(int)floor(($rem-syndamorph_collab_allowance($bytes,$images,0,$in,$out))*1000000/$out)));}
function syndamorph_collab_cost($usage,$in,$out){return ($usage['inputTokens']*$in+$usage['outputTokens']*$out)/1000000;}
function syndamorph_scope_candidate($manifest,$key){return $GLOBALS['candidate'];}
function syndamorph_scope_checkpoint($id,$checkpoint){return $GLOBALS['source'];}
function syndamorph_scope_reveal_receipt($manifest,$region,$source,$rooms){return $GLOBALS['receipt'];}
function syndamorph_rooms_quality($source,$receipt,$content){return $GLOBALS['qa'];}
function syndamorph_history_latest($id,$event){foreach(array_reverse($GLOBALS['events']) as [$t,$data])if($t===$event)return $data;return null;}
function syndamorph_history_account($id){return ['meteringComplete'=>true,'costBounded'=>true];}
function syndamorph_history_append($id,$type,$data){$GLOBALS['events'][]=[$type,$data];return count($GLOBALS['events']);}
require dirname(__DIR__).'/plugin/includes/production-rooms-agent-review.php';

function assure(bool $ok,string $why){if(!$ok)throw new RuntimeException($why);}
$k='rooms_fixture';
$source=['id'=>$k,'rawHTML'=>'MUST_NOT_BE_SENT','rawFont'=>'MUST_NOT_BE_SENT'];
$archive=str_repeat('a',64);
$manifest=['id'=>27,'jobId'=>'REF-000008','selected'=>$k,'mode'=>'section','meteringComplete'=>true,'budgetUsd'=>1.0,'spentUsd'=>0.0,
    'referenceArchive'=>['id'=>$archive],'regions'=>[$k=>['id'=>$k,'checkpoint'=>42,'roomsQa'=>['passed'=>true],'attempts'=>[]]]];
$receipt=['region'=>$k,'checkpoint'=>42,'archiveId'=>$archive,'sourceSha256'=>hash('sha256',wp_json_encode($source))];
$content='<!-- wp:group --><div class="sm-rooms-layout">Saved Rooms</div><!-- /wp:group -->';
$candidate=['eligible'=>true,'verifiedLayout'=>'rooms','content'=>$content,'checksum'=>hash('sha256',$content)];
$qa=['artifactSha256'=>$candidate['checksum'],'runtimeSha256'=>syndamorph_rooms_fingerprint(),'passed'=>true,
    'markup'=>['passed'=>true],'responsive'=>['status'=>'passed'],'visual'=>['passed'=>true,'views'=>array_map(
        fn($width)=>['width'=>$width,'pixelDifferenceRatio'=>0.003,'heightPassed'=>true,'sourcePixelAndHeightPassed'=>true],SYNDAMORPH_SOURCE_WIDTHS)],
    'functional'=>['passed'=>true,'widths'=>array_map(fn($w)=>['width'=>$w,'matched'=>true],[1440,1024,1023,768,375])]];
$goodQa=$qa;$test_lock=false;$shared=true;$events=[];$calls=0;
$fake=function($provider,$model,$instruction,$input,$max,$stream,$callback,$images,$prefix,$id) use (&$calls){
    $calls++;$data=json_decode($input,true);
    assure($provider==='anthropic'&&$model==='fixture-model'&&$images===[]&&$max<=600,'Unexpected provider scope');
    assure(!str_contains($input,'MUST_NOT_BE_SENT')&&!str_contains($input,'base64'),'Source internals leaked to provider');
    return ['model'=>$model,'metering'=>'provider_reported','usage'=>['inputTokens'=>300,'outputTokens'=>60],
        'text'=>wp_json_encode(['artifactSha256'=>$data['binding']['artifactSha256'],'evidenceSha256'=>$data['binding']['evidenceSha256'],
            'decision'=>'no_issues_found','summary'=>'No issues in the provided evidence.','issues'=>[]])];
};
$shared=false;assure(is_wp_error(syndamorph_scope_review_rooms($manifest,$k,$fake))&&$calls===0,'Direct-provider route accepted');
$shared=true;
$qa['functional']['widths'][4]['matched']=false;
assure(is_wp_error(syndamorph_scope_review_rooms($manifest,$k,$fake))&&$calls===0,'Interaction failure sent to AI');
$qa=$goodQa;$qa['artifactSha256']=str_repeat('0',64);
assure(is_wp_error(syndamorph_scope_review_rooms($manifest,$k,$fake))&&$calls===0,'Stale artifact sent to AI');
$qa=$goodQa;
$budget=$manifest;$budget['spentUsd']=0.7999;
assure(is_wp_error(syndamorph_scope_review_rooms($budget,$k,$fake))&&$calls===0,'Spent scope ran review');
$review=syndamorph_scope_review_rooms($manifest,$k,$fake);
assure(is_array($review)&&$review['status']==='advisory_only'&&$review['estimatedCostUsd']>0&&$calls===1,'Bound review did not record metered advisory');
assure(array_column($events,0)===['rooms_agent_review_binding','agent_start','agent_complete','rooms_agent_review_result']&&!$test_lock,'Changed production state or retained lock');
assure(is_wp_error(syndamorph_scope_review_rooms($manifest,$k,$fake))&&$calls===1,'Duplicate paid review dispatched');
$events=[];
$wrong=static fn()=>['model'=>'fixture-model','metering'=>'provider_reported','usage'=>['inputTokens'=>300,'outputTokens'=>60],'text'=>'{"decision":"no_issues_found"}'];
assure(is_wp_error(syndamorph_scope_review_rooms($manifest,$k,$wrong))&&$events[3][1]['status']==='needs_review','Unbound model decision accepted');
echo "PASS: capped validator route, exact receipt, stale/failed/budget and duplicate gates, steady REF status, metered advisory\n";
