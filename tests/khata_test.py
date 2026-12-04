"""Part 133a: Split Book split books for people without an account: bills + split + balances, share (view + add), creator-only delete.
Usage: (EXPENSEFLOW_2FA_OFF=1 php -S 127.0.0.1:8080 -t . router.php)  python3 tests/khata_test.py"""
import subprocess, requests, re
B = 'http://127.0.0.1:8080'
fails = 0
def sql(q): return subprocess.run(['mysql', '--socket=/run/mysqld/mysqld.sock', '-uroot', 'expenseflow_test', '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def ok(c, m):
    global fails
    print(('ok   ' if c else 'FAIL ') + m)
    if not c: fails += 1
h = subprocess.run(['php', '-r', 'echo password_hash("Test#12345",PASSWORD_DEFAULT);'], capture_output=True, text=True).stdout
emails = ('kh1@kh.local', 'kh2@kh.local', 'kh3@kh.local')
for e in emails: sql(f"DELETE FROM users WHERE email='{e}'")
sql("DELETE FROM rate_limit_hits")
for i, e in enumerate(emails):
    sql(f"INSERT INTO users(name,email,password,role,is_admin) VALUES ('KH {i+1}','{e}','{h}','user',0)")
u = [sql(f"SELECT id FROM users WHERE email='{e}'") for e in emails]
for x in u: sql(f"INSERT INTO user_settings (user_id, savings_goal, notifications, setup_done) VALUES ({x}, 20, 1, 1)")
def login(email):
    s = requests.Session()
    r = s.get(B + '/auth/login.php'); tok = re.search(r'name="csrf_token" value="([^"]+)"', r.text)
    d = {'email': email, 'password': 'Test#12345'}
    if tok: d['csrf_token'] = tok.group(1)
    s.post(B + '/auth/login.php', data=d); return s
def tok(s, url):
    return re.search(r'name="csrf_token" value="([^"]+)"', s.get(B + url).text).group(1)
def act(s, d, url='/shared/khata.php'):
    d = dict(d); d['csrf_token'] = tok(s, url)
    return s.post(B + '/shared/khata-action.php', data=d)
s1, s2, s3 = (login(e) for e in emails)
ok('Split Book' in s1.get(B + '/shared/index.php').text and 'khata.php' in s1.get(B + '/shared/groups.php').text, 'Shared overview and Groups link to Split Book')
r = act(s1, {'do': 'create', 'name': 'Shop', 'currency': 'PKR'})
bid = sql("SELECT MAX(id) FROM khata_books")
ok(f'khata-book.php?id={bid}' in r.url, 'creating a split book opens it')
for n in ('Ali', 'Bilal', 'Ali'): act(s1, {'do': 'person', 'book_id': bid, 'name': n}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT COUNT(*) FROM khata_people WHERE book_id={bid}") == '3', 'owner + 2 named people; the duplicate name was refused')
pid = {n: sql(f"SELECT id FROM khata_people WHERE book_id={bid} AND name='{n}'") for n in ('Ali', 'Bilal')}
me = sql(f"SELECT id FROM khata_people WHERE book_id={bid} AND is_owner=1")
def bill(s, title, amt, payer, parts, typ='equal', vals=None, extra=None):
    url = f'/shared/khata-bill.php?book={bid}'
    page = s.get(B + url).text
    d = {'csrf_token': re.search(r'name="csrf_token" value="([^"]+)"', page).group(1), 'ft': re.search(r'name="ft" value="([^"]+)"', page).group(1),
         'book_id': bid, 'title': title, 'amount': amt, 'paid_by': payer, 'split_type': typ, 'bill_date': '2026-01-05', 'note': 'plain note'}
    for p in parts: d[f'part[{p}]'] = '1'
    for k, v in (vals or {}).items(): d[f'val[{k}]'] = v
    return s.post(B + url, data=d)
r = bill(s1, 'Dinner', '1000', me, [me, pid['Ali'], pid['Bilal']])
ok('Bill added' in r.text, 'bill with 3 people saved')
ok(sql("SELECT SUM(share_minor) FROM khata_splits WHERE bill_id=(SELECT MAX(id) FROM khata_bills)") == '100000', 'shares add up to the total')
page = s1.get(f'{B}/shared/khata-book.php?id={bid}').text
ok('plain note' in page and 'Dinner' in page, 'description and note are shown')
ok('Still to collect' in page and 'PKR 666.66' in page and 'from 2 people' in page and 'KH 1</b> collects PKR 666.66' in page, 'top card: owner still has to collect 666.66 from 2 people')
ok('Ali pays KH 1' in page, 'settle up: Ali pays the owner')
r = bill(s1, 'Bad', '100', me, [me, pid['Ali']], 'exact', {me: '10', pid['Ali']: '10'})
ok('add up to the total' in r.text, 'exact split that does not add up is refused')
# share with a user: view + add
r = act(s1, {'do': 'share', 'book_id': bid, 'who': 'KH3@kh.local'}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT COUNT(*) FROM khata_access WHERE book_id={bid}") == '1', 'shared by e-mail')
ok(s2.get(f'{B}/shared/khata-book.php?id={bid}', allow_redirects=True).url.endswith('khata.php'), 'a stranger cannot open it')
t3 = s3.get(f'{B}/shared/khata-book.php?id={bid}').text
ok('Dinner' in t3 and 'Share this split book' not in t3 and 'Delete this split book' not in t3, 'shared user views it, with no owner controls')
r = bill(s3, 'Tea', '300', pid['Bilal'], [me, pid['Bilal']])
ok('Bill added' in r.text, 'shared user can add a bill')
tea = sql("SELECT id FROM khata_bills WHERE title='Tea'")
bill(s3, 'Tea2', '100', pid['Bilal'], [me, pid['Bilal']])
t2 = sql("SELECT id FROM khata_bills WHERE title='Tea2'")
act(s1, {'do': 'delete_bill', 'book_id': bid, 'bill_id': t2}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT COUNT(*) FROM khata_bills WHERE id={t2}") == '0', 'the owner controls the split book and can delete any bill')
act(s3, {'do': 'delete_bill', 'book_id': bid, 'bill_id': tea}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT COUNT(*) FROM khata_bills WHERE id={tea}") == '0', 'the person who added it can delete it')
act(s3, {'do': 'delete_book', 'book_id': bid}, f'/shared/khata-book.php?id={bid}')
act(s3, {'do': 'share', 'book_id': bid, 'who': 'kh2@kh.local'}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT COUNT(*) FROM khata_books WHERE id={bid}") == '1' and sql(f"SELECT COUNT(*) FROM khata_access WHERE book_id={bid}") == '1', 'shared user cannot delete or re-share')
act(s2, {'do': 'person', 'book_id': bid, 'name': 'Hack'}, '/shared/khata.php')
ok(sql(f"SELECT COUNT(*) FROM khata_people WHERE name='Hack'") == '0', 'a stranger cannot add people')
# access levels: view / add / edit
def setrole(r): act(s1, {'do': 'set_role', 'book_id': bid, 'user_id': u[2], 'role': r}, f'/shared/khata-book.php?id={bid}')
setrole('view')
ok(sql(f"SELECT role FROM khata_access WHERE book_id={bid} AND user_id={u[2]}") == 'view', 'owner sets view-only access')
t3 = s3.get(f'{B}/shared/khata-book.php?id={bid}').text
ok('Add a bill' not in t3 and 'Record a payment' not in t3 and 'only view' in t3, 'view-only: no add or payment controls')
r = s3.get(f'{B}/shared/khata-bill.php?book={bid}')
ok('khata-bill' not in r.url and 'view-only' in r.text, 'view-only is sent back from the add-bill page')
cs = tok(s3, f'/shared/khata-book.php?id={bid}')
s3.post(f'{B}/shared/khata-bill.php?book={bid}', data={'csrf_token': cs, 'book_id': bid, 'title': 'Sneaky', 'amount': '50', 'paid_by': me, 'split_type': 'equal', 'bill_date': '2026-01-05', f'part[{me}]': '1', 'ft': 'x'})
ok(sql("SELECT COUNT(*) FROM khata_bills WHERE title='Sneaky'") == '0', 'view-only cannot add a bill (even by posting directly)')
act(s3, {'do': 'person', 'book_id': bid, 'name': 'Nope'}, f'/shared/khata-book.php?id={bid}')
ok(sql("SELECT COUNT(*) FROM khata_people WHERE name='Nope'") == '0', 'view-only cannot add a person')
act(s3, {'do': 'set_role', 'book_id': bid, 'user_id': u[2], 'role': 'edit'}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT role FROM khata_access WHERE book_id={bid} AND user_id={u[2]}") == 'view', 'a shared user cannot raise their own access')
setrole('edit')
dn = sql("SELECT id FROM khata_bills WHERE title='Dinner'")
act(s3, {'do': 'rename_person', 'book_id': bid, 'person_id': pid['Bilal'], 'name': 'Bilal K'}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT name FROM khata_people WHERE id={pid['Bilal']}") == 'Bilal K', 'edit access can rename a person')
act(s3, {'do': 'rename_person', 'book_id': bid, 'person_id': pid['Bilal'], 'name': 'Bilal'}, f'/shared/khata-book.php?id={bid}')
r = bill(s1, 'ToDelete', '10', me, [me])
td = sql("SELECT id FROM khata_bills WHERE title='ToDelete'")
act(s3, {'do': 'delete_bill', 'book_id': bid, 'bill_id': td}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT COUNT(*) FROM khata_bills WHERE id={td}") == '0', "edit access can delete someone else's bill")
act(s3, {'do': 'delete_book', 'book_id': bid}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT COUNT(*) FROM khata_books WHERE id={bid}") == '1', 'edit access still cannot delete the split book')
setrole('add')
# payment
act(s1, {'do': 'payment', 'book_id': bid, 'from': pid['Ali'], 'to': me, 'amount': '333.33', 'paid_on': '2026-01-06'}, f'/shared/khata-book.php?id={bid}')
page = s1.get(f'{B}/shared/khata-book.php?id={bid}').text
ok('Settled' in page and 'Ali pays' not in page, 'paying the whole share settles Ali')
# per-person summary and a part payment
r = bill(s1, 'Lunch', '600', me, [me, pid['Ali']])
act(s1, {'do': 'payment', 'book_id': bid, 'from': pid['Ali'], 'to': me, 'amount': '100', 'paid_on': '2026-01-07'}, f'/shared/khata-book.php?id={bid}')
page = s1.get(f'{B}/shared/khata-book.php?id={bid}').text
ok('Bill share: <b>PKR 633.33</b>' in page and 'Paid: <b>PKR 433.33</b>' in page and 'Remaining: <b>PKR 200.00</b>' in page, 'Ali: share 633.33, paid 433.33, remaining 200')
ok('Record a payment' in page, 'part-payment form is on the page')
act(s1, {'do': 'rename_person', 'book_id': bid, 'person_id': pid['Ali'], 'name': 'Ali Raza'}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT name FROM khata_people WHERE id={pid['Ali']}") == 'Ali Raza', 'owner can rename a person')
act(s3, {'do': 'rename_person', 'book_id': bid, 'person_id': pid['Bilal'], 'name': 'Hacked'}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT name FROM khata_people WHERE id={pid['Bilal']}") == 'Bilal', 'a shared user cannot rename')
# remove person only when unused
act(s1, {'do': 'person', 'book_id': bid, 'name': 'Zed'}, f'/shared/khata-book.php?id={bid}')
z = sql(f"SELECT id FROM khata_people WHERE name='Zed'")
act(s1, {'do': 'remove_person', 'book_id': bid, 'person_id': pid['Ali']}, f'/shared/khata-book.php?id={bid}')
act(s1, {'do': 'remove_person', 'book_id': bid, 'person_id': z}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT COUNT(*) FROM khata_people WHERE id={pid['Ali']}") == '1' and sql(f"SELECT COUNT(*) FROM khata_people WHERE id={z}") == '0', 'only an unused person can be removed')
act(s1, {'do': 'delete_book', 'book_id': bid}, f'/shared/khata-book.php?id={bid}')
ok(sql(f"SELECT COUNT(*) FROM khata_books WHERE id={bid}") == '0' and sql(f"SELECT COUNT(*) FROM khata_splits WHERE bill_id NOT IN (SELECT id FROM khata_bills)") == '0', 'owner deletes the split book and everything in it')
for e in emails: sql(f"DELETE FROM users WHERE email='{e}'")
print('ALL PASSED' if not fails else f'{fails} FAILED'); raise SystemExit(1 if fails else 0)
