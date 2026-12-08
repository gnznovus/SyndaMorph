<?php
/** Bounded, attributable projections of server-owned production evidence. */
if(!defined('ABSPATH'))exit;
require_once __DIR__.'/production-settings.php';
require_once __DIR__.'/production-inspection-surgery.php';

function syndamorph_evidence_channels(): array {
    return array(
        'dom'=>array('version'=>1,'type'=>'observed_dom','path'=>'elements'),
        'computed'=>array('version'=>1,'type'=>'computed_style','path'=>'elements.styles'),
        'geometry'=>array('version'=>1,'type'=>'measured_geometry','path'=>'elements.rect'),
        'accessibility'=>array('version'=>1,'type'=>'accessibility_audit','path'=>'accessibility'),
        'keyboard'=>array('version'=>1,'type'=>'browser_tab_traversal','path'=>'keyboardFocus'),
        'interaction'=>array('version'=>1,'type'=>'registered_runtime_test','path'=>'interaction'),
        'source'=>array('version'=>1,'type'=>'artifact_source','path'=>'excerpt'),
    );
}

function syndamorph_evidence_identity(?string $artifactSha256=null,?string $rendererBuild=null): array {
    return array('artifactSha256'=>$artifactSha256,'rendererBuild'=>$rendererBuild);
}

function syndamorph_evidence_channel(array $descriptor,string $id,int $width,?int $observed,int $returned,bool $complete): array {
    return $descriptor+array('id'=>$id,'viewport'=>$width,
        'status'=>$observed===null?'unavailable':($complete&&$observed===$returned?'observed':'partial'),
        'coverage'=>array('observed'=>$observed,'returned'=>$returned,'complete'=>$observed!==null&&$complete&&$observed===$returned,
            'truncated'=>$observed!==null&&$observed>$returned));
}

function syndamorph_evidence_dom_rows(array $elements,array $options,int $width): array {
    $review=($options['profile']??'review')==='review';
    $selectors=$options['selectors']??array();
    $query=$options['query']??array();
    $projected=array();$visibleText=array();$matches=array();
    foreach($elements as $index=>$el){
        if(!syndamorph_inspection_surgery_matches_query($el,$query))continue;
        $matches[$index]=$el;
        $style=$el['styles']??array();
        $selected=array_filter($selectors,static fn($selector)=>syndamorph_inspection_surgery_matches($el,$selector));
        $control=in_array($el['tag']??null,array('A','BUTTON','INPUT','SELECT','SUMMARY'),true)||!empty($el['role']);
        $paint=($style['backgroundImage']??'none')!=='none'||isset($style['borderTopWidth'])||
            !in_array($style['backgroundColor']??'',array('','rgba(0, 0, 0, 0)','transparent'),true);
        $text=mb_substr((string)($el['normalizedText']??$el['text']??''),0,syndamorph_production_setting('evidence_text_chars'));
        if($review&&$index!==0&&!$selected&&!$control&&!$paint&&$text==='')continue;
        $visible=($el['visible']??null)===true;
        $fields=$review?array('fontFamily','fontSize','fontWeight','lineHeight','color','backgroundColor',
            'backgroundImage','textAlign','padding','borderTopWidth','borderTopStyle','borderTopColor'):
            syndamorph_inspection_surgery_allowed_fields()['styles'];
        $record=array('id'=>'view-'.$width.'-element-'.$index,'domId'=>$el['id']??null,'text'=>$text,
            'styles'=>array_intersect_key($style,array_flip($fields)))+
            array_intersect_key($el,array_flip(array('tag','node','parent','classes','rect','visible','role','name',
                'href','fragmentTarget','keyboardReachable','clipped','accessibility')));
        if(is_array($record['accessibility']??null)){
            $a=$record['accessibility'];
            $record['accessibility']=array_intersect_key($a,array_flip(
                array('labelledByTruncated','referencedLabelText')));
            if(is_array($a['attributes']??null))$record['accessibility']['attributes']=array_intersect_key(
                $a['attributes'],array_fill_keys(syndamorph_inspection_surgery_allowed_fields()['attributes'],true));
            if(is_array($a['labelledBy']??null))$record['accessibility']['labelledBy']=array_map(
                static fn($label)=>array_intersect_key($label,array('id'=>true,'found'=>true,'text'=>true)),
                array_slice($a['labelledBy'],0,syndamorph_production_setting('tool_matched_elements')));
        }
        if($review){
            if($visible&&$text!=='')$visibleText[]=array_intersect_key($record,array_flip(array('id','text','rect','visible')));
        }else{
            $record['evidenceId']=$record['id'];
            $record['id']=$record['domId']??'';
            $record['layout']=array_intersect_key($style,array_flip(array('display','gap','padding','alignItems','justifyContent','textWrapStyle')));
            $record+=array_intersect_key($style,array_flip(array('fontWeight','fontFamily','fontSize','maxWidth','textTransform',
                'letterSpacing','color','backgroundColor','backgroundImage')));
            $record+=syndamorph_inspection_surgery_fields($el,$query);
        }
        $projected[]=array('priority'=>$selected?0:($visible?($review?($control?1:($index===0||$paint?2:3)):0):4),
            'row'=>$record);
    }
    usort($projected,static fn($a,$b)=>$a['priority']<=>$b['priority']);
    $limit=syndamorph_production_setting($review?'evidence_elements_per_view':'tool_matched_elements');
    return array('elements'=>array_column(array_slice($projected,0,$limit),'row'),
        'visibleTextTail'=>array_slice($visibleText,-syndamorph_production_setting('evidence_visible_tail')),
        'projectedElementCount'=>count($projected),'matches'=>$matches);
}

