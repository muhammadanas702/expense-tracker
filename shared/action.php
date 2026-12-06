<?php
// One POST endpoint for every group action. Each action re-checks membership/ownership on the server.
require_once __DIR__ . '/../modules/shared/boot.php';
require_post_csrf();

$do = (string) ($_POST['do'] ?? '');
$gid = filter_var($_POST['group_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;

if ($do === 'create') {
    $key = rl_key((string) $user_id);
    if (rl_blocked($conn, 'shared_create', $key, 10, 3600)) {
        $_SESSION['error'] = 'You created many groups just now. Please try again later.';
        shared_back('shared/groups.php');
    }
    $name = clean_text($_POST['name'] ?? '', 60);
    if ($name === null) {
        $_SESSION['error'] = 'Please enter a group name (up to 60 characters).';
        shared_back('shared/groups.php');
    }
    $err = null;
    $id = shared_create_group($conn, $user_id, $name, (string) ($_POST['icon'] ?? ''), $err);
    if ($id === null) {
        $_SESSION['error'] = $err ?? 'Could not create the group.';
        shared_back('shared/groups.php');
    }
    rl_hit($conn, 'shared_create', $key);
    shared_emit($conn, $id, $user_id, 'group_create', ['title' => $name]);
    logAction($conn, $user_id, 'shared_create_group', "Group ID: $id");
    $_SESSION['success'] = 'Group created. Invite your friends with the link below.';
    shared_back('shared/group.php?id=' . $id);
}

if ($do === 'invite_friend' || $do === 'invite_accept' || $do === 'invite_decline') {
    if ($do === 'invite_friend') {
        $fid = filter_var($_POST['friend_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $r = shared_invite_friend($conn, $gid, $user_id, $fid);
        $_SESSION[$r['ok'] ? 'success' : 'error'] = $r['msg'];
        shared_back('shared/group.php?id=' . $gid . '#grp-invite');
    }
    $iid = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    $r = shared_invite_respond($conn, $user_id, $iid, $do === 'invite_accept' ? 'accept' : 'decline');
    $_SESSION[$r['ok'] ? 'success' : 'error'] = $r['msg'];
    shared_back(!empty($r['group']) ? 'shared/group.php?id=' . (int) $r['group'] : 'shared/groups.php');
}

if ($do === 'join') {
    $code = (string) ($_POST['code'] ?? '');
    $key = rl_key((string) $user_id);
    if (rl_blocked($conn, 'shared_join', $key, 20, 3600)) {
        $_SESSION['error'] = 'Too many attempts. Please try again later.';
        shared_back('shared/groups.php');
    }
    $g = null;
    if (preg_match('/^[0-9a-f]{32}$/', $code)) {
        $q = $conn->prepare('SELECT id, name FROM shared_groups WHERE invite_code = ? AND is_direct = 0');
        $q->execute([$code]);
        $g = $q->fetch(PDO::FETCH_ASSOC);
    }
    if (!$g) {
        rl_hit($conn, 'shared_join', $key);
        $_SESSION['error'] = 'This invite link is not valid any more.';
        shared_back('shared/groups.php');
    }
    $res = shared_add_member($conn, (int) $g['id'], $user_id);
    if ($res === 'full') {
        $_SESSION['error'] = 'This group is full, or you are in the maximum number of groups.';
        shared_back('shared/groups.php');
    }
    if ($res === 'joined') {
        $others = array_map(fn($m) => (int) $m['id'], shared_members_of($conn, (int) $g['id']));
        shared_emit($conn, (int) $g['id'], $user_id, 'member_join', [], $others);
        logAction($conn, $user_id, 'shared_join_group', 'Group ID: ' . (int) $g['id']);
        $_SESSION['success'] = t('You joined %s.', $g['name']);
    }
    shared_back('shared/group.php?id=' . (int) $g['id']);
}

// Everything below needs a group the signed-in user belongs to.
$group = $gid ? shared_group_for($conn, $gid, $user_id) : null;
if (!$group) {
    http_response_code(404);
    $_SESSION['error'] = 'Group not found.';
    shared_back('shared/groups.php');
}
$isOwner = $group['my_role'] === 'owner';
if (!empty($group['is_direct']) && in_array($do, ['rename', 'regen', 'remove', 'leave', 'delete', 'invite_friend'], true)) {
    $_SESSION['error'] = 'This is your private account with one friend. It has no members to change.';
    shared_back('shared/group.php?id=' . $gid);
}
$back = 'shared/group.php?id=' . $gid;

switch ($do) {
    case 'rename':
        if (!$isOwner) { $_SESSION['error'] = 'Only the group owner can do that.'; break; }
        $name = clean_text($_POST['name'] ?? '', 60);
        if ($name === null) { $_SESSION['error'] = 'Please enter a group name (up to 60 characters).'; break; }
        $conn->prepare('UPDATE shared_groups SET name = ?, icon = ? WHERE id = ?')->execute([$name, shared_icon_key($_POST['icon'] ?? ''), $gid]);
        if ($name !== $group['name']) { shared_emit($conn, $gid, $user_id, 'group_rename', ['title' => $name]); }
        logAction($conn, $user_id, 'shared_rename_group', "Group ID: $gid");
        $_SESSION['success'] = 'Group updated.';
        break;

    case 'regen':
        if (!$isOwner) { $_SESSION['error'] = 'Only the group owner can do that.'; break; }
        $conn->prepare('UPDATE shared_groups SET invite_code = ? WHERE id = ?')->execute([shared_new_code(), $gid]);
        logAction($conn, $user_id, 'shared_new_invite', "Group ID: $gid");
        $_SESSION['success'] = 'New invite link created. The old link no longer works.';
        break;

    case 'remove':
        if (!$isOwner) { $_SESSION['error'] = 'Only the group owner can do that.'; break; }
        $uid = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        if ($uid === $user_id) { $_SESSION['error'] = 'You are the owner. Delete the group instead.'; break; }
        if (shared_has_open_balance($conn, $gid, $uid)) { $_SESSION['error'] = 'This member still owes or is owed money. Settle up first.'; break; }
        shared_remove_member($conn, $gid, $uid);
        shared_emit($conn, $gid, $user_id, 'member_remove', ['target_id' => $uid], [$uid]);
        logAction($conn, $user_id, 'shared_remove_member', "Group ID: $gid, user ID: $uid");
        $_SESSION['success'] = 'Member removed.';
        break;

    case 'leave':
        if ($isOwner) { $_SESSION['error'] = 'The owner cannot leave. Delete the group instead.'; break; }
        if (shared_has_open_balance($conn, $gid, $user_id)) { $_SESSION['error'] = 'You still owe or are owed money in this group. Settle up before leaving.'; break; }
        shared_remove_member($conn, $gid, $user_id);
        shared_emit($conn, $gid, $user_id, 'member_leave', [], [(int) $group['owner_id']]);
        logAction($conn, $user_id, 'shared_leave_group', "Group ID: $gid");
        $_SESSION['success'] = 'You left the group.';
        shared_back('shared/groups.php');

    case 'delete_expense':
        $xid = filter_var($_POST['expense_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $x = $xid ? shared_expense_get($conn, $xid, $gid) : null;
        if (!$x) { $_SESSION['error'] = 'Expense not found.'; break; }
        if (!shared_can_edit($x, $group, $user_id, $conn)) { $_SESSION['error'] = 'Only the person who added it can delete this expense.'; break; }
        $involved = array_merge(array_keys(shared_splits_of($conn, $xid)), [(int) $x['paid_by']]);
        shared_expense_delete($conn, $x);
        shared_emit($conn, $gid, $user_id, 'expense_delete', ['title' => $x['title'], 'amount_minor' => (int) $x['amount_minor'], 'currency' => $x['currency']], $involved);
        logAction($conn, $user_id, 'shared_delete_expense', "Group ID: $gid, expense ID: $xid");
        $_SESSION['success'] = 'Expense deleted.';
        break;

    case 'settle_share':
    case 'unsettle_share':
        $xid = filter_var($_POST['expense_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $who = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $x = $xid ? shared_expense_get($conn, $xid, $gid) : null;
        if (!$x || !$who) { $_SESSION['error'] = 'Expense not found.'; break; }
        $err = $do === 'settle_share' ? shared_share_settle($conn, $group, $x, $who, $user_id) : shared_share_unsettle($conn, $x, $who, $user_id);
        if ($err !== '') { $_SESSION['error'] = $err; break; }
        if ($do === 'settle_share') {
            $sh = $conn->prepare('SELECT share_minor FROM shared_splits WHERE expense_id = ? AND user_id = ?');
            $sh->execute([$xid, $who]);
            shared_emit($conn, $gid, $who, 'settle', ['amount_minor' => (int) $sh->fetchColumn(), 'currency' => $x['currency'], 'target_id' => (int) $x['paid_by'], 'by' => $user_id], [$who, (int) $x['paid_by']]);
            logAction($conn, $user_id, 'shared_settle_share', "Group ID: $gid, expense ID: $xid, user ID: $who");
            $_SESSION['success'] = 'Marked as paid. Balances updated.';
        } else {
            logAction($conn, $user_id, 'shared_unsettle_share', "Group ID: $gid, expense ID: $xid, user ID: $who");
            $_SESSION['success'] = 'Marked as pending again. Balances updated.';
        }
        break;

    case 'delete_settlement':
        $sid = filter_var($_POST['settlement_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $st = $sid ? shared_settlement_get($conn, $sid, $gid) : null;
        if (!$st) { $_SESSION['error'] = 'Payment not found.'; break; }
        if (!shared_can_manage((int) $st['created_by'], $gid, $group, $user_id, $conn)) { $_SESSION['error'] = 'Only the person who recorded it can delete this payment.'; break; }
        $conn->prepare('DELETE FROM shared_settlements WHERE id = ?')->execute([$sid]);
        $conn->prepare('UPDATE shared_splits SET settled_at = NULL, settled_by = NULL, settlement_id = NULL WHERE settlement_id = ?')->execute([$sid]);
        shared_emit($conn, $gid, (int) $st['from_user'], 'settle_delete', ['amount_minor' => (int) $st['amount_minor'], 'currency' => $st['currency'], 'target_id' => (int) $st['to_user'], 'by' => $user_id], [(int) $st['from_user'], (int) $st['to_user']]);
        logAction($conn, $user_id, 'shared_delete_settlement', "Group ID: $gid, settlement ID: $sid");
        $_SESSION['success'] = 'Payment deleted.';
        break;

    case 'delete':
        if (!$isOwner) { $_SESSION['error'] = 'Only the group owner can do that.'; break; }
        shared_delete_group($conn, $gid);
        logAction($conn, $user_id, 'shared_delete_group', "Group ID: $gid");
        $_SESSION['success'] = 'Group deleted.';
        shared_back('shared/groups.php');

    default:
        $_SESSION['error'] = 'Unknown action.';
}
shared_back($back);
