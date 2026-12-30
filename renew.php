<?php 
require_once __DIR__.'/config.php';
$u=require_login();
if($u['role']==='owner')redirect('owner_plans.php');
$plans=plan_catalog();
$s=db_read('owner_gateway_settings',[]);
$orders=db_read('orders',[]);

if($_SERVER['REQUEST_METHOD']==='POST'){
    post_only();
    $act = $_POST['action'] ?? '';
    
    // Upload Proof
    if($act === 'upload_proof'){
        $id=(string)($_POST['order_id']??'');
        if(isset($orders[$id]) && (string)($orders[$id]['buyer_panel_id']??'')===(string)$u['id'] && ($orders[$id]['method']??'')==='manual' && ($orders[$id]['status']??'')==='pending'){
            try {
                $path=save_upload($_FILES['proof']??[],'proof');
                if(!$path) throw new RuntimeException('Choose a screenshot.');
                $orders[$id]['proof_path']=$path;
                $orders[$id]['status']='review';
                db_write('orders',$orders);
                flash('Screenshot submitted. Wait for owner approval.');
            } catch(Throwable $e){ flash($e->getMessage(),'err'); }
        }
        redirect('renew.php?order='.rawurlencode($id));
    }
    
    // Verify Payment
    if($act === 'verify'){
        $id=(string)($_POST['order_id']??'');
        $o=$orders[$id]??null;
        if($o && (string)$o['buyer_panel_id']===(string)$u['id'] && $o['status']==='pending'){
            try {
                $res = verify_gateway_payment($o['method'], $s, $o);
                if($res['paid']){
                    $users=db_read('panel_users',[]);
                    $uid=(string)$u['id'];
                    $users[$uid]['expires_at']=max(time(),(int)($users[$uid]['expires_at']??0))+((int)$o['days']*86400);
                    $users[$uid]['plan_name']=$o['plan_name'];
                    $users[$uid]['plan_id']=$o['plan_id'];
                    db_write('panel_users',$users);
                    
                    $orders[$id]['status']='paid';
                    $orders[$id]['utr']=$res['utr'];
                    $orders[$id]['paid_at']=time();
                    db_write('orders',$orders);
                    flash('Payment verified and subscription renewed.');
                } else {
                    flash('Payment not verified yet. Pay exact amount and retry.','err');
                }
            } catch(Throwable $e){ flash('Error: '.$e->getMessage(),'err'); }
        }
        redirect('renew.php?order='.rawurlencode($id));
    }

    // Create Order
    $pid=(string)($_POST['plan']??'');
    if(!isset($plans[$pid])){flash('Choose a valid plan.','err');redirect('renew.php');}
    $p=$plans[$pid];
    $method=$s['method']??'manual';
    $orderId=new_id('ord_');
    $o=['id'=>$orderId,'owner_id'=>$u['id'],'buyer_panel_id'=>$u['id'],'amount'=>(float)$p['price'],'plan_id'=>$pid,'plan_name'=>$p['name'],'days'=>(int)$p['days'],'method'=>$method,'status'=>'pending','created_at'=>time(),'bot_id'=>null,'buyer_chat_id'=>null,'group_link'=>null,'purpose'=>'subscription'];
    
    try{
        if($method==='manual'){
            if(empty($s['upi_id'])||!preg_match('/^[A-Za-z0-9._-]{2,}@[A-Za-z0-9.-]{2,}$/',$s['upi_id']))throw new RuntimeException('Set a valid UPI ID in Payment Settings.');
            $upi='upi://pay?'.http_build_query(['pa'=>$s['upi_id'],'pn'=>$s['payee_name']??'Merchant','am'=>number_format((float)$p['price'],2,'.',''),'cu'=>'INR','tn'=>'Renew '.$orderId]);
            $o['qr_url']='https://api.qrserver.com/v1/create-qr-code/?size=300x300&data='.rawurlencode($upi);
        }elseif($method==='famgateway'){
            if(empty($s['fam_api_key']))throw new RuntimeException('Set FamGateway API key first.');
            $d=http_json('https://famgateway.in/api/qr.php?'.http_build_query(['api_key'=>$s['fam_api_key'],'amount'=>$p['price'],'customer_name'=>$u['username'],'redirect_url'=>public_url('renew.php')]));
            if(($d['status']??'')!=='success')throw new RuntimeException($d['message']??'FamGateway error');
            $o['gateway_order_id']=$d['data']['order_id'];
            $o['expected_amount']=(float)($d['data']['amount'] ?? $p['price']);
            $o['checkout_url']=$d['data']['checkout_url']??'';
            $o['qr_url']=$d['data']['qr_url']??'';
        }else{
            if(empty($s['auto_api_key']))throw new RuntimeException('Set the adapter API key first.');
            $base=rtrim((string)($s['auto_base']??site_setting('gateway_auto_base','https://gateway.anujbots.in/')),'/').'/';
            $d=http_json($base.'autoqr.php?'.http_build_query(['api_key'=>$s['auto_api_key'],'amount'=>$p['price']]));
            if(($d['status']??'')!=='success')throw new RuntimeException($d['message']??'QR creation failed');
            $o['gateway_order_id']=$d['data']['order_id'];
            $o['expected_amount']=(float)($d['data']['amount'] ?? $p['price']);
            $o['qr_url']=$d['data']['qr_url']??'';
        }
    }catch(Throwable $e){flash($e->getMessage(),'err');redirect('renew.php');}
    $orders[$orderId]=$o;db_write('orders',$orders);
    redirect('renew.php?order='.rawurlencode($orderId));
}