/** Resolve legacy focus rows using a unique measured DOM identity when available. */
function syndamorph_evidence_keyboard(array $observations,array $elements,array $matches,bool $targeted): array {
    $rows=array();$unmatched=false;
    foreach($observations as $proof){
        if(!is_array($proof)||($proof['keyboardFocused']??null)!==true)continue;
        if($targeted){
            $identities=array_filter($elements,static function($el)use($proof){
                $node=$proof['node']??'';
                $href=$proof['href']??null;
                $tag=$proof['tag']??null;
                if(($tag!==null&&$tag!==($el['tag']??null))||$href!==($el['href']??null))return false;
                if($node!=='')return $node===($el['node']??null);
                $text=mb_substr(trim((string)($el['checkText']??$el['normalizedText']??$el['text']??'')),0,160);
                return $text!==''&&$text===($proof['text']??null);
            });
            if(count($identities)!==1){$unmatched=true;continue;}
            if(!isset($matches[array_key_first($identities)]))continue;
        }
        $rows[]=array_intersect_key($proof,array_flip(array('tag','index','node','href','text','keyboardFocused','focusVisible','indicatorVisible')));
    }
    return array($rows,!$unmatched);
}

function syndamorph_evidence_interaction(array $receipts,int $width): array {
    $observations=array();
    foreach($receipts as $test=>$receipt){
        if(!is_array($receipt))continue;
        foreach($receipt['viewports']??array() as $view){
            if(($view['width']??null)!==$width)continue;
            $fields=array_flip(array('passed','structure','initial','click','clicks','keyboard','indicator',
                'isolation','focusVisible','required','component','nativeStyle','contentMatches','label','href','keyboardProof'));
            $row=array('test'=>$test,'status'=>$view['status']??$receipt['status']??null)+
                array_intersect_key($view+($view['proof']??array()),$fields);
            if(isset($view['checks']))$row['checks']=array_map(static fn($check)=>array_intersect_key($check,$fields),$view['checks']);
            $observations[]=$row;
        }
    }
    return $observations;
}

