<?php
declare(strict_types=1);
function db_path(string $name): string { return STORAGE_DIR.'/'.preg_replace('/[^a-z0-9_-]/i','',$name).'.json'; }
function db_read(string $name, $default = []) {
    $p=db_path($name);
    if (!is_file($p)) return $default;
    $raw=@file_get_contents($p); if ($raw===false || $raw==='') return $default;
    $data=json_decode($raw,true); return is_array($data)?$data:$default;
}
function db_write(string $name, $data): bool {
    $p=db_path($name); $tmp=$p.'.tmp';
    $fp=@fopen($tmp,'c');
    if (!$fp) return false;
    if (!flock($fp,LOCK_EX)) { fclose($fp); return false; }
    ftruncate($fp,0); rewind($fp);
    $ok=fwrite($fp,json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE))!==false;
    fflush($fp); flock($fp,LOCK_UN); fclose($fp);
    if ($ok) return @rename($tmp,$p);
    @unlink($tmp); return false;
}
function h($v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function redirect(string $url): never { header('Location: '.$url); exit; }
function csrf_token(): string { if(empty($_SESSION['_csrf'])) $_SESSION['_csrf']=bin2hex(random_bytes(32)); return $_SESSION['_csrf']; }
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="'.h(csrf_token()).'">'; }
function csrf_check(): void {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $got=(string)($_POST['_csrf']??'');
        if (!$got || !hash_equals((string)($_SESSION['_csrf']??''),$got)) { http_response_code(419); exit('Invalid session token. Refresh and retry.'); }
    }
}
function flash(string $msg, string $type='ok'): void { $_SESSION['_flash']=['msg'=>$msg,'type'=>$type]; }
function take_flash(): ?array { $x=$_SESSION['_flash']??null; unset($_SESSION['_flash']); return $x; }
function current_user(): ?array {
    if (empty($_SESSION['user_id'])) return null;
    $users=db_read('panel_users',[]);
    return $users[(string)$_SESSION['user_id']]??null;
}
function require_login(): array { $u=current_user(); if(!$u) redirect('login.php'); if(($u['status']??'active')!=='active') { session_destroy(); exit('Account disabled. Contact owner.'); } return $u; }
function require_owner(): array { $u=require_login(); if(($u['role']??'')!=='owner') { http_response_code(403); exit('Owner access only.'); } return $u; }
function is_expired(array $u): bool { return empty($u['expires_at']) || (int)$u['expires_at'] < time(); }
function plan_catalog(): array { return db_read('subscription_plans',DEFAULT_PLANS); }
function new_id(string $prefix=''): string { return $prefix.bin2hex(random_bytes(6)); }
function site_setting(string $key, $default='') { $s=db_read('settings',[]); return $s[$key]??$default; }
function set_site_setting(string $key,$value): void { $s=db_read('settings',[]); $s[$key]=$value; db_write('settings',$s); }
function audit_log(string $event,array $extra=[]): void {
    $logs=db_read('audit_log',[]); $logs[]=array_merge(['at'=>date('c'),'actor'=>$_SESSION['user_id']??'system','event'=>$event],$extra);
    if(count($logs)>1000) $logs=array_slice($logs,-1000); db_write('audit_log',$logs);
}
function telegram_api(string $token,string $method,array $params=[]): array|bool {
    if(!function_exists('curl_init')) throw new RuntimeException('PHP cURL extension is required.');
    $ch=curl_init('https://api.telegram.org/bot'.trim($token).'/'.$method);
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$params,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20]);
    $raw=curl_exec($ch); $err=curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($raw===false) throw new RuntimeException('Telegram request failed: '.$err);
    $data=json_decode($raw,true);
    if(!is_array($data)||empty($data['ok'])) throw new RuntimeException('Telegram API error: '.($data['description']??('HTTP '.$code)));
    return $data['result']??[];
}
function http_json(string $url): array {
    if(!function_exists('curl_init')) throw new RuntimeException('PHP cURL extension is required.');
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_HTTPHEADER=>['Accept: application/json']]);
    $raw=curl_exec($ch); $err=curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($raw===false) throw new RuntimeException('Gateway request failed: '.$err);
    $d=json_decode($raw,true); if(!is_array($d)) throw new RuntimeException('Gateway returned invalid JSON (HTTP '.$code.').');
    return $d;
}
function app_base_url(): string { $configured=trim((string)site_setting('base_url',BASE_URL)); return rtrim($configured,'/'); }
function public_url(string $path): string { return app_base_url().'/'.ltrim($path,'/'); }
function safe_url(string $url): bool { return (bool)filter_var($url,FILTER_VALIDATE_URL) && in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true); }

