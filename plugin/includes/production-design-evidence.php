<?php
/** Compact browser facts and application-owned work-order checks. */
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/production-settings.php';
require_once __DIR__.'/production-evidence.php';

function syndamorph_verification_contract(): array {
    return array(
        'link'=>array('operators'=>array('exact','local-fragment','prefix'),'default'=>'exact',
            'input'=>'Use a selector. exact requires a complete local destination in value. local-fragment has no value. prefix requires a nonempty safe local prefix such as /docs/. # alone is not a destination.'),
        'element'=>array('operators'=>array('exists','count'),'default'=>'exists',
            'input'=>'Use a selector. For count, supply the exact number of visible matching elements as an integer value.'),
        'element-absent'=>array('operators'=>array('absent'),'default'=>'absent','input'=>'Use a selector.'),
        'text'=>array('operators'=>array('contains','exact'),'default'=>'contains','input'=>'Use value for literal text, with an optional selector.'),
        'style'=>array('operators'=>array('exact','increases'),'default'=>'exact',
            'fields'=>array('fontFamily','fontSize','fontWeight','lineHeight','backgroundColor','backgroundImage','color',
                'textAlign','paddingTop','paddingBottom'),'input'=>'exact: use selector, field and value. increases: requires a JSON widths array of exactly two distinct job viewport widths, plus selector and field. Use a computed pixel field (fontSize, lineHeight, paddingTop, paddingBottom). Optional numeric value is an explicitly known minimum in CSS pixels at the smaller width; never invent a minimum. Either operator accepts optional literal text to disambiguate. A pixel check alone does not prove readability.'),
        'center'=>array('operators'=>array('centered'),'default'=>'centered','input'=>'Use a selector.'),
        'keyboard-focus'=>array('operators'=>array('visible'),'default'=>'visible',
            'input'=>'Use a selector. Requires observed keyboard navigation and a visible focus indicator.'),
        'host-heading'=>array('operators'=>array(),'input'=>'Page host accessibility check with kind only.'),
        'host-contrast'=>array('operators'=>array(),'input'=>'Page host accessibility check with kind only.'),
    );
}

function syndamorph_verification_local_href($href): bool {
    return is_string($href)&&(preg_match('/^#[a-zA-Z][a-zA-Z0-9_-]*$/D',$href)===1||
        preg_match('#^/(?!/)[a-zA-Z0-9/_-]*$#D',$href)===1);
}

function syndamorph_verification_link_matches($href,array $check): bool {
    if(!syndamorph_verification_local_href($href))return false;
    return match($check['operator']??'exact'){
        'local-fragment'=>str_starts_with($href,'#'),
        'prefix'=>is_string($check['value']??null)&&$check['value']!==''&&str_starts_with($href,$check['value']),
        'exact'=>$href===($check['value']??null),
        default=>false,
    };
}

/** Identify a generic fragment criterion that an exact placeholder cannot represent. */
function syndamorph_verification_alignment(array $requirement,array $check): ?string {
    if($check['kind']!=='link')return null;
    $operator=$check['operator']??'exact';
    $value=$check['value']??null;
    $acceptance=$requirement['acceptance']??'';
    $genericFragment=preg_match('/\b(?:href|destination|link)\s+(?:begin(?:s|ning)?|start(?:s|ing)?)\s+with\s+["\x27]?#(?![\w-])/i',$acceptance)===1;
    $named=preg_match('/\b(?:exact(?:ly)?|equal(?:s)?|specifically)\s+(?:href\s+|to\s+)?["\x27]?([#\/][a-z0-9_\/-]+)/i',
        $acceptance,$destination)===1;
    if($operator==='exact'&&($value==='#'||($genericFragment&&!$named)))
        return 'The exact link comparison cannot represent a generic local fragment. Use operator local-fragment without value, or keep a specified exact destination.';
    if($operator==='exact'&&!syndamorph_verification_local_href($value))
        return 'The exact link destination must be an allowed local fragment or path.';
    if($named&&($operator!=='exact'||$value!==$destination[1]))
        return 'Use an exact comparison against the named destination in the acceptance criterion.';
    return null;
}

