<?php
declare(strict_types=1);
define('ABSPATH',__DIR__.'/');
require dirname(__DIR__).'/plugin/includes/production-standards.php';
require dirname(__DIR__).'/plugin/includes/production-specification.php';
class WP_Error { public function __construct(public $code,public $message,public $data) {} }
function expect(bool $ok,string $message): void { if(!$ok)throw new RuntimeException($message); }
$gen96Check=array('kind'=>'style','operator'=>'increases','selector'=>'h2','field'=>'fontSize');
$gen96Hint=syndamorph_design_check_correction_hint($gen96Check,array(1440,768,375));
expect(syndamorph_design_check_contract($gen96Check)===null&&($gen96Hint['problem']??null)==='missing'&&$gen96Hint['key']==='widths','GEN-96 exact model output stays invalid and the correction names the missing key');
$corrected=$gen96Check+array('widths'=>array(375,1440));
expect(syndamorph_design_check_contract($corrected)['widths']===array(375,1440)&&syndamorph_design_check_correction_hint($corrected,array(1440,768,375))===null,'GEN-96 accepts only a furnished comparison and retains both widths');
expect(syndamorph_design_check_contract($gen96Check+array('widths'=>array(375,375)))===null,'duplicate viewport observations cannot prove growth');
function fixture(string $id, array $guard): array {
    $spec=syndamorph_production_specification(array('version'=>1,'title'=>'Offline fixture',
        'sections'=>array(array('id'=>'section','label'=>'Section')),
        'requirements'=>array(array('id'=>$id,'target'=>'section','dimension'=>'implementation','basis'=>'brief',
            'requirement'=>'Preserve a job constraint','acceptance'=>'Matches an approved authored value','nativeGuard'=>$guard))));
    expect(is_array($spec),'specification requires a valid guard');
    return $spec;
}
foreach (array('boss','designer','developer','validator','reference') as $role){
    $prompt=syndamorph_production_task_context($role,$role);
    expect(str_contains($prompt,'Production playbook v1 - '.$role),'role injected');
    expect(substr_count($prompt,'Production playbook v1 -')===1,'no unrelated specialist guidance');
    foreach(array('Skills:','Techniques:','Rules:') as $label)expect(str_contains($prompt,$label),'playbook category injected');
}
expect(str_contains(syndamorph_production_cached_contract_for_test(),'Production playbook v1 - global'),'global prefix injected');
function syndamorph_block_plan_contract(): string { return 'test block contract'; }
function syndamorph_production_cached_contract_for_test(): string { return syndamorph_production_cached_contract(); }
$font=fixture('font-policy',array('blockTypes'=>array('group','heading','paragraph'),'field'=>'style.fontFamily','allowed'=>array(null,'preset-a')));
$plan=array('blocks'=>array(array('id'=>'outer','type'=>'group','children'=>array(
    array('id'=>'title','type'=>'heading','style'=>array('fontFamily'=>'system-serif'),'text'=>'Sample'),
    array('id'=>'body','type'=>'paragraph','text'=>'Test')))));
$findings=syndamorph_native_guard_findings($font,$plan);
expect(count($findings)===1&&$findings[0]['nodeId']==='title'&&$findings[0]['id']==='font-policy','explicit unapproved font rejected');
$plan['blocks'][0]['children'][0]['style']['fontFamily']='preset-a';
expect(!syndamorph_native_guard_findings($font,$plan),'approved preset and absent override pass');
$link=fixture('source-destination',array('blockTypes'=>array('button'),'nodeId'=>'primary','field'=>'href','allowed'=>array('/approved')));
$plan['blocks'][0]['children'][]=array('type'=>'buttons','id'=>'actions','children'=>array(
    array('type'=>'button','id'=>'primary','href'=>'/changed'),array('type'=>'button','id'=>'secondary','href'=>'/unrelated')));