function verify_gateway_payment(string $method, array $settings, array $order): array {
    $paid=false; $utr='';
    $expected = (float)($order['expected_amount'] ?? $order['amount']);
    
    if($method==='famgateway'){
        $d=http_json('https://famgateway.in/api/verify-order.php?'.http_build_query([
            'api_key'=>$settings['fam_api_key']??'',
            'order_id'=>$order['gateway_order_id']??'',
        ]));
        $statusOk = (strtolower((string)($d['status']??''))==='success' || strtolower((string)($d['data']['status']??''))==='success');
        $amt      = (float)($d['data']['amount'] ?? $d['amount'] ?? 0);
        $ordOk    = (string)($d['data']['order_id'] ?? $d['order_id'] ?? '') === (string)($order['gateway_order_id']??'');
        
        $paid     = $statusOk && $amt>0 && abs($amt-$expected)<0.01 && $ordOk;
        $utr      = (string)($d['data']['utr'] ?? $d['utr'] ?? '');
    } else {
        $base=rtrim((string)site_setting('gateway_auto_base','https://gateway.anujbots.in/'),'/').'/';
        $d=http_json($base.'autoverify.php?'.http_build_query([
            'api_key'=>$settings['auto_api_key']??'',
            'order_id'=>$order['gateway_order_id']??'',
        ]));
        $statusOk = (($d['status']??false)===true) && strtoupper((string)($d['data']['status']??''))==='PAID';
        $amt      = (float)($d['data']['amount'] ?? 0);
        $ordOk    = (string)($d['data']['order_id'] ?? '') === (string)($order['gateway_order_id']??'');
        $paid     = $statusOk && $amt>0 && abs($amt-$expected)<0.01 && $ordOk;
        $utr      = (string)($d['data']['utr'] ?? '');
    }
    return ['paid'=>$paid, 'utr'=>$utr];
}

function premium_emoji(string $text): string {
    $emojis = [
        "🔥" => "5039644681583985437", "🏆" => "5188344996356448758", "🎬" => "6168186783587637821",
        "💧" => "5834455158829879029", "🛒" => "5312361253610475399", "➡️" => "6158862632926319619",
        "💯" => "6168231481312287626", "✅" => "6026257381678124710", "👑" => "5041792560368977040",
        "💳" => "5472250091332993630", "💡" => "5042264341051605743", "💬" => "5040036030414062506",
        "⚠️" => "5039665997506675838", "⏳" => "6194961953308283021", "📌" => "5039600026809009149",
        "💎" => "5042050649248760772", "📢" => "5197304993920616826", "⚙️" => "5370935802844946281",
        "🔙" => "5332348837405145999", "🗑️" => "6278268268557897540", "📝" => "5444889156792646660",
        "📸" => "6136250085379413636", "🆘" => "6278102285251776290", "🔗" => "5042101437237036298",
        "💰" => "5039789890133296083", "1️⃣" => "5364021841801262907", "2️⃣" => "5363858809137677324",
        "3️⃣" => "5363938558090425835", "🔑" => "6172232131679360513", "🍾" => "5042274086332400375",
        "❌" => "5040042498634810056", "‼️" => "5042003580702164014", "📊" => "5042290883949495533",
        "👥" => "5305711192537325284", "➕" => "5420163708674384414", "✏️" => "5445128296276718145"
    ];
    foreach($emojis as $emoji => $id) {
        if (str_contains($text, $emoji)) {
            $text = str_replace($emoji, "<tg-emoji emoji-id=\"$id\">$emoji</tg-emoji>", $text);
        }
    }
    return $text;
}