/** Give a concrete schema error without choosing a measurement or accepting incomplete proof. */
function syndamorph_design_check_correction_hint($check,array $jobWidths): ?array {
    if(!is_array($check)||($check['kind']??null)!=='style'||($check['operator']??null)!=='increases')
        return null;
    $widths=$check['widths']??null;
    if(is_array($widths)&&array_is_list($widths)&&count($widths)===2&&
        is_int($widths[0])&&is_int($widths[1])&&$widths[0]!==$widths[1]&&
        in_array($widths[0],$jobWidths,true)&&in_array($widths[1],$jobWidths,true))return null;
    return array('key'=>'widths','problem'=>array_key_exists('widths',$check)?'invalid':'missing',
        'required'=>'Supply widths as exactly two distinct integer job viewport widths explicitly supported by the unchanged acceptance criterion. Do not guess a width or minimum or change the operator to avoid this requirement.',
        'jobViewportWidths'=>array_values($jobWidths));
}

function syndamorph_design_check_contract($check) {
    $kind=$check['kind']??null;
    $contract=syndamorph_verification_contract();
    if(!is_array($check)||!is_string($kind)||!isset($contract[$kind]))return null;
    if(!$contract[$kind]['operators'])return array_keys($check)===array('kind')?$check:null;
    if(array_diff(array_keys($check),array('kind','selector','operator','value','widths','field','literal')))return null;
    if($kind!=='style'&&(isset($check['field'])||isset($check['literal'])))return null;
    $operator=$check['operator']??$contract[$kind]['default'];
    if(!in_array($operator,$contract[$kind]['operators'],true))return null;
    $result=array('kind'=>$kind);
    if(isset($check['operator']))$result['operator']=$operator;
    if($kind!=='text'||array_key_exists('selector',$check)){
        $selector=$check['selector']??null;
        if(!is_string($selector)||$selector===''||preg_match('/^(?:[a-z][a-z0-9-]{0,31})?(?:[.#][a-zA-Z][a-zA-Z0-9_-]{0,62})?$/D',$selector)!==1)return null;
        $result['selector']=$selector;
    }
    if($operator==='count'){
        if(!is_int($check['value']??null)||$check['value']<0||$check['value']>200)return null;
        $result['value']=$check['value'];
    }elseif(in_array($operator,array('exact','contains','prefix'),true)){
        $value=$check['value']??null;
        if(!is_string($value)||trim($value)===''||mb_strlen($value)>($kind==='text'?1000:240))return null;
        $result['value']=trim($value);
        if($kind==='link'&&$operator==='prefix'&&(!syndamorph_verification_local_href($result['value'])||$result['value']==='/'))return null;
    }elseif($kind==='style'&&$operator==='increases'&&array_key_exists('value',$check)){
        $minimum=$check['value'];
        if((!is_int($minimum)&&!is_float($minimum))||!is_finite($minimum)||$minimum<0||$minimum>1920)return null;
        $result['value']=$minimum;
    }elseif(array_key_exists('value',$check))return null;
    if($kind==='style'){
        $field=$check['field']??null;
        if(!in_array($field,$contract[$kind]['fields'],true)||
            ($operator==='increases'&&!in_array($field,array('fontSize','lineHeight','paddingTop','paddingBottom'),true)))return null;
        $result['field']=$field;
        if(array_key_exists('literal',$check)){
            $literal=$check['literal'];
            if(!is_string($literal)||trim($literal)===''||mb_strlen($literal)>240)return null;
            $result['literal']=trim($literal);
        }
    }
    if(isset($check['widths'])){
        $widths=$check['widths'];
        if(!is_array($widths)||!array_is_list($widths)||!$widths||count($widths)>8||
            count(array_filter($widths,static fn($width)=>is_int($width)&&$width>=320&&$width<=1920))!==count($widths))
            return null;
        $result['widths']=array_values(array_unique($widths));
    }
    if($operator==='increases'){
        if(count($check['widths']??array())!==2||count($result['widths']??array())!==2)return null;
        sort($result['widths'],SORT_NUMERIC);
    }
    return $result;
}

