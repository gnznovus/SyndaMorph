<?php
/** Independent native acceptance receipts for standard standalone-section criteria. */
if(!defined('ABSPATH'))exit;

function syndamorph_native_acceptance_elements(array $sample,string $tag): array {
    return array_values(array_filter($sample['snapshot']['elements']??array(),
        static fn($el)=>($el['tag']??null)===$tag&&($el['visible']??false)===true));
}

function syndamorph_native_acceptance_contrast(string $foreground,string $background): ?float {
    $parse=static function(string $color): ?array {
        if(!preg_match('/^rgb\(\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3})\s*\)$/D',$color,$m))return null;
        $values=array_map('intval',array_slice($m,1));
        return max($values)<=255?$values:null;
    };
    $a=$parse($foreground);$b=$parse($background);
    if(!$a||!$b)return null;
    $luminance=static function(array $rgb):float {
        $parts=array_map(static function(int $c):float {
            $c/=255;
            return $c<=0.04045?$c/12.92:(($c+0.055)/1.055)**2.4;
        },$rgb);
        return 0.2126*$parts[0]+0.7152*$parts[1]+0.0722*$parts[2];
    };
    $a=$luminance($a);$b=$luminance($b);
    return (max($a,$b)+0.05)/(min($a,$b)+0.05);
}

/**
 * Computed backgroundColor is transparent for CSS gradients. Measure both
 * gradient endpoints and take the lowest contrast, never treat transparent
 * as a painted black or white background.
 */
function syndamorph_native_acceptance_backgrounds(array $element): array {
    $styles=$element['styles']??array();
    $image=(string)($styles['backgroundImage']??'none');
    if($image!=='none'){
        if(!preg_match('/^linear-gradient\\(\\s*(?:[a-z -]+|[0-9.]+deg)?\\s*,?\\s*rgb\\(\\s*\\d{1,3},\\s*\\d{1,3},\\s*\\d{1,3}\\s*\\)\\s*,\\s*rgb\\(\\s*\\d{1,3},\\s*\\d{1,3},\\s*\\d{1,3}\\s*\\)\\s*\\)$/D',$image))return array();
        preg_match_all('/rgb\\(\\s*\\d{1,3},\\s*\\d{1,3},\\s*\\d{1,3}\\s*\\)/',$image,$colors);
        return $colors[0]??array();
    }
    $color=(string)($styles['backgroundColor']??'');
    return str_starts_with($color,'rgb(')?array($color):array();
}

function syndamorph_native_acceptance_contrast_on(array $element,array $backgrounds): ?float {
    if(!$backgrounds)return null;
    $ratios=array_map(static fn($bg)=>syndamorph_native_acceptance_contrast(
        (string)($element['styles']['color']??''),$bg),$backgrounds);
    return in_array(null,$ratios,true)?null:min($ratios);
}

/** Verify the root selector or root namespace in the approved reference style. */
function syndamorph_native_reference_style_scope(string $reference): ?bool {
    if(preg_match_all('~<style\b[^>]*>(.*?)</style\s*>~is',$reference,$styles)!==1)
        return false;
    if(!class_exists('WP_HTML_Tag_Processor'))return null;
    $html=new WP_HTML_Tag_Processor($reference);
    do { if(!$html->next_tag())return null; } while($html->get_tag()==='STYLE');
    $rootId=$html->get_attribute('id');
    $classes=preg_split('/\s+/',trim((string)$html->get_attribute('class')),-1,PREG_SPLIT_NO_EMPTY);
    $anchors=array_map(static fn($class)=>'\.'.preg_quote($class,'~').'(?:__[\w-]+|--[\w-]+)?',$classes);
    if(is_string($rootId)&&$rootId!=='')$anchors[]='#'.preg_quote($rootId,'~');
    if(!$anchors)return null;
    $style=preg_replace('~/\*.*?\*/~s','',$styles[1][0]);
    if(!preg_match_all('~(?:^|(?<=[{}]))\s*([^{}]+?)\s*\{~',$style,$rules))return null;
    $uncertain=false;$count=0;
    foreach($rules[1] as $rule){
        if(preg_match('/^@(media|supports|container|layer)\b/i',$rule))continue;
        if(str_starts_with($rule,'@')||str_contains($rule,'(')){$uncertain=true;continue;}
        foreach(explode(',',$rule) as $selector){
            $selector=trim($selector);
            if(preg_match('~^(?:[a-z][a-z0-9-]*)?(?:'.implode('|',$anchors).')(?![\w-])~i',$selector)&&
                strpbrk($selector,'+~')===false){$count++;continue;}
            if(preg_match('/^(?:html|body|:root|\*)(?:[.:#\[]|\s*$)/i',$selector))return false;
            $uncertain=true;
        }
    }
    return $count>0&&!$uncertain?true:null;
}

/**
 * Structural proof for the explicit standard root-name obligation. Scope is
 * the sole approved top-level section, never a guessed native node ID.
 */
