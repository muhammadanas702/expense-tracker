<?php
/**
 * Split Book (split book): a private split book for people who have no account. The owner writes names, bills with a description and
 * the same split types as groups. The owner can also give another ExpenseFlow user access to view it and add bills.
 * Pure helpers on top of split.php / balance.php; one currency per ledger.
 */
require_once __DIR__ . '/split.php';
require_once __DIR__ . '/balance.php';

const KHATA_MAX_BOOKS = 20;
const KHATA_MAX_PEOPLE = 30;
const KHATA_MAX_BILLS = 2000;
const KHATA_MAX_SHARES = 10;
/** What a shared person may do: view = look only; add = + add bills, payments, names; edit = + change or delete anyone's bills and payments, rename or remove people. */
const KHATA_ROLES = ['view' => 'View only', 'add' => 'View and add', 'edit' => 'View, add and edit'];

function khata_ensure_schema(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $conn->exec("CREATE TABLE IF NOT EXISTS `khata_books` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `owner_id` INT UNSIGNED NOT NULL, `name` VARCHAR(60) NOT NULL,
        `currency` VARCHAR(3) NOT NULL DEFAULT 'PKR', `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`id`), KEY `idx_khata_books_owner` (`owner_id`)) $t");
    $conn->exec("CREATE TABLE IF NOT EXISTS `khata_people` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `book_id` INT UNSIGNED NOT NULL, `name` VARCHAR(40) NOT NULL,
        `is_owner` TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (`id`), UNIQUE KEY `uq_khata_people` (`book_id`, `name`)) $t");
    $conn->exec("CREATE TABLE IF NOT EXISTS `khata_bills` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `book_id` INT UNSIGNED NOT NULL, `title` VARCHAR(100) NOT NULL,
        `note` VARCHAR(255) NULL DEFAULT NULL, `amount_minor` BIGINT UNSIGNED NOT NULL, `paid_by` INT UNSIGNED NOT NULL, `created_by` INT UNSIGNED NOT NULL,
        `split_type` VARCHAR(8) NOT NULL DEFAULT 'equal', `bill_date` DATE NOT NULL, `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`), KEY `idx_khata_bills_book` (`book_id`, `bill_date`, `id`)) $t");
    $conn->exec("CREATE TABLE IF NOT EXISTS `khata_splits` (`bill_id` INT UNSIGNED NOT NULL, `person_id` INT UNSIGNED NOT NULL, `share_minor` BIGINT UNSIGNED NOT NULL,
        `weight` DECIMAL(12,2) NULL DEFAULT NULL, PRIMARY KEY (`bill_id`, `person_id`)) $t");
    $conn->exec("CREATE TABLE IF NOT EXISTS `khata_payments` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `book_id` INT UNSIGNED NOT NULL, `from_person` INT UNSIGNED NOT NULL,
        `to_person` INT UNSIGNED NOT NULL, `amount_minor` BIGINT UNSIGNED NOT NULL, `paid_on` DATE NOT NULL, `note` VARCHAR(255) NULL DEFAULT NULL,
        `created_by` INT UNSIGNED NOT NULL, `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`id`), KEY `idx_khata_pay_book` (`book_id`, `paid_on`, `id`)) $t");
    $conn->exec("CREATE TABLE IF NOT EXISTS `khata_access` (`book_id` INT UNSIGNED NOT NULL, `user_id` INT UNSIGNED NOT NULL, `added_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`book_id`, `user_id`), KEY `idx_khata_access_user` (`user_id`)) $t");
    if (!$conn->query("SHOW COLUMNS FROM khata_access LIKE 'role'")->fetch()) {
        $conn->exec("ALTER TABLE khata_access ADD COLUMN `role` VARCHAR(6) NOT NULL DEFAULT 'add'");
    }
    $done = true;
}

/** The split book if this user may open it. 'role' = owner | edit | add | view, plus can_add / can_edit flags. Otherwise null. */
function khata_book(PDO $conn, int $bookId, int $userId): ?array
{
    $q = $conn->prepare('SELECT b.*, (b.owner_id = ?) AS is_owner, (SELECT a.role FROM khata_access a WHERE a.book_id = b.id AND a.user_id = ?) AS acc FROM khata_books b WHERE b.id = ?');
    $q->execute([$userId, $userId, $bookId]);
    $b = $q->fetch(PDO::FETCH_ASSOC);
    if (!$b || (!(int) $b['is_owner'] && $b['acc'] === null)) {
        return null;
    }
    $b['role'] = (int) $b['is_owner'] ? 'owner' : (isset(KHATA_ROLES[$b['acc']]) ? $b['acc'] : 'view');
    $b['can_add'] = in_array($b['role'], ['owner', 'edit', 'add'], true);
    $b['can_edit'] = in_array($b['role'], ['owner', 'edit'], true);
    return $b;
}