function syndamorph_design_style_value(array $styles,string $field): ?string {
    if(isset($styles[$field]))return $styles[$field];
    if(!in_array($field,array('paddingTop','paddingBottom'),true)||!is_string($styles['padding']??null))return null;
    $sides=preg_split('/\s+/',trim($styles['padding']));
    if(!is_array($sides)||count($sides)>4||array_filter($sides,static fn($side)=>!preg_match('/^\d+(?:\.\d+)?px$/D',$side)))
        return null;
    return $field==='paddingBottom'?($sides[2]??$sides[0]):$sides[0];
}

function syndamorph_design_matches(array $element,string $selector): bool {
    if(($element['visible']??null)!==true)return false;
    return syndamorph_inspection_surgery_matches($element,$selector);
}

function syndamorph_design_computed_value(string $field,string $value): string {
    if(in_array($field,array('color','backgroundColor'),true)){
        if(preg_match('/^#([a-f0-9]{3}|[a-f0-9]{6})$/iD',$value,$match)){
            $hex=strlen($match[1])===3?preg_replace('/./','$0$0',$match[1]):$match[1];
            return 'rgb('.implode(', ',array_map('hexdec',str_split($hex,2))).')';
        }
        if(preg_match('/^rgb\(\s*(\d+)\s*[, ]\s*(\d+)\s*[, ]\s*(\d+)\s*\)$/iD',$value,$match))
            return 'rgb('.implode(', ',array_slice($match,1)).')';
    }
    return $value;
}

function syndamorph_design_browser_facts(array $samples,array $specification,array $identity=array(),array $interaction=array()): array {
    $selectors=array_values(array_filter(array_map(static fn($item)=>$item['check']['selector']??null,
        $specification['requirements'])));
    return syndamorph_evidence_project($samples,$identity+syndamorph_evidence_identity(),
        array('selectors'=>$selectors,'interaction'=>$interaction));
}

/** Inspect the configured Page target. The eventual draft still needs its own QA. */
function syndamorph_design_wordpress_page_context(): ?array {
    if(!function_exists('get_block_template')||!function_exists('wp_get_global_styles'))return null;
    $theme=get_stylesheet();
    $template=get_block_template($theme.'//page','wp_template');
    if(!is_string($template->content??null)||$template->content==='')return null;
    $blocks=array();
    $walk=static function(array $rows)use(&$walk,&$blocks):void {
        foreach($rows as $row){
            if(in_array($row['blockName'],array('core/post-title','core/post-content'),true))$blocks[]=$row;
            $walk($row['innerBlocks']);
        }
    };
    $walk(parse_blocks($template->content));
    $level=$blocks[0]['attrs']['level']??null;
    $background=wp_get_global_styles(array('color','background'),array('transforms'=>array('resolve-variables')));
    if(array_column($blocks,'blockName')!==array('core/post-title','core/post-content')||!is_int($level)||
        $level<1||$level>6||!is_string($background)||!preg_match('/^#[a-f0-9]{6}$/iD',$background))return null;
    return array('id'=>'wordpress-page-template','theme'=>$theme,'template'=>$template->slug,
        'templateSha256'=>hash('sha256',$template->content),'pageTitleLevel'=>$level,'globalBackground'=>$background,
        'globalStylesSha256'=>hash('sha256',wp_get_global_stylesheet()),
        'scope'=>'Default local WordPress Page template settings. Verify the final draft in its actual insertion context.');
}