/** Use the same measured channels in normal reviews, diagnostics, and handoffs. */
function syndamorph_evidence_project(array $samples,array $identity,array $options=array()): array {
    $registry=syndamorph_evidence_channels();
    unset($registry['source']);
    $review=($options['profile']??'review')==='review';
    $query=$options['query']??array();
    if(isset($query['channels']))$registry=array_intersect_key($registry,array_fill_keys($query['channels'],true));
    $targeted=isset($query['selector'])||isset($query['node']);
    $result=array();
    foreach($samples as $sample){
        $width=$sample['width']??null;
        if(!is_int($width)||(isset($query['width'])&&$query['width']!==$width))continue;
        $id='view-'.$width;
        $snapshot=$sample['snapshot']??array();
        $elements=$snapshot['elements']??array();
        $knownCount=$snapshot['elementCount']??null;
        $snapshotComplete=is_int($knownCount)&&$knownCount===count($elements);
        $inputTruncated=is_int($knownCount)&&$knownCount>count($elements);
        $dom=syndamorph_evidence_dom_rows($elements,$options,$width);
        $matchCount=count($dom['matches']);
        $visible=count(array_filter($dom['matches'],static fn($el)=>($el['visible']??null)===true));
        $view=array('id'=>$id,'width'=>$width,'provenance'=>$identity,'overflow'=>$snapshot['overflow']??null,
            'channels'=>array(),'coverage'=>array('snapshotComplete'=>$snapshotComplete,
                'matchedResultsTruncated'=>$dom['projectedElementCount']>count($dom['elements'])));
        if(array_intersect(array('dom','computed','geometry'),array_keys($registry))){
            $view+=array_intersect_key($dom,array('elements'=>true,'visibleTextTail'=>true,'projectedElementCount'=>true));
            if(!$review)$view+=array('matchedElementCount'=>$matchCount,'visibleMatchCount'=>$visible);
            else $view['copySha256']=is_string($snapshot['copy']??null)?hash('sha256',$snapshot['copy']):null;
        }
        foreach($registry as $name=>$descriptor){
            $complete=$snapshotComplete;$observed=null;$returned=0;
            switch($name){
                case 'dom':
                case 'computed':
                case 'geometry':
                    $observed=array_key_exists('elements',$snapshot)?$matchCount:null;
                    $returned=count($dom['elements']);
                    if($name!=='dom'&&$observed!==null){
                        $field=$name==='computed'?'styles':'rect';
                        $returned=count(array_filter($dom['elements'],static fn($el)=>!empty($el[$field])));
                        $complete=$complete&&$returned===count($dom['elements']);
                    }
                    break;
                case 'accessibility':
                    if(!is_array($sample['a11y']??null))break;
                    $issues=array_map(static function($issue){
                        return array_intersect_key($issue,array('id'=>true,'impact'=>true))+array('nodes'=>array_map(
                            static fn($node)=>array_intersect_key($node,array('target'=>true,'summary'=>true)),
                            $issue['nodes']??array()));
                    },array_slice($sample['a11y'],0,syndamorph_production_setting('evidence_a11y_issues')));
                    $observed=count($sample['a11y']);$returned=count($issues);
                    $complete=($sample['a11yTruncated']??null)===false;
                    $view['accessibility']=$issues;$view['accessibilityIssueCount']=$observed;
                    break;
                case 'keyboard':
                    if(!is_array($snapshot['keyboardFocus']??null))break;
                    [$rows,$identified]=syndamorph_evidence_keyboard($snapshot['keyboardFocus'],$elements,$dom['matches'],$targeted);
                    $observed=count($rows);
                    $view['keyboardFocus']=array_slice($rows,0,syndamorph_production_setting('tool_matched_elements'));
                    $returned=count($view['keyboardFocus']);
                    $complete=!$targeted||($snapshotComplete&&$identified);
                    break;
                case 'interaction':
                    $tests=syndamorph_evidence_interaction($options['interaction']??array(),$width);
                    if(!$tests)break;
                    $observed=count($tests);
                    $view['interaction']=array_slice($tests,0,syndamorph_production_setting('tool_matched_elements'));
                    $returned=count($view['interaction']);
                    $complete=!array_filter($tests,static fn($test)=>in_array($test['status'],
                        array('pending','uncertain','infrastructure_blocked'),true));
                    break;
            }
            $view['channels'][$name]=syndamorph_evidence_channel($descriptor,$id.'-'.$name,$width,$observed,$returned,$complete);
            if(in_array($name,array('dom','computed','geometry'),true)||($name==='keyboard'&&$targeted))
                $view['channels'][$name]['coverage']['inputTruncated']=$inputTruncated;
        }
        $result[]=$view;
    }
    return $result;
}

