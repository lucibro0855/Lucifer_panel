<?php
require_once __DIR__.'/config.php';
if(is_file(STORAGE_DIR.'/installed.lock')) { http_response_code(403); exit('Already installed. Delete install.php.'); }
$error='';
if($_SERVER['REQUEST_METHOD']==='POST') {
    $username=trim((string)($_POST['username']??''));
    $password=(string)($_POST['password']??'');
    $base=rtrim(trim((string)($_POST['base_url']??'')),'/');
    if(strlen($username)<3 || strlen($password)<12 || !filter_var($base,FILTER_VALIDATE_URL) || parse_url($base,PHP_URL_SCHEME)!=='https') $error='Enter username (3+ chars), password (12+ chars), and HTTPS base URL.';
    else {
        if(!is_dir(STORAGE_DIR)) mkdir(STORAGE_DIR,0750,true);
        if(!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR,0750,true);
        db_write('panel_users',['1'=>['id'=>1,'username'=>$username,'password_hash'=>password_hash($password,PASSWORD_DEFAULT),'role'=>'owner','status'=>'active','created_at'=>time(),'expires_at'=>null]]);
        db_write('subscription_plans',DEFAULT_PLANS);
        db_write('settings',['site_title'=>'MultiBot SaaS','footer_text'=>'© '.date('Y').' MultiBot SaaS','base_url'=>$base]);
        foreach(['bots','bot_plans','orders','demo_videos','audit_log'] as $n) db_write($n,[]);
        file_put_contents(STORAGE_DIR.'/installed.lock',date('c'));
        $cfgPath=__DIR__.'/config.php';
        $cfg=@file_get_contents($cfgPath);
        if($cfg!==false) {
            $cfg=str_replace('CHANGE_THIS_TO_A_LONG_RANDOM_SECRET_BEFORE_PRODUCTION',bin2hex(random_bytes(32)),$cfg);
            @file_put_contents($cfgPath,$cfg,LOCK_EX);
        }
        flash('Installation complete. Delete install.php now.'); redirect('login.php');
    }
}
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Install MultiBot SaaS</title><link rel="stylesheet" href="assets/style.css"></head><body><div class="login-wrap"><div class="login-card"><h1>Install MultiBot SaaS</h1><p class="muted">Create the owner account. Use HTTPS.</p><?php if($error):?><div class="notice err"><?=h($error)?></div><?php endif?><form method="post" class="form"><div class="field"><label>Owner username</label><input name="username" required minlength="3" autocomplete="username"></div><div class="field"><label>Owner password (12+ characters)</label><input type="password" name="password" required minlength="12" autocomplete="new-password"></div><div class="field"><label>Public HTTPS URL</label><input name="base_url" placeholder="https://example.com" required></div><button>Install</button></form></div></div></body></html>