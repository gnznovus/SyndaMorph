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

/**
 * Only evaluate supported, inspectable standard criteria. Unknown criteria
 * stay unresolved; these receipts never substitute for actual editor testing.
 */
function syndamorph_native_acceptance_receipt(array $requirement,array $samples,array $context): ?array {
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
                $missing=count($headings)!==1||count($paragraphs)!==1||count($links)!==1||
                    count($ratios)!==3||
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
                $family=(string)($headings[0]['styles']['fontFamily']??'');
                $bodyFamily=(string)($paragraphs[0]['styles']['fontFamily']??'');
                $preset=(string)($requirement['requirement']??'');
                $font=str_contains(strtolower($preset),'manrope')?'manrope':null;
                $ok=$font!==null&&count($headings)===1&&count($paragraphs)===1&&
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