function syndamorph_native_root_name_receipt(array $requirement,array $context): ?array {
    if(($requirement['dimension']??null)!=='implementation'||($requirement['basis']??null)!=='standard'||
        isset($requirement['check'])||
        ($requirement['requirement']??null)!=='Native plan root section accessible name matches its visible H2.'||
        ($requirement['acceptance']??null)!=='If delivered as a native plan, the root section ariaLabel exactly equals the visible H2 text.')
        return null;

    $sections=$context['approvedSections']??null;
    $roots=is_array($sections)?array_values(array_filter($sections,
        static fn($section)=>is_array($section)&&array_key_exists('parent',$section)&&$section['parent']===null)):array();
    $target=$requirement['target']??null;
    $scoped=count($roots)===1&&is_string($target)&&$target!==''&&($roots[0]['id']??null)===$target;
    $artifact=$context['artifact']??array();
    $content=$artifact['content']??null;
    if(!is_string($content)||$content==='')return null;
    $sha=hash('sha256',$content);
    $blocks=array_values(array_filter(parse_blocks($content),static fn($block)=>$block['blockName']!==null||
        trim((string)($block['innerHTML']??''))!==''));
    $group=count($blocks)===1?$blocks[0]:array();
    $hidden=static function(WP_HTML_Tag_Processor $tag):bool{
        return $tag->get_attribute('hidden')!==null||strtolower((string)$tag->get_attribute('aria-hidden'))==='true'||
            preg_match('/(?:^|\s)sm-view-/',(string)$tag->get_attribute('class'))===1||
            preg_match('/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*(?:hidden|collapse))\b/i',
                (string)$tag->get_attribute('style'))===1;
    };
    $root=new WP_HTML_Tag_Processor($group['innerHTML']??'');
    $section=($group['blockName']??null)==='core/group'&&($group['attrs']['tagName']??null)==='section'&&
        $root->next_tag()&&$root->get_tag()==='SECTION'&&!$hidden($root)&&$root->get_attribute('aria-labelledby')===null;
    $label=$section?$root->get_attribute('aria-label'):null;
    $headings=array();
    $scan=static function(array $node,bool $ancestorHidden=false)use(&$scan,&$headings,$hidden):void{
        $tag=new WP_HTML_Tag_Processor($node['innerHTML']??'');
        $hasTag=$tag->next_tag();
        $isHidden=$ancestorHidden||($hasTag&&$hidden($tag));
        if(($node['blockName']??null)==='core/heading'&&$hasTag&&$tag->get_tag()==='H2')
            $headings[]=$isHidden?null:syndamorph_evidence_text(html_entity_decode(
                wp_strip_all_tags(preg_replace('/<br\s*\/?>/i',' ',$node['innerHTML'])),ENT_QUOTES|ENT_HTML5,'UTF-8'));
        foreach($node['innerBlocks']??array() as $child)$scan($child,$isHidden);
    };
    $scan($group);
    $sectionsInMarkup=0;
    $html=new WP_HTML_Tag_Processor($content);
    while($html->next_tag('SECTION'))++$sectionsInMarkup;
    $labelMatches=$section&&$sectionsInMarkup===1&&is_string($label)&&$label!==''&&
        ($group['attrs']['ariaLabel']??null)===$label&&count($headings)===1&&$headings[0]!==null&&
        $headings[0]!==''&&syndamorph_evidence_text($label)===$headings[0];
    $checks=$artifact['checks']??array();
    $native=($checks['native_blocks_only']??false)===true&&($checks['valid_plan']??false)===true&&
        ($checks['no_active_markup']??false)===true;
    $editor=$context['editor']??null;
    $bound=is_array($editor)&&($editor['contentSha256']??null)===$sha;
    $status=!$scoped||!$labelMatches||!$native||($bound&&($editor['passed']??null)===false)?'failed':
        ($bound&&($editor['passed']??null)===true?'verified':'pending');
    return array('status'=>$status,'owner'=>'implementation_qa',
        'dependencies'=>array('compiled_native','wordpress_editor'),
        'reason'=>!$scoped?'root_section_scope_unbound':(!$labelMatches?'section_label_does_not_match_unique_visible_h2':
            ($status==='pending'?'registered_editor_receipt_required':'root_section_accessible_name')),
        'evidence'=>array('contentSha256'=>$sha,'approvedSection'=>$scoped?$target:null,
            'sectionLabelMatchesH2'=>$labelMatches,'editorBlockCount'=>$bound?($editor['blockCount']??null):null));
}

/**
 * Split the standard standalone fragment exclusion from actual host integration.
 * A host-owned row is not proof of the host document, and never replaces an
 * explicit brief or executable host check.
 */
