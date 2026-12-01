<?php
define('ABSPATH',__DIR__);
class WP_Error{public function __construct(public string $code,public string $message){}}
function is_wp_error($value){return $value instanceof WP_Error;}
function wp_json_encode($value){return json_encode($value);}
require __DIR__.'/../plugin/includes/production-inspection-surgery.php';
function check($value,$message){if(!$value)throw new RuntimeException($message);}
$query=array('selector'=>'section.hero-s','width'=>375,'attributes'=>array('aria-labelledby','aria-label'),'resolveAccessibleName'=>true);
$request=syndamorph_inspection_surgery_query(array('mode'=>'targeted','query'=>$query),array(1440,375));
check($request['widths']===array(375),'Targeted width');
check(is_wp_error(syndamorph_inspection_surgery_query(array('mode'=>'targeted','query'=>array('selector'=>'section > h2')),array(375))),'Reject arbitrary selector');
check(is_wp_error(syndamorph_inspection_surgery_query(array('mode'=>'targeted','query'=>array('selector'=>'section','attributes'=>array('onclick'))),array(375))),'Reject arbitrary attributes');
$element=array('tag'=>'SECTION','classes'=>array('hero-s'),'visible'=>true,'accessibility'=>array('attributes'=>array('aria-labelledby'=>'hero-s-title','aria-label'=>null),'labelledBy'=>array(array('id'=>'hero-s-title','found'=>true,'text'=>'Welcome')),'referencedLabelText'=>'Welcome','labelledByTruncated'=>false));
check(syndamorph_inspection_surgery_matches($element,$query['selector']),'Compound selector');
$fields=syndamorph_inspection_surgery_fields($element,$query);
check($fields['attributes']['aria-labelledby']['value']==='hero-s-title'&&$fields['attributes']['aria-label']['status']==='observed','Present versus absent');
check($fields['labelEvidence']['referencedLabelText']==='Welcome'&&$fields['labelEvidence']['accessibleNameStatus']==='not_computed','No fabricated accessible name');
$sample=array('width'=>375,'snapshot'=>array('elementCount'=>1,'elements'=>array($element)));
check(syndamorph_inspection_surgery_compatible(array($sample),$query),'Compatible cache');
unset($sample['snapshot']['elements'][0]['accessibility']);
check(!syndamorph_inspection_surgery_compatible(array($sample),$query),'Legacy cache lacks requested evidence');
check(syndamorph_inspection_surgery_fields($sample['snapshot']['elements'][0],$query)['attributes']['aria-labelledby']['status']==='unavailable','Unknown not absent');
$GLOBALS['syndamorph_production_renderer_build']='a';$key=syndamorph_inspection_surgery_key('hero',array(375));
$GLOBALS['syndamorph_production_renderer_build']='b';check($key!==syndamorph_inspection_surgery_key('hero',array(375)),'Renderer build invalidates cache identity');
echo "PASS: Inspection Surgery query, accessibility evidence and cache identity.\n";

require __DIR__.'/../plugin/includes/production-surgery.php';
$stableComponent='hero-intro';
$stableStyle='style-'.substr(hash('sha256',$stableComponent),0,12);
check(syndamorph_surgery_verifiable_focus(array(array('id'=>$stableStyle,'component'=>$stableComponent,
    'source'=>'model','category'=>'typography'))),'GEN-039 model typography issue requires verification, not a forced edit');
check(syndamorph_surgery_verifiable_focus(array(array('id'=>'geometry-a','component'=>'hero-copy',
    'source'=>'browser','measurement'=>true))),'Measured browser issue can request verification');
check(!syndamorph_surgery_verifiable_focus(array(array('id'=>'invented','component'=>'hero-intro',
    'source'=>'model','category'=>'typography'))),'Unbound model findings cannot be self-closed');
check(!syndamorph_surgery_verifiable_focus(array(array('id'=>$stableStyle,'component'=>'hero-intro',
    'source'=>'model','category'=>'typography'),array('id'=>'security-warning','source'=>'security'))),
    'Verification cannot silently close non-measured issues');
echo "PASS: GEN-039 verification-only eligibility contract.\n";

check(syndamorph_surgery_is_verification_request(array('changes'=>array(),'diagnosis'=>'Matches baseline')),
    'GEN-039 no-edit response must trigger measured verification');
check(syndamorph_surgery_is_verification_request(array('action'=>'verify','changes'=>array())),
    'Explicit verification action supported');
check(!syndamorph_surgery_is_verification_request(array('blocked'=>'missing_evidence','changes'=>array())),
    'Explicit capability blocker cannot be reclassified as verification');
check(!syndamorph_surgery_is_verification_request(array('changes'=>array(array('target'=>'hero-intro','path'=>'style.color','value'=>'red')))),
    'Actual edits must stay in surgery path');
echo "PASS: Empty-edit proposals become independent measurement requests.\n";
