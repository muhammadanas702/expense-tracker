"""Part 136: each group expense shows who added it (with time), who paid, who it is divided between, and a per-person Paid/Pending
status with Mark paid / Undo; the group page lists Pending and Settled expenses separately and balances stay right.
Usage: (EXPENSEFLOW_2FA_OFF=1 php -S 127.0.0.1:8080 -t . router.php)  python3 tests/shared_expense_status_test.py"""
import subprocess, requests, re
B = 'http://127.0.0.1:8080'
fails = 0
def sql(q): return subprocess.run(['mysql', '--socket=/run/mysqld/mysqld.sock', '-uroot', 'expenseflow_test', '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def ok(c, m):
    global fails
    print(('ok   ' if c else 'FAIL ') + m)
    if not c: fails += 1
h = subprocess.run(['php', '-r', 'echo password_hash("Test#12345",PASSWORD_DEFAULT);'], capture_output=True, text=True).stdout
emails = ('st1@st.local', 'st2@st.local', 'st3@st.local', 'st4@st.local')
for e in emails: sql(f"DELETE FROM users WHERE email='{e}'")
sql("DELETE FROM rate_limit_hits")
for i, e in enumerate(emails): sql(f"INSERT INTO users(name,email,password,role,is_admin) VALUES ('ST {i+1}','{e}','{h}','user',0)")
u = [sql(f"SELECT id FROM users WHERE email='{e}'") for e in emails]
for x in u: sql(f"INSERT INTO user_settings (user_id, savings_goal, notifications, setup_done) VALUES ({x}, 20, 1, 1)")
def login(email):
    s = requests.Session(); r = s.get(B + '/auth/login.php'); tok = re.search(r'name="csrf_token" value="([^"]+)"', r.text)
    d = {'email': email, 'password': 'Test#12345'}
    if tok: d['csrf_token'] = tok.group(1)
    s.post(B + '/auth/login.php', data=d); return s
S = [login(e) for e in emails]
def tok(s, url): return re.search(r'name="csrf_token" value="([^"]+)"', s.get(B + url).text).group(1)
def post(s, d, gid):
    d = dict(d); d['group_id'] = gid; d['csrf_token'] = tok(s, f'/shared/group.php?id={gid}')
    return s.post(B + '/shared/action.php', data=d)
sql(f"INSERT INTO shared_groups (owner_id,name,invite_code,icon) VALUES ({u[0]},'Trip','stcode{u[0]}','trip')")
g = sql("SELECT MAX(id) FROM shared_groups")
for i, x in enumerate(u[:3]): sql(f"INSERT INTO shared_members (group_id,user_id,role) VALUES ({g},{x},'{'owner' if i == 0 else 'member'}')")
def expense(title, amt, payer, users):
    sql(f"INSERT INTO shared_expenses (group_id,title,amount_minor,currency,paid_by,created_by,split_type,expense_date) VALUES ({g},'{title}',{amt},'PKR',{payer},{payer},'equal',CURDATE())")
    x = sql("SELECT MAX(id) FROM shared_expenses")
    for w in users: sql(f"INSERT INTO shared_splits (expense_id,user_id,share_minor) VALUES ({x},{w},{amt // len(users)})")
    return x
x1 = expense('Hotel', 90000, u[0], u[:3])          # ST1 paid, ST2 and ST3 owe 300 each
x2 = expense('Solo', 5000, u[1], [u[1]])       # only the payer: settled by nature
page = S[0].get(f'{B}/shared/group.php?id={g}').text
ok('Pending expenses' in page and 'Settled expenses' in page, 'page has Pending and Settled sections')
ok('Added by You' in page and re.search(r'\d{2} \w{3} \d{4}, \d{2}:\d{2} [AP]M', page) is not None, 'shows who added it, with the time')
ok('Divided between' in page and 'Paid the bill' in page and page.count('>Pending<') == 2, 'lists the people, payer marked, two pending')
net = lambda uid: int(sql(f"SELECT COALESCE((SELECT SUM(amount_minor) FROM shared_expenses WHERE group_id={g} AND paid_by={uid}),0) - COALESCE((SELECT SUM(s.share_minor) FROM shared_splits s JOIN shared_expenses e ON e.id=s.expense_id WHERE e.group_id={g} AND s.user_id={uid}),0) + COALESCE((SELECT SUM(amount_minor) FROM shared_settlements WHERE group_id={g} AND from_user={uid}),0) - COALESCE((SELECT SUM(amount_minor) FROM shared_settlements WHERE group_id={g} AND to_user={uid}),0)"))
ok(net(u[0]) == 60000 and net(u[1]) == -30000 + 5000 - 5000, 'before: ST1 is owed 600, ST2 owes 300')
# stranger (not in the expense) cannot mark
post(S[3], {'do': 'settle_share', 'expense_id': x1, 'user_id': u[1]}, g)
ok(sql(f"SELECT COUNT(*) FROM shared_settlements WHERE group_id={g}") == '0', 'a non-member cannot mark a share paid')
# ST3 cannot mark ST2's share
post(S[2], {'do': 'settle_share', 'expense_id': x1, 'user_id': u[1]}, g)
ok(sql(f"SELECT COUNT(*) FROM shared_settlements WHERE group_id={g}") == '0', 'another member cannot mark someone else\'s share')
# debtor marks own share
post(S[1], {'do': 'settle_share', 'expense_id': x1, 'user_id': u[1]}, g)
ok(sql(f"SELECT COUNT(*) FROM shared_settlements WHERE group_id={g} AND from_user={u[1]} AND to_user={u[0]} AND amount_minor=30000") == '1', 'the debtor marks their share paid: a payment is recorded')
ok(net(u[1]) == 0 + (5000 - 5000) and net(u[0]) == 30000, 'balances follow: ST2 settled, ST1 is owed 300')
post(S[1], {'do': 'settle_share', 'expense_id': x1, 'user_id': u[1]}, g)
ok(sql(f"SELECT COUNT(*) FROM shared_settlements WHERE group_id={g}") == '1', 'marking twice does not duplicate the payment')
page = S[0].get(f'{B}/shared/group.php?id={g}').text
ok(page.count('>Pending<') == 1, 'one pending person left')
# the payer marks ST3
post(S[0], {'do': 'settle_share', 'expense_id': x1, 'user_id': u[2]}, g)
page = S[0].get(f'{B}/shared/group.php?id={g}').text
ok('Every expense is settled' in page and net(u[0]) == 0, 'all shares paid: the expense moves to Settled, Pending is empty')
# undo
post(S[0], {'do': 'unsettle_share', 'expense_id': x1, 'user_id': u[2]}, g)
ok(sql(f"SELECT COUNT(*) FROM shared_settlements WHERE group_id={g}") == '1' and net(u[2]) == -30000, 'undo removes that payment and brings the debt back')
# deleting the linked payment from Payments made clears the mark
sid = sql(f"SELECT settlement_id FROM shared_splits WHERE expense_id={x1} AND user_id={u[1]}")
post(S[1], {'do': 'delete_settlement', 'settlement_id': sid}, g)
ok(sql(f"SELECT settled_at IS NULL FROM shared_splits WHERE expense_id={x1} AND user_id={u[1]}") == '1', 'deleting the payment record clears the paid mark')
# deleting the expense removes its linked payments
post(S[0], {'do': 'settle_share', 'expense_id': x1, 'user_id': u[2]}, g)
post(S[0], {'do': 'delete_expense', 'expense_id': x1}, g)
ok(sql(f"SELECT COUNT(*) FROM shared_settlements WHERE group_id={g}") == '0', 'deleting the expense deletes the payments made through it')
sql(f"DELETE FROM shared_groups WHERE id={g}")
for e in emails: sql(f"DELETE FROM users WHERE email='{e}'")
print('ALL PASSED' if not fails else f'{fails} FAILED'); raise SystemExit(1 if fails else 0)
