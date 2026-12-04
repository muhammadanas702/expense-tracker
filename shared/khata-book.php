<?php
require_once __DIR__ . '/../modules/shared/boot.php';
$bid = (int) ($_GET['id'] ?? 0);
$book = $bid ? khata_book($conn, $bid, $user_id) : null;
if (!$book) {
    $_SESSION['error'] = 'That split book was not found.';
    shared_back('shared/khata.php');
}
$isOwner = $book['role'] === 'owner';
$canAdd = $book['can_add'];
$canEdit = $book['can_edit'];
$cur = (string) $book['currency'];
$people = khata_people($conn, $bid);
$bal = khata_balances($conn, $bid);
$act = ef_url('shared/khata-action.php');
$csrf = csrf_field();
$pn = fn($id) => $people[$id]['name'] ?? t('Former member');
$bq = $conn->prepare('SELECT b.*, u.name AS by_name, (SELECT COUNT(*) FROM khata_splits s WHERE s.bill_id = b.id) AS n FROM khata_bills b JOIN users u ON u.id = b.created_by WHERE b.book_id = ? ORDER BY b.bill_date DESC, b.id DESC LIMIT 200');
$bq->execute([$bid]);
$bills = $bq->fetchAll(PDO::FETCH_ASSOC);
$pq = $conn->prepare('SELECT p.*, u.name AS by_name FROM khata_payments p JOIN users u ON u.id = p.created_by WHERE p.book_id = ? ORDER BY p.paid_on DESC, p.id DESC LIMIT 100');
$pq->execute([$bid]);
$pays = $pq->fetchAll(PDO::FETCH_ASSOC);
$aq = $conn->prepare('SELECT u.id, u.name, a.role FROM khata_access a JOIN users u ON u.id = a.user_id WHERE a.book_id = ? ORDER BY a.added_at');
$aq->execute([$bid]);
$shared = $aq->fetchAll(PDO::FETCH_ASSOC);
$owner = shared_names($conn, [(int) $book['owner_id']])[(int) $book['owner_id']] ?? '';
$total = (int) $conn->query('SELECT COALESCE(SUM(amount_minor),0) FROM khata_bills WHERE book_id = ' . $bid)->fetchColumn();

ef_page_start(['title' => $book['name'], 'sub' => $isOwner ? 'Your split book' : t('Shared by %s', $owner), 'mode' => 's', 'active' => 'khata', 'user' => $user]);
?>
<?php $collect = array_sum(array_filter($bal['net'], fn($n) => $n > 0)); $debtors = count(array_filter($bal['net'], fn($n) => $n < 0)); $creditors = array_filter($bal['net'], fn($n) => $n > 0); arsort($creditors); ?>
<div class="G2" style="grid-template-columns:repeat(2,minmax(0,1fr))">
  <div class="g card"><div class="k"><?= e(t('Total bills')) ?></div><div class="v"><?= shared_money($total, $cur) ?></div><div class="k"><?= e(count($bills) === 1 ? t('1 bill') : t('%d bills', count($bills))) ?></div></div>
  <div class="g card"><div class="k"><?= e(t('Still to collect')) ?></div><div class="v <?= $collect > 0 ? 'in' : '' ?>"><?= shared_money($collect, $cur) ?></div>
    <?php if ($collect > 0): ?>
      <?php foreach (array_slice($creditors, 0, 3, true) as $cid => $cn): ?><div class="k" style="overflow-wrap:anywhere"><b><?= e($pn($cid)) ?></b> <?= e(t('collects')) ?> <?= strip_tags(shared_money($cn, $cur)) ?></div><?php endforeach; ?>
      <div class="k"><?= e($debtors === 1 ? t('from 1 person') : t('from %d people', $debtors)) ?></div>
    <?php else: ?><div class="k"><?= e(t('All settled')) ?></div><?php endif; ?>
  </div>
</div>
<?php if ($canAdd): ?>
<a class="btn" style="width:100%;margin:14px 0;text-align:center" href="<?= e(ef_url('shared/khata-bill.php?book=' . $bid)) ?>"><?= ef_icon('pl') ?> <?= e(t('Add a bill')) ?></a>
<?php else: ?>
<p class="k" style="margin:12px 4px"><?= e(t('You can only view this split book.')) ?></p>
<?php endif; ?>