/** Map the approved outer box to native Page widths using the exact inspected viewports. */
function syndamorph_design_section_alignment(array $samples,array $widths,array $host=array()): array {
    $views=array();
    if(!$widths||array_column($samples,'width')!==$widths)
        return array('alignment'=>null,'basis'=>'missing_viewports','views'=>$views);
    foreach($samples as $sample){
        $roots=array_values(array_filter($sample['snapshot']['elements']??array(),static fn($element)=>
            array_key_exists('parent',$element)&&$element['parent']===null&&($element['visible']??false)));
        $box=$roots[0]['rect']??null;
        if(count($roots)!==1||!in_array($roots[0]['tag']??null,array('SECTION','ARTICLE','MAIN','DIV','HEADER','FOOTER'),true)||
            !is_array($box)||!array_is_list($box)||count($box)!==4||
            array_filter($box,static fn($value)=>(!is_int($value)&&!is_float($value))||!is_finite($value))||
            $box[2]<=0||($sample['snapshot']['overflow']??null)!==false)
            return array('alignment'=>null,'basis'=>'unidentified_root','views'=>$views);
        $views[]=array('viewport'=>$sample['width'],'left'=>$box[0],'width'=>$box[2]);
    }
    if(!array_filter($views,static fn($view)=>abs($view['left'])>2||
        abs($view['left']+$view['width']-$view['viewport'])>2))
        return array('alignment'=>'full','basis'=>'measured_viewport_edges','views'=>$views);
    if(array_column($host,'width')===$widths){
        foreach(array('content','wide') as $alignment){
            foreach($views as $index=>$view){
                $elements=array_column($host[$index]['snapshot']['elements']??array(),null,'id');
                $box=$elements['sm-width-'.$alignment]['rect']??null;
                if(!is_numeric($box[0]??null)||!is_numeric($box[2]??null)||
                    abs($view['left']-$box[0])>2||abs($view['width']-$box[2])>2)continue 2;
            }
            return array('alignment'=>$alignment,'basis'=>'measured_theme_width','views'=>$views);
        }
    }
    return array('alignment'=>null,'basis'=>'unmatched_theme_width','views'=>$views);
}

/** Do not promise a host audit when the job has no declared host. */
function syndamorph_design_host_check_scope(bool $hasHostContext): string {
    $always=' Preserve explicit accessibility requirements; do not claim a host audit from the fragment preview.';
    return ($hasHostContext?
        ' A measured WordPress Page context is available for host-heading and host-contrast checks.':
        ' No configured WordPress Page context is available for this job. Do not add a host-heading or host-contrast executable check just to restate a general standard. Separate checks of the fragment from the eventual page integration. If the brief explicitly requires host proof, retain it as unresolved and identify the actual host needed.')
        .$always;
}

function syndamorph_design_review_phase_guidance(): string {
    return ' Decide the reference design now. Rows owned by implementation_qa must remain unverified until compilation and QA; their pending status alone is not grounds to hold a reference design. Never mark them passed, and do not defer or waive an actual blocking design check. You own subjective reference design decisions assigned to Boss: make them from the current visual evidence, and request human direction only if a decision actually needs it.';
}

function syndamorph_design_host_checks(array $specification): array {
    $checks=array();
    foreach($specification['requirements']??array() as $item){
        $kind=$item['check']['kind']??null;
        if(in_array($kind,array('host-heading','host-contrast'),true))$checks[$item['id']]=$kind;
    }
    return $checks;
}

/** Verify a fragment in the configured WordPress Page heading and background context. */
function syndamorph_design_host_accessibility(string $fragment,array $checks,?array $context,array $widths): array {
    $receipt=array('status'=>'pending','fragmentSha256'=>hash('sha256',$fragment),'target'=>$context,'checks'=>array());
    if(!$checks||$context===null)return $receipt;
    $level=$context['pageTitleLevel'];
    $html='<html lang="'.esc_attr(get_bloginfo('language')).'"><head><style>'.wp_get_global_stylesheet().
        '</style></head><body class="page" style="background-color:'.$context['globalBackground'].'"><div class="wp-site-blocks"><main>'.
        '<h'.$level.' class="wp-block-post-title" data-sm-host-title>Page title</h'.$level.'>'.
        '<div class="entry-content wp-block-post-content" data-sm-host-target>'.$fragment.'</div></main></div></body></html>';
    $evidence=syndamorph_collab_inspect($html,$widths,$build,'page-fold');
    if(is_wp_error($evidence)){
        $receipt['inspection']=syndamorph_inspection_diagnostic($evidence);
        return $receipt;
    }
    foreach($checks as $id=>$kind){
        $check=array('id'=>$id,'kind'=>$kind,'status'=>'verified','views'=>array());
        foreach($evidence as $sample){
            $host=$sample['snapshot']['hostAccessibility']??array();
            $state='uncertain';
            if($kind==='host-heading'&&($host['titleLevel']??null)===$level&&is_array($host['levels']??null)){
                $depth=$level;$valid=(bool)$host['levels'];
                foreach($host['levels'] as $next){
                    $valid=$valid&&is_int($next)&&$next>$level&&$next<=$depth+1;
                    $depth=$next;
                }
                $state=$valid?'verified':'failed';
            }elseif($kind==='host-contrast'&&($host['textRuns']??0)>0&&($host['unresolved']??null)===0&&
                is_numeric($host['minContrast']??null))$state=$host['minContrast']>=4.5?'verified':'failed';
            if($state!=='verified'&&$check['status']!=='failed')$check['status']=$state;
            $check['views'][]=array('width'=>$sample['width'],'status'=>$state,'evidence'=>$host);
        }
        $receipt['checks'][$id]=$check;
    }
    $statuses=array_column($receipt['checks'],'status');
    $receipt['status']=in_array('failed',$statuses,true)?'failed':(in_array('uncertain',$statuses,true)?'pending':'passed');
    return $receipt;
}