function syndamorph_native_fragment_host_receipt(array $requirement,array $context): ?array {
    if(($requirement['dimension']??null)!=='implementation'||($requirement['basis']??null)!=='standard'||
        isset($requirement['check'])||
        ($requirement['requirement']??null)!=='Host owns document language, title, metadata, viewport, page H1 and page-level structured data.'||
        ($requirement['acceptance']??null)!=='The fragment contains none of these. Page-level proof stays unresolved until the host integration is checked.')
        return null;

    $sections=$context['approvedSections']??array();
    $roots=array_values(array_filter($sections,
        static fn($section)=>is_array($section)&&array_key_exists('parent',$section)&&$section['parent']===null));
    $target=$requirement['target']??null;
    $scoped=is_string($target)&&$target!==''&&count($roots)===1&&($roots[0]['id']??null)===$target;
    $artifact=$context['artifact']??array();
    $content=$artifact['content']??null;
    if(!is_string($content)||$content==='')return null;
    $sha=hash('sha256',$content);
    $blocks=array_values(array_filter(parse_blocks($content),static fn($block)=>$block['blockName']!==null||
        trim((string)($block['innerHTML']??''))!==''));
    $root=count($blocks)===1?$blocks[0]:array();
    $opening=new WP_HTML_Tag_Processor($root['innerHTML']??'');
    $section=($root['blockName']??null)==='core/group'&&($root['attrs']['tagName']??null)==='section'&&
        $opening->next_tag()&&$opening->get_tag()==='SECTION';
    $native=($artifact['checks']['native_blocks_only']??false)===true&&
        ($artifact['checks']['valid_plan']??false)===true&&($artifact['checks']['no_active_markup']??false)===true;

    $scan=new WP_HTML_Tag_Processor($content);
    $excluded=preg_match('~<!doctype\b~i',$content)===0;
    while($excluded&&$scan->next_tag()){
        $tag=$scan->get_tag();
        $type=strtolower(trim((string)$scan->get_attribute('type')));
        $excluded=!in_array($tag,array('HTML','HEAD','BODY','H1','TITLE','META','BASE','LINK'),true)&&
            ($tag!=='SCRIPT'||!str_starts_with($type,'application/ld+json'))&&
            $scan->get_attribute('itemscope')===null&&$scan->get_attribute('typeof')===null;
    }

    $editor=$context['editor']??null;
    $bound=is_array($editor)&&($editor['contentSha256']??null)===$sha;
    $passed=$bound&&($editor['passed']??null)===true;
    $status=!$scoped||!$section||!$native||!$excluded||($bound&&($editor['passed']??null)===false)?'failed':
        ($passed?'host_owned':'pending');
    return array('status'=>$status,'owner'=>$status==='host_owned'?'host':'implementation_qa',
        'dependencies'=>array('compiled_native','wordpress_editor'),
        'reason'=>!$scoped?'fragment_host_scope_unbound':(!$excluded?'component_injects_host_document_markup':
            (!$section||!$native?'standalone_native_section_required':
            ($status==='host_owned'?'fragment_exclusion_verified_host_integration_unverified':
            ($status==='failed'?'registered_editor_invalid':'registered_editor_receipt_required')))),
        'evidence'=>array('contentSha256'=>$sha,'approvedSection'=>$scoped?$target:null,
            'fragmentExclusionVerified'=>$status==='host_owned','hostIntegrationStatus'=>'unverified'));
}

/**
 * Evaluate component obligations in an approved work order against the exact
 * compiled output. This does not assert validity of an enclosing host page.
 */