<?php if ($bal['pay']): ?>
<?php shared_panel('Settle up', 'send', count($bal['pay']) === 1 ? t('1 payment waiting') : t('%d payments waiting', count($bal['pay'])), '', 'orange'); ?>
  <?php foreach ($bal['pay'] as $p): ?>
  <div class="row"><?= shared_avatar_for((int) $p['from'], $pn($p['from'])) ?><span><?= e(t('%s pays %s', $pn($p['from']), $pn($p['to']))) ?></span><b><?= shared_money($p['amount'], $cur) ?></b>
    <?php if ($canAdd): ?><form method="POST" action="<?= e($act) ?>" onsubmit="return confirm(<?= e(json_encode(t('Record this payment as done?'))) ?>)"><?= $csrf ?>
      <input type="hidden" name="do" value="payment"><input type="hidden" name="book_id" value="<?= $bid ?>"><input type="hidden" name="from" value="<?= (int) $p['from'] ?>"><input type="hidden" name="to" value="<?= (int) $p['to'] ?>">
      <input type="hidden" name="amount" value="<?= e(shared_from_minor($p['amount'])) ?>"><input type="hidden" name="paid_on" value="<?= e(date('Y-m-d')) ?>">
      <button class="btn sm o" type="submit"><?= e(t('Mark paid')) ?></button></form><?php endif; ?></div>
  <?php endforeach; ?>
<?php shared_panel_end(); ?>
<?php endif; ?>

<?php shared_panel('Everyone\'s balance', 'bar', count($people) === 1 ? t('1 person') : t('%d people', count($people))); ?>
  <?php foreach ($people as $id => $p): $n = $bal['net'][$id] ?? 0; $sh = $bal['share'][$id] ?? 0; $pd = $bal['paid'][$id] ?? 0; ?>
  <div class="row" style="flex-wrap:wrap"><?= shared_avatar_for($id, $p['name']) ?><span style="flex:1 1 0;min-width:0;overflow-wrap:anywhere"><?= e($p['name']) ?><?= $p['is_owner'] ? ' <small>' . e(t('owner')) . '</small>' : '' ?></span>
    <b style="flex:none" class="<?= $n > 0 ? 'in' : ($n < 0 ? 'ex' : 'k') ?>"><?= $n === 0 ? e(t('Settled')) : ($n > 0 ? e(t('gets %s', strip_tags(shared_money($n, $cur)))) : e(t('owes %s', strip_tags(shared_money(-$n, $cur))))) ?></b>
    <div class="k" style="flex:1 1 100%;display:flex;flex-wrap:wrap;gap:4px 14px;font-size:.78rem">
      <span><?= e(t('Bill share')) ?>: <b><?= strip_tags(shared_money($sh, $cur)) ?></b></span>
      <span><?= e(t('Paid')) ?>: <b><?= strip_tags(shared_money(max(0, $pd), $cur)) ?></b></span>
      <span><?= e(t('Remaining')) ?>: <b><?= strip_tags(shared_money(max(0, $sh - $pd), $cur)) ?></b></span>
    </div>
    <?php if ($canEdit && !$p['is_owner']): ?>
    <details style="flex:1 1 100%"><summary class="k" style="cursor:pointer;font-size:.78rem;text-align:end"><?= e(t('Edit name')) ?></summary>
    <div style="display:flex;gap:8px;margin-top:8px;align-items:center">
      <form method="POST" action="<?= e($act) ?>" autocomplete="off" style="display:flex;gap:6px;flex:1;min-width:0"><?= $csrf ?><input type="hidden" name="do" value="rename_person"><input type="hidden" name="book_id" value="<?= $bid ?>"><input type="hidden" name="person_id" value="<?= $id ?>">
        <input class="inp" type="text" name="name" maxlength="40" required value="<?= e($p['name']) ?>" aria-label="<?= e(t('Name')) ?>" style="flex:1;min-width:0;padding:6px 10px">
        <button class="btn sm o" type="submit"><?= e(t('Rename')) ?></button></form>
      <?php if (!khata_person_used($conn, $bid, $id)): ?>
      <form method="POST" action="<?= e($act) ?>" onsubmit="return confirm(<?= e(json_encode(t('Remove this person?'))) ?>)"><?= $csrf ?><input type="hidden" name="do" value="remove_person"><input type="hidden" name="book_id" value="<?= $bid ?>"><input type="hidden" name="person_id" value="<?= $id ?>">
        <button class="btn sm o" type="submit" aria-label="<?= e(t('Remove')) ?>"><?= ef_icon('tr') ?></button></form>
      <?php endif; ?>
    </div></details>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  <?php if ($canAdd): ?><form method="POST" action="<?= e($act) ?>" autocomplete="off" style="display:flex;gap:8px;margin-top:12px"><?= $csrf ?><input type="hidden" name="do" value="person"><input type="hidden" name="book_id" value="<?= $bid ?>">
    <input class="inp" type="text" name="name" maxlength="40" required placeholder="<?= e(t('Add a name, e.g. Ali')) ?>" aria-label="<?= e(t('Name')) ?>" style="flex:1;min-width:0">
    <button class="btn" type="submit"><?= e(t('Add')) ?></button></form><?php endif; ?>
