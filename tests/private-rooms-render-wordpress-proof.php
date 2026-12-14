<?php
declare(strict_types=1);
/** Office-only replay of a previously exported diagnostic. Never invokes a provider or writes History. */
$root=getenv('SM_PRIVATE_TEST_WP_ROOT');
$smPrivateProofPlugin=getenv('SM_PRIVATE_TEST_PLUGIN');
if(!$root||!$smPrivateProofPlugin||$argc!==3)throw new RuntimeException('Provide the WordPress root, plugin and two saved evidence files.');
$GLOBALS['wp_filter']['option_active_plugins'][5][]=['function'=>static fn()=>[],'accepted_args'=>0];
require rtrim($root,'/').'/wp-load.php';
require rtrim($smPrivateProofPlugin,'/').'/syndamorph.php';
require_once rtrim($smPrivateProofPlugin,'/').'/includes/storage-private-fonts.php';
$check=static function($ok,string $message):void{
    if(is_wp_error($ok))throw new RuntimeException($message.' ('.$ok->get_error_code().')');
    if(!$ok)throw new RuntimeException($message);
};
$admin=get_users(['role'=>'administrator','number'=>1])[0]??null;
$check($admin,'Missing local administrator.');
$packet=json_decode(file_get_contents($argv[1]),true,64,JSON_THROW_ON_ERROR);
$history=json_decode(file_get_contents($argv[2]),true,64,JSON_THROW_ON_ERROR);
$receipt=null;
foreach($history['events'] as $event)if($event['type']==='source_rooms_verified')$receipt=$event['data'];
$check($packet['jobId']===$history['jobId'] && $receipt && $receipt['sourceSha256']===$packet['sourceSha256'] &&
    $receipt['archiveId']===$packet['archiveId'] && hash('sha256',$packet['content'])===$packet['artifactSha256'],
    'The diagnostic and saved interaction receipt do not match.');
$req=['Beausite Classic'=>[400,600,700],'Beausite Grand'=>[400],'Beausite Fit'=>[700]];
wp_set_current_user(0);
$check(is_wp_error(syndamorph_private_rooms_font_frame($req)),'An anonymous request received a frame.');
wp_set_current_user((int)$admin->ID);
$check(is_wp_error(syndamorph_private_rooms_font_frame(['Unknown Office Font 123'=>[400]])),'A missing exact face did not fail closed.');
$font=syndamorph_private_rooms_font_frame($req);
$check($font,'Could not resolve the private face slots.');
$check(is_wp_error($font('<div onclick="alert(1)">Example</div>')),'Active markup entered the private renderer.');
$renderer=syndamorph_private_rooms_renderer();
$inspect=static function($html,$widths,&$build,$extent=null,$frames=null)use($renderer,$font){
    return syndamorph_collab_inspect($html,$widths,$build,$extent,$frames,null,[],$renderer,$font);
};
$native=syndamorph_native_core_preview(parse_blocks($packet['content']));
$slide=syndamorph_rooms_visual_slide($native);
$widths=SYNDAMORPH_SOURCE_WIDTHS;$build=null;
$frames=array_column($packet['frames'],'top','width');
$views=$inspect($slide,$widths,$build,'section',$frames);
$check($views,'Private inspection failed.');
$report=syndamorph_source_visual($packet['reference'],$views,true,[],$renderer);
$check($report['passed'],'Exact visual gate did not pass.');
$resp=syndamorph_native_responsive_receipt($slide,$widths,$views,$build,$packet['artifactSha256'],null,$inspect);
if($resp['status']!=='passed')echo wp_json_encode(['responsive'=>$resp['status'],'details'=>$resp['inspection']??($resp['findings']??[])]) . PHP_EOL;
$check($resp['status']==='passed','Continuous responsive checks did not pass.');
$frame=$font($native);
$checks=syndamorph_rooms_native_interactions($frame['html'],$renderer);
$check($checks,'Private interaction renderer failed.');
$functional=syndamorph_rooms_interaction_evidence($checks,$receipt);
$check($functional['passed'],'Source interaction parity failed.');
echo wp_json_encode(['status'=>'diagnostic_only','build'=>$build,'exactVisualDiffs'=>array_column($report['views'],'pixelDifferenceRatio','width'),
    'responsiveWidths'=>$resp['widths'],'interactionWidths'=>array_column($functional['widths'],'width'),'providerCalled'=>false]) . PHP_EOL;
