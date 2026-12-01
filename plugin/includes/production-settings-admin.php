<?php
if(!defined('ABSPATH'))exit;
function syndamorph_production_settings_render(): void {
    $registry=syndamorph_production_settings_registry();$values=syndamorph_production_preferences();
    $groups=array('Global Defaults','Agent Configuration','Collaboration','Recovery & Adaptive Surgery','Advanced Configuration');
    $notice=is_string($_GET['production_settings']??null)?sanitize_key($_GET['production_settings']):'';
    if($notice==='saved')echo '<div class="notice notice-success inline"><p>Production preferences saved. New jobs use these values.</p></div>';
    if($notice==='invalid')echo '<div class="notice notice-error inline"><p>Invalid production preferences. No changes saved.</p></div>';
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="sm-production-settings">
    <input type="hidden" name="action" value="syndamorph_production_settings_save">
    <?php wp_nonce_field('syndamorph_production_settings_save'); ?>
    <p class="sm-hint">Local preferences only. Provider capabilities, budget ceilings and mandatory execution safeguards remain authoritative. Changes apply to new jobs.</p>
    <?php foreach($groups as $group): ?>
    <details class="sm-card sm-config-card"><summary class="sm-card-header"><strong><?php echo esc_html($group); ?></strong><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></summary>
    <div class="sm-card-body sm-config-fields">
    <?php $roleGroups=$group==='Agent Configuration'?array('boss'=>'Bossy','designer'=>'Designer','developer'=>'Developer','validator'=>'QA'):array(''=>''); ?>
    <?php foreach($roleGroups as $role=>$roleLabel): ?>
    <?php if($role!==''): ?><details class="sm-config-agent"><summary><?php echo esc_html($roleLabel); ?></summary><div class="sm-config-fields"><?php endif; ?>
    <?php foreach($registry as $key=>$d): if($d[0]!==$group)continue;
      if($role!=='' && !str_starts_with($key,'agent_'.$role.'_') && !(str_starts_with($key,'task_') && (syndamorph_production_settings_tasks()[substr($key,5,-7)]??null)===$role))continue; ?>
      <div class="sm-field"><label class="sm-field-label" for="sm-config-<?php echo esc_attr($key); ?>"><?php echo esc_html($d[1]); ?></label>
      <?php if(is_string($d[2])): ?>
      <textarea class="sm-control" id="sm-config-<?php echo esc_attr($key); ?>" name="preferences[<?php echo esc_attr($key); ?>]" maxlength="<?php echo (int)$d[4]; ?>" rows="4"><?php echo esc_textarea($values[$key]); ?></textarea>
      <?php else: ?>
      <input class="sm-control" id="sm-config-<?php echo esc_attr($key); ?>" name="preferences[<?php echo esc_attr($key); ?>]" type="number" step="1" min="<?php echo (int)$d[3]; ?>" max="<?php echo (int)$d[4]; ?>" value="<?php echo esc_attr($values[$key]); ?>" required>
      <?php endif; ?>
      <p class="sm-hint"><?php echo esc_html($d[5]); ?> Default: <?php echo esc_html($d[2]===''?'None':(string)$d[2]); ?>.<?php if(str_ends_with($key,'_tokens')&&$key!=='output_tokens'): ?> Saved inherited request: <?php echo (int)syndamorph_production_token_preference($role,str_starts_with($key,'task_')?substr($key,5,-7):'',128000); ?> tokens before backend/budget limits.<?php endif; ?></p></div>
    <?php endforeach; ?>
    <?php if($role!==''): ?></div></details><?php endif; ?>
    <?php endforeach; ?>
    <div class="sm-config-reset"><button type="submit" name="reset_group" value="<?php echo esc_attr($group); ?>" class="sm-outline-button" formnovalidate>Restore card defaults</button></div>
    </div></details>
    <?php endforeach; ?>
    <div class="sm-config-actions"><button type="submit" name="reset_all" value="1" class="sm-outline-button" formnovalidate>Restore all defaults</button><button type="submit" class="sm-primary">Save configuration</button></div>
    </form>
    <?php
}
add_action('admin_post_syndamorph_production_settings_save',static function():void{
    if(!current_user_can('manage_options'))wp_die('Forbidden','',array('response'=>403));
    check_admin_referer('syndamorph_production_settings_save');
    $raw=isset($_POST['preferences'])&&is_array($_POST['preferences'])?wp_unslash($_POST['preferences']):array();
    if(isset($_POST['reset_all']))$raw=array();
    elseif(isset($_POST['reset_group'])){
        $raw=syndamorph_production_preferences();
        $group=is_string($_POST['reset_group'])?wp_unslash($_POST['reset_group']):'';
        foreach(syndamorph_production_settings_registry() as $key=>$d)if($d[0]===$group)unset($raw[$key]);
    }
    $saved=syndamorph_production_settings_normalize($raw,true);
    if(!is_wp_error($saved))update_option('syndamorph_production_preferences',$saved,false);
    wp_safe_redirect(add_query_arg('production_settings',is_wp_error($saved)?'invalid':'saved',admin_url('admin.php?page=syndamorph&tab=ai')));
    exit;
});