/** Additional context compaction is visible in the same channel contract. */
function syndamorph_evidence_compact_view(array $view,int $elements,bool $metadataOnly=false): array {
    if(isset($view['elements']))$view['elements']=array_slice($view['elements'],0,$elements);
    if(isset($view['coverage'])&&$metadataOnly)$view['coverage']['matchedResultsTruncated']=true;
    foreach($view['channels']??array() as $name=>$channel){
        $available=count($view['elements']??array());
        if($name==='computed'||$name==='geometry'){
            $field=$name==='computed'?'styles':'rect';
            $available=count(array_filter($view['elements']??array(),static fn($el)=>!empty($el[$field])));
        }elseif($name!=='dom'&&!$metadataOnly)continue;
        $coverage=$channel['coverage'];
        $returned=$metadataOnly?0:$available;
        if($returned>=$coverage['returned'])continue;
        $view['channels'][$name]['status']='partial';
        $view['channels'][$name]['coverage']=array_replace($coverage,
            array('returned'=>$returned,'complete'=>false,'truncated'=>true));
        if(isset($view['coverage']))$view['coverage']['matchedResultsTruncated']=true;
    }
    if($metadataOnly)return array_intersect_key($view,array_flip(
        array('id','width','provenance','overflow','matchedElementCount','visibleMatchCount','coverage',
            'accessibilityIssueCount','channels')));
    return $view;
}

/** Reduce large model contexts without changing pinned receipts or hiding omissions. */
function syndamorph_evidence_compact_context(array $context,int $limit): array {
    if(strlen(wp_json_encode($context))<=$limit)return $context;
    if(isset($context['diagnosticEvidence']['receipts'])){
        $context['diagnosticEvidence']['receipts']=array();
        $context['diagnosticEvidence']['coverage']['returned']=0;
        $context['diagnosticEvidence']['coverage']['truncated']=!empty($context['diagnosticEvidence']['observations']);
    }
    if(strlen(wp_json_encode($context))<=$limit)return $context;
    $rebaseDiagnostics=static function(array $rebase): array {
        if(!empty($rebase['diagnostics'])){
            $rebase['diagnostics']=array_map('syndamorph_evidence_receipt_summary',$rebase['diagnostics']);
            $rebase['diagnosticsCompacted']='Full retained observations are available by observationId through the authorized tool.';
        }
        return $rebase;
    };
    if(isset($context['authoritativeRebase']))$context['authoritativeRebase']=$rebaseDiagnostics($context['authoritativeRebase']);
    if(isset($context['stageContext']['authoritativeRebase']))
        $context['stageContext']['authoritativeRebase']=$rebaseDiagnostics($context['stageContext']['authoritativeRebase']);
    if(strlen(wp_json_encode($context))<=$limit)return $context;
    foreach(array(8,4,1,0) as $rowLimit){
        $compact=static fn(array $view): array=>syndamorph_evidence_compact_view($view,$rowLimit);
        if(isset($context['browserFacts']))$context['browserFacts']=array_map($compact,$context['browserFacts']);
        if(isset($context['stageContext']['authoritativeRebase']['browserFacts']))
            $context['stageContext']['authoritativeRebase']['browserFacts']=array_map($compact,
                $context['stageContext']['authoritativeRebase']['browserFacts']);
        if(isset($context['evidence']['browser'])&&array_is_list($context['evidence']['browser'])&&
            isset($context['evidence']['browser'][0]['channels']))
            $context['evidence']['browser']=array_map($compact,$context['evidence']['browser']);
        if(strlen(wp_json_encode($context))<=$limit)break;
    }
    return $context;
}

function syndamorph_evidence_ids(array $views): array {
    $ids=array();
    foreach($views as $view){
        $ids[]=$view['id'];
        foreach(array_merge($view['elements']??array(),$view['visibleTextTail']??array()) as $el)
            $ids[]=$el['evidenceId']??$el['id'];
        foreach($view['channels']??array() as $channel)
            if($channel['status']!=='unavailable'&&($channel['coverage']['returned']>0||$channel['coverage']['complete']))$ids[]=$channel['id'];
    }
    return array_values(array_unique($ids));
}

/** Exact source search and excerpts against bytes already owned by this job. */
function syndamorph_evidence_source_query(string $source,array $query): array|WP_Error {
    $max=syndamorph_production_setting('tool_record_reason_bytes');
    $length=$query['length']??$max;
    $offset=$query['offset']??null;
    $needle=$query['needle']??null;
    $unknown=array_values(array_diff(array_keys($query),array('offset','length','needle')));
    if($unknown)return syndamorph_tool_input_error('query.'.$unknown[0],'Unsupported source inspection field.');
    if(!is_int($length)||$length<1||$length>$max)
        return syndamorph_tool_input_error('query.length','Use a positive byte length within the evidence limit.');
    if($offset!==null&&(!is_int($offset)||$offset<0||$offset>strlen($source)))
        return syndamorph_tool_input_error('query.offset','Use an integer byte offset within the artifact.');
    if($needle!==null&&(!is_string($needle)||$needle===''||strlen($needle)>$max||preg_match('//u',$needle)!==1))
        return syndamorph_tool_input_error('query.needle','Use a nonempty bounded UTF-8 literal.');
    return array($length,$offset,$needle);
}