function save_upload(array $file,string $prefix): ?string {
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) return null;
    if(($file['size']??0)>8*1024*1024) throw new RuntimeException('File too large (max 8 MB).');
    $finfo=new finfo(FILEINFO_MIME_TYPE); $mime=$finfo->file($file['tmp_name']);
    $allowed=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm'];
    if(!isset($allowed[$mime])) throw new RuntimeException('Unsupported file type.');
    if(!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR,0750,true);
    $name=$prefix.'_'.bin2hex(random_bytes(10)).'.'.$allowed[$mime];
    if(!move_uploaded_file($file['tmp_name'],UPLOAD_DIR.'/'.$name)) throw new RuntimeException('Could not save upload.');
    return 'uploads/'.$name;
}

function render_header(string $title=''): void {
    $name=site_setting('site_title',APP_NAME); $u=current_user(); $f=take_flash();
    $current_page = basename($_SERVER['PHP_SELF']);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title?:$name).'</title><link rel="stylesheet" href="assets/style.css"></head><body>';
    
    if($u) {
        echo '<div class="mobile-header"><div class="brand" style="font-size:16px;align-items:flex-start;text-align:left;">'.h($name).'</div><button class="menu-btn" onclick="document.querySelector(\'.sidebar\').classList.add(\'open\');document.querySelector(\'.sidebar-overlay\').classList.add(\'active\');">☰</button></div>';
        echo '<div class="sidebar-overlay" onclick="document.querySelector(\'.sidebar\').classList.remove(\'open\');this.classList.remove(\'active\');"></div>';
    }
    
    echo '<div class="layout">';
    
    if($u) {
        echo '<aside class="sidebar"><div class="sidebar-head"><a class="brand" href="dashboard.php">'; 
        $logo=trim((string)site_setting('logo_url','')); 
        if($logo!=='') echo '<img class="site-logo" src="'.h($logo).'" alt="Logo">'; 
        echo '<span>'.h($name).'</span>'; 
        echo '</a></div><div class="muted small">'.h($u['username']).' · '.h($u['role']).'</div><nav id="side-nav">';
        
        if($u['role']==='owner') {
            $links = [
                'dashboard.php'=>'📊 Dashboard',
                'users.php'=>'👥 Users',
                'owner_plans.php'=>'📦 Subscription Plans',
                'payments.php'=>'💳 Payments',
                'gateway_settings.php'=>'⚙️ Payment Settings',
                'appearance.php'=>'🎨 Branding',
                'profile.php'=>'👤 Profile'
            ];
        } else {
            $links = [
                'dashboard.php'=>'📊 Dashboard',
                'renew.php'=>'💳 Renewal',
                'bot_settings.php'=>'🤖 Bot Settings',
                'payment_settings.php'=>'⚙️ Payment Setting',
                'bot_plans.php'=>'📦 Bot Panel Setting',
                'payments.php'=>'⏳ Pending Payments', // Added pending payments menu
                'demo_videos.php'=>'🎬 Demo Videos',
                'profile.php'=>'👤 Profile Settings'
            ];
        }
        
        foreach($links as $href=>$label) {
            $active = ($current_page === $href) ? 'active' : '';
            echo '<a href="'.h($href).'" class="'.$active.'">'.h($label).'</a>';
        }
        echo '<a class="logout" href="logout.php">🚪 Logout</a></nav></aside>';
    }
    
    echo '<main class="main">';
    if($f) echo '<div class="notice '.h($f['type']).'">'.h($f['msg']).'</div>';
}
function render_footer(): void { echo '<footer>'.h(site_setting('footer_text','© '.date('Y').' MultiBot SaaS')).'</footer></main></div><script>document.querySelectorAll("[data-confirm]").forEach(x=>x.addEventListener("click",e=>{if(!confirm(x.dataset.confirm))e.preventDefault()}));document.querySelectorAll("[data-countdown]").forEach(el=>{const end=Number(el.dataset.countdown)*1000;function tick(){let s=Math.max(0,Math.floor((end-Date.now())/1000));el.textContent=s===0?"Expired":Math.floor(s/86400)+"d "+Math.floor(s%86400/3600)+"h "+Math.floor(s%3600/60)+"m "+s%60+"s";}tick();setInterval(tick,1000);});</script></body></html>'; }
function post_only(): void { if($_SERVER['REQUEST_METHOD']!=='POST') { http_response_code(405); exit('Method not allowed'); } csrf_check(); }