function syndamorph_native_component_receipt(array $requirement,array $context): ?array {
    $rootName=syndamorph_native_root_name_receipt($requirement,$context);
    if($rootName!==null)return $rootName;
    $hostExclusion=syndamorph_native_fragment_host_receipt($requirement,$context);
    if($hostExclusion!==null)return $hostExclusion;
    $dimension=$requirement['dimension']??null;
    if(!in_array($dimension,array('implementation','accessibility'),true))return null;
    $text=strtolower((string)($requirement['requirement']??'').' '.(string)($requirement['acceptance']??''));
    $artifact=$context['artifact']??array();
    $content=$artifact['content']??null;
    if(!is_string($content)||$content==='')return null;
    // Recognize this bounded compound criterion independently of the model's
    // chosen requirement ID. Both the label and the native link need proof.
    $semanticAcceptance=trim((string)($requirement['acceptance']??''));
    if(($requirement['basis']??null)==='standard'&&
        preg_match('/^Root is a section label(?:l)?ed by its H2; the CTA is a native link, not a styled non-interactive element\.$/iD',$semanticAcceptance)===1){
        $editor=$context['editor']??null;
        $editorBound=is_array($editor)&&($editor['contentSha256']??null)===hash('sha256',$content);
        $roots=array_values(array_filter(parse_blocks($content),static fn($block)=>$block['blockName']!==null||
            trim((string)($block['innerHTML']??''))!==''));
        $root=count($roots)===1?$roots[0]:array();
        $group=new WP_HTML_Tag_Processor($root['innerHTML']??'');
        $section=($root['blockName']??null)==='core/group'&&$group->next_tag()&&$group->get_tag()==='SECTION';
        $label=$section?$group->get_attribute('aria-label'):null;
        $headings=array();$buttons=array();
        $walk=static function(array $block)use(&$walk,&$headings,&$buttons):void{
            $kind=$block['blockName']??null;
            if($kind==='core/heading'){
                $tag=new WP_HTML_Tag_Processor($block['innerHTML']);
                if($tag->next_tag()&&$tag->get_tag()==='H2')$headings[]=syndamorph_evidence_text(
                    html_entity_decode(wp_strip_all_tags($block['innerHTML']),ENT_QUOTES|ENT_HTML5,'UTF-8'));
            }elseif($kind==='core/button'){
                $tag=new WP_HTML_Tag_Processor($block['innerHTML']);
                $href=$tag->next_tag(array('tag_name'=>'A'))?$tag->get_attribute('href'):null;
                $buttons[]=is_string($href)&&trim($href)!=='';
            }
            foreach($block['innerBlocks']??array() as $child)$walk($child);
        };
        $walk($root);
        $labelled=$section&&is_string($label)&&count($headings)===1&&$headings[0]!==''&&
            syndamorph_evidence_text($label)===$headings[0];
        $nativeLink=$buttons===array(true);
        $native=($artifact['checks']['native_blocks_only']??false)===true&&($artifact['checks']['valid_plan']??false)===true;
        $status=!$labelled||!$nativeLink||!$native||($editorBound&&($editor['passed']??null)===false)?'failed':
            (($editorBound&&($editor['passed']??null)===true)?'verified':'pending');
        return array('status'=>$status,'owner'=>'implementation_qa','dependencies'=>array('compiled_native','wordpress_editor'),
            'reason'=>$status==='pending'?'registered_editor_receipt_required':'labelled_section_and_native_cta_link',
            'evidence'=>array('sectionLabelMatchesH2'=>$labelled,'nativeCtaHasAnchor'=>$nativeLink,
                'editorBlockCount'=>$editorBound?($editor['blockCount']??null):null));
    }
    // An authored stylesheet belongs to the reference, not to native block markup.
    if(($requirement['basis']??null)==='standard'&&$dimension==='implementation'&&empty($requirement['check'])&&
        ($requirement['requirement']??null)==='One independently embeddable semantic section with a single scoped style element and no document wrapper.'&&
        $semanticAcceptance==='Artifact is one section element with no html, head, body, title or meta tags; a single scoped style element is allowed in the HTML reference only.'){
        $roots=array_values(array_filter(parse_blocks($content),static fn($block)=>$block['blockName']!==null||
            trim((string)($block['innerHTML']??''))!==''));
        $root=count($roots)===1?$roots[0]:array();
        $tag=new WP_HTML_Tag_Processor($root['innerHTML']??'');
        $section=($root['blockName']??null)==='core/group'&&($root['attrs']['tagName']??null)==='section'&&
            $tag->next_tag()&&$tag->get_tag()==='SECTION';
        $scan=new WP_HTML_Tag_Processor($content);
        $sections=0;
        while($scan->next_tag(array('tag_name'=>'SECTION')))++$sections;
        $nativeSafe=($artifact['checks']['native_blocks_only']??false)===true&&
            ($artifact['checks']['valid_plan']??false)===true&&($artifact['checks']['no_active_markup']??false)===true;
        $noWrappers=preg_match('~<!doctype\b|<\s*/?\s*(?:html|head|body|title|meta|base|style)\b~i',$content)===0;
        $reference=$context['referenceHtml']??null;
        $scoped=is_string($reference)&&$reference!==''?syndamorph_native_reference_style_scope($reference):null;
        $editor=$context['editor']??null;
        $bound=is_array($editor)&&($editor['contentSha256']??null)===hash('sha256',$content);
        $ok=$section&&$sections===1&&$noWrappers&&$nativeSafe;
        $status=!$ok||$scoped===false||($bound&&($editor['passed']??null)===false)?'failed':
            ($scoped===true&&$bound&&($editor['passed']??null)===true?'verified':'pending');
        return array('status'=>$status,'owner'=>'implementation_qa',
            'dependencies'=>array('compiled_native','wordpress_editor'),
            'reason'=>'single_native_section_and_reference_style_scope',
            'evidence'=>array('contentSha256'=>hash('sha256',$content),'sectionCount'=>$sections,
                'sectionRoot'=>$section,'noDocumentWrappersOrStyle'=>$noWrappers,'referenceStyleScoped'=>$scoped,
                'editorBlockCount'=>$bound?($editor['blockCount']??null):null));
    }
    $hostRole=($requirement['target']??null)==='page'&&($requirement['basis']??null)==='standard'&&empty($requirement['check'])&&
        (bool)preg_match('/\b(?:belong(?:s)? to the host|host (?:page )?owns|host responsibility)\b/',$text)&&
        (bool)preg_match('/\b(?:document language|title|viewport|page h1|structured data)\b/',$text);
    $documentMarkup=preg_match('~<!doctype\b|<\s*/?\s*(?:html|head|body|title|meta|base)\b~i',$content)===1;
    if($hostRole){
        $injectsHostMarkup=$documentMarkup||preg_match('~<\s*(?:h1\b|script\b[^>]*\bapplication/ld\+json)~i',$content)===1;
        return array('status'=>$injectsHostMarkup?'failed':'host_owned','owner'=>'host',
            'reason'=>$injectsHostMarkup?'component_injects_host_document_markup':'host_document_obligations_deferred',
            'evidence'=>array('scope'=>'standalone_component','componentObligationPassed'=>!$injectsHostMarkup));
    }
    if($dimension!=='implementation')return null;
    $externalConstraint=str_contains($text,'external assets')||str_contains($text,'remote urls')||
        preg_match('/\bno external (?:images|fonts|scripts|iframes|resources|dependencies)\b/',$text)===1;
    $nativeScope=str_contains($text,'native blocks')&&str_contains($text,'scoped style')&&
        preg_match('/\bno external\b/',$text)===1;
    if($externalConstraint&&($nativeScope||str_contains($text,'self-contained')||str_contains($text,'independently embeddable'))){
        $reference=$context['referenceHtml']??null;
        $deliveryMarkup=$content.(is_string($reference)?$reference:'');
        $active=preg_match('~<\s*(?:script|iframe|object|embed|form|link)\b|\bon[a-z]+\s*=~i',$deliveryMarkup)===1;
        $external=preg_match('~(?:\b(?:src|srcset|href|poster)\s*=\s*["\']?\s*|url\(\s*["\']?\s*)(?:https?:)?//|@import\b|@font-face\b~i',$deliveryMarkup)===1;
        $documentMarkup=$documentMarkup||preg_match('~<!doctype\b|<\s*/?\s*(?:html|head|body|title|meta|base)\b~i',$deliveryMarkup)===1;
        $styleOk=true;
        if(str_contains($text,'scoped style')){
            if(!$nativeScope)$styleOk=is_string($reference)?syndamorph_native_reference_style_scope($reference):null;
            if(preg_match('~<style\b~i',$content)===1||($artifact['checks']['no_active_markup']??false)!==true)$styleOk=false;
        }
        $noImages=preg_match('/\bno (?:external )?(?:img|images)\b/i',(string)($requirement['acceptance']??''))===1;
        $imagePresent=$noImages&&preg_match('~<\s*img\b~i',$content)===1;
        $status=($documentMarkup||$active||$external||$imagePresent||$styleOk===false)?'failed':($styleOk===true?'verified':'pending');
        return array('status'=>$status,'owner'=>'implementation_qa',
            'reason'=>match($status){
                'verified'=>'component_markup_and_dependency_constraints_verified',
                'failed'=>'component_dependency_or_markup_constraint_failed',
                default=>'reference_style_scope_proof_unavailable',
            },
            'evidence'=>array('documentMarkup'=>$documentMarkup,'activeMarkup'=>$active,
                'externalDependency'=>$external,'referenceStyleConstraintPassed'=>$styleOk));
    }
    if(!str_contains($text,'native')||!preg_match('/\b(?:gutenberg|editor|editability)\b/',$text))return null;
    // Only claim structural criteria described by this verifier. The registered
    // editor receipt verifies editability and is separately bound to the bytes.
    if(!preg_match('/\b(?:root|section group|editable blocks|native blocks|native-block-compatible structure)\b/',$text))return null;
    $plan=$context['plan']['blocks']??array();
    $root=count($plan)===1?$plan[0]:null;
    if(!is_array($root))return array('status'=>'pending','owner'=>'implementation_qa','reason'=>'bound_native_plan_required');
    $count=array();
    $visit=static function(array $node)use(&$visit,&$count):void{
        $kind=$node['type']??'';
        $count[$kind]=($count[$kind]??0)+1;
        if($kind==='heading'&&($node['level']??null)===2)$count['h2']=($count['h2']??0)+1;
        foreach($node['children']??array() as $child)$visit($child);
    };
    $visit($root);
    $structure=($artifact['checks']['native_blocks_only']??false)===true&&($artifact['checks']['valid_plan']??false)===true;
    if(str_contains($text,'root section group'))
        $structure=$structure&&($root['type']??null)==='group'&&($root['tagName']??null)==='section';
    $numbers=array('one'=>1,'single'=>1,'two'=>2,'three'=>3,'four'=>4,'five'=>5,'six'=>6);
    $singleList=preg_match('/\b(?:one|single) h2, (?:a )?paragraph (?:and|&) (?:a )?button\b/',$text)===1;
    foreach(array('h2','paragraph','button') as $kind){
        if(preg_match('/\b'.$kind.'s?\b/',$text)!==1)continue;
        $target=$singleList?1:null;
        if(preg_match('/\b(one|single|two|three|four|five|six|[1-9][0-9]*)\s+(?:editable\s+|native\s+)?'.$kind.'s?\b/',$text,$match))
            $target=$numbers[$match[1]]??(int)$match[1];
        $actual=$count[$kind]??0;
        $structure=$structure&&($target===null?$actual>0:$actual===$target);
    }
    $editor=$context['editor']??null;
    $sha=hash('sha256',$content);
    $editorBound=is_array($editor)&&($editor['contentSha256']??null)===$sha;
    $status=!$structure||($editorBound&&($editor['passed']??null)===false)?'failed':
        (($editorBound&&($editor['passed']??null)===true)?'verified':'pending');
    return array('status'=>$status,'owner'=>'implementation_qa','dependencies'=>array('compiled_native','wordpress_editor'),
        'reason'=>match($status){
            'verified'=>'bound_registered_editor_structure_verified',
            'failed'=>'required_native_structure_or_serialization_failed',
            default=>'registered_editor_receipt_required',
        },
        'evidence'=>array('nativeStructurePassed'=>$structure,'editorBlockCount'=>$editorBound?($editor['blockCount']??null):null));
}

