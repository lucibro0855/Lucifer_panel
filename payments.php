<?php 
require_once __DIR__.'/config.php';
$u=require_login();
$orders=db_read('orders',[]);
$bots=db_read('bots',[]);

// Sirf apne orders filter karo agar user hai
if($u['role']!=='owner'){
    $orders = array_filter($orders, fn($o) => (string)($o['owner_id']??'') === (string)$u['id']);
}

// Telegram Proof Image Viewer
if(isset($_GET['view_proof'])){
    $id=(string)$_GET['view_proof'];$o=$orders[$id]??null;
    if(!$o||empty($o['proof_file_id'])||empty($o['bot_id'])){http_response_code(404);exit('Proof not found.');}
    $b=$bots[$o['bot_id']]??null;if(!$b){http_response_code(404);exit('Bot not found.');}
    try{
        $f=telegram_api($b['token'],'getFile',['file_id'=>$o['proof_file_id']]);
        $path=$f['file_path']??'';
        $ch=curl_init('https://api.telegram.org/file/bot'.$b['token'].'/'.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20]);
        $bytes=curl_exec($ch);curl_close($ch);
        if($bytes===false)throw new RuntimeException('Download failed.');
        header('Content-Type: image/jpeg'); echo $bytes; exit;
    }catch(Throwable $e){http_response_code(502);echo h($e->getMessage());exit;}
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    post_only();$id=(string)($_POST['order_id']??'');$act=(string)($_POST['action']??'');
    if(!isset($orders[$id])){flash('Order not found.','err');redirect('payments.php');}
    $o=$orders[$id];
    
    if($act==='approve'&&in_array($o['status'],['review','pending'],true)){
        if(($o['method']??'')!=='manual'){flash('Auto-gateway payments must be verified with the gateway status API.','err');redirect('payments.php');}
        if(empty($o['proof_path'])&&empty($o['proof_file_id'])){flash('No screenshot is attached.','err');redirect('payments.php');}
        
        $o['status']='paid';$o['paid_at']=time();$orders[$id]=$o;
        
        // Save global orders back
        $all_orders = db_read('orders',[]);
        $all_orders[$id] = $o;
        db_write('orders',$all_orders);

        if(($o['purpose']??'')==='subscription'){ 
            $users=db_read('panel_users',[]);$uid=(string)$o['buyer_panel_id'];
            if(isset($users[$uid])){$users[$uid]['expires_at']=max(time(),(int)($users[$uid]['expires_at']??0))+((int)$o['days']*86400);$users[$uid]['plan_name']=$o['plan_name'];$users[$uid]['plan_id']=$o['plan_id'];db_write('panel_users',$users);} 
        } elseif(!empty($o['bot_id'])&&!empty($o['buyer_chat_id'])){
            try{
                $b=$bots[$o['bot_id']]??null;
                if($b){
                    $link=$o['group_link']??'';
                    telegram_api($b['token'],'sendMessage',['chat_id'=>$o['buyer_chat_id'],'text'=>"🎉 <b>Payment approved!</b>\n\nPlan: ".$o['plan_name']."\n\n🔗 <b>Join Link:</b>\n".$link,'parse_mode'=>'HTML','disable_web_page_preview'=>true]);
                }
            }catch(Throwable $e){audit_log('delivery_error',['order_id'=>$id,'error'=>$e->getMessage()]);}
        }
        audit_log('payment_approved',['order_id'=>$id]);flash('Payment approved. Delivery/renewal attempted.');
    }elseif($act==='reject'){
        $o['status']='rejected';$orders[$id]=$o;
        $all_orders = db_read('orders',[]);
        $all_orders[$id] = $o;
        db_write('orders',$all_orders);
        audit_log('payment_rejected',['order_id'=>$id]);flash('Payment rejected.');
    }
    redirect('payments.php');
}
render_header('Payments');
?>
<h1>Payments / Orders</h1>
<p class="muted">Approve manual screenshots only after checking the payment in your merchant/bank app.</p>
<div class="table-wrap"><table><tr><th>Order</th><th>Buyer / plan</th><th>Amount / method</th><th>Proof</th><th>Status</th><th>Actions</th></tr>
<?php foreach(array_reverse($orders,true) as $id=>$o):?><tr>
<td class="mono"><?=h($id)?><div class="muted small"><?=date('d M Y H:i',(int)($o['created_at']??time()))?></div></td>
<td><?=h($o['plan_name']??'—')?><div class="muted small">Buyer ID: <?=h($o['buyer_chat_id']??$o['buyer_panel_id']??'—')?></div></td>
<td>₹<?=h($o['amount']??0)?><div class="muted small"><?=h($o['method']??'')?></div>
<?php if(!empty($o['expected_amount']) && abs((float)$o['expected_amount']-(float)$o['amount'])>0.01): ?>
    <div class="muted small" style="color:#ff6b6b">⚠️ Expected: ₹<?=h($o['expected_amount'])?></div>
<?php endif; ?>
</td>
<td>
    <?php if(!empty($o['proof_path'])):?><a href="<?=h($o['proof_path'])?>" target="_blank">View File</a>
    <?php elseif(!empty($o['proof_file_id'])):?><a href="payments.php?view_proof=<?=rawurlencode($id)?>" target="_blank">View TG Photo</a>
    <?php else:?>—<?php endif?>
</td>
<td><span class="pill"><?=h($o['status'])?></span><?php if(!empty($o['utr'])):?><div class="muted small">UTR <?=h($o['utr'])?></div><?php endif?></td>
<td><?php if(in_array($o['status'],['review','pending'],true)):?><div class="row-actions">
    <form method="post"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=h($id)?>"><input type="hidden" name="action" value="approve"><button class="success">Approve</button></form>
    <form method="post"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=h($id)?>"><input type="hidden" name="action" value="reject"><button class="danger" data-confirm="Reject this payment?">Reject</button></form>
</div><?php endif?></td></tr><?php endforeach?></table></div>
<?php render_footer();