expect(count(syndamorph_native_guard_findings($link,$plan))===1,'changed destination rejected');
$plan['blocks'][0]['children'][2]['children'][0]['href']='/approved';
expect(!syndamorph_native_guard_findings($link,$plan),'matching destination passes without restricting unrelated button');
$plan['blocks'][0]['children'][2]['children'][0]['id']='replacement';
expect(syndamorph_native_guard_findings($link,$plan)[0]['status']==='unverified_target','missing target not a pass');
expect(syndamorph_native_guard_contract(array('blockTypes'=>array('heading'),'field'=>'href','allowed'=>array('/approved')))===null,'unsupported field/type rejected');
expect(syndamorph_native_guard_contract(array('blockTypes'=>array('button'),'field'=>'href','allowed'=>array(null,'/approved')))===null,'missing links are not allowed');
$gen95Guard=array('blockTypes'=>array('heading','paragraph','buttons'),'field'=>'style.fontFamily','allowed'=>array(null));
$gen95Details=syndamorph_native_guard_type_diagnostic($gen95Guard);
expect(syndamorph_native_guard_contract($gen95Guard)===null,'font policy cannot target the layout-only Buttons wrapper');
expect($gen95Details['unsupportedBlockTypes']===array('buttons')&&$gen95Details['validBlockTypesForSubmittedField']===array('group','heading','paragraph','button'),'font correction names the unsupported wrapper and supported leaf');
expect(syndamorph_native_guard_type_diagnostic(array('blockTypes'=>array('button'),'field'=>'href'))['unsupportedBlockTypes']===array(),'correction carries field-specific types, not a canned font example');
expect(!syndamorph_native_guard_findings(array('requirements'=>array(array('id'=>'archived-prose'))),$plan),'old jobs do not acquire invented constraints');
$handoff=syndamorph_production_repair_requirements($font,array('requirements'=>array(
    array('id'=>'font-policy','status'=>'verified','owner'=>'implementation_qa','dependencies'=>array('implementation_qa'),'history'=>array('old')))));
expect($handoff[0]['status']==='verified'&&$handoff[0]['nativeGuard']===$font['requirements'][0]['nativeGuard']&&
    !array_key_exists('history',$handoff[0]),'repair receives pinned satisfied obligations without archived evidence');
$fresh=array('version'=>1,'title'=>'Independent section test',
    'sections'=>array(array('id'=>'section','label'=>'Independent section')),
    'requirements'=>array(array('id'=>'typography-choice','target'=>'section','dimension'=>'implementation','basis'=>'standard',
        'requirement'=>'Font family is inherited unless an installed preset is explicitly selected.',
        'acceptance'=>'If a preset is chosen, use an installedFontPresets slug; no font URLs appear.')));
$visual=$fresh;
$visual['requirements'][0]['dimension']='visual';
expect(syndamorph_production_specification($visual,array('preset-a')) instanceof WP_Error,'visual classification does not hide a concrete authored restriction');
$needs=syndamorph_production_specification($fresh,array('preset-a'));
expect($needs instanceof WP_Error&&$needs->data['requiredField']==='style.fontFamily','fresh prose-only restriction is sent back before design');
expect(is_array(syndamorph_production_specification($fresh)),'legacy replay does not require new evidence');
$guard=array('blockTypes'=>array('group','heading','paragraph'),'field'=>'style.fontFamily','allowed'=>array(null,'system-serif'));
$fresh['requirements'][0]['nativeGuard']=$guard;
expect(syndamorph_production_specification($fresh,array('preset-a')) instanceof WP_Error,'unknown substitute cannot expand the approved policy');
$fresh['requirements'][0]['nativeGuard']['allowed']=array(null,'preset-a');
expect(is_array(syndamorph_production_specification($fresh,array('preset-a'))),'authorized typed correction accepted');
$plain=$fresh;
unset($plain['requirements'][0]['nativeGuard']);
$plain['requirements'][0]['requirement']='No remote font requests.';
$plain['requirements'][0]['acceptance']='Browser evidence reports zero remote requests.';
expect(is_array(syndamorph_production_specification($plain,array('preset-a'))),'network-only policy does not imply a local family restriction');
$buttonFont=array('blockTypes'=>array('button'),'field'=>'style.fontFamily','allowed'=>array(null,'preset-a'));
expect(syndamorph_native_guard_contract($buttonFont)!==null,'installed or inherited Button font policy is supported');
$buttonFont['allowed']=array('system-serif');
expect(syndamorph_native_guard_contract($buttonFont)===null,'Button font policy must not advertise built-in serif');
echo "Production playbook and native guard fixtures passed.\n";