function syndamorph_design_host_acceptance(array $result,string $checksum): bool {
    $required=syndamorph_design_host_checks($result['designApproval']['productionSpecification']??array());
    if(!$required)return true;
    $receipt=$result['quality']['hostAccessibility']??null;
    $context=syndamorph_design_wordpress_page_context();
    $widths=$result['quality']['viewportWidths']??array();
    if(($receipt['status']??null)!=='passed'||($receipt['artifactSha256']??null)!==$checksum||
        ($receipt['fragmentSha256']??null)!==hash('sha256',$result['artifact']['preview']??'')||
        $context===null||($receipt['target']??null)!==$context||!$widths)return false;
    foreach($required as $id=>$kind){
        $check=$receipt['checks'][$id]??null;
        if(($check['kind']??null)!==$kind||($check['status']??null)!=='verified'||
            array_column($check['views']??array(),'width')!==$widths||
            array_unique(array_column($check['views']??array(),'status'))!==array('verified'))return false;
    }
    return true;
}

function syndamorph_design_focus_check(array $snapshot,string $selector): string {
    if(!is_array($snapshot['keyboardFocus']??null))return 'uncertain';
    $elements=$snapshot['elements']??array();
    $matches=array_filter($elements,static fn($el)=>syndamorph_inspection_surgery_matches($el,$selector));
    $complete=($snapshot['elementCount']??null)===count($elements);
    if(!$matches)return $complete?'failed':'uncertain';
    foreach($matches as $el)
        if(($el['visible']??null)===false||($el['keyboardReachable']??null)===false)return 'failed';
    [$observed,$identified]=syndamorph_evidence_keyboard($snapshot['keyboardFocus'],$elements,$matches,true);
    foreach($observed as $proof){
        if(($proof['focusVisible']??null)===false||($proof['indicatorVisible']??null)===false)return 'failed';
        if(($proof['focusVisible']??null)!==true||($proof['indicatorVisible']??null)!==true)return 'uncertain';
    }
    if(!$complete||!$identified)return 'uncertain';
    return count($observed)===count($matches)?'verified':'failed';
}

/** Compare computed pixel measurements across viewports, never guessed target values. */
function syndamorph_design_style_increase(array $check,array $samples): array {
    $result=array('status'=>'uncertain','evidence'=>array(),'owner'=>'browser');
    $check=syndamorph_design_check_contract($check);
    if($check===null)return $result;
    $views=array_column($samples,null,'width');
    $measurements=array();$positions=array();$missing=false;
    foreach($check['widths'] as $width){
        $snapshot=$views[$width]['snapshot']??array();
        $elements=$snapshot['elements']??null;
        $value=null;
        if(is_array($elements)&&isset($snapshot['elementCount'])&&$snapshot['elementCount']===count($elements)){
            $matching=array_filter($elements,static fn($element)=>
                syndamorph_design_matches($element,$check['selector'])&&
                (!isset($check['literal'])||
                 (empty($element['checkTextTruncated'])&&
                  ($element['checkText']??$element['normalizedText']??null)===$check['literal'])));
            if(count($matching)===1){
                $computed=syndamorph_design_style_value(reset($matching)['styles']??array(),$check['field']);
                if(is_string($computed)&&preg_match('/^(\d+(?:\.\d+)?)px$/D',$computed,$m))
                    $value=(float)$m[1];
            }elseif(!$matching&&!isset($check['literal']))$missing=true;
        }
        $measurements[]=$value;
        $positions[]=$value===null?null:array_key_first($matching);
        $result['evidence'][]=array('id'=>'view-'.$width,'status'=>$value===null?'uncertain':'verified','observedPx'=>$value);
    }
    if($missing)$result['status']='failed';
    elseif($measurements[0]!==null&&$measurements[1]!==null&&$positions[0]===$positions[1])
        $result['status']=$measurements[1]>$measurements[0]&&
            (!isset($check['value'])||$measurements[0]>=$check['value'])?'verified':'failed';
    return $result;
}