/**
 * Only evaluate supported, inspectable standard criteria. Unknown criteria
 * stay unresolved; these receipts never substitute for actual editor testing.
 */
function syndamorph_native_local_fragment_receipt(array $requirement,array $context): ?array {
    if(($requirement['basis']??null)!=='standard'||($requirement['dimension']??null)!=='implementation'||
        !empty($requirement['check'])||
        ($requirement['requirement']??null)!=='No executable scripts, forms, iframes, external assets or remote URLs.'||
        ($requirement['acceptance']??null)!=='Fragment contains only local markup and CSS; links are local fragments only.')
        return null;
    $artifact=$context['artifact']??array();
    $content=$artifact['content']??null;
    $receipt=array('status'=>'uncertain','owner'=>'native-acceptance');
    if(!is_string($content)||!class_exists('WP_HTML_Tag_Processor')||$content===''||strlen($content)>120000||
        ($artifact['checks']['native_blocks_only']??false)!==true||
        ($artifact['checks']['valid_plan']??false)!==true)return $receipt;
    $receipt['status']='failed';
    if(($artifact['checks']['no_active_markup']??false)!==true)return $receipt;
    $scan=new WP_HTML_Tag_Processor($content);
    // Narrow registered, inline-only fragment vocabulary. Unknown native
    // blocks may require a different proof, not a broader allowlist here.
    $safeTags=array('SECTION','DIV','H1','H2','H3','H4','H5','H6','P','A','SPAN','BR','STRONG','EM','B','I');
    $safeCss=static fn(string $value):bool=>!preg_match('~(?:url\s*\(|@|\\\\|https?:|(?:^|[\s(])//|data:|/\*)~i',$value);
    $count=0;$links=0;
    while($scan->next_tag()){
        if(++$count>160)return array('status'=>'uncertain','owner'=>'native-acceptance');
        $tag=$scan->get_tag();
        if(!in_array($tag,$safeTags,true))return $receipt;
        foreach($scan->get_attribute_names_with_prefix('')??array() as $name){
            if(!in_array($name,array('id','class','style','aria-label','aria-labelledby','href','role'),true))
                return $receipt;
            $value=$scan->get_attribute($name);
            if($name==='style'&&(!is_string($value)||!$safeCss($value)))return $receipt;
            if($name==='href'){
                if($tag!=='A'||!is_string($value)||!str_starts_with($value,'#')||
                    !syndamorph_verification_local_href($value))return $receipt;
                ++$links;
            }
        }
        if($tag==='A'&&$scan->get_attribute('href')===null)return $receipt;
    }
    if(!$count)return array('status'=>'uncertain','owner'=>'native-acceptance');
    return array('status'=>'verified','owner'=>'native-acceptance',
        'contentSha256'=>hash('sha256',$content),'elements'=>$count,'localFragmentLinks'=>$links);
}