<?php shared_panel_end(); ?>

<?php if ($canAdd && count($people) > 1): ?>
<?php shared_panel('Record a payment', 'ck', 'Part or full, any amount'); ?>
  <form method="POST" action="<?= e($act) ?>" autocomplete="off"><?= $csrf ?><input type="hidden" name="do" value="payment"><input type="hidden" name="book_id" value="<?= $bid ?>">
    <div class="fgrid2">
      <div class="fl"><label for="pf"><?= e(t('Who paid')) ?></label><select class="inp" id="pf" name="from"><?php foreach ($people as $id => $p): ?><option value="<?= $id ?>"<?= !$p['is_owner'] ? ' selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
      <div class="fl"><label for="pt"><?= e(t('Paid to')) ?></label><select class="inp" id="pt" name="to"><?php foreach ($people as $id => $p): ?><option value="<?= $id ?>"<?= $p['is_owner'] ? ' selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
    </div>
    <div class="fgrid2">
      <div class="fl"><label for="pa"><?= e(t('Amount')) ?> (<?= e($cur) ?>)</label><input class="inp amt" id="pa" type="number" inputmode="decimal" step="0.01" min="0.01" max="99999999.99" name="amount" placeholder="0.00" required></div>
      <div class="fl"><label for="pd"><?= e(t('Date')) ?></label><input class="inp" id="pd" type="date" name="paid_on" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" required></div>
    </div>
    <div class="fl"><label for="pn"><?= e(t('Note (optional)')) ?></label><input class="inp" id="pn" type="text" name="note" maxlength="255"></div>
    <button class="btn" type="submit" style="width:100%"><?= e(t('Record payment')) ?></button>
  </form>
<?php shared_panel_end(); ?>
<?php endif; ?>

<?php shared_panel('Bills', 'rcp', $bills ? (count($bills) === 1 ? t('1 bill') : t('%d bills', count($bills))) : 'No bills yet'); ?>
  <?php if (!$bills): ?><p class="k" style="padding:8px 0"><?= e(t('No bills yet. Tap "Add a bill" to write the first one.')) ?></p><?php endif; ?>
  <?php foreach ($bills as $b): $mineB = $canEdit || ((int) $b['created_by'] === $user_id && $canAdd); ?>
  <div class="row" style="flex-wrap:wrap"><span style="flex:1 1 55%;min-width:0;overflow-wrap:anywhere"><b><?= e($b['title']) ?></b><small><?= e(t('Paid by %s', $pn((int) $b['paid_by']))) ?> · <?= e(t('split between %d', (int) $b['n'])) ?> · <?= e($b['bill_date']) ?></small>
    <?php if ($b['note']): ?><small><?= e($b['note']) ?></small><?php endif; ?>
    <?php if ((int) $b['created_by'] !== $user_id): ?><small><?= e(t('Added by %s', $b['by_name'])) ?></small><?php endif; ?></span>
    <b style="flex:none"><?= shared_money((int) $b['amount_minor'], $cur) ?></b>
    <?php if ($mineB): ?>
    <span style="flex:1 1 100%;display:flex;gap:8px;justify-content:flex-end">
    <a class="btn sm o" href="<?= e(ef_url('shared/khata-bill.php?book=' . $bid . '&edit=' . (int) $b['id'])) ?>"><?= e(t('Edit')) ?></a>
    <form method="POST" action="<?= e($act) ?>" onsubmit="return confirm(<?= e(json_encode(t('Delete this entry?'))) ?>)"><?= $csrf ?><input type="hidden" name="do" value="delete_bill"><input type="hidden" name="book_id" value="<?= $bid ?>"><input type="hidden" name="bill_id" value="<?= (int) $b['id'] ?>">
      <button class="btn sm o" type="submit"><?= e(t('Delete')) ?></button></form>
    </span>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
<?php shared_panel_end(); ?>

<?php if ($pays): ?>
<?php shared_panel('Payments made', 'ck', count($pays) === 1 ? t('1 payment') : t('%d payments', count($pays))); ?>
  <?php foreach ($pays as $p): ?>
  <div class="row"><span><?= e(t('%s paid %s', $pn((int) $p['from_person']), $pn((int) $p['to_person']))) ?><small><?= e($p['paid_on']) ?><?= $p['note'] ? ' · ' . e($p['note']) : '' ?></small></span><b><?= shared_money((int) $p['amount_minor'], $cur) ?></b>
    <?php if ($canEdit || ((int) $p['created_by'] === $user_id && $canAdd)): ?>
    <form method="POST" action="<?= e($act) ?>" onsubmit="return confirm(<?= e(json_encode(t('Delete this entry?'))) ?>)"><?= $csrf ?><input type="hidden" name="do" value="delete_payment"><input type="hidden" name="book_id" value="<?= $bid ?>"><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
      <button class="btn sm o" type="submit"><?= e(t('Delete')) ?></button></form>
    <?php endif; ?></div>
  <?php endforeach; ?>
