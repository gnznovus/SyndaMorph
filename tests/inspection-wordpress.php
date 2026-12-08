<?php
/** Read-only local/CI integration of real WordPress HTTP, renderer and Chromium. */
if (PHP_SAPI !== 'cli') exit;
require '/var/www/html/wp-load.php';
require_once WP_PLUGIN_DIR.'/syndamorph/includes/production-collaboration.php';
require_once WP_PLUGIN_DIR.'/syndamorph/includes/production-block-plan.php';
require_once WP_PLUGIN_DIR.'/syndamorph/includes/production-scope.php';

function inspection_assert(bool $passed,string $message): void {
    if(!$passed)throw new RuntimeException($message);
}
function inspection_require_result($result) {
    if(is_wp_error($result))throw new RuntimeException($result->get_error_code().' '.
        wp_json_encode(syndamorph_inspection_diagnostic($result)));
    return $result;
}

$responses=array();
add_action('http_api_debug',static function($response,$context,$class,$args,$url)use(&$responses){
    if($context!=='response'||!str_ends_with($url,'/inspect')||is_wp_error($response))return;
    $body=wp_remote_retrieve_body($response);
    $responses[]=array('bytes'=>strlen($body),'declared'=>(int)wp_remote_retrieve_header($response,'content-length'),
        'status'=>wp_remote_retrieve_response_code($response),'build'=>wp_remote_retrieve_header($response,'x-syndamorph-renderer-build'));
},10,5);

$default=array(1440,768,375);
$ready=inspection_require_result(syndamorph_inspection_ready($default));
$ordinary='<section><h2>Inspection fixture</h2><p>Local synthetic example.</p><img src="about:blank"></section>';
foreach(array($default,array(375,820,1680),$default) as $widths) {
    $samples=inspection_require_result(syndamorph_production_tool('designer','playwright.inspect',array(
        'html'=>$ordinary,'viewports'=>$widths,
    )));
    inspection_assert(array_column($samples,'width')===$widths,'Inspections did not preserve requested viewport order');
    foreach($samples as $sample) {
        inspection_assert(in_array('image-alt',array_column($sample['a11y'],'id'),true),'Real axe evidence missing');
        inspection_assert($sample['snapshot']['overflow']===false,'Valid ordinary fixture reported overflow');
    }
}

// Deterministic high-entropy pixels exercise the screenshot and upload caps.
$texture='<style>body{margin:0}</style><svg width="100%" height="900" aria-label="Texture" role="img"><filter id="noise"><feTurbulence baseFrequency=".88" numOctaves="3" stitchTiles="stitch" seed="42"/></filter><rect width="100%" height="900" filter="url(#noise)"/></svg>';
$wide=array(1920,1840,1760,1680,1600);
$shots=array();
for($i=0;$i<2;$i++) {
    $samples=inspection_require_result(syndamorph_collab_inspect($texture,$wide));
    $lengths=array_map('strlen',array_column($samples,'screenshot'));
    inspection_assert(count($lengths)===5&&max($lengths)<=SYNDAMORPH_INSPECTION_SCREENSHOT_BYTES,'Screenshot bound violated');
    inspection_assert(2*array_sum($lengths)>2*1024*1024,'Heavy fixture did not exercise the old comparison upload cap');
    $shots[]=$lengths;
}
$comparison=inspection_require_result(syndamorph_collab_compare($samples,$samples));
inspection_assert(array_column($comparison,'width')===$wide&&
    array_sum(array_column($comparison,'pixelDifferenceRatio'))===0,'Large evidence comparison is not lossless');

inspection_assert(count($responses)===5,'Unexpected transport retry during normal sequential inspections');
foreach($responses as $response) {
    inspection_assert($response['bytes']===$response['declared']&&$response['bytes']<=SYNDAMORPH_INSPECTION_RESPONSE_BYTES&&
        $response['status']===200&&$response['build']===$ready['build'],'Evidence transport framing or renderer build changed');
}

// Exercise recovery with otherwise real Chromium results. The filter mutates
// only the first successful WordPress response in each individual test.
$receivedRequests=array();
$fault=null;
$inject=static function($response,$args,$url)use(&$fault,&$receivedRequests){
    if(!str_ends_with($url,'/inspect'))return $response;
    $input=json_decode($args['body'],true);
    $receivedRequests[]=$input['viewports'];
    if($fault===null)return $response;
    $payload=json_decode($response['body'],true);
    if($fault==='reorder')$payload['evidence']=array_reverse($payload['evidence']);
    elseif($fault==='missing')array_pop($payload['evidence']);
    elseif($fault==='unrecoverable')$payload['evidence']=array_values(array_filter($payload['evidence'],
        static fn($sample)=>$sample['width']!==375));
    elseif($fault==='raster')unset($payload['evidence'][0]['rasterProfile']);
    if($fault!=='unrecoverable')$fault=null;
    $response['body']=wp_json_encode($payload);
    $response['headers']['content-length']=(string)strlen($response['body']);
    return $response;
};
add_filter('http_response',$inject,10,3);
$fault='reorder';
$reordered=inspection_require_result(syndamorph_collab_inspect($ordinary,$default));
inspection_assert(array_column($reordered,'width')===$default && $receivedRequests===array($default),'Reordering required another browser pass');
$fault='missing';$receivedRequests=array();
$recovered=inspection_require_result(syndamorph_collab_inspect($ordinary,$default));
inspection_assert(array_column($recovered,'width')===$default&&$receivedRequests===array($default,array(375)),
    'Recovery did not inspect just the missing viewport');
$fault='unrecoverable';$receivedRequests=array();
$pending=syndamorph_collab_inspect($ordinary,$default);
inspection_assert(is_wp_error($pending)&&syndamorph_inspection_diagnostic($pending)['missingWidths']===array(375)&&
    $receivedRequests===array($default,array(375),array(375)),'Unrecoverable viewport was accepted or substituted');
$fault=null;
$profile=SYNDAMORPH_PAGE_RASTER_PROFILE;
$matched=inspection_require_result(syndamorph_collab_inspect($ordinary,$default,$rasterBuild,'page',null,$profile));
inspection_assert(array_column($matched,'rasterProfile')===array_fill(0,count($default),$profile),
    'Full-page raster retry did not prove its requested capture profile.');
$fault='raster';
$wrongRaster=syndamorph_collab_inspect($ordinary,array(375),$rasterBuild,'page-fold',null,$profile);
inspection_assert(is_wp_error($wrongRaster)&&$wrongRaster->get_error_code()==='sm_inspect_protocol_mismatch',
    'An unattested raster profile passed as equivalent browser evidence.');
remove_filter('http_response',$inject,10);

$replayUrl='https://recorded-page.invalid/';
$archive=array('version'=>1,'format'=>'singlefile-2.27.3','sourceUrl'=>$replayUrl,'runtimeSha256'=>str_repeat('a',64),'views'=>array());
$identity=array(1,$archive['format'],$replayUrl);
$pinned=array();
$folds=inspection_require_result(syndamorph_collab_inspect($ordinary,$default,$rasterBuild,'page-fold',null,$profile));
$dark=inspection_require_result(syndamorph_collab_inspect(
    '<style>html,body{background:#111;color:#fff}</style><main><h1>Different source replay</h1></main>',
    array(375),$rasterBuild,'page-fold',null,$profile))[0]['screenshot'];