function syndamorph_native_acceptance_receipt(array $requirement,array $samples,array $context): ?array {
    $localOnly=syndamorph_native_local_fragment_receipt($requirement,$context);
    if($localOnly!==null)return $localOnly;
    $id=(string)($requirement['id']??'');
    $suffixes=array('semantics','heading','intro','contrast','touch-target','premium-style',
        'font-decision','font','responsive-widths','mobile-stack','fluid-spacing','no-external','native-compat');
    $kind=null;
    foreach($suffixes as $suffix)if(str_ends_with($id,'-'.$suffix)){$kind=$suffix;break;}
    if($kind===null)return null;
    $artifact=$context['artifact']??array();
    $reference=$context['reference']??array();
    $responsive=$context['responsive']??array();
    $visualApproved=($context['visualApproved']??false)===true;
    $checks=array();$details=array();
    foreach($samples as $index=>$sample){
        $width=$sample['width']??null;
        $snapshot=$sample['snapshot']??array();
        $elements=$snapshot['elements']??array();
        $root=$elements[0]??array();
        $headings=syndamorph_native_acceptance_elements($sample,'H2');
        $paragraphs=syndamorph_native_acceptance_elements($sample,'P');
        $links=syndamorph_native_acceptance_elements($sample,'A');
        $ok=null;
        switch($kind){
            case 'semantics':
                $label=$root['accessibility']['attributes']['aria-label']??null;
                $labelled=$root['accessibility']['referencedLabelText']??null;
                $heading=count($headings)===1?($headings[0]['normalizedText']??null):null;
                $ok=($root['tag']??null)==='SECTION'&&is_string($heading)&&
                    $heading!==''&&($label===$heading||$labelled===$heading);
                break;
            case 'heading':
            case 'intro':
                $tag=$kind==='heading'?'H2':'P';
                $native=$kind==='heading'?$headings:$paragraphs;
                $original=isset($reference[$index])?
                    syndamorph_native_acceptance_elements($reference[$index],$tag):array();
                // For a brief requiring an introduction after the heading,
                // a preceding eyebrow is not a second introduction.
                $words=(string)($requirement['requirement']??'').' '.(string)($requirement['acceptance']??'');
                if($kind==='intro'&&($requirement['basis']??null)==='brief'&&
                    preg_match('/\b(?:below|after|follows) (?:the )?(?:headline|heading|h2)\b/i',$words)===1){
                    $afterHeading=static function(array $view):array{
                        if(count(syndamorph_native_acceptance_elements($view,'H2'))!==1)return array();
                        $pastHeading=false;$result=array();
                        foreach($view['snapshot']['elements']??array() as $element){
                            if(($element['visible']??false)!==true)continue;
                            if(($element['tag']??null)==='H2')$pastHeading=true;
                            elseif($pastHeading&&($element['tag']??null)==='P')$result[]=$element;
                        }
                        return $result;
                    };
                    $native=$afterHeading($sample);
                    $original=$afterHeading($reference[$index]??array());
                    if(str_contains(strtolower($words),'one to two sentences')){
                        $sentences=preg_split('/(?<=[.!?])\s+/u',trim((string)($native[0]['normalizedText']??'')),-1,PREG_SPLIT_NO_EMPTY);
                        if(!is_array($sentences)||count($sentences)<1||count($sentences)>2){$ok=false;break;}
                    }
                }
                $ok=count($native)===1&&count($original)===1&&
                    is_string($native[0]['normalizedText']??null)&&
                    ($native[0]['normalizedText']??'')!==''&&
                    $native[0]['normalizedText']===$original[0]['normalizedText'];
                break;
            case 'contrast':
                $sectionBackground=syndamorph_native_acceptance_backgrounds($root);
                $ratios=array();
                foreach($headings as $element){
                    $ratios[]=array('ratio'=>syndamorph_native_acceptance_contrast_on($element,$sectionBackground),
                        'minimum'=>(float)($element['styles']['fontSize']??0)>=24?3.0:4.5);
                }
                foreach($paragraphs as $element){
                    $ratios[]=array('ratio'=>syndamorph_native_acceptance_contrast_on($element,$sectionBackground),
                        'minimum'=>4.5);
                }
                foreach($links as $element){
                    $ratios[]=array('ratio'=>syndamorph_native_acceptance_contrast_on(
                        $element,syndamorph_native_acceptance_backgrounds($element)),'minimum'=>4.5);
                }
                $paragraphCount=count($paragraphs);
                // More than one paragraph is valid (for example an eyebrow and intro).
                // Require a full census from the compiled native fragment, not a sample.
                $completeParagraphs=$paragraphCount===1;
                if($paragraphCount>1&&is_string($artifact['content']??null)&&class_exists('WP_HTML_Tag_Processor')){
                    $markup=new WP_HTML_Tag_Processor($artifact['content']);
                    $count=0;
                    while($markup->next_tag('P'))++$count;
                    $completeParagraphs=$count===$paragraphCount;
                }
                $missing=count($headings)!==1||!$completeParagraphs||count($links)!==1||
                    count($ratios)!==2+$paragraphCount||
                    (bool)array_filter($ratios,static fn($entry)=>$entry['ratio']===null);
                if($missing)$details['missingContrastEvidence'][]=$width;
                $ok=!$missing&&!array_filter($ratios,static fn($entry)=>
                    $entry['ratio']<$entry['minimum']);
                $details['contrastRatios'][$width]=$ratios;
                break;
            case 'touch-target':
                $rect=$links[0]['rect']??null;
                $ok=count($links)===1&&is_array($rect)&&count($rect)===4&&
                    $rect[2]>=24&&$rect[3]>=24;
                break;
            case 'font-decision':
                // No source-approved font preset: require inherited typography
                // and prohibit embedded/remote font declaration in the artifact.
                $content=(string)($artifact['content']??'');
                $ok=$content!==''&&
                    !preg_match('/(?:"fontFamily"\\s*:|font-family\\s*:|@font-face\\b|https?:\\/\\/)/i',$content);
                break;
            case 'font':
                $offlinePolicy=($requirement['basis']??null)==='standard'&&
                    ($requirement['dimension']??null)==='implementation'&&
                    ($requirement['requirement']??null)==='Any selected font family must come from installed presets; no font URLs or embedded font bytes.'&&
                    ($requirement['acceptance']??null)==='Font family is inherited or uses an installedFontPresets entry; no external font requests occur.';
                if($offlinePolicy){
                    $network=$snapshot['fontNetwork']??null;
                    $preview=$artifact['preview']??null;
                    $plan=$context['plan']??null;
                    if(($network['version']??null)!==1||!is_int($network['remoteAttempts']??null)||
                        $network['remoteAttempts']<0||$network['remoteAttempts']>255||
                        !is_string($preview)||!is_array($plan)||!is_array($plan['blocks']??null)||
                        ($artifact['checks']['valid_plan']??null)!==true||
                        ($artifact['checks']['native_blocks_only']??null)!==true)break;
                    if($network['remoteAttempts']>0||
                        preg_match('~(?:@font-face\b|data:(?:font/|application/(?:font|x-font)))~i',$preview)){
                        $ok=false;break;
                    }
                    $presets=syndamorph_production_font_families();
                    $count=0;$selected=array();
                    $collect=static function(array $nodes)use(&$collect,&$count,&$selected):bool{
                        foreach($nodes as $node){
                            if(!is_array($node)||++$count>96)return false;
                            if(isset($node['style']['fontFamily'])){
                                if(!is_string($node['style']['fontFamily']))return false;
                                $selected[$node['style']['fontFamily']]=true;
                            }
                            if(isset($node['children'])&&(!is_array($node['children'])||!$collect($node['children'])))return false;
                        }
                        return true;
                    };
                    if(!$collect($plan['blocks'])||!$count)break;
                    // A compiler-supported system override is not an installed
                    // preset and is not inherited from the host.
                    if(array_diff_key($selected,$presets)){$ok=false;break;}
                    if($selected&&($snapshot['installedFonts']['status']??null)!=='ready')break;
                    $ok=true;break;
                }
                $family=(string)($headings[0]['styles']['fontFamily']??'');
                $bodyFamily=(string)($paragraphs[0]['styles']['fontFamily']??'');
                $preset=(string)($requirement['requirement']??'');
                $font=str_contains(strtolower($preset),'manrope')?'manrope':null;
                // This receipt only proves the named preset. Do not convert
                // other font requirements, such as an offline network policy,
                // into a failed measurement without the evidence they require.
                if($font===null)break;
                $ok=count($headings)===1&&count($paragraphs)===1&&
                    str_starts_with(strtolower($family),$font)&&
                    str_starts_with(strtolower($bodyFamily),$font)&&
                    ($snapshot['installedFonts']['status']??null)==='ready';
                break;
            case 'responsive-widths':
                $ok=($responsive['status']??null)==='passed'&&
                    ($snapshot['overflow']??true)===false&&
                    !array_filter($elements,static fn($el)=>!empty($el['clipped']));
                break;
            case 'mobile-stack':
                if($width!==min(array_column($samples,'width')))continue 2;
                $a=$headings[0]['rect']??null;$b=$paragraphs[0]['rect']??null;$c=$links[0]['rect']??null;
                $ok=is_array($a)&&is_array($b)&&is_array($c)&&
                    ($a[1]+$a[3])<=$b[1]+2&&($b[1]+$b[3])<=$c[1]+2&&
                    ($snapshot['overflow']??true)===false;
                break;
            case 'fluid-spacing':
                $content=(string)($artifact['content']??'');
                $ok=preg_match('/font-size:clamp\\(/i',$content)===1&&
                    preg_match('/padding-(?:top|right|bottom|left):clamp\\(/i',$content)===1&&
                    ($snapshot['overflow']??true)===false;
                break;
            case 'no-external':
                $content=$artifact['content']??null;
                $ok=is_string($content)&&($artifact['checks']['no_active_markup']??false)===true&&
                    preg_match('~(?:https?://|<\s*(?:script|iframe|img|form)\b)~i',$content)!==1;
                break;
            case 'native-compat':
                $ok=($artifact['checks']['native_blocks_only']??false)===true&&
                    ($artifact['checks']['valid_plan']??false)===true;
                break;
            case 'premium-style':
                $ok=$visualApproved&&($responsive['status']??null)==='passed';
                break;
        }
        if($ok!==null)$checks[]=array('width'=>$width,'passed'=>$ok);
    }
    $expected=count($samples);
    if($kind==='mobile-stack')$expected=1;
    if(!$checks||count($checks)!==$expected)$status='uncertain';
    else $status=array_filter($checks,static fn($check)=>!$check['passed'])?'failed':'verified';
    if($kind==='contrast'&&!empty($details['missingContrastEvidence']))$status='uncertain';
    return array('status'=>$status,'owner'=>'native-acceptance','evidence'=>$checks)+$details;
}


