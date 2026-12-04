<?php
// One POST endpoint for every split book action. Each action re-checks access on the server.
require_once __DIR__ . '/../modules/shared/boot.php';
require_post_csrf();

$do = (string) ($_POST['do'] ?? '');
$bid = filter_var($_POST['book_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$key = rl_key((string) $user_id);

if ($do === 'create') {
    $name = clean_text($_POST['name'] ?? '', 60);
    $cur = normalize_currency($_POST['currency'] ?? '');
    if ($name === null || $cur === null) {
        $_SESSION['error'] = 'Please enter a name (up to 60 characters) and choose a currency.';
        shared_back('shared/khata.php');
    }
    if (rl_blocked($conn, 'khata_create', $key, 10, 3600)) {
        $_SESSION['error'] = 'You created many split books just now. Please try again later.';
        shared_back('shared/khata.php');
    }
    $id = khata_create($conn, $user_id, $name, $cur, (string) $user['name']);
    if (is_string($id)) {
        $_SESSION['error'] = $id;
        shared_back('shared/khata.php');
    }
    rl_hit($conn, 'khata_create', $key);
    logAction($conn, $user_id, 'khata_create', "Split Book ID: $id");
    $_SESSION['success'] = 'Split Book created. Add the people first, then their bills.';
    shared_back('shared/khata-book.php?id=' . $id);
}

$book = $bid ? khata_book($conn, $bid, $user_id) : null;
if (!$book) {
    $_SESSION['error'] = 'That split book was not found.';
    shared_back('shared/khata.php');
}
$back = 'shared/khata-book.php?id=' . $bid;
$isOwner = $book['role'] === 'owner';
$people = khata_people($conn, $bid);

if ($do === 'person') { // owner, "add" and "edit" access may add names
    $name = clean_text($_POST['name'] ?? '', 40);
    if (!$book['can_add']) {
        $_SESSION['error'] = 'You do not have permission to do that in this split book.';
    } elseif ($name === null) {
        $_SESSION['error'] = 'Please enter a name (up to 40 characters).';
    } else {
        $r = khata_add_person($conn, $bid, $name);
        if (is_string($r)) {
            $_SESSION['error'] = $r;
        } else {
            $_SESSION['success'] = 'Person added.';
        }
    }
} elseif ($do === 'rename_person') {
    $pid = (int) ($_POST['person_id'] ?? 0);
    $name = clean_text($_POST['name'] ?? '', 40);
    if (!$book['can_edit']) {
        $_SESSION['error'] = 'You do not have permission to do that in this split book.';
    } elseif (!isset($people[$pid]) || $people[$pid]['is_owner']) {
        $_SESSION['error'] = 'That person was not found.';
    } elseif ($name === null) {
        $_SESSION['error'] = 'Please enter a name (up to 40 characters).';
    } else {
        $dup = false;
        foreach ($people as $o) { if ($o['id'] !== $pid && mb_strtolower($o['name']) === mb_strtolower($name)) { $dup = true; } }
        if ($dup) {
            $_SESSION['error'] = 'Someone with that name is already in this split book.';
        } else {
            $conn->prepare('UPDATE khata_people SET name = ? WHERE id = ? AND book_id = ?')->execute([$name, $pid, $bid]);
            $_SESSION['success'] = 'Name updated.';
        }
    }
} elseif ($do === 'remove_person') {
    $pid = (int) ($_POST['person_id'] ?? 0);
    if (!$book['can_edit']) {
        $_SESSION['error'] = 'You do not have permission to do that in this split book.';
    } elseif (!isset($people[$pid]) || $people[$pid]['is_owner']) {
        $_SESSION['error'] = 'That person was not found.';
    } elseif (khata_person_used($conn, $bid, $pid)) {
        $_SESSION['error'] = 'This person is in a bill or payment, so they cannot be removed.';
    } else {
        $conn->prepare('DELETE FROM khata_people WHERE id = ? AND book_id = ?')->execute([$pid, $bid]);
        $_SESSION['success'] = 'Person removed.';
    }
} elseif ($do === 'payment') {
    $from = (int) ($_POST['from'] ?? 0);
    $to = (int) ($_POST['to'] ?? 0);
    $amt = parse_amount($_POST['amount'] ?? '');
    $date = valid_date($_POST['paid_on'] ?? date('Y-m-d'));
    if (!$book['can_add']) {
        $_SESSION['error'] = 'You do not have permission to do that in this split book.';
    } elseif (!isset($people[$from], $people[$to]) || $from === $to) {
        $_SESSION['error'] = 'Choose two different people.';
    } elseif ($amt === null || $date === null || $date > date('Y-m-d', strtotime('+1 day'))) {
        $_SESSION['error'] = 'Please enter a valid amount and date.';
    } elseif (rl_blocked($conn, 'khata_pay', $key, 60, 3600)) {
        $_SESSION['error'] = 'You added many payments just now. Please try again later.';
    } else {
        $note = clean_text($_POST['note'] ?? '', 255);
        $conn->prepare('INSERT INTO khata_payments (book_id, from_person, to_person, amount_minor, paid_on, note, created_by) VALUES (?,?,?,?,?,?,?)')
            ->execute([$bid, $from, $to, (int) round($amt * 100), $date, ($note === null || $note === '') ? null : $note, $user_id]);
        rl_hit($conn, 'khata_pay', $key);
        $_SESSION['success'] = 'Payment recorded.';
    }
} elseif ($do === 'delete_payment') {
    $pid = (int) ($_POST['payment_id'] ?? 0);
    $q = $conn->prepare('SELECT created_by FROM khata_payments WHERE id = ? AND book_id = ?');
    $q->execute([$pid, $bid]);
    $by = $q->fetchColumn();
    if ($by === false || !($book['can_edit'] || ((int) $by === $user_id && $book['can_add']))) {
        $_SESSION['error'] = 'Only the person who recorded this payment, or someone with edit access, can delete it.';
    } else {
        $conn->prepare('DELETE FROM khata_payments WHERE id = ?')->execute([$pid]);
        $_SESSION['success'] = 'Payment deleted.';
    }
} elseif ($do === 'delete_bill') {
    $id = (int) ($_POST['bill_id'] ?? 0);
    $q = $conn->prepare('SELECT created_by FROM khata_bills WHERE id = ? AND book_id = ?');
    $q->execute([$id, $bid]);
    $by = $q->fetchColumn();
    if ($by === false || !($book['can_edit'] || ((int) $by === $user_id && $book['can_add']))) {
        $_SESSION['error'] = 'Only the person who added it, or someone with edit access, can delete this bill.';
    } else {
        khata_delete_bill($conn, $id);
        $_SESSION['success'] = 'Bill deleted.';
    }
} elseif ($do === 'share') {
    if (!$isOwner) {
        $_SESSION['error'] = 'Only the owner of this split book can do that.';
    } else {
        $uid = khata_find_user($conn, (string) ($_POST['who'] ?? ''));
        $role = (string) ($_POST['role'] ?? 'add');
        $role = isset(KHATA_ROLES[$role]) ? $role : 'add';
        $cnt = $conn->prepare('SELECT COUNT(*) FROM khata_access WHERE book_id = ?');
        $cnt->execute([$bid]);
        if ($uid <= 0) {
            $_SESSION['error'] = 'No person found with that e-mail or @username.';
        } elseif ($uid === $user_id) {
            $_SESSION['error'] = 'You already own this split book.';
        } elseif ((int) $cnt->fetchColumn() >= KHATA_MAX_SHARES) {
            $_SESSION['error'] = 'You can share a split book with up to 10 people.';
        } else {
            $conn->prepare('INSERT INTO khata_access (book_id, user_id, role) VALUES (?,?,?) ON DUPLICATE KEY UPDATE role = VALUES(role)')->execute([$bid, $uid, $role]);
            logAction($conn, $user_id, 'khata_share', "Split Book ID: $bid, user ID: $uid, access: $role");
            $_SESSION['success'] = t('Shared. Their access:') . ' ' . t(KHATA_ROLES[$role]) . '.';
        }
    }
} elseif ($do === 'set_role') {
    $uid = (int) ($_POST['user_id'] ?? 0);
    $role = (string) ($_POST['role'] ?? '');
    if (!$isOwner) {
        $_SESSION['error'] = 'Only the owner of this split book can do that.';
    } elseif (!isset(KHATA_ROLES[$role])) {
        $_SESSION['error'] = 'Choose what they can do.';
    } else {
        $conn->prepare('UPDATE khata_access SET role = ? WHERE book_id = ? AND user_id = ?')->execute([$role, $bid, $uid]);
        $_SESSION['success'] = 'Access updated.';
    }
} elseif ($do === 'unshare') {
    $uid = (int) ($_POST['user_id'] ?? 0);
    if ($isOwner || $uid === $user_id) { // the owner removes anyone; a person may leave
        $conn->prepare('DELETE FROM khata_access WHERE book_id = ? AND user_id = ?')->execute([$bid, $uid]);
        $_SESSION['success'] = $uid === $user_id ? 'You left this split book.' : 'Access removed.';
        if ($uid === $user_id) {
            shared_back('shared/khata.php');
        }
    } else {
        $_SESSION['error'] = 'Only the owner of this split book can do that.';
    }
} elseif ($do === 'delete_book') {
    if (!$isOwner) {
        $_SESSION['error'] = 'Only the owner of this split book can do that.';
    } else {
        khata_delete_book($conn, $bid);
        logAction($conn, $user_id, 'khata_delete', "Split Book ID: $bid");
        $_SESSION['success'] = 'Split Book deleted.';
        shared_back('shared/khata.php');
    }
}
shared_back($back);