foreach($matched as $i=>$sample){
    $width=$sample['width'];
    $view=array('width'=>$width,'viewportHeight'=>900,'scrollWidth'=>$width,'pageHeight'=>$sample['extent'],
        'pixelDifferenceRatio'=>0,'javascriptEnabled'=>false,'externalRequests'=>0,'verified'=>true,'copySha256'=>str_repeat('b',64));
    $entry=array($width);
    foreach(array('sourceDOMSha256','sourceScreenshotSha256','archiveSha256','replayScreenshotSha256') as $key)
        $entry[]=$view[$key]=hash('sha256',$key.$width);
    $archive['views'][]=$view;
    $identity[]=$entry;
    $pinned[$width]=array('width'=>$width,'height'=>$sample['extent'],'whole'=>$sample['screenshot'],'fold'=>$folds[$i]['screenshot']);
}
$identity[]=$archive['runtimeSha256'];
$archive['id']=hash('sha256',wp_json_encode($identity,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
$drift=false;
$sourceReply=static function($pre,$args,$url)use(&$drift,$pinned,$archive,$profile,$dark){
    if(!str_ends_with($url,'/production-touch'))return $pre;
    $input=json_decode($args['body'],true);
    $width=$input['width'];
    $screens=array_intersect_key($pinned[$width],array('whole'=>true,'fold'=>true));
    $original=$screens;
    if($drift&&$width===375)$original['fold']=$dark;
    return array('response'=>array('code'=>200),'body'=>wp_json_encode(array(
        'profile'=>$profile,'archiveId'=>$archive['id'],'copySha256'=>str_repeat('b',64),'stateSha256'=>str_repeat('c',64),
        'width'=>$width,'height'=>$pinned[$width]['height'],'original'=>$original,'matched'=>$screens)));
};
add_filter('pre_http_request',$sourceReply,10,3);
try{
    $manifest=array('referenceArchive'=>$archive,'sourceUrl'=>$replayUrl);
    $comparison=syndamorph_scope_page_raster_source($manifest,array_values($pinned));
    inspection_assert($comparison['status']==='verified','A matching sealed source witness was rejected.');
    $drift=true;
    $comparison=syndamorph_scope_page_raster_source($manifest,array_values($pinned));
    inspection_assert($comparison['status']==='pending'&&$comparison['reason']==='recorded_page_replay_drift'&&
        !isset($comparison['frames']),'A matched raster frame bypassed a drifting ordinary source replay.');
}finally{remove_filter('pre_http_request',$sourceReply,10);}

$origin=array(1440=>7681.890625,768=>6643.0625,375=>5662.25);
$section='<section style="height:1050.4px;background:#fff"><h2 style="margin:0;padding:40px">Captured paint</h2></section>';
$unframed=inspection_require_result(syndamorph_collab_inspect($section,$default,$unframedBuild,'section'));
$framed=inspection_require_result(syndamorph_collab_inspect($section,$default,$frameBuild,'section',$origin));
foreach($framed as $i=>$sample){
    $width=$sample['width'];
    inspection_assert((float)$sample['sourceFrame']['top']===$origin[$width]&&
        $sample['sourceFrame']['screenshotTop']===(int)round($origin[$width])&&$sample['extent']===1050&&
        $sample['snapshot']===$unframed[$i]['snapshot'],'Source framing changed measured layout or missed its exact capture origin.');
}
$changed=inspection_require_result(syndamorph_collab_inspect(str_replace('#fff','#a0182c',$section),$default,$frameBuild,'section',$origin));
$differences=inspection_require_result(syndamorph_collab_compare($framed,$changed,true));
inspection_assert(min(array_column($differences,'pixelDifferenceRatio'))>0.8,'Source framing concealed a real paint mismatch.');
$wrongOrigin=syndamorph_collab_inspect($section,$default,$frameBuild,'section',array(1440=>500));
$unshiftable=syndamorph_collab_inspect(str_replace('margin:0','position:fixed;top:0;margin:0',$section),
    array(375),$frameBuild,'section',array(375=>5662.25));
inspection_assert(is_wp_error($wrongOrigin)&&$wrongOrigin->get_error_code()==='sm_inspect_source_frame_unavailable'&&
    is_wp_error($unshiftable)&&$unshiftable->get_error_code()==='sm_inspect_source_frame_unavailable',
    'Incomplete or unmeasurable source framing passed inspection.');
$wrongReceipt=static function($response,$args,$url){
    if(!str_ends_with($url,'/inspect'))return $response;
    $data=json_decode($response['body'],true);
    $data['evidence'][0]['sourceFrame']['top']=12;
    $response['body']=wp_json_encode($data);
    $response['headers']['content-length']=(string)strlen($response['body']);
    return $response;
};
add_filter('http_response',$wrongReceipt,10,3);
try { $unproven=syndamorph_collab_inspect($section,array(375),$frameBuild,'section',array(375=>5662.25)); }
finally { remove_filter('http_response',$wrongReceipt,10); }
inspection_assert(is_wp_error($unproven)&&$unproven->get_error_code()==='sm_inspect_source_frame_unavailable',
    'A substituted source frame passed inspection.');
$frameBatches=array();
$omitFrame=static function($response,$args,$url)use(&$frameBatches){
    if(!str_ends_with($url,'/inspect'))return $response;
    $frameBatches[]=json_decode($args['body'],true)['sourceFrames']??null;
    if(count($frameBatches)>1)return $response;
    $data=json_decode($response['body'],true);
    unset($data['evidence'][1]['sourceFrame']);
    $response['body']=wp_json_encode($data);
    $response['headers']['content-length']=(string)strlen($response['body']);
    return $response;
};
add_filter('http_response',$omitFrame,10,3);
try { $reframed=inspection_require_result(syndamorph_collab_inspect($section,$default,$frameBuild,'section',$origin)); }
finally { remove_filter('http_response',$omitFrame,10); }
inspection_assert($frameBatches===array($origin,array(768=>$origin[768]))&&array_column($reframed,'width')===$default,
    'Missing source framing retried unrelated widths or substituted evidence.');

$testedFont=null;
$presets=syndamorph_production_font_families();
if($presets){
    $slug=array_key_first($presets);
    $family=$presets[$slug]['name'];
    $plan=array('version'=>1,'blocks'=>array(array('type'=>'group','id'=>'font-root','style'=>array('fontFamily'=>$slug),
        'children'=>array(array('type'=>'heading','text'=>'Editable installed typography')))));
    $native=inspection_require_result(syndamorph_compile_block_plan(wp_json_encode($plan)));
    $parsed=parse_blocks($native['content']);
    inspection_assert($parsed[0]['attrs']['fontFamily']===$slug&&!str_contains($native['content'],'data:font/'),
        'The saved native block did not preserve a portable preset reference.');
    $reference='<style>.sample{--sample-family:"'.$family.'";font-family:var(--sample-family),sans-serif}</style>'.
        '<section class="sample"><h2>Editable installed typography</h2></section>';
    foreach(array($reference,$native['preview']) as $fontHtml){
        $fontViews=inspection_require_result(syndamorph_collab_inspect($fontHtml,$default));
        foreach($fontViews as $sample)inspection_assert(in_array($family,$sample['snapshot']['installedFonts']['loaded']??array(),true),
            'The browser silently substituted the locally installed font.');
    }
    $plan['blocks'][0]['style']['fontFamily']='unregistered-fixture-preset';
    inspection_assert(is_wp_error(syndamorph_compile_block_plan(wp_json_encode($plan)))&&
        syndamorph_production_font_path('https://fonts.invalid/unchecked.woff2')===null,
        'The compiler accepted uninstalled or remote font input.');
    $dropFontEvidence=static function($response,$args,$url){
        if(!str_ends_with($url,'/inspect'))return $response;
        $data=json_decode($response['body'],true);
        unset($data['evidence'][0]['snapshot']['installedFonts']);
        $response['body']=wp_json_encode($data);
        $response['headers']['content-length']=(string)strlen($response['body']);
        return $response;
    };
    add_filter('http_response',$dropFontEvidence,10,3);
    try { $unchecked=syndamorph_collab_inspect($reference,array(375)); }
    finally { remove_filter('http_response',$dropFontEvidence,10); }
    inspection_assert(is_wp_error($unchecked)&&$unchecked->get_error_code()==='sm_inspect_font_evidence_missing',
        'A renderer response without font evidence passed inspection.');
    $testedFont=$family;
}
$host=syndamorph_design_wordpress_page_context();
if($host!==null){
    $level=$host['pageTitleLevel']+1;
    $positive='<section style="background:#fff;color:#222"><h'.$level.'>Correct hierarchy</h'.$level.'><p>Visible text</p></section>';
    $checks=array('heading'=>'host-heading','contrast'=>'host-contrast');
    $good=syndamorph_design_host_accessibility($positive,$checks,$host,$default);
    inspection_assert($good['status']==='passed'&&array_column($good['checks']['contrast']['views'],'width')===$default,
        'The host check did not evaluate the terminal WordPress Page context at all required widths.');
    $sha=hash('sha256',$positive);
    $result=array('artifact'=>array('preview'=>$positive),'quality'=>array('viewportWidths'=>$default,
        'hostAccessibility'=>$good+array('artifactSha256'=>$sha)),
        'designApproval'=>array('productionSpecification'=>array('requirements'=>array(
            array('id'=>'heading','check'=>array('kind'=>'host-heading')),array('id'=>'contrast','check'=>array('kind'=>'host-contrast'))))));
    inspection_assert(syndamorph_design_host_acceptance($result,$sha),'Verified host evidence did not permit the exact artifact.');
    $result['quality']['hostAccessibility']['checks']['contrast']['views']=array_slice($good['checks']['contrast']['views'],0,2);
    inspection_assert(!syndamorph_design_host_acceptance($result,$sha)&&
        !syndamorph_design_host_acceptance($result,hash('sha256','changed')),
        'Missing viewport evidence or a different artifact passed host acceptance.');
    $bad=str_replace(array('h'.$level,'#222'),array('h'.$host['pageTitleLevel'],'#aaa'),$positive);
    $failed=syndamorph_design_host_accessibility($bad,$checks,$host,$default);
    inspection_assert($failed['status']==='failed'&&array_column($failed['checks'],'status')===array('failed','failed'),
        'An invalid heading hierarchy or low contrast passed the default Page evidence check.');
    $ambiguous=str_replace('background:#fff','background:linear-gradient(#fff,#000)',$positive);
    $pending=syndamorph_design_host_accessibility($ambiguous,$checks,$host,array(375));
    inspection_assert($pending['status']==='pending'&&$pending['checks']['contrast']['status']==='uncertain',
        'An unresolved composed background was assumed to have adequate contrast.');
    $blended=syndamorph_design_host_accessibility('<div style="opacity:.35">'.$positive.'</div>',$checks,$host,array(375));
    inspection_assert($blended['status']==='pending'&&$blended['checks']['contrast']['status']==='uncertain',
        'A translucent ancestor was silently treated as an opaque background.');
}
$roomRows='';
foreach(array('Standard Rooms','Premium Rooms','One Bedroom Suite','Thonglor Suite') as $index=>$label){
    $active=$index===0;
    $roomRows.='<div class="sm-rooms-category" data-sm-room-active="'.($active?'true':'false').'">'.
        '<div class="sm-rooms-category-header"><p class="sm-rooms-name">'.esc_html($label).'</p>'.
        '<p class="sm-rooms-summary">Room details</p></div>'.
        ($active?'<div class="sm-rooms-detail" style="min-height:160px"><p>Room size and beds</p></div>':'').'</div>';
}
$rooms='<style>'.syndamorph_rooms_asset('production-rooms.css').'</style>'.
    '<section class="sm-rooms-layout"><div class="sm-rooms-grid"><div class="sm-rooms-carousel"></div>'.
    '<div class="sm-rooms-categories">'.$roomRows.'</div></div></section>';
$roomEvidence=inspection_require_result(syndamorph_collab_inspect($rooms,array(1920),$roomsBuild,'section'));
$roomElements=$roomEvidence[0]['snapshot']['elements'];
$byClass=static fn(string $class):array=>array_values(array_filter($roomElements,
    static fn(array $element):bool=>in_array($class,$element['classes'],true)));
$list=$byClass('sm-rooms-categories')[0]['rect'];
$stage=$byClass('sm-rooms-carousel')[0]['rect'];
$rows=$byClass('sm-rooms-category');
$headers=$byClass('sm-rooms-category-header');
$rowCount=count($rows);
inspection_assert($rowCount===4&&count($headers)===$rowCount,'Rooms accordion evidence is incomplete.');
$closed=$rows[1]['rect'];
$header=$headers[1]['rect'];
$topSpace=$header[1]-$closed[1];
$bottomSpace=$closed[1]+$closed[3]-$header[1]-$header[3]-1;
inspection_assert(abs($list[1]-$stage[1])<0.2&&abs($list[3]-$stage[3])<0.2&&
    $closed[3]>130&&abs($topSpace-$bottomSpace)<0.3,
    'The desktop Rooms accordion did not fill the carousel height and center its row content.');
// GEN-000069: a tag-qualified class must retain all criteria, not silently
// widen to any element with that class or to arbitrary browser selectors.
$checkWidths=array(1440,768,375);
$ctaFixture='<style>a.hero-cta:focus-visible{outline:3px solid #000;outline-offset:3px}</style>'.
    '<section><span class="hero-cta">Wrong tag</span><a class="hero-cta" href="#rooms">Explore rooms</a></section>';
$ctaEvidence=inspection_require_result(syndamorph_production_tool('boss','playwright.inspect',
    array('html'=>$ctaFixture,'viewports'=>$checkWidths)));
foreach(array('link'=>'local-fragment','keyboard-focus'=>'visible') as $kind=>$operator){
    $check=syndamorph_design_check_contract(array('kind'=>$kind,'operator'=>$operator,'selector'=>'a.hero-cta','widths'=>$checkWidths));
    inspection_assert($check!==null&&syndamorph_design_run_check($check,$ctaEvidence)['status']==='verified',
        'The observed GEN-000069 selector did not pass its bounded check.');
}
inspection_assert(!syndamorph_design_matches(array('tag'=>'SPAN','classes'=>array('hero-cta'),'visible'=>true),'a.hero-cta'),
    'A different tag passed the qualified selector.');
foreach(array('', 'section a.hero-cta','a[href]','a.hero-cta:hover','.one.two') as $unsupported)
    inspection_assert(syndamorph_design_check_contract(array('kind'=>'element','selector'=>$unsupported))===null,
        'Selector grammar expanded past a single tag qualified by one class or ID.');

// Cross-viewport computed styles: test the relational check against actual browser measurements.
$scaleWidths=array(1440,375);
$scaleHtml='<style>h2{font-size:clamp(20px,5vw,64px)}</style><h2>Measured heading</h2>';
$scaleEvidence=inspection_require_result(syndamorph_production_tool('boss','playwright.inspect',
    array('html'=>$scaleHtml,'viewports'=>$scaleWidths)));
$scaleCheck=array('kind'=>'style','operator'=>'increases','field'=>'fontSize','selector'=>'h2','widths'=>$scaleWidths);
$scale=syndamorph_design_run_check($scaleCheck,$scaleEvidence);
inspection_assert($scale['status']==='verified'&&array_column($scale['evidence'],'id')===array('view-375','view-1440')&&
    array_column($scale['evidence'],'observedPx')===array(20.0,64.0),'A responsive font was not verified from two measured widths.');
inspection_assert(syndamorph_design_run_check($scaleCheck+array('value'=>20),$scaleEvidence)['status']==='verified'&&
    syndamorph_design_run_check($scaleCheck+array('value'=>21),$scaleEvidence)['status']==='failed',
    'The existing minimum at the smaller width was not enforced.');
$fixedEvidence=inspection_require_result(syndamorph_production_tool('boss','playwright.inspect',
    array('html'=>'<style>h2{font-size:20px}</style><h2>Measured heading</h2>','viewports'=>$scaleWidths)));
inspection_assert(syndamorph_design_run_check($scaleCheck,$fixedEvidence)['status']==='failed'&&
    syndamorph_design_run_check($scaleCheck,array_slice($scaleEvidence,0,1))['status']==='uncertain',
    'A fixed size passed the relational check or an unobserved width counted as measured.');
// A responsive swap between two distinct matching elements does not prove a change in one element.
$swapHtml='<style>h2{font-size:20px}h2.large{display:none;font-size:64px}'.
    '@media(min-width:800px){h2.small{display:none}h2.large{display:block}}</style>'.
    '<h2 class="small">One</h2><h2 class="large">Two</h2>';
$swapEvidence=inspection_require_result(syndamorph_production_tool('boss','playwright.inspect',
    array('html'=>$swapHtml,'viewports'=>$scaleWidths)));
inspection_assert(syndamorph_design_run_check($scaleCheck,$swapEvidence)['status']==='uncertain',
    'Switching between two headings was treated as growth of the same element.');
$partialScale=$scaleEvidence;
$partialScale[0]['snapshot']['elementCount']+=1;
inspection_assert(syndamorph_design_run_check($scaleCheck,$partialScale)['status']==='uncertain'&&
    syndamorph_design_check_contract(array_replace($scaleCheck,array('widths'=>array(375,375))))===null&&
    syndamorph_design_check_contract(array_replace($scaleCheck,array('field'=>'color')))===null&&
    syndamorph_design_check_contract($scaleCheck+array('value'=>'20px'))===null,
    'Incomplete evidence or an invalid relational check was accepted.');

// GEN-000070: authored style tags are outside the rendered DOM projection.
$sourceFixture='<section><!--<style>--><style>a{color:red}</style><iframe></iframe>'.
    '<script>let x="<form><h1>";</script><h2>Heading</h2><a href="#more">More</a></section>';
$tagFacts=syndamorph_evidence_source_tag_facts($sourceFixture);
inspection_assert($tagFacts['artifactSha256']===hash('sha256',$sourceFixture)&&$tagFacts['counts']===array(
    'SECTION'=>1,'STYLE'=>1,'SCRIPT'=>1,'FORM'=>0,'IFRAME'=>1,'LINK'=>0,'A'=>1,'BUTTON'=>0,'IMG'=>0,
    'H1'=>0,'H2'=>1,'H3'=>0,'H4'=>0,'H5'=>0,'H6'=>0),
    'Counts must be bound to exact authored bytes and exclude comments and text inside scripts.');

/* GEN-000077: a reference-only token checklist must not be mistaken for a native CSS obligation. */
$tokenReference='<section class="hero"><style>.hero{--ink:#121212;--step:1rem;--size:1.25rem;color:var(--ink);padding:var(--step);font-size:var(--size)}.hero p{margin-top:var(--step)}@media(max-width:374px){.hero p{margin-top:0}}</style><p>Stay here</p></section>';
$tokenRequirement=array('id'=>'some-css-check','basis'=>'standard','dimension'=>'implementation',
    'requirement'=>'Maintainable scoped styles with reusable tokens.',
    'acceptance'=>'Colors, spacing and type sizes use reusable tokens in the scoped style element with no duplicated declarations.');
$tokenBinding=array('artifactSha256'=>hash('sha256',$tokenReference),'requirementIds'=>array('some-css-check'));
$tokenReceipt=syndamorph_reference_token_receipt($tokenRequirement,$tokenReference,$tokenBinding);
inspection_assert(($tokenReceipt['scope']??null)==='approved_reference_only'&&$tokenReceipt['tokenUses']['--step']===2,
    'Bound scoped reference token receipt, with measured reuse');
foreach(array(
    str_replace('.hero p{margin-top:var(--step)}','body{margin-top:var(--step)}',$tokenReference),
    str_replace('padding:var(--step);','padding:var(--step);padding:2rem;',$tokenReference),
    str_replace('font-size:var(--size)','font-size:var(--undefined)',$tokenReference)
) as $badTokenReference){
    inspection_assert(syndamorph_reference_token_receipt($tokenRequirement,$badTokenReference,
        array_replace($tokenBinding,array('artifactSha256'=>hash('sha256',$badTokenReference))))===null,
        'Malformed or unscoped token evidence stays unresolved');
}
inspection_assert(syndamorph_reference_token_receipt($tokenRequirement,$tokenReference.' ',$tokenBinding)===null&&
    syndamorph_reference_token_receipt(array_replace($tokenRequirement,array('basis'=>'source')),$tokenReference,$tokenBinding)===null,
    'Stale or differently scoped requirements cannot use the reference-only receipt');

// GEN-000073: a block CTA fills its parent on mobile even though width
// reports auto at all viewports. Intrinsic controls must not be flagged.
$cssSwitch='<style>.s{width:90%;max-width:36rem;margin:auto}.s a{display:inline-block;padding:12px 24px}'.
    '@media(max-width:480px){.s a{display:block}}</style>';
$ctaMarkup='<section><div class="s"><a href="#rooms">Explore rooms</a></div></section>';
$measure=static fn(string $html)=>syndamorph_reference_unrealizable(inspection_require_result(
    syndamorph_production_tool('designer','playwright.inspect',array('html'=>$html,'viewports'=>array(1440,768,375)))));
$widthSwitch=array_values(array_filter($measure($cssSwitch.$ctaMarkup),
    static fn($item)=>$item['capability']==='responsive-cta-width'));
$sameWidth=$measure($cssSwitch.'<style>@media(max-width:480px){.s a{display:inline-block}}</style>'.$ctaMarkup);
inspection_assert(count($widthSwitch)===1&&$widthSwitch[0]['views'][375]['value']==='auto'&&
    $widthSwitch[0]['views'][375]['effectiveWidth']==='full'&&
    !in_array('responsive-cta-width',array_column($sameWidth,'capability'),true),
    'Mobile-only layout stretch escaped detection or flagged intrinsic width.');

// GEN-000081: repair only a measured constant CTA size that host fluid type drifted.
$button=array('type'=>'button','id'=>'fixed-cta','text'=>'Explore','style'=>array('fontSize'=>'1rem','fontWeight'=>700));
$fontSamples=static fn(array $sizes)=>array_map(static fn(int $width,string $size)=>array(
    'width'=>$width,'snapshot'=>array('elements'=>array(array('tag'=>'A','text'=>'Explore',
        'rect'=>array(0,0,160,48),'styles'=>array('fontSize'=>$size,'fontWeight'=>'700','letterSpacing'=>'normal',
            'padding'=>'14px 28px','fontFamily'=>'system-ui'))))),array(1440,768,375),$sizes);
$fixed=$fontSamples(array('16px','16px','16px'));
$drifted=$fontSamples(array('16px','14.8781px','14.1078px'));
$repair=syndamorph_repair_measured($button,$fixed,$drifted);
inspection_assert(($repair['replacement']['style']??null)===array('fontSize'=>'clamp(16px,16px,16px)','fontWeight'=>700),
    'Measured CTA typography must preserve only the fixed font size.');
inspection_assert(syndamorph_repair_measured($button,$drifted,$drifted)===null&&
    syndamorph_repair_measured($button,$fixed,$fixed)===null,
    'Do not pin intentionally fluid or already matching CTA size.');

// The eyebrow adds a fourth proof row; low-contrast extras are still blockers.
$section='<section style="background:#fff;color:#111"><h2>Welcome</h2><p>Intro</p>';
$link='<a href="#rooms" style="color:#fff;background:#111">Explore</a></section>';
$ctaCriteria=array(
    array('id'=>'visible-cta','target'=>'section','dimension'=>'visual','basis'=>'brief',
        'requirement'=>'Call-to-action is visible.','acceptance'=>'a.hero-link exists and is not clipped.',
        'check'=>array('kind'=>'element','operator'=>'exists','selector'=>'a.hero-link','widths'=>array(375))),
    array('id'=>'asset-policy','target'=>'section','dimension'=>'implementation','basis'=>'standard',
        'requirement'=>'No executable scripts, forms, iframes, external assets or remote URLs.',
        'acceptance'=>'Fragment contains only local markup and CSS; links are local fragments only.'));
$ctaPlan=array('version'=>1,'blocks'=>array(array('type'=>'group','id'=>'section','tagName'=>'section','ariaLabel'=>'Stay here','children'=>array(
    array('type'=>'group','id'=>'section-copy','children'=>array(array('type'=>'heading','id'=>'section-heading','level'=>2,'text'=>'Stay here'))),
    array('type'=>'buttons','id'=>'action-row','children'=>array(
        array('type'=>'button','id'=>'learn-action','text'=>'Learn more','href'=>'#learn')))))));
$ctaArtifact=inspection_require_result(syndamorph_compile_block_plan(wp_json_encode($ctaPlan)));

$nameRequirement=array('id'=>'arbitrary-naming-id','target'=>'approved-region','dimension'=>'implementation','basis'=>'standard',
    'requirement'=>'Native plan root section accessible name matches its visible H2.',
    'acceptance'=>'If delivered as a native plan, the root section ariaLabel exactly equals the visible H2 text.');
$nameSpec=array('format'=>'structured','sections'=>array(
    array('id'=>'approved-region','parent'=>null),array('id'=>'copy-only','parent'=>'approved-region')));
$nameArtifact=$ctaArtifact;
$nameSha=hash('sha256',$nameArtifact['content']);
$nameBinding=array('artifactSha256'=>$nameSha,'artifactVersion'=>1,'evidenceSha256'=>$nameSha);
$nameLedger=array('requirements'=>array(array('id'=>$nameRequirement['id'],'status'=>'uncertain','history'=>array(),'requirement'=>$nameRequirement)));
$nameProof=static function(array $artifact,?string $editorSha,string $target='approved-region')use($nameSpec,$nameLedger,$nameBinding):string{
    $ledger=$nameLedger;
    $ledger['requirements'][0]['requirement']['target']=$target;
    $result=syndamorph_dialogue_native_ledger($ledger,$nameSpec,$nameBinding,array(),array(),array(),
        array('artifact'=>$artifact,'editor'=>$editorSha===null?null:array('contentSha256'=>$editorSha,'passed'=>true)));
    return $result['requirements'][0]['status'];
};
inspection_assert($nameProof($nameArtifact,$nameSha)==='verified','Root name proof depended on native or logical naming conventions.');
inspection_assert($nameProof($nameArtifact,$nameSha,'copy-only')==='failed','Wrong section received root-name proof.');
inspection_assert($nameProof($nameArtifact,null)==='pending'&&$nameProof($nameArtifact,str_repeat('0',64))==='pending',
    'Root-name proof accepted missing or stale editor evidence.');
$wrongHeading=$nameArtifact;
$wrongHeading['content']=str_replace('>Stay here</h2>','>Wrong heading</h2>',$nameArtifact['content'],$nameChanges);
inspection_assert($nameChanges===1&&$nameProof($wrongHeading,hash('sha256',$wrongHeading['content']))==='failed',
    'A differently named H2 received root-name proof.');
$hiddenHeading=$nameArtifact;
$hiddenHeading['content']=preg_replace('/<h2\b/i','<h2 hidden',$nameArtifact['content'],1,$hiddenChanges);
inspection_assert($hiddenChanges===1&&$nameProof($hiddenHeading,hash('sha256',$hiddenHeading['content']))==='failed',
    'A hidden H2 received root-name proof.');
// Fragment proof must not imply page integration, nor accept a child target or stale editor result.
$hostExclusion=array('id'=>'arbitrary-host-boundary-id','target'=>'approved-region','dimension'=>'implementation','basis'=>'standard',
    'requirement'=>'Host owns document language, title, metadata, viewport, page H1 and page-level structured data.',
    'acceptance'=>'The fragment contains none of these. Page-level proof stays unresolved until the host integration is checked.');
$hostExclusionProof=static function(array $artifact,array $criterion,?string $editorSha)use($nameSpec):?array {
    return syndamorph_native_component_receipt($criterion,array('approvedSections'=>$nameSpec['sections'],
        'artifact'=>$artifact,'editor'=>$editorSha===null?null:array('contentSha256'=>$editorSha,'passed'=>true)));
};
$cleanHostProof=$hostExclusionProof($nameArtifact,$hostExclusion,$nameSha);
inspection_assert(($cleanHostProof['status']??null)==='host_owned'&&
    $cleanHostProof['evidence']['fragmentExclusionVerified']===true&&
    $cleanHostProof['evidence']['hostIntegrationStatus']==='unverified','Fragment result was mistaken for host integration.');
inspection_assert($hostExclusionProof($nameArtifact,array_replace($hostExclusion,array('target'=>'copy-only')),$nameSha)['status']==='failed',
    'Child section accepted as the standalone delivery scope.');
inspection_assert($hostExclusionProof($nameArtifact,$hostExclusion,null)['status']==='pending'&&
    $hostExclusionProof($nameArtifact,$hostExclusion,str_repeat('0',64))['status']==='pending',
    'Host exclusion accepted missing or stale editor evidence.');
foreach(array('<h1>Page heading</h1>','<meta name="viewport">','<html lang="en">','<title>Page title</title>',
    '<script type="application/ld+json">{}</script>','<div itemscope></div>') as $pageMarkup){
    $badHostArtifact=$nameArtifact;
    $badHostArtifact['content']=str_replace('</section>',$pageMarkup.'</section>',$nameArtifact['content']);
    inspection_assert($hostExclusionProof($badHostArtifact,$hostExclusion,hash('sha256',$badHostArtifact['content']))['status']==='failed',
        'Document-level markup accepted inside the fragment.');
}
inspection_assert($hostExclusionProof($nameArtifact,array_replace($hostExclusion,array('basis'=>'brief')),$nameSha)===null&&
    $hostExclusionProof($nameArtifact,array_replace($hostExclusion,array('check'=>array('kind'=>'host-heading'))),$nameSha)===null&&
    $hostExclusionProof($nameArtifact,array_replace($hostExclusion,array('acceptance'=>'Verify the actual host page.')),$nameSha)===null,
    'Fragment proof overrode an explicit host verification requirement.');
$ctaSource='<section><a class="hero-link" href="#learn">Learn more</a></section>';
$ctaRef=inspection_require_result(syndamorph_collab_inspect($ctaSource,array(375),$ctaRefBuild));
$ctaNative=inspection_require_result(syndamorph_collab_inspect($ctaArtifact['preview'],array(375),$ctaBuild));
$bindCTA=static function(array $samples)use($ctaSource,$ctaArtifact,$ctaPlan,$ctaBuild,$ctaRef,$ctaCriteria): array {
    $identity=syndamorph_correspondence_identity($ctaSource,$ctaArtifact,$ctaPlan,1,$ctaBuild,$ctaRef,$samples);
    return syndamorph_native_local_link_checks(array('requirements'=>$ctaCriteria),$samples,
        array('plan'=>$ctaPlan,'reference'=>$ctaRef,'identity'=>$identity))['visible-cta']??array();
};
$visibleReceipt=$bindCTA($ctaNative);
inspection_assert($ctaRefBuild===$ctaBuild&&($visibleReceipt['status']??null)==='verified'&&
    ($visibleReceipt['evidence'][0]['binding']['nativePlanNode']??null)==='learn-action',
    'CTA visibility incorrectly depended on the reference CSS class surviving in Gutenberg');
$wrongScopeCTA=$ctaCriteria[0];
$wrongScopeCTA['target']='section-copy';
$identity=syndamorph_correspondence_identity($ctaSource,$ctaArtifact,$ctaPlan,1,$ctaBuild,$ctaRef,$ctaNative);
$wrongScopeProof=syndamorph_native_local_link_checks(array('requirements'=>array($wrongScopeCTA)),$ctaNative,
    array('plan'=>$ctaPlan,'reference'=>$ctaRef,'identity'=>$identity));
inspection_assert(($wrongScopeProof['visible-cta']['status']??null)!=='verified',
    'A sibling action must not prove an explicitly copy-scoped requirement.');
$ctaClipped=$ctaNative;
foreach($ctaClipped[0]['snapshot']['elements'] as &$element)if(($element['node']??null)==='learn-action')$element['clipped']=true;
unset($element);
inspection_assert(($bindCTA($ctaClipped)['status']??null)==='failed','Clipped native CTA was incorrectly verified');
$contentCTA=$ctaCriteria[0];
$contentCTA['id']='content-link-exists';
$contentCTA['target']='action-row';
$contentCTA['dimension']='content';
$contentCTA['acceptance']='One visible a.hero-link link with a short action label.';
$literalCTA=$contentCTA;
$literalCTA['id']='literal-class';
$literalCTA['acceptance']='One visible anchor must retain the reference CSS class.';
$receipt=static function(array $samples)use($ctaSource,$ctaArtifact,$ctaPlan,$ctaBuild,$ctaRef,$contentCTA,$literalCTA): array{
    $identity=syndamorph_correspondence_identity($ctaSource,$ctaArtifact,$ctaPlan,1,$ctaBuild,$ctaRef,$samples);
    return syndamorph_native_local_link_checks(array('requirements'=>array($contentCTA,$literalCTA)),$samples,
        array('plan'=>$ctaPlan,'reference'=>$ctaRef,'identity'=>$identity));
};
$contentProof=$receipt($ctaNative);
inspection_assert(($contentProof['content-link-exists']['status']??null)==='verified'&&
    !isset($contentProof['literal-class']),'A visible content anchor requires correspondence, while a literal CSS class stays literal.');
inspection_assert(($receipt($ctaClipped)['content-link-exists']['status']??null)==='failed',
    'Content CTA correspondence must not verify a clipped anchor.');
$assetPolicy=static fn(array $artifact)=>syndamorph_native_acceptance_receipt($ctaCriteria[1],$ctaNative,array('artifact'=>$artifact))['status']??null;
inspection_assert($assetPolicy($ctaArtifact)==='verified','Safe native local fragment had no implementation receipt');
foreach(array('href="#learn"'=>'href="https://example.invalid/"','</a>'=>'</a><img src="/local.png">') as $old=>$new){
    $unsafeArtifact=$ctaArtifact;
    $unsafeArtifact['content']=str_replace($old,$new,$ctaArtifact['content']);
    inspection_assert($assetPolicy($unsafeArtifact)==='failed','Remote link or unapproved asset passed the fragment policy');
}

$priorProof=array('requirementLedger'=>array('unresolved'=>array('visible-cta'),'requirements'=>array(
    array('id'=>'visible-cta','requirement'=>$ctaCriteria[0]))));
inspection_assert(syndamorph_delivery_needs_native_proof_refresh($priorProof),
    'Older pending delivery did not request its newly supported native proof');
$priorProof['deliveryVerification']['nativeProofRevision']=SYNDAMORPH_DELIVERY_NATIVE_PROOF_REVISION;
inspection_assert(!syndamorph_delivery_needs_native_proof_refresh($priorProof),
    'A fresh failing proof would be recollected repeatedly');
unset($priorProof['deliveryVerification']);
$priorProof['requirementLedger']['requirements'][0]['requirement']['dimension']='unsupported';
inspection_assert(!syndamorph_delivery_needs_native_proof_refresh($priorProof),
    'An unrelated pending criterion incorrectly forced a replay');

$visualReference='<section><h2>Stay here</h2></section>';
$visualBinding=array('artifactSha256'=>hash('sha256',$visualReference),'artifactVersion'=>2,'evidenceSha256'=>str_repeat('b',64));
$visualId='subjective-visual';
$visualCriterion=array('id'=>$visualId,'dimension'=>'visual','acceptance'=>'Exact layout is intentional; exact appearance needs design acceptance.');
$visualRow=array('id'=>$visualId,'owner'=>'boss','status'=>'uncertain','requirement'=>$visualCriterion,
    'history'=>array($visualBinding+array('stage'=>'design_approval','owner'=>'boss','status'=>'uncertain')));
$visualCandidate=array('referenceHtml'=>$visualReference,'stageStatus'=>array('design'=>'approved'),
    'requirementLedger'=>array('format'=>'structured','binding'=>$visualBinding,'unresolved'=>array($visualId),
        'requirements'=>array($visualRow)));
inspection_assert(syndamorph_delivery_boss_visual_requirements($visualCandidate)===array($visualId),
    'Pinned subjective criterion could not reach its owner');
inspection_assert(is_wp_error(syndamorph_delivery_owner_visual_receipts($visualCandidate,array('decision'=>'approved'))),
    'Overall approval mistakenly cleared an undecided subjective criterion');
$visualReply=array('decision'=>'approved','visualChecks'=>array(
    array('id'=>$visualId,'status'=>'verified','reason'=>'Observed and approved in the paired review.')));
inspection_assert(array_keys(syndamorph_delivery_owner_visual_receipts($visualCandidate,$visualReply))===array($visualId),
    'Explicit owner receipt did not verify the assigned subjective criterion');
$visualCandidate['requirementLedger']['requirements'][0]['history'][0]['artifactVersion']=1;
inspection_assert(syndamorph_delivery_boss_visual_requirements($visualCandidate)===array(),
    'A stale design decision reached the delivery owner');

$pairedVisualFixture=array('referenceHtml'=>$ctaSource,'artifact'=>$ctaArtifact,
    'deliveryVerification'=>array('rendererBuild'=>$ctaBuild),'quality'=>array('viewportWidths'=>array(375),
        'evidence'=>array('reference'=>$ctaRef,'native'=>$ctaNative)));
foreach(array('reference','native') as $side){
    $view=&$pairedVisualFixture['quality']['evidence'][$side][0];
    $view['screenshotSha256']=hash('sha256',base64_decode($view['screenshot'],true));
    unset($view);
}
$pairEvidence=inspection_require_result(syndamorph_delivery_boss_visual_evidence($pairedVisualFixture));
inspection_assert(count($pairEvidence['images'])===1&&$pairEvidence['order']===array('375-reference-left-native-right'),
    'One responsive pair must use one image slot without dropping either side');
$pairedVisualFixture['quality']['evidence']['native'][0]['screenshotSha256']=str_repeat('0',64);
inspection_assert(is_wp_error(syndamorph_delivery_boss_visual_evidence($pairedVisualFixture)),
    'A mismatched retained screenshot bypassed the visual evidence binding');

$normalLinePlan=array('version'=>1,'blocks'=>array(array('type'=>'group','id'=>'normal-line-root','children'=>array(
    array('type'=>'paragraph','id'=>'normal-line-eyebrow','text'=>'Hotel',
        'style'=>array('fontSize'=>'clamp(12px,13px,14px)','lineHeight'=>'normal'))))));
$normalLineArtifact=inspection_require_result(syndamorph_compile_block_plan(wp_json_encode($normalLinePlan)));
inspection_assert(str_contains($normalLineArtifact['content'],'line-height:normal'),
    'Explicit paragraph normal line height did not survive native serialization');
foreach(inspection_require_result(syndamorph_collab_inspect($normalLineArtifact['preview'],$default)) as $sample) {
    $paragraph=syndamorph_native_acceptance_elements($sample,'P')[0]??array();
    inspection_assert(($paragraph['styles']['lineHeight']??null)==='normal',
        'Explicit paragraph normal line height inherited a numeric theme value');
}
$fontPolicy=array('id'=>'hero-font','basis'=>'standard','dimension'=>'implementation',
    'requirement'=>'Any selected font family must come from installed presets; no font URLs or embedded font bytes.',
    'acceptance'=>'Font family is inherited or uses an installedFontPresets entry; no external font requests occur.');
$fontLocal=inspection_require_result(syndamorph_collab_inspect($normalLineArtifact['preview'],array(375)));
$fontContext=array('artifact'=>$normalLineArtifact,'plan'=>$normalLinePlan);
$fontReceipt=static fn(array $samples,array $context)=>syndamorph_native_acceptance_receipt($fontPolicy,$samples,$context)['status']??null;
inspection_assert($fontReceipt($fontLocal,$fontContext)==='verified',
    'Inherited native font policy lacked proof despite observed zero remote attempts');
$legacyFontEvidence=$fontLocal;
unset($legacyFontEvidence[0]['snapshot']['fontNetwork']);
inspection_assert($fontReceipt($legacyFontEvidence,$fontContext)==='uncertain',
    'An older renderer without font network evidence falsely proved the policy');
$remoteFontMarkup='<style>@font-face{font-family:RemoteProbe;src:url(https://font-probe.invalid/a.woff2)}p{font-family:RemoteProbe,serif}</style><p>Blocked fixture.</p>';
$fontRemote=inspection_require_result(syndamorph_collab_inspect($remoteFontMarkup,array(375)));
inspection_assert(($fontRemote[0]['snapshot']['fontNetwork']['remoteAttempts']??0)>0,
    'Renderer did not report its blocked remote font attempt');
$genericPlan=$normalLinePlan;
$genericPlan['blocks'][0]['style']['fontFamily']='system-serif';
$genericArtifact=inspection_require_result(syndamorph_compile_block_plan(wp_json_encode($genericPlan)));
$genericSamples=inspection_require_result(syndamorph_collab_inspect($genericArtifact['preview'],array(375)));
inspection_assert($fontReceipt($genericSamples,array('artifact'=>$genericArtifact,'plan'=>$genericPlan))==='failed',
    'Explicit system serif is not an installed preset for this strict policy');
if(isset($presets['manrope'])) {
    $installedPlan=$normalLinePlan;
    $installedPlan['blocks'][0]['style']['fontFamily']='manrope';
    $installedArtifact=inspection_require_result(syndamorph_compile_block_plan(wp_json_encode($installedPlan)));
    $installedSamples=inspection_require_result(syndamorph_collab_inspect($installedArtifact['preview'],array(375)));
    inspection_assert($fontReceipt($installedSamples,array('artifact'=>$installedArtifact,'plan'=>$installedPlan))==='verified',
        'Verified local preset failed the non-network font requirement');
}
$normalLinePlan['blocks'][0]['children'][0]['style']['lineHeight']='inherit';
inspection_assert(is_wp_error(syndamorph_compile_block_plan(wp_json_encode($normalLinePlan))),
    'A CSS keyword outside the narrow normal line-height allowance was accepted');

$contrastReceipt=static function(string $html,?string $compiled=null): array {
    return syndamorph_native_acceptance_receipt(array('id'=>'hero-contrast'),
        inspection_require_result(syndamorph_collab_inspect($html,array(375))),
        array('artifact'=>array('content'=>$compiled??$html)));
};
$goodExtra=$section.'<p>Eyebrow</p>'.$link;
$verified=$contrastReceipt($goodExtra);
inspection_assert($verified['status']==='verified'&&count($verified['contrastRatios'][375])===4,
    'Contrast audit must check all four visible text elements.');
inspection_assert($contrastReceipt($section.'<p style="color:#eee">Eyebrow</p>'.$link)['status']==='failed',
    'Additional low contrast text cannot pass.');
inspection_assert($contrastReceipt($goodExtra,$section.'<p>Eyebrow</p><p>Missing browser evidence</p>'.$link)['status']==='uncertain',
    'Incomplete multi-paragraph browser evidence cannot pass.');

// A reference heading may include an in-flow painted pseudo-element
// while native paints an equivalent separate Group. Compare text to text.
$refBox=array('tag'=>'H2','normalizedText'=>'Matched heading','rect'=>array(20,12,260,56),
    'textRect'=>array(20,38,210,30));
$nativeBox=$refBox;
$nativeBox['rect']=array(20,38,260,30);
$rootBox=array('tag'=>'SECTION','rect'=>array(0,0,375,180));
$geometrySample=static fn(array $heading)=>array(array('width'=>375,'snapshot'=>array('elements'=>array($rootBox,$heading))));
$geometryPlan=array('blocks'=>array(array('id'=>'section','children'=>array(array('id'=>'headline','text'=>'Matched heading')))));
$aligned=syndamorph_visual_metrics($geometrySample($refBox),$geometrySample($nativeBox),$geometryPlan);
inspection_assert($aligned['alignment|section']['views'][375]['error']===0.0,
    'Equivalent text ink must not fail because decoration changed outer box structure.');
$shifted=$nativeBox;$shifted['rect'][1]+=22;$shifted['textRect'][1]+=22;
$shiftedMetrics=syndamorph_visual_metrics($geometrySample($refBox),$geometrySample($shifted),$geometryPlan);
inspection_assert($shiftedMetrics['alignment|section']['views'][375]['error']===22.0,
    'True vertical text movement must remain visible to the geometry gate.');

$negativeSource='<section><h2>Example</h2><a href="#more">Read more</a></section>';
$one=syndamorph_evidence_source($negativeSource,array('needle'=>'http'));
$two=syndamorph_evidence_source($negativeSource,array('needle'=>'url('));
inspection_assert(($one['lookup']['occurrences']??null)===0&&($two['lookup']['occurrences']??null)===0&&
    $one['lookup']['needle']==='http'&&$two['lookup']['needle']==='url('&&
    syndamorph_evidence_tool_id(array('evidence'=>$one))!==syndamorph_evidence_tool_id(array('evidence'=>$two)),
    'Separate negative full-source lookups must have distinct evidence identities.');
inspection_assert(syndamorph_evidence_tool_id(array('evidence'=>$one))===syndamorph_evidence_tool_id(
    array('evidence'=>syndamorph_evidence_source($negativeSource,array('needle'=>'http')))),
    'Repeating the same lookup must still produce a stable identity.');

$nativeFixture='<section><div data-sm-node="hero-inner"><h2>Native target</h2></div>'.
    '<div id="hero-inner">Distinct DOM ID</div></section>';
$nativeArtifacts=array('native'=>$nativeFixture,'viewports'=>array(375));
$nodeProbe=static function(array $target)use($nativeArtifacts):array {
    $result=inspection_require_result(syndamorph_production_tool_request('developer',array(
        'name'=>'playwright.inspect','target'=>'native','mode'=>'targeted','reason'=>'Measure the exact native component.',
        'query'=>$target+array('width'=>375,'channels'=>array('dom','geometry'))),$nativeArtifacts));
    return $result['evidence']['viewports'][0];
};
$byNativeNode=$nodeProbe(array('node'=>'hero-inner'));
$byDomId=$nodeProbe(array('selector'=>'#hero-inner'));
$noNativeNode=$nodeProbe(array('node'=>'not-there'));
inspection_assert($byNativeNode['matchedElementCount']===1&&$byNativeNode['elements'][0]['node']==='hero-inner'&&
    $byNativeNode['elements'][0]['id']===''&&!empty($byNativeNode['elements'][0]['rect']),
    'Native component ID did not return its independent browser geometry.');
inspection_assert($byDomId['matchedElementCount']===1&&($byDomId['elements'][0]['node']??null)!=='hero-inner'&&
    $noNativeNode['matchedElementCount']===0,'DOM ID and native component queries must not silently substitute for each other.');
inspection_assert(is_wp_error(syndamorph_inspection_surgery_query(
    array('mode'=>'targeted','query'=>array('node'=>'div > *')),array(375))),
    'A raw CSS selector was accepted as a native component ID.');

// Installed Button presets compile directly without changing surrounding families.
// Retain the conservative guard on legacy ancestor hoists.
if(isset($presets['manrope'],$presets['beausite-grand'])){
    $nested=array('version'=>1,'blocks'=>array(
        array('type'=>'group','id'=>'frame','children'=>array(
            array('type'=>'group','id'=>'content','children'=>array(
                array('type'=>'heading','id'=>'title','level'=>2,'text'=>'Fixture title','style'=>array('fontFamily'=>'beausite-grand')),
                array('type'=>'paragraph','id'=>'intro','text'=>'Fixture body','style'=>array('fontFamily'=>'manrope')),
                array('type'=>'buttons','id'=>'actions','children'=>array(
                    array('type'=>'button','id'=>'action','text'=>'Fixture action','href'=>'#details','style'=>array('fontFamily'=>'manrope'))))))))));
    $direct=inspection_require_result(syndamorph_compile_block_plan(wp_json_encode($nested)));
    inspection_assert(preg_match('/<!-- wp:button \{"fontFamily":"manrope"\} -->/', $direct['content'])===1&&
        str_contains($direct['content'],'has-manrope-font-family'),'Installed font must serialize on the native Button.');
    $original=$nested;
    foreach(array('system-serif','not-installed','Manrope, sans-serif') as $bad){
        $nested['blocks'][0]['children'][0]['children'][2]['children'][0]['style']['fontFamily']=$bad;
        inspection_assert(is_wp_error(syndamorph_compile_block_plan(wp_json_encode($nested))),
            'A Button may only select an installed font preset slug.');
    }
    $nested=$original;
    $views=inspection_require_result(syndamorph_production_tool('developer','playwright.inspect',
        array('html'=>$direct['preview'],'viewports'=>array(1440,768,375))));
    $diagnostic=array('code'=>'sm_block_plan_invalid','field'=>'blocks[0].children[0].children[2].children[0].style.fontFamily',
        'message'=>'Native block plan rejected: Unsupported style for block.');
    foreach($views as $view){
        $textStyles=array();
        foreach($view['snapshot']['elements'] as $node)if(in_array($node['tag']??null,array('H2','P','A'),true))
            $textStyles[$node['tag']]=strtolower($node['styles']['fontFamily']??'');
        inspection_assert(str_contains($textStyles['H2']??'','beausite grand')&&
            str_contains($textStyles['P']??'','manrope')&&str_contains($textStyles['A']??'','manrope'),
            'Local font repair changed or lost a text leaf family.');
    }
    unset($nested['blocks'][0]['children'][0]['children'][1]['style']['fontFamily']);
    inspection_assert(syndamorph_surgery_normalize($nested,$diagnostic)===null,
        'A sibling with unknown inherited font must block the hoist.');
}

echo wp_json_encode(array('renderer'=>$ready,'responses'=>$responses,'heavyScreenshotBytes'=>$shots,
    'comparisonUploadBase64Bytes'=>2*array_sum($shots[0]),'phpPeakBytes'=>memory_get_peak_usage(true),
    'recoveryCases'=>array('reordered','missing','unrecoverable'),'verifiedInstalledFont'=>$testedFont)).PHP_EOL;