<?php shared_panel_end(); ?>
<?php endif; ?>

<?php if ($isOwner): ?>
<?php shared_panel('Share this split book', 'link', $shared ? (count($shared) === 1 ? t('1 person') : t('%d people', count($shared))) : 'Only you can see it'); ?>
  <p class="k" style="margin-bottom:10px"><?= e(t('Choose what each person can do. Only you can share, change access, or delete the split book.')) ?></p>
  <?php foreach ($shared as $s): ?>
  <div class="row" style="flex-wrap:wrap"><?= shared_avatar_for((int) $s['id'], $s['name']) ?><span style="flex:1 1 0;min-width:0;overflow-wrap:anywhere"><?= e($s['name']) ?></span>
    <form method="POST" action="<?= e($act) ?>" onsubmit="return confirm(<?= e(json_encode(t('Remove access?'))) ?>)"><?= $csrf ?><input type="hidden" name="do" value="unshare"><input type="hidden" name="book_id" value="<?= $bid ?>"><input type="hidden" name="user_id" value="<?= (int) $s['id'] ?>">
      <button class="btn sm o" type="submit"><?= e(t('Remove')) ?></button></form>
    <form method="POST" action="<?= e($act) ?>" style="flex:1 1 100%"><?= $csrf ?><input type="hidden" name="do" value="set_role"><input type="hidden" name="book_id" value="<?= $bid ?>"><input type="hidden" name="user_id" value="<?= (int) $s['id'] ?>">
      <select class="inp" name="role" aria-label="<?= e(t('Access')) ?>" onchange="this.form.submit()" style="padding:8px 10px"><?php foreach (KHATA_ROLES as $rk => $rl): ?><option value="<?= e($rk) ?>"<?= $s['role'] === $rk ? ' selected' : '' ?>><?= e(t($rl)) ?></option><?php endforeach; ?></select></form></div>
  <?php endforeach; ?>
  <form method="POST" action="<?= e($act) ?>" autocomplete="off" style="margin-top:12px"><?= $csrf ?><input type="hidden" name="do" value="share"><input type="hidden" name="book_id" value="<?= $bid ?>">
    <div class="fl"><label for="who"><?= e(t('Share with')) ?></label><input class="inp" id="who" type="text" name="who" maxlength="120" required placeholder="<?= e(t('E-mail or @username')) ?>"></div>
    <div class="fl"><label for="role"><?= e(t('They can')) ?></label><select class="inp" id="role" name="role"><?php foreach (KHATA_ROLES as $rk => $rl): ?><option value="<?= e($rk) ?>"<?= $rk === 'add' ? ' selected' : '' ?>><?= e(t($rl)) ?></option><?php endforeach; ?></select>
      <small class="k"><?= e(t('Edit access can also change or delete anyone\'s bills and payments and rename people.')) ?></small></div>
    <button class="btn" type="submit" style="width:100%"><?= e(t('Share')) ?></button></form>
<?php shared_panel_end(); ?>
<form method="POST" action="<?= e($act) ?>" onsubmit="return confirm(<?= e(json_encode(t('Delete this split book and all its bills? This cannot be undone.'))) ?>)"><?= $csrf ?><input type="hidden" name="do" value="delete_book"><input type="hidden" name="book_id" value="<?= $bid ?>">
  <button class="btn o" type="submit" style="width:100%"><?= e(t('Delete this split book')) ?></button></form>
<?php else: ?>
<p class="k" style="margin:4px"><?= e(t('Your access:')) ?> <b><?= e(t(KHATA_ROLES[$book['role']] ?? 'View only')) ?></b></p>
<form method="POST" action="<?= e($act) ?>" onsubmit="return confirm(<?= e(json_encode(t('Leave this split book?'))) ?>)"><?= $csrf ?><input type="hidden" name="do" value="unshare"><input type="hidden" name="book_id" value="<?= $bid ?>"><input type="hidden" name="user_id" value="<?= $user_id ?>">
  <button class="btn o" type="submit" style="width:100%"><?= e(t('Leave this split book')) ?></button></form>
<?php endif; ?>
<?php ef_page_end(['mode' => 's', 'active' => 'khata', 'scripts' => '']);
