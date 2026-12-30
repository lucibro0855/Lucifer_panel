<?php 
require_once __DIR__.'/config.php'; 
$u=require_login(); 

// Handle Approve/Reject directly from dashboard
if($_SERVER['REQUEST_METHOD']==='POST' && $u['role']!=='owner'){
    post_only();
    $id=(string)($_POST['order_id']??'');$act=(string)($_POST['action']??'');
    $orders=db_read('orders',[]);
    if(isset($orders[$id]) && (string)($orders[$id]['owner_id']??'')===(string)$u['id']){
        if($act==='approve' && in_array($orders[$id]['status'],['review','pending'])){
            $orders[$id]['status']='paid';$orders[$id]['paid_at']=time();
            db_write('orders',$orders);
            $bots=db_read('bots',[]);
            $b=$bots[$orders[$id]['bot_id']]??null;
            if($b){
                try{
                    $msg="🎉 <b>Payment approved!</b>\n\nPlan: ".$orders[$id]['plan_name']."\n\n🔗 <b>Join Link:</b>\n".$orders[$id]['group_link'];
                    telegram_api($b['token'],'sendMessage',['chat_id'=>$orders[$id]['buyer_chat_id'],'text'=>$msg,'parse_mode'=>'HTML']);
                }catch(Throwable $e){}
            }
            flash('Payment approved and link sent to user.');
        } elseif($act==='reject'){
            $orders[$id]['status']='rejected';
            db_write('orders',$orders);
            flash('Payment rejected.');
        }
    }
    redirect('dashboard.php');
}

render_header('Dashboard'); 

$users=db_read('panel_users',[]);
$bots=db_read('bots',[]);
$orders=db_read('orders',[]);
$myBots=array_filter($bots,fn($b)=>$u['role']==='owner'||(string)$b['owner_id']===(string)$u['id']);
$myOrders=array_filter($orders,fn($o)=>$u['role']==='owner'||(string)$o['owner_id']===(string)$u['id']);
$activeBots=count(array_filter($myBots,fn($b)=>($b['status']??'')==='running'));
$pending=count(array_filter($myOrders,fn($o)=>($o['status']??'')==='pending'||($o['status']??'')==='review'));
$revenue=array_sum(array_map(fn($o)=>($o['status']??'')==='paid'?(float)$o['amount']:0,$myOrders));
?>
<div class="top"><h1>Dashboard</h1><span class="pill"><?=h(strtoupper($u['role']))?></span></div>
<div class="grid">
    <div class="card"><div class="muted">Bots</div><div class="metric"><?=count($myBots)?></div></div>
    <div class="card"><div class="muted">Running bots</div><div class="metric"><?=$activeBots?></div></div>
    <div class="card"><div class="muted">Pending payments</div><div class="metric"><?=$pending?></div></div>
    <div class="card"><div class="muted">Recorded revenue</div><div class="metric">₹<?=number_format($revenue,2)?></div></div>
</div>

<?php if($u['role']==='owner'):?>
    <div class="card"><h2>Owner overview</h2><p>Total panel users: <b><?=count($users)-1?></b></p><p>Owner can create accounts and assign subscription expiry from <a href="users.php">Users</a>.</p><a class="btn" href="users.php">Manage users</a></div>
<?php else: $left=(int)($u['expires_at']??0);?>
    <div class="card" style="margin-bottom:20px;">
        <h2>Your subscription</h2>
        <p>Plan: <b><?=h($u['plan_name']??'Not assigned')?></b></p>
        <p>Expires: <b><?= $left?date('d M Y H:i',$left):'Not set' ?></b></p>
        <p style="font-size:18px;margin-top:15px;">Time remaining: <b data-countdown="<?=$left?>" style="color:#6d7cff;">Calculating…</b></p>
        <p><a class="btn" href="renew.php">Renew plan</a> <a class="btn secondary" href="bot_settings.php">Configure bot</a></p>
    </div>

    <h2 style="margin-top:30px;">Recent Pending Orders (Bots)</h2>
    <div class="table-wrap">
        <table>
            <tr><th>Order / Date</th><th>Buyer Info</th><th>Plan / Amount</th><th>Proof</th><th>Actions</th></tr>
            <?php 
            $has_pending = false;
            foreach(array_reverse($myOrders,true) as $id=>$o):
                if(($o['status']??'')==='pending' || ($o['status']??'')==='review'):
                    $has_pending = true;
            ?>
            <tr>
                <td class="mono"><?=h($id)?><div class="muted small"><?=date('d M Y H:i',(int)($o['created_at']??time()))?></div></td>
                <td>
                    <b>Chat ID:</b> <span class="mono"><?=h($o['buyer_chat_id']??'—')?></span>
                    <?php 
                    $buyers = db_read('telegram_buyers',[]);
                    $b_info = $buyers[(string)($o['buyer_chat_id']??'')] ?? null;
                    if($b_info && !empty($b_info['username'])) echo "<div class='muted small'>@".h($b_info['username'])."</div>";
                    elseif($b_info && !empty($b_info['first_name'])) echo "<div class='muted small'>".h($b_info['first_name'])."</div>";
                    ?>
                </td>
                <td><?=h($o['plan_name']??'—')?><div class="muted small">₹<?=h($o['amount']??0)?></div></td>
                <td>
                    <?php if(!empty($o['proof_file_id'])):?>
                        <a href="payments.php?view_proof=<?=rawurlencode($id)?>" target="_blank" class="btn secondary" style="padding:5px 10px;font-size:12px;">View Photo</a>
                    <?php elseif(!empty($o['proof_path'])):?>
                        <a href="<?=h($o['proof_path'])?>" target="_blank" class="btn secondary" style="padding:5px 10px;font-size:12px;">View File</a>
                    <?php else:?>—<?php endif?>
                </td>
                <td>
                    <div class="row-actions">
                        <?php if(($o['status']??'')==='pending' && ($o['method']??'')==='manual'):?>
                            <form method="post"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=h($id)?>"><input type="hidden" name="action" value="approve"><button class="success" style="padding:6px 12px;font-size:13px;">Approve</button></form>
                        <?php elseif(($o['status']??'')==='review'):?>
                            <form method="post"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=h($id)?>"><input type="hidden" name="action" value="approve"><button class="success" style="padding:6px 12px;font-size:13px;">Approve</button></form>
                        <?php endif?>
                        <form method="post"><?=csrf_field()?><input type="hidden" name="order_id" value="<?=h($id)?>"><input type="hidden" name="action" value="reject"><button class="danger" style="padding:6px 12px;font-size:13px;" data-confirm="Reject?">Reject</button></form>
                    </div>
                </td>
            </tr>
            <?php endif; endforeach; ?>
            <?php if(!$has_pending): ?><tr><td colspan="5" style="text-align:center;padding:20px;">No pending orders.</td></tr><?php endif; ?>
        </table>
    </div>
<?php endif; ?>
<?php render_footer(); ?>