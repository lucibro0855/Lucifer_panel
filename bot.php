<?php
require_once dirname(__DIR__).'/config.php';
header('Content-Type: application/json');

$botId=(string)($_GET['bot_id']??'');
$key=(string)($_GET['key']??'');
$bots=db_read('bots',[]);
$bot=$bots[$botId]??null;

if(!$bot||empty($bot['webhook_key'])||!hash_equals((string)$bot['webhook_key'],$key)){
    http_response_code(403); echo json_encode(['ok'=>false]); exit;
}

$raw=file_get_contents('php://input');
$update=json_decode($raw,true);
if(!is_array($update)){echo json_encode(['ok'=>true]);exit;}

function send_msg(array $bot,int $chat,string $text,array $markup=[]):void{
    $p=['chat_id'=>$chat,'text'=>$text,'parse_mode'=>'HTML','disable_web_page_preview'=>true];
    if($markup)$p['reply_markup']=json_encode($markup);
    telegram_api($bot['token'],'sendMessage',$p);
}
function bot_kb(array $rows):array{return ['inline_keyboard'=>$rows];}
function safe_text($s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}

try{
 if(isset($update['message'])){
  $m=$update['message'];$chat=(int)($m['chat']['id']??0);$from=$m['from']??[];$text=trim((string)($m['text']??''));
  $users=db_read('telegram_buyers',[]);$uid=(string)($from['id']??$chat);
  $users[$uid]=['id'=>$uid,'username'=>$from['username']??'','first_name'=>$from['first_name']??'','last_seen'=>time()];db_write('telegram_buyers',$users);

  // Admin Video Upload Logic
  if(isset($m['video'])){
      $admin_id = (string)($bot['admin_id'] ?? '');
      if($admin_id !== '' && $uid === $admin_id){
          $file_id = $m['video']['file_id'];
          $markup = bot_kb([[['text'=>'✅ Yes, Add to Demo','callback_data'=>'demoadd:'.$file_id, 'style'=>'success'],['text'=>'❌ No','callback_data'=>'cancel', 'style'=>'danger']]]);
          telegram_api($bot['token'],'sendMessage',['chat_id'=>$chat,'text'=>'Do you want to upload this video for DEMO?','reply_markup'=>json_encode($markup)]);
          return;
      } else {
          send_msg($bot,$chat,"⚠️ Only admin can upload demo videos.");
          return;
      }
  }

  if($text==='/start'||str_starts_with($text,'/start ')){
   $plans=db_read('bot_plans',[]);$rows=[];
   
   $welcome_text = premium_emoji("🔥 <b>Welcome to PREMIUM STORE !!</b> 🔥\n\nHello <b>".safe_text($from['first_name'])."</b>!\n\n🏆 <b>PREMIUM COLLECTIONS</b>\n\n💧 ALL MIX\n💧 INDIAN DESI\n💧 PREMIUM PACKS\n\n<b>Choose a plan below:</b>");

   foreach($plans as $pid=>$p){
       if((string)$p['owner_id']===(string)$bot['owner_id']&&($p['active']??true)){
           $style = $p['color'] ?? 'primary';
           $rows[]=[['text'=>"💎💎 ".$p['name']." — ₹".$p['price'],'callback_data'=>'buy:'.$pid, 'style'=>$style]];
       }
   }
   $rows[]=[['text'=>'🎬 Demo Videos','callback_data'=>'demos', 'style'=>'primary'],['text'=>'ℹ️ How to Buy','callback_data'=>'how', 'style'=>'primary']];
   $rows[]=[['text'=>'🆘 Support','callback_data'=>'support', 'style'=>'success']];
   send_msg($bot,$chat,$welcome_text,bot_kb($rows));

  } elseif(isset($m['photo'])){
   $orders=db_read('orders',[]);$found=null;
   foreach($orders as $oid=>$o){
       if(($o['bot_id']??'')===$botId&&(string)($o['buyer_chat_id']??'')===(string)$chat&&($o['method']??'')==='manual'&&in_array($o['status']??'', ['pending','awaiting_proof'],true)){
           $found=$oid; break;
       }
   }
   if($found){
       $photos=$m['photo'];$largest=end($photos);
       $orders[$found]['proof_file_id']=$largest['file_id'];
       $orders[$found]['status']='review';
       $orders[$found]['proof_submitted_at']=time();
       db_write('orders',$orders);
       send_msg($bot,$chat,premium_emoji("📸 <b>Screenshot Received!</b>\n\nYour payment is waiting for owner approval."));
   } else {
       send_msg($bot,$chat,premium_emoji("⚠️ Please create/select a plan payment first, then send the payment screenshot."));
   }
  }
 }

 if(isset($update['callback_query'])){
  $cb=$update['callback_query'];$chat=(int)($cb['message']['chat']['id']??0);$data=(string)($cb['data']??'');
  telegram_api($bot['token'],'answerCallbackQuery',['callback_query_id'=>$cb['id']]);

  if($data==='cancel'){
      telegram_api($bot['token'],'editMessageText',['chat_id'=>$chat,'message_id'=>$cb['message']['message_id'],'text'=>'Cancelled.']);
  }
  elseif(str_starts_with($data,'demoadd:')){
      $file_id = substr($data, 8);
      $videos = db_read('demo_videos', []);
      $new_id = new_id('vid_');
      $videos[$new_id] = ['owner_id'=>$bot['owner_id'], 'bot_id'=>$botId, 'file_id'=>$file_id, 'created_at'=>time()];
      db_write('demo_videos', $videos);
      telegram_api($bot['token'],'editMessageText',['chat_id'=>$chat,'message_id'=>$cb['message']['message_id'],'text'=>'✅ Video added to your bot Demo list!']);
  }
  elseif($data==='demos'){
      $videos=db_read('demo_videos',[]);
      $found = false;
      foreach($videos as $v){
          if(($v['bot_id']??'') === $botId) {
              $found = true;
              telegram_api($bot['token'],'sendVideo',['chat_id'=>$chat,'video'=>$v['file_id']]);
          }
      }
      if(!$found) send_msg($bot,$chat,'No demo videos available yet.');
  }
  elseif($data==='how'){
      send_msg($bot,$chat,premium_emoji("1️⃣ Choose a plan.\n2️⃣ Pay the exact amount.\n3️⃣ Send your screenshot in this chat.\n4️⃣ The link is delivered after approval."));
  }
  elseif($data==='support'){
      send_msg($bot,$chat,premium_emoji("🆘 Please contact the seller/support team."));
  }
  elseif(str_starts_with($data,'buy:')){
   $pid=substr($data,4);$plans=db_read('bot_plans',[]);$p=$plans[$pid]??null;
   if(!$p||(string)$p['owner_id']!==(string)$bot['owner_id'])send_msg($bot,$chat,'Plan not found.');
   else{
    $settings=db_read('user_payment_settings',[])[(string)$bot['owner_id']]??[];$method=$settings['method']??'manual';$oid=new_id('ord_');
    $o=['id'=>$oid,'owner_id'=>$bot['owner_id'],'bot_id'=>$botId,'buyer_chat_id'=>$chat,'amount'=>(float)$p['price'],'plan_id'=>$pid,'plan_name'=>$p['name'],'group_link'=>$p['group_link'],'method'=>$method,'status'=>'pending','created_at'=>time(),'purpose'=>'bot_plan'];
    $msg=premium_emoji("💳 <b>".safe_text($p['name'])."</b>\nAmount: <b>₹".safe_text($p['price'])."</b>\nOrder: <code>".safe_text($oid)."</code>\n\n");
    
    try{
     if($method==='manual'){
         if(empty($settings['upi_id']))throw new RuntimeException('Seller has not configured UPI ID.');
         $uri='upi://pay?'.http_build_query(['pa'=>$settings['upi_id'],'pn'=>$settings['payee_name']??'Merchant','am'=>number_format((float)$p['price'],2,'.',''),'cu'=>'INR','tn'=>$oid]);
         $qr='https://api.qrserver.com/v1/create-qr-code/?size=300x300&data='.rawurlencode($uri);$o['qr_url']=$qr;$o['upi_uri']=$uri;
         $msg.='Scan QR, pay the exact amount, then send the payment screenshot in this chat.';
         $orders=db_read('orders',[]);$orders[$oid]=$o;db_write('orders',$orders);
         telegram_api($bot['token'],'sendPhoto',['chat_id'=>$chat,'photo'=>$qr,'caption'=>$msg,'parse_mode'=>'HTML']);
     }
     elseif($method==='famgateway'){
         if(empty($settings['fam_api_key']))throw new RuntimeException('FamGateway is not configured.');
         $d=http_json('https://famgateway.in/api/qr.php?'.http_build_query(['api_key'=>$settings['fam_api_key'],'amount'=>$p['price'],'customer_name'=>$cb['from']['first_name']??'Customer']));
         if(($d['status']??'')!=='success')throw new RuntimeException($d['message']??'Gateway error');
         $o['gateway_order_id']=$d['data']['order_id'];$o['expected_amount']=(float)($d['data']['amount'] ?? $p['price']);
         $o['checkout_url']=$d['data']['checkout_url']??'';$o['qr_url']=$d['data']['qr_url']??'';
         $orders=db_read('orders',[]);$orders[$oid]=$o;db_write('orders',$orders);
         
         $checkMarkup=bot_kb([[['text'=>'🔎 Check Payment','callback_data'=>'check:'.$oid, 'style'=>'primary']]]);
         if($o['qr_url'])telegram_api($bot['token'],'sendPhoto',['chat_id'=>$chat,'photo'=>$o['qr_url'],'caption'=>$msg.'Pay and wait for confirmation.','parse_mode'=>'HTML','reply_markup'=>json_encode($checkMarkup)]);
         else telegram_api($bot['token'],'sendMessage',['chat_id'=>$chat,'text'=>$msg.'Checkout: '.safe_text($o['checkout_url']),'parse_mode'=>'HTML','reply_markup'=>json_encode($checkMarkup)]);
     }
     else{
         if(empty($settings['auto_api_key']))throw new RuntimeException('Gateway API key is not configured.');
         $base=rtrim((string)site_setting('gateway_auto_base','https://gateway.anujbots.in/'),'/').'/';
         $d=http_json($base.'autoqr.php?'.http_build_query(['api_key'=>$settings['auto_api_key'],'amount'=>$p['price']]));
         if(($d['status']??'')!=='success')throw new RuntimeException($d['message']??'QR error');
         $o['gateway_order_id']=$d['data']['order_id'];$o['expected_amount']=(float)($d['data']['amount'] ?? $p['price']);$o['qr_url']=$d['data']['qr_url']??'';
         $orders=db_read('orders',[]);$orders[$oid]=$o;db_write('orders',$orders);
         
         telegram_api($bot['token'],'sendPhoto',['chat_id'=>$chat,'photo'=>$o['qr_url'],'caption'=>$msg.'Pay the exact amount, then press Check Payment.','parse_mode'=>'HTML','reply_markup'=>json_encode(bot_kb([[['text'=>'🔎 Check Payment','callback_data'=>'check:'.$oid, 'style'=>'success']]]))]);
     }
    }catch(Throwable $e){send_msg($bot,$chat,'Payment setup error: '.safe_text($e->getMessage()));}
   }
  }
  elseif(str_starts_with($data,'check:')){
      $oid=substr($data,6);$orders=db_read('orders',[]);$o=$orders[$oid]??null;
      if(!$o||(string)($o['bot_id']??'')!==$botId||(string)($o['buyer_chat_id']??'')!==(string)$chat)send_msg($bot,$chat,'Order not found.');
      elseif(($o['status']??'')!=='pending')send_msg($bot,$chat,'Order status: '.safe_text($o['status']).'.');
      else{
          try{
              $settings=db_read('user_payment_settings',[])[(string)$bot['owner_id']]??[];
              $res = verify_gateway_payment($o['method'], $settings, $o);
              if($res['paid']){
                  $o['status']='paid'; $o['utr']=$res['utr']; $o['paid_at']=time(); $orders[$oid]=$o; db_write('orders',$orders);
                  
                  $success_msg = premium_emoji("🎉 <b>PAYMENT SUCCESSFUL!</b> 🎉\n\nThank you for your purchase.\n\n<b>Plan Details:</b>\n💎 Plan: <b>".safe_text($o['plan_name'])."</b>\n💰 Price: <b>₹".safe_text($o['amount'])."</b>\n🧾 Order ID: <code>".safe_text($oid)."</code>\n\n🔗 <b>Join your private group/channel here:</b>\n👉 ".safe_text($o['group_link'])."\n\n❤️ Enjoy your premium access!");
                  send_msg($bot,$chat,$success_msg);
              } else {
                  send_msg($bot,$chat,premium_emoji("⏳ Payment not confirmed yet. Try again in a few seconds."));
              }
          }catch(Throwable $e){
              $safe=preg_replace('/bot\d+:[A-Za-z0-9_-]+/','bot***',$e->getMessage());
              error_log('Bot check error: '.$safe);
              send_msg($bot,$chat,'Verification temporarily unavailable.');
          }
      }
  }
 }
}catch(Throwable $e){
    $safe=preg_replace('/bot\d+:[A-Za-z0-9_-]+/','bot***',$e->getMessage());
    error_log('Bot webhook error: '.$safe);
}
echo json_encode(['ok'=>true]);