function syndamorph_design_run_check(array $check,array $samples): array {
    $kind=$check['kind']??null;
    $contract=is_string($kind)?(syndamorph_verification_contract()[$kind]??null):null;
    if($contract===null||!in_array($check['operator']??$contract['default']??null,$contract['operators'],true))
        return array('status'=>'uncertain','evidence'=>array(),'owner'=>'browser','reason'=>'unsupported_verification_operator');
    $operator=$check['operator']??$contract['default'];
    if($kind==='style'&&$operator==='increases')return syndamorph_design_style_increase($check,$samples);
    $textMatches=static fn(string $text):bool=>$operator==='exact'?$text===$check['value']:str_contains($text,$check['value']);
    $widths=$check['widths']??array_column($samples,'width');
    $views=array_column($samples,null,'width');
    $status='verified';
    $evidence=array();
    foreach($widths as $width){
        $snapshot=$views[$width]['snapshot']??null;
        $outcome='uncertain';
        if($check['kind']==='keyboard-focus'&&is_array($snapshot)){
            $outcome=syndamorph_design_focus_check($snapshot,$check['selector']);
        }elseif($check['kind']==='text'&&!isset($check['selector'])&&is_string($snapshot['copy']??null)){
            $outcome=$textMatches($snapshot['copy'])?'verified':'failed';
        }elseif(isset($check['selector'])){
            $elements=$snapshot['elements']??array();
            if(is_array($snapshot)&&array_key_exists('elements',$snapshot)&&(!$elements||array_key_exists('visible',$elements[0]))){
                $matching=array_values(array_filter($elements,
                    static fn($element)=>syndamorph_design_matches($element,$check['selector'])||
                        // Compiler node identities are not DOM ids. For native links
                        // only, match the independently measured anchor's node.
                        ($check['kind']==='link'&&str_starts_with($check['selector'],'#')&&
                         ($element['tag']??null)==='A'&&
                         ($element['node']??null)===substr($check['selector'],1)&&
                         ($element['id']??'')==='')));
                $complete=($snapshot['elementCount']??count($elements))===count($elements);
                if($check['kind']==='text'){
                    $outcome=$complete?'failed':'uncertain';
                    foreach($matching as $element){
                        $text=$element['checkText']??$element['normalizedText']??null;
                        if(is_string($text)&&$textMatches($text)&&($operator!=='exact'||empty($element['checkTextTruncated']))){
                            $outcome='verified';break;
                        }
                        if(!is_string($text)||($element['checkTextTruncated']??($text===''||strlen($text)>=250)))
                            $outcome='uncertain';
                    }
                }elseif($check['kind']==='element'){
                    $outcome=$operator==='count'?
                        (count($matching)>$check['value']?'failed':($complete?(count($matching)===$check['value']?'verified':'failed'):'uncertain')):
                        ($matching?'verified':'failed');
                }
                elseif($check['kind']==='element-absent')$outcome=$matching?'failed':($complete?'verified':'uncertain');
                elseif($check['kind']==='link'){
                    $verified=array_filter($matching,static fn($element)=>($element['tag']??null)==='A'&&
                        syndamorph_verification_link_matches($element['href']??null,$check)&&!empty($element['keyboardReachable'])&&
                        empty($element['clipped'])&&empty($element['unnamedControl'])&&($element['accessibility']['attributes']['aria-hidden']??null)!=='true');
                    $outcome=$verified?'verified':'failed';
                }elseif($check['kind']==='center'){
                    $outcome=$matching?'verified':'failed';
                    foreach($matching as $element){
                        $rect=$element['rect']??null;
                        if(!is_array($rect)||count($rect)!==4){
                            if($outcome!=='failed')$outcome='uncertain';
                        }elseif(abs($rect[0]+$rect[2]/2-$width/2)>2)$outcome='failed';
                    }
                }else{
                    $expected=syndamorph_design_computed_value($check['field'],$check['value']);
                    if(isset($check['literal'])){
                        $matching=array_values(array_filter($matching,static fn($element)=>
                            ($element['checkText']??$element['normalizedText']??null)===$check['literal']));
                        $outcome=!$complete?'uncertain':(count($matching)===1?
                            (syndamorph_design_style_value($matching[0]['styles']??array(),$check['field'])===$expected?'verified':'failed'):'failed');
                    }else $outcome=$matching&&count(array_filter($matching,
                        static fn($element)=>syndamorph_design_style_value($element['styles']??array(),$check['field'])===$expected))===count($matching)
                        ?'verified':'failed';
                }
                if(!$complete&&$outcome==='failed'&&!$matching)$outcome='uncertain';
            }
        }
        $evidence[]=array('id'=>'view-'.$width,'status'=>$outcome);
        if($outcome==='failed'||($outcome==='uncertain'&&$status!=='failed'))$status=$outcome;
    }
    return array('status'=>$widths?$status:'uncertain','evidence'=>$evidence,'owner'=>'browser');
}