/** Evidence for one narrowly defined reference-source standard; not a general CSS validator. */
function syndamorph_reference_token_receipt(array $req,string $reference,array $design): ?array {
    if(($req['basis']??null)!=='standard'||($req['dimension']??null)!=='implementation'||
        !empty($req['check'])||($req['requirement']??null)!=='Maintainable scoped styles with reusable tokens.'||
        ($req['acceptance']??null)!=='Colors, spacing and type sizes use reusable tokens in the scoped style element with no duplicated declarations.')
        return null;
    $sha=hash('sha256',$reference);
    if(($design['artifactSha256']??null)!==$sha||!in_array($req['id'],$design['requirementIds']??array(),true)||
        strlen($reference)>25000||!class_exists('WP_HTML_Tag_Processor')||
        preg_match_all('~<style\s*>([^<>]*)</style\s*>~i',$reference,$style)!==1||
        syndamorph_native_reference_style_scope($reference)!==true)return null;

    $html=new WP_HTML_Tag_Processor($reference);
    if(!$html->next_tag()||$html->get_tag()!=='SECTION')return null;
    $classes=preg_split('/\s+/',trim((string)$html->get_attribute('class')),-1,PREG_SPLIT_NO_EMPTY);
    if(count($classes)!==1||!preg_match('/^[a-z][a-z0-9-]*$/D',$classes[0]))return null;
    $anchor='.'. $classes[0];
    $child='(?:\.[a-z][a-z0-9-]*|\*|[a-z][a-z0-9-]*)';
    $selector='~^'.preg_quote($anchor,'~').'(?: +'.$child.')*(?::(?:hover|focus-visible|:before|:after))?$~D';
    $defs=array();$uses=array();$category=array();$declarations=array();$ruleCount=0;
    $walk=static function(string $css,string $media='')use(&$walk,&$defs,&$uses,&$category,&$declarations,&$ruleCount,$anchor,$selector):bool {
        for($offset=0;$offset<strlen($css);){
            if(preg_match('~\G\s*\z~',$css,$m,0,$offset))break;
            if(!$media&&preg_match('~\G\s*(@media\s*\(\s*(?:min|max)-width\s*:\s*\d+(?:\.\d+)?(?:px|em|rem)\s*\))\s*\{((?:[^{}]|\{[^{}]*\})*)\}~',$css,$m,0,$offset)){
                $offset+=strlen($m[0]);
                if(!$walk($m[2],strtolower(preg_replace('/\s+/','',$m[1]))))return false;
                continue;
            }
            if(!preg_match('~\G\s*([^@{}]+)\{([^{}]+)\}~',$css,$m,0,$offset)||++$ruleCount>64)return false;
            $offset+=strlen($m[0]);
            $selectors=array_values(array_unique(array_map('trim',explode(',',$m[1]))));
            foreach($selectors as $s)if(!preg_match($selector,$s))return false;
            $seen=array();
            foreach(explode(';',$m[2]) as $item){
                if(trim($item)==='')continue;
                if(!preg_match('~^\s*((?:--)?[a-z][a-z0-9-]*)\s*:\s*([a-zA-Z0-9#().,%+*/ -]+?)\s*$~D',$item,$d)||
                    isset($seen[$d[1]])||str_contains($d[2],'/*')||preg_match('/\b(?:url|attr|env)\(/i',$d[2]))return false;
                $seen[$d[1]]=true;
                [$all,$key,$value]=$d;
                if(str_starts_with($key,'--')){
                    // Literal root declarations cannot depend on other custom properties.
                    if($media||$selectors!==array($anchor)||isset($defs[$key])||
                        !preg_match('/^(?:#[a-f0-9]{3,8}|(?:clamp\([0-9a-z.,%+ -]+\)|[0-9.]+(?:rem|em|px|%)?))$/iD',$value))return false;
                    $defs[$key]=$value;
                    continue;
                }
                if(preg_match_all('/var\(\s*(--[a-z][a-z0-9-]*)\s*\)/',$value,$vars)){
                    foreach($vars[1] as $name)$uses[$name]=($uses[$name]??0)+1;
                    if(!$media){
                        $group=match(true){
                            in_array($key,array('color','background','background-color'),true)=>'color',
                            in_array($key,array('padding','margin','gap','margin-top','max-width'),true)=>'spacing',
                            $key==='font-size'=>'type',
                            default=>null
                        };
                        if($group!==null)foreach($vars[1] as $name)$category[$group][$name]=true;
                    }
                }
                foreach($selectors as $s){
                    // Separate responsive overrides are legitimate; duplicate
                    // declarations in the same rule or same base selector/value are not.
                    $fingerprint=$media.'|'.$s.'|'.$key.'|'.preg_replace('/\s+/','',$value);
                    if(isset($declarations[$fingerprint]))return false;
                    $declarations[$fingerprint]=true;
                }
            }
        }
        return true;
    };
    if(!$walk($style[1][0])||!$ruleCount||array_diff_key($uses,$defs)||array_diff_key($defs,$uses)||
        count($category)!==3||!array_filter($uses,static fn($count)=>$count>1))return null;
    foreach($category as $group=>$tokens)foreach($tokens as $token=>$_){
        if(($group==='color')!==str_starts_with($defs[$token],'#'))return null;
    }
    return array('status'=>'verified','dependencies'=>array('reference_source'),
        'scope'=>'approved_reference_only','referenceSha256'=>$sha,'rules'=>$ruleCount,
        'tokenUses'=>$uses,'categories'=>array_map('array_keys',$category));
}