/** Split Books the user owns or was given access to. */
function khata_books_of(PDO $conn, int $userId): array
{
    $q = $conn->prepare('SELECT b.id, b.name, b.currency, b.owner_id, u.name AS owner_name,
        (SELECT COUNT(*) FROM khata_people p WHERE p.book_id = b.id) AS people, (SELECT COUNT(*) FROM khata_bills x WHERE x.book_id = b.id) AS bills
        FROM khata_books b JOIN users u ON u.id = b.owner_id
        WHERE b.owner_id = ? OR b.id IN (SELECT book_id FROM khata_access WHERE user_id = ?) ORDER BY b.id DESC');
    $q->execute([$userId, $userId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function khata_people(PDO $conn, int $bookId): array
{
    $q = $conn->prepare('SELECT id, name, is_owner FROM khata_people WHERE book_id = ? ORDER BY is_owner DESC, id');
    $q->execute([$bookId]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int) $r['id']] = ['id' => (int) $r['id'], 'name' => $r['name'], 'is_owner' => (int) $r['is_owner']];
    }
    return $out;
}

/** Creates a split book with the owner as the first person. Returns the id or an error string. */
function khata_create(PDO $conn, int $userId, string $name, string $currency, string $ownerName)
{
    $n = $conn->prepare('SELECT COUNT(*) FROM khata_books WHERE owner_id = ?');
    $n->execute([$userId]);
    if ((int) $n->fetchColumn() >= KHATA_MAX_BOOKS) {
        return 'You have reached the limit of ledgers.';
    }
    $conn->beginTransaction();
    try {
        $conn->prepare('INSERT INTO khata_books (owner_id, name, currency) VALUES (?,?,?)')->execute([$userId, $name, $currency]);
        $id = (int) $conn->lastInsertId();
        $conn->prepare('INSERT INTO khata_people (book_id, name, is_owner) VALUES (?,?,1)')->execute([$id, mb_substr($ownerName, 0, 40)]);
        $conn->commit();
        return $id;
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        error_log('ExpenseFlow split book create failed: ' . $e->getMessage());
        return 'Something went wrong. Please try again.';
    }
}

/** Adds a named person. Returns the id or an error string. */
function khata_add_person(PDO $conn, int $bookId, string $name)
{
    $people = khata_people($conn, $bookId);
    if (count($people) >= KHATA_MAX_PEOPLE) {
        return 'This split book already has the most people it can hold.';
    }
    foreach ($people as $p) {
        if (mb_strtolower($p['name']) === mb_strtolower($name)) {
            return 'Someone with that name is already in this ledger.';
        }
    }
    $conn->prepare('INSERT INTO khata_people (book_id, name, is_owner) VALUES (?,?,0)')->execute([$bookId, $name]);
    return (int) $conn->lastInsertId();
}

/** Net per person (positive = is owed) and the fewest payments that settle it. */
function khata_balances(PDO $conn, int $bookId): array
{
    $ids0 = array_keys(khata_people($conn, $bookId));
    $share = array_fill_keys($ids0, 0);
    $paid = array_fill_keys($ids0, 0);
    $q = $conn->prepare('SELECT id, paid_by, amount_minor FROM khata_bills WHERE book_id = ?');
    $q->execute([$bookId]);
    $ids = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $paid[(int) $b['paid_by']] = ($paid[(int) $b['paid_by']] ?? 0) + (int) $b['amount_minor'];
        $ids[] = (int) $b['id'];
    }
    if ($ids) {
        foreach ($conn->query('SELECT person_id, share_minor FROM khata_splits WHERE bill_id IN (' . implode(',', $ids) . ')') as $r) {
            $share[(int) $r['person_id']] = ($share[(int) $r['person_id']] ?? 0) + (int) $r['share_minor'];
        }
    }
    $q = $conn->prepare('SELECT from_person, to_person, amount_minor FROM khata_payments WHERE book_id = ?');
    $q->execute([$bookId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $paid[(int) $p['from_person']] = ($paid[(int) $p['from_person']] ?? 0) + (int) $p['amount_minor'];
        $paid[(int) $p['to_person']] = ($paid[(int) $p['to_person']] ?? 0) - (int) $p['amount_minor'];
    }
    // net = what the person has put in (bills they paid + money they handed over - money they received) minus their share of every bill
    $net = [];
    foreach (array_unique(array_merge(array_keys($share), array_keys($paid))) as $id) {
        $net[$id] = ($paid[$id] ?? 0) - ($share[$id] ?? 0);
    }
    return ['net' => $net, 'share' => $share, 'paid' => $paid, 'pay' => shared_simplify($net)];
}

/** Saves a new bill (or replaces $editId) with its split. $res is the result of shared_compute_split. */
function khata_save_bill(PDO $conn, int $bookId, int $userId, array $f, array $res, int $editId = 0): int
{
    $conn->beginTransaction();
    try {
        if ($editId > 0) {
            $conn->prepare('UPDATE khata_bills SET title=?, note=?, amount_minor=?, paid_by=?, split_type=?, bill_date=? WHERE id=? AND book_id=?')
                ->execute([$f['title'], $f['note'], $f['amount_minor'], $f['paid_by'], $f['split_type'], $f['bill_date'], $editId, $bookId]);
            $conn->prepare('DELETE FROM khata_splits WHERE bill_id = ?')->execute([$editId]);
            $id = $editId;
        } else {
            $conn->prepare('INSERT INTO khata_bills (book_id, title, note, amount_minor, paid_by, created_by, split_type, bill_date) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$bookId, $f['title'], $f['note'], $f['amount_minor'], $f['paid_by'], $userId, $f['split_type'], $f['bill_date']]);
            $id = (int) $conn->lastInsertId();
        }
        $ins = $conn->prepare('INSERT INTO khata_splits (bill_id, person_id, share_minor, weight) VALUES (?,?,?,?)');
        foreach ($res['shares'] as $pid => $share) {
            $ins->execute([$id, $pid, $share, $res['weights'][$pid] ?? null]);
        }
        $conn->commit();
        return $id;
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
}

function khata_delete_bill(PDO $conn, int $billId): void
{
    $conn->prepare('DELETE FROM khata_splits WHERE bill_id = ?')->execute([$billId]);
    $conn->prepare('DELETE FROM khata_bills WHERE id = ?')->execute([$billId]);
}

function khata_delete_book(PDO $conn, int $bookId): void
{
    $conn->prepare('DELETE FROM khata_splits WHERE bill_id IN (SELECT id FROM khata_bills WHERE book_id = ?)')->execute([$bookId]);
    foreach (['khata_bills', 'khata_payments', 'khata_people', 'khata_access'] as $t) {
        $conn->prepare("DELETE FROM $t WHERE book_id = ?")->execute([$bookId]);
    }
    $conn->prepare('DELETE FROM khata_books WHERE id = ?')->execute([$bookId]);
}

/** A person who is in no bill and no payment can be removed. */
function khata_person_used(PDO $conn, int $bookId, int $personId): bool
{
    $q = $conn->prepare('SELECT (SELECT COUNT(*) FROM khata_bills WHERE book_id = ? AND paid_by = ?) + (SELECT COUNT(*) FROM khata_splits s JOIN khata_bills b ON b.id = s.bill_id WHERE b.book_id = ? AND s.person_id = ?)
        + (SELECT COUNT(*) FROM khata_payments WHERE book_id = ? AND (from_person = ? OR to_person = ?))');
    $q->execute([$bookId, $personId, $bookId, $personId, $bookId, $personId, $personId]);
    return (int) $q->fetchColumn() > 0;
}

/** Finds a user by e-mail or @username for sharing. */
function khata_find_user(PDO $conn, string $who): int
{
    if (function_exists('friends_username_ensure')) {
        friends_username_ensure($conn);
    }
    $who = strtolower(trim($who));
    $q = $conn->prepare('SELECT id FROM users WHERE email = ? OR username = ? LIMIT 1');
    $q->execute([$who, ltrim($who, '@')]);
    return (int) $q->fetchColumn();
}

/** Tells the owner and everyone the split book is shared with (except the person who did it). Never throws. */
function khata_notify(PDO $conn, array $book, int $actorId, string $actorName, string $kind, string $what = ''): void
{
    try {
        if (!function_exists('push_notify_i18n')) {
            $f = __DIR__ . '/../push/lib.php';
            if (!is_file($f)) {
                return;
            }
            require_once $f;
        }
        $q = $conn->prepare('SELECT user_id FROM khata_access WHERE book_id = ?');
        $q->execute([(int) $book['id']]);
        $to = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        $to[] = (int) $book['owner_id'];
        $to = array_values(array_diff(array_unique($to), [$actorId]));
        if ($kind === 'share') { // only the person who just got access
            $to = [(int) $what];
        }
        if (!$to) {
            return;
        }
        $name = (string) $book['name'];
        $url = 'shared/khata-book.php?id=' . (int) $book['id'];
        push_notify_i18n($conn, $to, function () use ($kind, $actorName, $name, $what) {
            if ($kind === 'share') {
                return [t('A split book was shared with you'), t('%s shared "%s" with you. You can view it and add bills.', $actorName, $name)];
            }
            return [$name, t('%s added a bill: %s', $actorName, $what)];
        }, $url);
    } catch (Throwable $e) {
        error_log('ExpenseFlow split book notify failed: ' . $e->getMessage());
    }
}