if(isset($_GET['order'])){
    $id=(string)$_GET['order'];$o=$orders[$id]??null;
    if(!$o||(string)$o['buyer_panel_id']!==(string)$u['id']){http_response_code(404);exit('Order not found');}
    render_header('Renewal Payment');
    ?>
    <h1>Renewal Payment</h1>
    <div class="card">
        <p>Plan: <b><?=h($o['plan_name'])?></b> · Amount: <b>₹<?=h($o['amount'])?></b></p>
        <p>Order: <span class="mono"><?=h($id)?></span></p>
        <?php if(!empty($o['checkout_url'])):?><p><a class="btn" href="<?=h($o['checkout_url'])?>" target="_blank" rel="noopener">Open secure checkout</a></p><?php endif?>
        <?php if(!empty($o['qr_url'])):?><img class="qr" src="<?=h($o['qr_url'])?>" alt="Payment QR"><?php endif?>
        <p>Status: <span class="pill"><?=h($o['status'])?></span></p>
        
        <?php if($o['method']==='manual'&&$o['status']==='pending'):?>
            <form method="post" enctype="multipart/form-data" class="form">
                <?=csrf_field()?><input type="hidden" name="action" value="upload_proof"><input type="hidden" name="order_id" value="<?=h($id)?>">
                <div class="field"><label>Upload payment screenshot</label><input type="file" name="proof" accept="image/jpeg,image/png,image/webp" required></div>
                <button>Submit for approval</button>
            </form>
        <?php elseif(in_array($o['method'],['famgateway','slice','paytm'])&&$o['status']==='pending'):?>
            <form method="post">
                <?=csrf_field()?><input type="hidden" name="action" value="verify"><input type="hidden" name="order_id" value="<?=h($id)?>">
                <button class="success">Check payment status</button>
            </form>
        <?php endif?>
    </div>
    <?php render_footer();exit;
}
render_header('Renewal');
?>
<h1>Renew subscription</h1>
<div class="card">
    <p>Current plan: <?=h($u['plan_name']??'—')?>. Choose a plan below.</p>
    <form method="post" class="form">
        <?=csrf_field()?>
        <div class="field"><label>Subscription plan</label>
            <select name="plan">
                <?php foreach($plans as $id=>$p):?><option value="<?=h($id)?>"><?=h($p['name'])?> — ₹<?=h($p['price'])?> / <?=h($p['days'])?> days</option><?php endforeach?>
            </select>
        </div>
        <button>Create payment</button>
    </form>
</div>
<?php render_footer();