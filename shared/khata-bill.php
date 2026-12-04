<?php
require_once __DIR__ . '/../modules/shared/boot.php';
$bid = (int) ($_GET['book'] ?? $_POST['book_id'] ?? 0);
$book = $bid ? khata_book($conn, $bid, $user_id) : null;
if (!$book) {
    $_SESSION['error'] = 'That split book was not found.';
    shared_back('shared/khata.php');
}
if (!$book['can_add']) {
    $_SESSION['error'] = 'You have view-only access to this split book.';
    shared_back('shared/khata-book.php?id=' . $bid);
}
$people = khata_people($conn, $bid);
$ids = array_keys($people);
$editId = (int) ($_GET['edit'] ?? 0);
$existing = null;
if ($editId > 0) {
    $q = $conn->prepare('SELECT * FROM khata_bills WHERE id = ? AND book_id = ?');
    $q->execute([$editId, $bid]);
    $existing = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$existing || !($book['can_edit'] || (int) $existing['created_by'] === $user_id)) {
        $_SESSION['error'] = 'Only the person who added it, or someone with edit access, can edit this bill.';
        shared_back('shared/khata-book.php?id=' . $bid);
    }
}
$old = ['title' => '', 'amount' => '', 'paid_by' => (string) ($ids[0] ?? ''), 'split_type' => 'equal', 'bill_date' => date('Y-m-d'), 'note' => '', 'part' => [], 'val' => []];
foreach ($ids as $i) { $old['part'][(string) $i] = '1'; }
if ($existing) {
    $old = ['title' => $existing['title'], 'amount' => shared_from_minor((int) $existing['amount_minor']), 'paid_by' => (string) $existing['paid_by'], 'split_type' => $existing['split_type'],
        'bill_date' => $existing['bill_date'], 'note' => (string) $existing['note'], 'part' => [], 'val' => []];
    $sq = $conn->prepare('SELECT person_id, share_minor, weight FROM khata_splits WHERE bill_id = ?');
    $sq->execute([$editId]);
    foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $old['part'][(string) $r['person_id']] = '1';
        if ($existing['split_type'] === 'exact') { $old['val'][(string) $r['person_id']] = shared_from_minor((int) $r['share_minor']); }
        elseif ($r['weight'] !== null) { $old['val'][(string) $r['person_id']] = rtrim(rtrim((string) $r['weight'], '0'), '.'); }
    }
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (['title', 'amount', 'paid_by', 'split_type', 'bill_date', 'note'] as $f) {
        $v = $_POST[$f] ?? $old[$f];
        $old[$f] = is_string($v) ? $v : $old[$f];
    }
    $old['part'] = [];
    foreach ((array) ($_POST['part'] ?? []) as $pid => $v) {
        if (is_scalar($v) && ctype_digit((string) $pid)) { $old['part'][(string) $pid] = '1'; }
    }
    $old['val'] = [];
    foreach ((array) ($_POST['val'] ?? []) as $pid => $v) {
        if (is_string($v) && ctype_digit((string) $pid)) { $old['val'][(string) $pid] = trim($v); }
    }
    $title = clean_text($old['title'], 100);
    $amount = parse_amount($old['amount']);
    $date = valid_date($old['bill_date']);
    $payer = ctype_digit($old['paid_by']) ? (int) $old['paid_by'] : 0;
    $note = trim($old['note']) === '' ? null : clean_text($old['note'], 255);
    $type = $old['split_type'];
    $parts = array_values(array_filter(array_map('intval', array_keys($old['part'])), fn($i) => in_array($i, $ids, true)));
    $key = rl_key((string) $user_id);
    $ft = (string) ($_POST['ft'] ?? '');
    if (!csrf_valid()) {
        $error = 'Your session expired. Please try again.';
    } elseif (!shared_token_valid($ft)) {
        shared_back('shared/khata-book.php?id=' . $bid);
    } elseif (!$existing && rl_blocked($conn, 'khata_bill', $key, 60, 3600)) {
        $error = 'You added many bills just now. Please try again later.';
    } elseif ($title === null) {
        $error = 'Please enter a description (up to 100 characters).';
    } elseif ($amount === null) {
        $error = 'Please enter a valid total amount greater than zero.';
    } elseif ($date === null || $date > date('Y-m-d', strtotime('+1 day'))) {
        $error = 'Please choose a valid date (not in the future).';
    } elseif (!in_array($payer, $ids, true)) {
        $error = 'The person who paid must be in this split book.';
    } elseif (!isset(SHARED_SPLIT_TYPES[$type])) {
        $error = 'Please choose how to split.';
    } elseif (trim($old['note']) !== '' && $note === null) {
        $error = 'The note is too long (255 characters at most).';
    } else {
        $totalMinor = (int) round($amount * 100);
        $inputs = [];
        foreach ($parts as $pid) { $inputs[$pid] = $old['val'][(string) $pid] ?? ''; }
        $res = shared_compute_split($totalMinor, $type, $parts, $inputs);
        if (is_string($res)) {
            $error = $res;
        } else {
            try {
                shared_token_use($ft);
                $id = khata_save_bill($conn, $bid, $user_id, ['title' => $title, 'note' => $note, 'amount_minor' => $totalMinor, 'paid_by' => $payer, 'split_type' => $type, 'bill_date' => $date], $res, $existing ? $editId : 0);
                if (!$existing) { rl_hit($conn, 'khata_bill', $key); }
                logAction($conn, $user_id, $existing ? 'khata_edit_bill' : 'khata_add_bill', "Split Book ID: $bid, bill ID: $id");
                if (!$existing) { khata_notify($conn, $book, $user_id, (string) $user['name'], 'bill', $title); }
                $_SESSION['success'] = $existing ? 'Bill updated.' : 'Bill added and split.';
                shared_back('shared/khata-book.php?id=' . $bid);
            } catch (Throwable $e) {
                error_log('ExpenseFlow split book bill save failed: ' . $e->getMessage());
                $error = 'Something went wrong. Please try again.';
            }
        }
    }
}
$ftoken = ($_SERVER['REQUEST_METHOD'] === 'POST' && shared_token_valid($_POST['ft'] ?? null)) ? (string) $_POST['ft'] : shared_token_new();
ef_page_start(['title' => $existing ? 'Edit bill' : 'Add a bill', 'sub' => $book['name'], 'mode' => 's', 'active' => 'khata', 'user' => $user]);
?>
<div class="g" style="max-width:720px;margin:0 auto;padding:16px">
<?php if ($error !== ''): ?><div class="msg err" role="alert"><?= e(t((string) $error)) ?></div><?php endif; ?>
  <form method="POST" autocomplete="off" id="sx" data-type="<?= e($old['split_type']) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="book_id" value="<?= $bid ?>"><input type="hidden" name="ft" value="<?= e($ftoken) ?>">
    <div class="fl"><label for="title"><?= e(t('Description')) ?></label>
      <input class="inp" id="title" type="text" name="title" maxlength="100" value="<?= e($old['title']) ?>" placeholder="<?= e(t('e.g. Dinner, Hotel, Petrol')) ?>" required></div>
    <div class="fl"><label for="amount"><?= e(t('Total amount')) ?> (<?= e($book['currency']) ?>)</label>
      <input class="inp amt" id="amount" type="number" inputmode="decimal" step="0.01" min="0.01" max="99999999.99" name="amount" value="<?= e($old['amount']) ?>" placeholder="0.00" required></div>
    <div class="fl"><label for="paid_by"><?= e(t('Paid by')) ?></label>
      <select class="inp" id="paid_by" name="paid_by">
        <?php foreach ($people as $m): ?><option value="<?= (int) $m['id'] ?>"<?= (string) $m['id'] === $old['paid_by'] ? ' selected' : '' ?>><?= e($m['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="fl"><label><?= e(t('Split')) ?></label>
      <div class="chips">
        <?php foreach (SHARED_SPLIT_TYPES as $k => $label): ?>
        <label><input type="radio" name="split_type" value="<?= e($k) ?>"<?= $old['split_type'] === $k ? ' checked' : '' ?>><span class="chip"><?= e(t($label)) ?></span></label>
        <?php endforeach; ?>
      </div></div>
    <div class="fl"><label><?= e(t('Split between')) ?></label>
      <?php foreach ($people as $m): $pid = (int) $m['id']; ?>
      <div class="row" style="gap:12px">
        <label style="display:flex;align-items:center;gap:10px;flex:1;min-width:0;text-transform:none;letter-spacing:0;font-size:.85rem;color:var(--tx);cursor:pointer">
          <input type="checkbox" name="part[<?= $pid ?>]" value="1" class="pc"<?= isset($old['part'][(string) $pid]) ? ' checked' : '' ?>>
          <?= shared_avatar_for($pid, $m['name']) ?><span style="overflow-wrap:anywhere"><?= e($m['name']) ?></span>
        </label>
        <span class="vw" style="display:flex;align-items:center;gap:6px">
          <input class="inp vi" style="width:104px;padding:8px 10px" type="text" inputmode="decimal" name="val[<?= $pid ?>]" value="<?= e($old['val'][(string) $pid] ?? '') ?>" aria-label="Value for <?= e($m['name']) ?>">
          <small class="vu k" style="min-width:22px"></small>
        </span>
        <b class="pv k" style="min-width:84px;text-align:right"></b>
      </div>
      <?php endforeach; ?>
      <p class="k" id="sum" style="margin-top:8px" aria-live="polite"></p>
    </div>
    <div class="fl"><label for="bill_date"><?= e(t('Date')) ?></label>
      <input class="inp" id="bill_date" type="date" name="bill_date" value="<?= e($old['bill_date']) ?>" max="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" required></div>
    <div class="fl"><label for="note"><?= e(t('Note (optional)')) ?></label>
      <input class="inp" id="note" type="text" name="note" maxlength="255" value="<?= e($old['note']) ?>"></div>
    <button class="btn" type="submit" style="width:100%;padding:14px"><?= e(t($existing ? 'Save changes' : 'Add bill')) ?></button>
    <a class="btn o" style="width:100%;margin-top:8px;text-align:center" href="<?= e(ef_url('shared/khata-book.php?id=' . $bid)) ?>"><?= e(t('Cancel')) ?></a>
  </form>
</div>
<?php
$js = <<<'JS'
<script>(function(){var f=document.getElementById("sx");if(!f)return;
var amt=f.amount,sum=document.getElementById("sum"),rows=[].slice.call(f.querySelectorAll(".row")).filter(function(r){return r.querySelector(".pc")});
var cur=function(){return (f.querySelector('input[name=split_type]:checked')||{}).value||"equal"};
var num=function(v){v=parseFloat(String(v).replace(",","."));return isFinite(v)&&v>0?v:0};
function upd(){var t=cur(),total=Math.round(num(amt.value)*100),sel=rows.filter(function(r){return r.querySelector(".pc").checked}),n=sel.length,acc=0,tot=0;
rows.forEach(function(r){var on=r.querySelector(".pc").checked,vi=r.querySelector(".vi"),vw=r.querySelector(".vw"),vu=r.querySelector(".vu"),pv=r.querySelector(".pv");
vw.style.display=(t==="equal"||!on)?"none":"flex";vu.textContent=t==="percent"?"%":(t==="shares"?"sh":"");vi.placeholder=t==="exact"?"0.00":(t==="percent"?"0":"1");
if(on&&t!=="equal"){var v=num(vi.value);acc+=t==="exact"?Math.round(v*100):Math.round(v*100)}});
var base=0;sel.forEach(function(r){base+=Math.round(num(r.querySelector(".vi").value)*100)});
rows.forEach(function(r){var on=r.querySelector(".pc").checked,pv=r.querySelector(".pv"),v=Math.round(num(r.querySelector(".vi").value)*100),s="";
if(on&&total>0){if(t==="equal"&&n)s=(total/n/100).toFixed(2);else if(t==="exact")s=(v/100).toFixed(2);else if(t==="percent")s=(total*v/10000/100).toFixed(2);else if(t==="shares"&&base>0)s=(total*v/base/100).toFixed(2)}pv.textContent=s?"≈ "+s:""});
if(t==="exact"){var left=total-base;sum.textContent=total?(left===0?"Amounts add up.":(left>0?(left/100).toFixed(2)+" left to assign.":(-left/100).toFixed(2)+" too much.")):""}
else if(t==="percent"){sum.textContent=(base/100).toFixed(2)+"% of 100%"}else{sum.textContent=n?n+" selected":"Choose at least one person."}}
f.addEventListener("submit",function(){var b=f.querySelector('button[type=submit]');if(b){setTimeout(function(){b.disabled=true},0)}});f.addEventListener("input",upd);f.addEventListener("change",upd);
var p=document.getElementById("personal"),cb=document.getElementById("catbox");if(p&&cb){var t2=function(){cb.style.display=p.checked?"block":"none"};p.addEventListener("change",t2);t2()}
upd()})()</script>
JS;

ef_page_end(['mode' => 's', 'active' => 'khata', 'scripts' => $js]);