function syndamorph_evidence_source(string $source,array $query): array|WP_Error {
    $bounds=syndamorph_evidence_source_query($source,$query);
    if(is_wp_error($bounds))return $bounds;
    [$length,$offset,$needle]=$bounds;
    $bytes=strlen($source);
    $position=$needle===null?false:strpos($source,$needle);
    $start=$offset??($position===false?0:max(0,$position-intdiv(max(0,$length-strlen($needle)),2)));
    while($start<$bytes&&(ord($source[$start])&0xc0)===0x80)$start++;
    $excerpt=mb_strcut($source,$start,$length,'UTF-8');
    $end=$start+strlen($excerpt);
    $receipt=syndamorph_evidence_channels()['source'];
    return $receipt+array('status'=>'observed','provenance'=>syndamorph_evidence_identity(hash('sha256',$source)),
        'viewport'=>null,'sourceBytes'=>$bytes,'startByte'=>$start,'endByteExclusive'=>$end,
        'coverage'=>array('complete'=>$start===0&&$end===$bytes,'truncated'=>$start!==0||$end!==$bytes),
        'lookup'=>$needle===null?null:array('needle'=>$needle,'status'=>$position===false?'not_found':'found',
            'complete'=>true,'firstByte'=>$position===false?null:$position,'occurrences'=>substr_count($source,$needle)),
        'excerpt'=>$excerpt);
}

function syndamorph_evidence_tool_id(array $result): string {
    $data=$result['evidence'];
    unset($data['reason']);
    return 'tool-evidence-'.hash('sha256',wp_json_encode($data));
}

/** Extend the current binding only with observations from the active artifact. */
function syndamorph_evidence_attach_tool(array $binding,array $result): array {
    $id=syndamorph_evidence_tool_id($result);
    if(in_array($id,$binding['evidenceIds'],true))return $binding;
    $binding['evidenceIds']=array_values(array_unique(array_merge($binding['evidenceIds'],array($id),
        syndamorph_evidence_ids($result['evidence']['viewports']??array()))));
    $binding['evidenceSha256']=hash('sha256',wp_json_encode(array($binding['evidenceSha256'],$id)));
    return $binding;
}

/** Scope excludes prose and request mode, which affect dispatch rather than observation identity. */
function syndamorph_evidence_query_identity(array $query): array {
    if(array_is_list($query)){
        sort($query,SORT_REGULAR);
        return $query;
    }
    ksort($query);
    foreach($query as &$value)if(is_array($value))$value=syndamorph_evidence_query_identity($value);
    unset($value);
    return $query;
}

function syndamorph_evidence_query_scope(array $receipt): string {
    return hash('sha256',wp_json_encode(array($receipt['tool'],$receipt['target'],$receipt['artifactSha256'],
        $receipt['artifactVersion'],$receipt['rendererBuild'],syndamorph_evidence_query_identity($receipt['query']),
        array_values($receipt['viewports']))));
}

/** Keep authoritative receipts beside the raw inspection cache for this job. */
function syndamorph_evidence_record_tool(array $result,?callable $emit): array {
    $receipt=$result['receipt'];
    $scope=syndamorph_evidence_query_scope($receipt);
    $id=syndamorph_evidence_tool_id($result);
    $store=&$GLOBALS['syndamorph_production_tool_cache']['diagnosticReceipts'];
    $prior=$store['latest'][$scope]??null;
    $channels=array_merge(...array_map(static fn($view)=>array_column($view['channels']??array(),'status'),
        $result['evidence']['viewports']??array()));
    $availability=$channels?(count(array_filter($channels,static fn($state)=>$state==='unavailable'))===count($channels)?
        'unavailable':(array_diff($channels,array('observed'))?'incomplete':'observed')):'observed';
    $receipt['observationId']=$id;
    $receipt['queryIdentity']=$scope;
    $receipt['availability']=$availability;
    $receipt['observation']=$prior!==null&&$prior!==$id?'contradictory':
        ($receipt['mode']==='fresh'?'refreshed':($prior===$id?'previously_available':'new'));
    $receipt['priorObservationId']=$prior;
    $result['receipt']=$receipt;
    $store['latest'][$scope]=$id;
    if(!isset($store['byScope'][$scope][$id])){
        $store['byScope'][$scope][$id]=$result;
        if($emit)$emit('tool_evidence',$result+array('evidenceId'=>$id));
    }
    return $result;
}