function syndamorph_design_requirements(array $specification,array $samples,array $facts,array $approval,
    array $extraEvidence,array $hostChecks=array(),array $interactionChecks=array()): array {
    if($specification['format']!=='structured')return array('checks'=>array(),'blocking'=>array());
    $reported=array();
    foreach((array)($approval['requirementChecks']??array()) as $row){
        if(!is_array($row)||!is_string($row['id']??null))continue;
        $reported[$row['id']]=array_key_exists($row['id'],$reported)?null:$row;
    }
    $available=array_fill_keys(array_merge($extraEvidence,syndamorph_evidence_ids($facts)),true);
    $checks=array();
    $blocking=array();
    $implementationProof=array();
    foreach($specification['interactions']??array() as $interaction)
        foreach($interaction['proof']??array() as $proof)$implementationProof[$proof['requirementId']]=$proof['check'];
    foreach($specification['requirements'] as $requirement){
        $id=$requirement['id'];
        $result=array('id'=>$id,'dimension'=>$requirement['dimension'],'owner'=>'boss',
            'status'=>'uncertain','evidence'=>array());
        if(isset($interactionChecks[$id])){
            $result=array_replace($result,$interactionChecks[$id]);
        }elseif(isset($implementationProof[$id])||in_array($requirement['dimension'],array('functional','implementation'),true)){
            $result['owner']='implementation_qa';
            $result['reason']='Requires independent implementation evidence.';
            if(isset($implementationProof[$id]))$result['check']=$implementationProof[$id];
            $checks[]=$result;
            continue;
        }elseif(in_array($requirement['check']['kind']??null,array('host-heading','host-contrast'),true)){
            $result['owner']='browser';
            $result['status']=$hostChecks[$id]['status']??'uncertain';
            $result['evidence']=$hostChecks[$id]['views']??array();
        }elseif(isset($requirement['check'])){
            $result=array_replace($result,syndamorph_design_run_check($requirement['check'],$samples));
        }else{
            $claim=$reported[$id]??array();
            $state=$claim['status']??null;
            $evidence=array_values(array_filter((array)($claim['evidence']??array()),
                static fn($key)=>is_string($key)&&isset($available[$key])));
            if($state==='not_applicable'&&$requirement['basis']==='standard'&&
                is_string($claim['reason']??null)&&trim($claim['reason'])!==''){
                $result['status']=$state;
                $result['reason']=mb_substr(trim($claim['reason']),0,160);
            }elseif(in_array($state,array('verified','failed'),true)&&$evidence){
                $result['status']=$state;
                $result['evidence']=array_slice(array_unique($evidence),0,6);
            }
        }
        if(in_array($result['status'],array('failed','uncertain'),true))$blocking[]=$id;
        $checks[]=$result;
    }
    return array('checks'=>$checks,'blocking'=>$blocking);
}
