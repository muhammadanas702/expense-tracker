"""Parts 136-137: each group expense shows who added it (with time), who paid, who it is divided between, and a per-person Paid/Pending
status worked out from the payments (oldest share first, partial payments, extra carries to the next); the group page lists Pending and Settled expenses separately and balances stay right.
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
def pay(frm, to, amt): sql(f"INSERT INTO shared_settlements (group_id,from_user,to_user,amount_minor,currency,settled_on,created_by) VALUES ({g},{frm},{to},{amt},'PKR',CURDATE(),{frm})")
def page(): return S[0].get(f'{B}/shared/group.php?id={g}').text
x1 = expense('One', 200000, u[0], u[:2])    # B owes A 1000.00
x2 = expense('Two', 138000, u[0], u[:2])    # B owes A 690.00
x3 = expense('Three', 100000, u[0], u[:2])  # B owes A 500.00
x4 = expense('Solo', 5000, u[1], [u[1]])    # only the payer: settled by nature
p = page()
ok('Pending expenses' in p and 'Settled expenses' in p, 'page has Pending and Settled sections')
ok('Added by You' in p and re.search(r'\d{2} \w{3} \d{4}, \d{2}:\d{2} [AP]M', p) is not None, 'shows who added it, with the time')
ok('Divided between' in p and 'Paid the bill' in p and p.count('>Pending<') == 3, 'lists the people; payer marked; three pending')
pay(u[1], u[0], 67000)                       # B pays 670 of the 1000
p = page()
ok('Paid PKR 670.00 · PKR 330.00 left' in p, '670 paid against 1000: shows 330 left')
ok(p.count('>Pending<') == 2 and sql(f"SELECT 1") == '1', 'the other two expenses are still pending')
pay(u[1], u[0], 33000 + 69000 + 1000)        # now 1700 + 10 in total? 670+330=1000 (One), +690 (Two) +10 (Three)
p = page()
ok('Paid PKR 10.00 · PKR 490.00 left' in p, 'a 700 payment on a 690 expense settles it and puts the extra 10 on the next one')
ok('Settled expenses' in p and p.count('PKR 690.00') >= 1 and p.count('>Pending<') == 0, 'One and Two moved to Settled')
pay(u[1], u[2], 10000)                       # B sends 100 to someone he does not owe: still counts toward his oldest share
p = page()
ok('Paid PKR 110.00 · PKR 390.00 left' in p, 'money sent to another member still reduces the oldest share left')
pay(u[1], u[0], 39000)
p = page()
ok('Every expense is settled' in p, 'everything paid: Pending is empty')
# the pay button links to the prefilled payment form for the right amount
sql(f"DELETE FROM shared_settlements WHERE group_id={g}")
p = page()
ok(f'settle.php?group={g}&amp;from={u[1]}&amp;to={u[0]}&amp;amount=1000.00' in p, 'Record payment button is prefilled with who, to whom and the amount left')
# balances are unchanged by this feature: ST1 is owed 2190, ST2 owes 2190
ok(sql(f"SELECT SUM(s.share_minor) FROM shared_splits s JOIN shared_expenses e ON e.id=s.expense_id WHERE e.group_id={g} AND s.user_id={u[1]} AND e.paid_by={u[0]}") == '219000', 'shares in the database are untouched')
sql(f"DELETE FROM shared_groups WHERE id={g}")
for e in emails: sql(f"DELETE FROM users WHERE email='{e}'")
print('ALL PASSED' if not fails else f'{fails} FAILED'); raise SystemExit(1 if fails else 0)