function syndamorph_evidence_tool_receipts(array $artifacts): array {
    $active=array();
    foreach(array('reference','native','plan') as $target){
        $data=$artifacts[$target]??null;
        if(is_array($data)&&$target==='plan')$data=wp_json_encode($data);
        if(is_string($data))$active[$target]=hash('sha256',$data);
    }
    $build=$GLOBALS['syndamorph_production_renderer_build']??null;
    $versions=$GLOBALS['syndamorph_production_artifact_versions']??array();
    $store=$GLOBALS['syndamorph_production_tool_cache']['diagnosticReceipts']??array();
    $receipts=array();
    foreach($store['byScope']??array() as $scope=>$observations){
        foreach($observations as $id=>$result){
            $provenance=$result['receipt'];
            $sha=$provenance['artifactSha256'];
            if(($active[$provenance['target']]??null)!==$sha||
                ($provenance['rendererBuild']!==null&&$provenance['rendererBuild']!==$build))continue;
            $version=$versions[$sha]??null;
            if($provenance['artifactVersion']!==null&&$version!==null&&$provenance['artifactVersion']!==$version)continue;
            $result['receipt']['currentForQuery']=($store['latest'][$scope]??null)===$id;
            $receipts[$scope.':'.$id]=$result;
        }
    }
    return $receipts;
}

function syndamorph_evidence_receipt_summary(array $result): array {
    return array_intersect_key($result['receipt']??array(),array_flip(array('tool','target','artifactSha256','artifactVersion',
        'rendererBuild','viewports','query','observationId','availability','currentForQuery','observation','priorObservationId')));
}

function syndamorph_evidence_tool_context(array $artifacts): array {
    $results=syndamorph_evidence_tool_receipts($artifacts);
    $index=array_map('syndamorph_evidence_receipt_summary',array_values($results));
    $limit=syndamorph_production_setting('tool_matched_elements');
    return array('observations'=>$index,'receipts'=>array_values(array_slice($results,-$limit)),
        'coverage'=>array('observed'=>count($index),'returned'=>min(count($index),$limit),'truncated'=>count($index)>$limit),
        'retrieve'=>'Use the same authorized tool and target with evidenceId from observations. A retained earlier observation may differ from the current observation.');
}

/** Authored tag counts supplement the rendered snapshot, never its behavior checks. */
function syndamorph_evidence_source_tag_facts(string $reference): ?array {
    if(!class_exists('WP_HTML_Tag_Processor'))return null;
    $counts=array_fill_keys(array('SECTION','STYLE','SCRIPT','FORM','IFRAME','LINK','A','BUTTON','IMG','H1','H2','H3','H4','H5','H6'),0);
    $processor=new WP_HTML_Tag_Processor($reference);
    while($processor->next_tag()){
        $tag=$processor->get_tag();
        if(isset($counts[$tag]))++$counts[$tag];
    }
    $sha=hash('sha256',$reference);
    return array('id'=>'source-tag-counts-'.$sha,'artifactSha256'=>$sha,'channel'=>'authored_source',
        'scope'=>'Full approved HTML source, opening tags only. Not proof of visibility, style scope, link safety or runtime behavior.',
        'counts'=>$counts);
}

function syndamorph_evidence_agent_guidance(): string {
    return ' Separate proven defects, missing evidence, truncated projections, unsupported inspection, contradictory evidence, and checks deferred to implementation. No record in missing or partial evidence proves an implementation is absent. Use an applicable diagnostic before requesting changes when verification is possible. Source excerpts prove literal bytes; measured behavior comes from runtime channels. Do not use rendered DOM to count non-rendered style or script tags. A full-source literal lookup uses {"name":"artifact.source","target":"reference","reason":"Count the authored style opener","query":{"needle":"<style"}}. Put parameters in query, not reason. lookup.occurrences counts the whole artifact even when the excerpt is truncated. artifact.source has no mode. Cite the applicable artifact, width and evidence IDs. Never invent a repair to satisfy an unsupported rejection.';
}
