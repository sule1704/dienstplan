import json, urllib.request, websocket, base64, time

import os
# Konfiguration über Umgebungsvariablen (siehe run.sh)
PORT = int(os.environ.get('CHROME_PORT', '9360'))
BASE = os.environ.get('DIENSTPLAN_URL', 'http://127.0.0.1:8820/index.php')
WORK = os.environ.get('DIENSTPLAN_TESTDIR', '/tmp/dienstplan-test')
PLAN = os.environ.get('DIENSTPLAN_DATA', WORK + '/data/plan.json')
USERS = os.environ.get('DIENSTPLAN_USERS', WORK + '/data/users.json')
SHOTS = WORK + '/shots'

bws = websocket.create_connection(
    json.load(urllib.request.urlopen(f'http://127.0.0.1:{PORT}/json/version'))['webSocketDebuggerUrl'],
    suppress_origin=True)
_bid = 0
def bcmd(m, **p):
    global _bid; _bid += 1
    bws.send(json.dumps({'id': _bid, 'method': m, 'params': p}))
    while True:
        r = json.loads(bws.recv())
        if r.get('id') == _bid: return r.get('result', r)

ERRORS = []
DIALOGS = []

class Page:
    def __init__(self, name, w=1100, h=800, mobile=False):
        self.name = name
        ctx = bcmd('Target.createBrowserContext')['browserContextId']
        tid = bcmd('Target.createTarget', url='about:blank', browserContextId=ctx)['targetId']
        self.ws = websocket.create_connection(f'ws://127.0.0.1:{PORT}/devtools/page/{tid}', suppress_origin=True)
        self.id = 0
        self.accept = True
        self.cmd('Page.enable'); self.cmd('Runtime.enable')
        self.cmd('Emulation.setFocusEmulationEnabled', enabled=True)
        self.cmd('Emulation.setDeviceMetricsOverride', width=w, height=h, deviceScaleFactor=1, mobile=mobile)
    def cmd(self, m, **p):
        self.id += 1; my = self.id
        self.ws.send(json.dumps({'id': my, 'method': m, 'params': p}))
        while True:
            r = json.loads(self.ws.recv())
            ev = r.get('method')
            if ev == 'Page.javascriptDialogOpening':
                DIALOGS.append((self.name, r['params']['type'], r['params']['message']))
                self.id += 1
                self.ws.send(json.dumps({'id': self.id, 'method': 'Page.handleJavaScriptDialog', 'params': {'accept': self.accept}}))
            elif ev == 'Runtime.exceptionThrown':
                ERRORS.append((self.name, r['params']['exceptionDetails'].get('exception', {}).get('description', '?')[:200]))
            if r.get('id') == my: return r.get('result', r)
    def ev(self, js):
        r = self.cmd('Runtime.evaluate', expression=js, awaitPromise=True, returnByValue=True)
        if 'exceptionDetails' in r: return 'EXC ' + json.dumps(r['exceptionDetails'])[:300]
        return r['result'].get('value')
    def go(self, path='', wait=1.2):
        self.cmd('Page.navigate', url=BASE + path); time.sleep(wait)
    def wait(self, s=1.0): time.sleep(s); self.cmd('Runtime.evaluate', expression='1')
    def shot(self, n):
        d = self.cmd('Page.captureScreenshot', format='png', captureBeyondViewport=True)['data']
        open(f'{SHOTS}/{n}.png', 'wb').write(base64.b64decode(d))
    def q(self, sel, prop='textContent'):
        return self.ev(f"(document.querySelector({json.dumps(sel)})||{{}})[{json.dumps(prop)}]")
    def count(self, sel): return self.ev(f"document.querySelectorAll({json.dumps(sel)}).length")
    def exists(self, sel): return self.count(sel) > 0
    def visible(self, sel):
        return self.ev(f"(()=>{{const e=document.querySelector({json.dumps(sel)});return !!e && getComputedStyle(e).display!=='none'}})()")
    def fill(self, sel, text):
        self.ev(f"(()=>{{const e=document.querySelector({json.dumps(sel)});e.focus();e.value='';}})()")
        self.cmd('Input.insertText', text=text)
    def click(self, sel): self.ev(f"document.querySelector({json.dumps(sel)}).click()")
    def submit(self, form_sel, wait=1.6):
        self.ev(f"document.querySelector({json.dumps(form_sel)}).requestSubmit()"); time.sleep(wait)
    def cell(self, sheet, ri, ci): return f'#tb-{sheet} input[data-ri="{ri}"][data-ci="{ci}"]'
    def type_cell(self, sheet, ri, ci, text, wait=1.2):
        self.fill(self.cell(sheet, ri, ci), text)
        self.ev('document.activeElement.blur()'); time.sleep(wait)
    def cell_text(self, sheet, ri, ci):
        return self.ev(f"(()=>{{const tr=document.querySelectorAll('#tb-{sheet} tr')[{ri}+1];const td=tr.children[{ci}+1];"
                       f"const i=td.querySelector('input');return i? 'INPUT:'+i.value : td.textContent}})()")
    def post_save(self, payload):
        return self.ev("fetch('?action=save',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},body:%s})"
                       ".then(async r=>({s:r.status,j:await r.json().catch(()=>null)}))" % json.dumps(json.dumps(payload)))
    def login(self, u, p, wait=1.8):
        self.go('?action=login'); self.fill('#username', u); self.fill('#password', p); self.submit('form', wait)
    def logout(self): self.go('?action=logout')

results = []
def chk(label, cond, extra=''):
    results.append((label, bool(cond)))
    print(('PASS ' if cond else 'FAIL ') + label + (f'   [{extra}]' if (extra != '' and not cond) else ''), flush=True)
def load(p):
    try: return json.load(open(p))
    except Exception: return None
def section(t): print(f'\n── {t} ──', flush=True)

admin = Page('admin')

section('1. Nicht angemeldet')
admin.go('')
chk('/ → Login-Seite', admin.ev('location.search') == '?action=login')
chk('Login-Formular komplett', admin.exists('#username') and admin.exists('#password') and admin.exists('button[type=submit]'))
admin.go('?action=users');           chk('?action=users → Login', admin.ev('location.search') == '?action=login')
admin.go('?action=data');            chk('?action=data ohne Login → 401', 'Nicht angemeldet' in admin.ev('document.body.textContent'))
admin.go('?action=change_password'); chk('Passwortseite ohne Login → Login', admin.ev('location.search') == '?action=login')
admin.go('?action=login'); admin.shot('01_login')

section('2. Login-Fehler')
admin.login('admin', 'falsch');  chk('falsches Passwort: Fehlermeldung', 'falsch' in (admin.q('.error-msg') or ''))
admin.login('gibtsnicht', 'x');  chk('unbekannter Benutzer: gleiche Meldung', admin.q('.error-msg') == 'Benutzername oder Passwort falsch.')

section('3. Erst-Login admin/admin → Pflicht-Passwortwechsel')
admin.login('admin', 'admin')
chk('Weiterleitung auf Passwort ändern', admin.ev('location.search') == '?action=change_password')
chk('Zwangsseite: kein "aktuelles Passwort"-Feld', not admin.exists('#cur'))
admin.go('');                        chk('Plan gesperrt', admin.ev('location.search') == '?action=change_password')
admin.go('?action=users');           chk('Verwaltung gesperrt', admin.ev('location.search') == '?action=change_password')
admin.go('?action=data');            chk('Daten gesperrt', 'persönliches Passwort' in admin.ev('document.body.textContent'))
admin.go('?action=change_password'); admin.fill('#pw1', 'abc'); admin.fill('#pw2', 'abc'); admin.submit('form')
chk('zu kurz → Fehler', 'mindestens' in (admin.q('.error-msg') or ''))
admin.go('?action=change_password'); admin.fill('#pw1', 'adminpw1'); admin.fill('#pw2', 'adminpw2'); admin.submit('form')
chk('ungleich → Fehler', 'stimmen nicht' in (admin.q('.error-msg') or ''))
admin.go('?action=change_password'); admin.fill('#pw1', 'adminpw1'); admin.fill('#pw2', 'adminpw1'); admin.submit('form')
chk('Passwort gesetzt → Plan', admin.ev('location.search') == '' and admin.exists('#sheets'))
u = load(USERS)
chk('users.json: admin gehasht, must_change=false', u and u[0]['must_change'] is False and u[0]['password'].startswith('$2y$'))

section('4. Plan als Admin')
admin.wait(0.5)
chk('body.admin + Badge + Name', admin.ev("document.body.classList.contains('admin')") and admin.q('.role-badge') == 'Admin' and admin.q('.header-user') == 'admin')
chk('Header-Links', admin.ev("[...document.querySelectorAll('header a')].map(a=>a.textContent).join('|')") == 'Benutzerverwaltung|Passwort ändern|Abmelden')
chk('2 Tabs', admin.ev("[...document.querySelectorAll('.tab')].map(t=>t.textContent).join('|')") == 'Prunksitzungen|Kinderfasching / Jukeboxparty / Umzug')
chk('Zeilen 24 + 21', admin.count('#tb-prunk tr.row') == 24 and admin.count('#tb-fasching tr.row') == 21)
chk('Zähler 0 / 112', admin.q('#cnt-filled') == '0' and admin.q('#cnt-total') == '112')
chk('Köpfe Prunk', admin.ev("[...document.querySelectorAll('#sheet-prunk thead th')].map(t=>t.textContent).join('|')") == 'Prunksitzungen|1. Prunksitzung|2. Prunksitzung|3. Prunksitzung|23.01.27|29.01.27|30.01.27')
chk('Köpfe Fasching', admin.ev("[...document.querySelectorAll('#sheet-fasching thead th')].map(t=>t.textContent).join('|')") == 'Kinderfasching · Jukebox Party · Umzug|Kinderfasching|Jukebox Party|Umzug|05.02.27|06.02.27|07.02.27')
chk('Hallenöffnung Fasching', admin.ev("[...document.querySelectorAll('#tb-fasching tr.info td')].map(t=>t.textContent).join('|')") == 'Hallenöffnung|16:00 Uhr|18:00 Uhr|12:00 Uhr')
chk('Austräger fest ×3', admin.ev("[...document.querySelectorAll('#tb-prunk td.fixed')].map(t=>t.textContent).join(',')") == 'Abiturienten,Abiturienten,Abiturienten')
chk('Admin: Zurücksetzen sichtbar', admin.visible('#sheet-prunk .btn-reset'))
chk('Blatt 1 aktiv', admin.visible('#sheet-prunk') and not admin.visible('#sheet-fasching'))
admin.click('.tab:nth-child(2)'); admin.wait(0.3)
chk('Tab-Wechsel', admin.visible('#sheet-fasching') and not admin.visible('#sheet-prunk'))
R = "document.querySelectorAll('#tb-fasching tr.row')"
chk('Blatt 2: Zeilenreihenfolge ab Getränk', admin.ev(f"[...{R}].map(r=>r.children[0].textContent).slice(15).join('|')") == 'Kuchen|Kuchen|Kuchen|Kuchen|Springer|Schliessdienst')
chk('Blatt 2: 20 graue Felder ohne Input', admin.count('#tb-fasching td.ro') == 20 and admin.count('#tb-fasching td.ro input') == 0)
chk('Blatt 2: Grau = #999', admin.ev("getComputedStyle(document.querySelector('#tb-fasching td.ro')).backgroundColor") == 'rgb(153, 153, 153)')
chk('Blatt 2: graue Felder an den ODS-Stellen', admin.ev(
    f"[...{R}].map((tr,i)=>[...tr.querySelectorAll('td')].slice(1).map((td,c)=>td.classList.contains('ro')?i+':'+c:null).filter(Boolean)).flat().join(',')")
    == '1:0,1:2,2:0,2:2,3:0,3:2,7:0,7:2,13:2,14:2,15:1,15:2,16:1,16:2,17:1,17:2,18:1,18:2,19:0,19:2')
chk('Blatt 2: Zeilenfarben', admin.ev(f"[...{R}].map(r=>r.style.getPropertyValue('--bg')).filter((v,i,a)=>a.indexOf(v)===i).join(' ')") == '#ffdbb6 #dee6ef #afd095 #dde8cb #f6f9d4 #ffd8ce #fff5ce')
chk('Kuchen: Kasten um 4 Zeilen', admin.ev(f"{R}[15].classList.contains('gtop')&&{R}[18].classList.contains('gbottom')&&!{R}[16].classList.contains('gtop')&&!{R}[17].classList.contains('gtop')"))
chk('Kuchen: nur Spalte Kinderfasching editierbar', admin.ev(f"[...{R}].slice(15,19).every(r=>r.querySelectorAll('input').length==1&&!!r.children[1].querySelector('input'))"))
admin.shot('02_admin_blatt2')
admin.click('.tab:nth-child(1)'); admin.wait(0.3)

section('5. Admin trägt ein und speichert')
admin.type_cell('prunk', 0, 0, 'Admin Eins', wait=0.5)
chk('Admin: blur speichert nicht automatisch', (load(PLAN) or {}).get('prunk', [[None]])[0][0] in ('', None))
admin.fill(admin.cell('prunk', 3, 1), 'Küche Kai')
admin.click('#sheet-prunk .btn-save'); admin.wait(1.0)
chk('Button zeigt "Gespeichert"', 'Gespeichert' in (admin.q('#sheet-prunk .btn-save') or ''))
p = load(PLAN)
chk('Server: Einträge gespeichert', p and p['prunk'][0][0] == 'Admin Eins' and p['prunk'][3][1] == 'Küche Kai')
chk('Zähler 2 / 112', admin.q('#cnt-filled') == '2' and admin.q('#cnt-total') == '112')
admin.go('')
chk('Reload: Admin sieht Inputs mit Werten', admin.cell_text('prunk', 0, 0) == 'INPUT:Admin Eins' and admin.cell_text('prunk', 3, 1) == 'INPUT:Küche Kai')

section('6. Admin: Blatt zurücksetzen')
admin.accept = False
admin.click('#sheet-prunk .btn-reset'); admin.wait(0.3)
chk('Abbrechen: nichts passiert', admin.q('#cnt-filled') == '2')
chk('Dialogtext', DIALOGS and DIALOGS[-1][1] == 'confirm' and 'zurücksetzen' in DIALOGS[-1][2])
admin.accept = True
admin.click('#sheet-prunk .btn-reset'); admin.wait(0.3)
chk('OK: Blatt leer, Server noch unverändert', admin.q('#cnt-filled') == '0' and load(PLAN)['prunk'][0][0] == 'Admin Eins')
admin.go('')
chk('ohne Speichern bleiben Daten', admin.q('#cnt-filled') == '2')
admin.click('#sheet-prunk .btn-reset'); admin.wait(0.3)
admin.click('#sheet-prunk .btn-save'); admin.wait(1.0)
chk('Zurücksetzen + Speichern leert Server', load(PLAN)['prunk'][0][0] == '' and admin.q('#cnt-filled') == '0')

section('7. Benutzerverwaltung: anlegen')
admin.go('?action=users')
chk('Titel + 1 Benutzer', admin.q('.page-content h2') == 'Benutzerverwaltung' and admin.count('table.user-table tbody tr') == 1)
chk('eigenes Konto: "(du)", kein Löschen', '(du)' in admin.q('table.user-table tbody tr td') and admin.count('table.user-table tbody tr .btn-danger') == 0)
chk('Header-Links', admin.ev("[...document.querySelectorAll('header a')].map(a=>a.textContent).join('|')") == '← Einsatzplan|Passwort ändern|Abmelden')
def add_user(name, pw, role='user'):
    admin.go('?action=users', wait=0.8)
    admin.fill('.add-box input[name=username]', name); admin.fill('.add-box input[name=password]', pw)
    admin.ev(f"document.querySelector('.add-box select[name=role]').value={json.dumps(role)}")
    admin.submit('.add-box form')
add_user('Anna', 'start123')
chk('Anna angelegt (ausstehend)', admin.count('table.user-table tbody tr') == 2 and 'Passwort ausstehend' in admin.q('table.user-table'))
add_user('Boris', 'start123', 'admin')
chk('Boris als Admin', admin.ev("[...document.querySelectorAll('table.user-table tbody tr')].map(r=>r.children[0].textContent.trim()+':'+r.children[1].textContent.trim()).join(',')") == 'admin (du):Admin,Anna:Benutzer,Boris:Admin')
add_user('Clara', 'start123')
add_user('anna', 'start123')
chk('Duplikat (anna≈Anna) abgelehnt', 'bereits vergeben' in (admin.q('.error-msg') or '') and admin.count('table.user-table tbody tr') == 4)
add_user('<img src=x onerror=alert(1)>', 'start123')
chk('Name mit HTML-Zeichen abgelehnt', 'erlaubt sind' in (admin.q('.error-msg') or ''))
chk('HTML-Name nicht angelegt/escaped', 'onerror' not in admin.q('table.user-table'))
admin.go('?action=users')
chk('Anlegen-Formular: minlength=6 gesetzt', admin.ev("document.querySelector('.add-box input[name=password]').minLength") == 6)
r = admin.ev("fetch('?action=add_user',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'username=Dora&password=123&role=user&csrf='+encodeURIComponent(document.querySelector('input[name=csrf]').value)}).then(r=>r.text())")
chk('Server lehnt kurzes Passwort ab', 'mindestens' in r and 'Dora' not in admin.ev("fetch('?action=users').then(r=>r.text())") )
admin.shot('03_users')
admin.go('')
chk('Plan: Hinweis "Passwort ausstehend"', admin.exists('.alert') and 'kein persönliches Passwort' in admin.q('.alert'))

section('8. Benutzer Anna: Erst-Login')
anna = Page('anna')
anna.login('Anna', 'start123')
chk('Pflicht-Passwortwechsel', anna.ev('location.search') == '?action=change_password')
anna.fill('#pw1', 'annapw12'); anna.fill('#pw2', 'annapw12'); anna.submit('form')
chk('Anna im Plan', anna.ev('location.search') == '' and anna.exists('#sheets'))
anna.wait(0.5)
chk('kein Admin-UI', not anna.ev("document.body.classList.contains('admin')") and not anna.q('.role-badge'))
chk('Header-Links', anna.ev("[...document.querySelectorAll('header a')].map(a=>a.textContent).join('|')") == 'Passwort ändern|Abmelden')
chk('Zurücksetzen/Admin-Hinweis unsichtbar', not anna.visible('#sheet-prunk .btn-reset') and not anna.visible('#sheet-prunk .hint.admin-only'))
chk('Zähler 0/112', anna.q('#cnt-filled') == '0' and anna.q('#cnt-total') == '112')
anna.go('?action=users'); chk('Verwaltung → Zugriff verweigert', 'Zugriff verweigert' in anna.ev('document.body.textContent'))

section('9. Anna füllt Felder')
anna.go('')
anna.type_cell('prunk', 1, 0, 'Anna Eingang')
chk('Eintrag → Text statt Input', anna.cell_text('prunk', 1, 0) == 'Anna Eingang')
chk('Server hat Eintrag', load(PLAN)['prunk'][1][0] == 'Anna Eingang')
chk('Zähler 1', anna.q('#cnt-filled') == '1')
anna.go('')
chk('Reload: gefüllt = kein Input + Klasse filled', anna.cell_text('prunk', 1, 0) == 'Anna Eingang' and anna.ev("document.querySelectorAll('#tb-prunk tr')[2].children[1].classList.contains('filled')"))
anna.type_cell('prunk', 5, 2, '   ', wait=0.6)
chk('nur Leerzeichen: nichts gespeichert', load(PLAN)['prunk'][5][2] == '')
anna.type_cell('prunk', 5, 2, '  Mit Leerzeichen  ')
chk('Eingabe getrimmt', load(PLAN)['prunk'][5][2] == 'Mit Leerzeichen')
anna.type_cell('prunk', 6, 0, 'ü' * 150)
chk('auf 100 Zeichen begrenzt', len(load(PLAN)['prunk'][6][0]) == 100)
anna.click('.tab:nth-child(2)'); anna.wait(0.2)
anna.type_cell('fasching', 0, 1, 'Jukebox Jan')
chk('Blatt 2: Eintrag gespeichert', load(PLAN)['fasching'][0][1] == 'Jukebox Jan')
anna.type_cell('fasching', 15, 0, 'Kuchen Karin')
chk('Kuchen: Eintrag gespeichert', load(PLAN)['fasching'][15][0] == 'Kuchen Karin' and anna.cell_text('fasching', 15, 0) == 'Kuchen Karin')
chk('Kuchen: Jukebox/Umzug grau, ohne Input', anna.count('#tb-fasching td.ro input') == 0 and anna.ev(f"{R}[16].querySelectorAll('td.ro').length") == 2)
anna.click('#sheet-fasching .btn-save'); anna.wait(1.0)
chk('Speichern-Button', 'Gespeichert' in anna.q('#sheet-fasching .btn-save'))
p = load(PLAN)
chk('Einträge bleiben', p['prunk'][1][0] == 'Anna Eingang' and p['fasching'][0][1] == 'Jukebox Jan' and p['fasching'][15][0] == 'Kuchen Karin')

section('10. Manipulationsversuche eines Benutzers (direkte Anfragen)')
resp = anna.post_save({'prunk': {'3': ['', 'GEHACKT', ''], '1': ['ÜBERSCHRIEBEN', '', ''], '22': ['fest!', '', ''], '8': ['', 'NEU ERLAUBT', '']},
                       'fasching': {'1': ['grau!', '', ''], '16': ['', 'KUCHEN-GRAU', 'KUCHEN-GRAU'], '19': ['SPR-GRAU', '', 'SPR-GRAU'], '13': ['', '', 'GETR-GRAU'], '14': ['', '', 'GETR-GRAU'], '20': ['Schluss', '', '']}})
p = load(PLAN)
chk('bestehender Eintrag nicht überschreibbar', p['prunk'][1][0] == 'Anna Eingang')
chk('Austräger-Zeile bleibt leer', p['prunk'][22] == ['', '', ''])
chk('graue Felder Eingang/Getränke/Kuchen/Springer bleiben leer', p['fasching'][1] == ['', '', ''] and p['fasching'][16] == ['', '', ''] and p['fasching'][19] == ['', '', ''] and p['fasching'][13][2] == '' and p['fasching'][14][2] == '')
chk('leere erlaubte Felder werden gefüllt', p['prunk'][8][1] == 'NEU ERLAUBT' and p['fasching'][20][0] == 'Schluss')
chk('Antwort enthält Serverstand', resp['s'] == 200 and resp['j']['state']['prunk'][1][0] == 'Anna Eingang')
r2 = anna.ev("fetch('?action=save',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'}).then(r=>r.status)")
chk('Speichern ohne CSRF-Token → 403', r2 == 403)
r3 = anna.ev("fetch('?action=add_user',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'username=Mallory&password=secret1&role=admin&csrf='+CSRF}).then(r=>r.status)")
chk('Benutzer legt keinen Admin an → 403', r3 == 403 and 'Mallory' not in json.dumps(load(USERS)))
r4 = anna.ev("fetch('?action=reset_password',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'username=admin&password=hacked1&csrf='+CSRF}).then(r=>r.status)")
chk('Benutzer setzt kein Passwort zurück → 403', r4 == 403)
anna.go('')
chk('Seite zeigt Serverstand', anna.cell_text('prunk', 1, 0) == 'Anna Eingang')

section('11. Gleichzeitige Eingabe (Anna / Clara)')
clara = Page('clara')
clara.login('Clara', 'start123')
clara.fill('#pw1', 'clarapw12'); clara.fill('#pw2', 'clarapw12'); clara.submit('form')
clara.wait(0.5)
chk('Clara im Plan, sieht Annas Eintrag', clara.exists('#sheets') and clara.cell_text('prunk', 1, 0) == 'Anna Eingang')
anna.go(''); anna.type_cell('prunk', 10, 1, 'Anna zuerst')
chk('Anna zuerst gespeichert', load(PLAN)['prunk'][10][1] == 'Anna zuerst')
clara.type_cell('prunk', 10, 1, 'Clara zu spät')
chk('Server behält ersten Eintrag', load(PLAN)['prunk'][10][1] == 'Anna zuerst')
chk('Claras Seite zeigt den Gewinner', clara.cell_text('prunk', 10, 1) == 'Anna zuerst')

section('12. Passwort ändern (freiwillig)')
anna.go('?action=change_password')
chk('Feld "Aktuelles Passwort"', anna.exists('#cur'))
anna.fill('#cur', 'falsch'); anna.fill('#pw1', 'annapw99'); anna.fill('#pw2', 'annapw99'); anna.submit('form')
chk('falsches aktuelles Passwort → Fehler', 'aktuelle' in (anna.q('.error-msg') or ''))
anna.go('?action=change_password')
anna.fill('#cur', 'annapw12'); anna.fill('#pw1', 'annapw99'); anna.fill('#pw2', 'annapw99'); anna.submit('form')
chk('Passwortwechsel OK → Plan', anna.ev('location.search') == '' and anna.exists('#sheets'))
anna.shot('04_anna_plan')
anna.logout(); chk('Abmelden → Login', anna.ev('location.search') == '?action=login')
anna.go(''); chk('nach Logout: Plan gesperrt', anna.ev('location.search') == '?action=login')
anna.login('Anna', 'annapw12'); chk('altes Passwort ungültig', anna.exists('#username') and 'falsch' in (anna.q('.error-msg') or ''))
anna.login('Anna', 'annapw99'); chk('neues Passwort gilt', anna.exists('#sheets'))

section('13. Admin setzt Passwort zurück / löscht Benutzer')
admin.go('?action=users')
row = "(()=>[...document.querySelectorAll('table.user-table tbody tr')].find(r=>r.children[0].textContent.trim().startsWith('%s')))()"
admin.ev("(()=>{const r=%s;const i=r.querySelector('input[name=password]');i.focus();i.value='';})()" % (row % 'Boris'))
admin.cmd('Input.insertText', text='reset123')
admin.ev("(()=>%s.querySelector('form').requestSubmit())()" % (row % 'Boris')); time.sleep(1.5)
chk('Reset: Boris "ausstehend"', 'Passwort ausstehend' in admin.ev("(()=>%s.textContent)()" % (row % 'Boris')))
boris = Page('boris')
boris.login('Boris', 'start123');  chk('Boris: altes Passwort ungültig', boris.exists('#username'))
boris.login('Boris', 'reset123');  chk('Boris: Pflichtwechsel nach Reset', boris.ev('location.search') == '?action=change_password')
boris.fill('#pw1', 'borispw12'); boris.fill('#pw2', 'borispw12'); boris.submit('form')
boris.wait(0.5)
chk('Boris (Admin): Plan mit Admin-UI', boris.ev("document.body.classList.contains('admin')") and boris.visible('#sheet-prunk .btn-reset'))
boris.go('?action=users'); chk('Boris: Verwaltung erreichbar', boris.q('.page-content h2') == 'Benutzerverwaltung')
admin.go('?action=users')
admin.accept = False
admin.ev("(()=>%s.querySelectorAll('form')[1].requestSubmit())()" % (row % 'Clara')); time.sleep(1.0)
chk('Löschen abbrechen: Clara bleibt', 'Clara' in admin.q('table.user-table'))
chk('Dialogtext nennt Benutzer', 'Clara' in DIALOGS[-1][2] and 'löschen' in DIALOGS[-1][2])
admin.accept = True

section('14. Gelöschter Benutzer wird sofort ausgesperrt')
clara.go('')
chk('Clara noch drin', clara.exists('#sheets'))
admin.ev("(()=>%s.querySelectorAll('form')[1].requestSubmit())()" % (row % 'Clara')); time.sleep(1.5)
chk('Clara aus Liste entfernt', 'Clara' not in admin.q('table.user-table'))
clara.ev("window.alert=m=>sessionStorage.setItem('al',m)")
clara.type_cell('prunk', 12, 0, 'Geisterstimme', wait=2.5)
al = clara.ev("sessionStorage.getItem('al')")
chk('Clara: Abmeldung + Hinweis', clara.ev('location.search') == '?action=login' and 'abgelaufen' in (al or ''), al)
chk('Geistereintrag nicht gespeichert', load(PLAN)['prunk'][12][0] == '')
clara.go(''); chk('Clara: Plan unerreichbar', clara.ev('location.search') == '?action=login')
clara.login('Clara', 'clarapw12'); chk('Clara: Login unmöglich', clara.exists('#username'))
r5 = admin.ev("fetch('?action=delete_user',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'username=admin&csrf='+encodeURIComponent(document.querySelector('input[name=csrf]').value)}).then(r=>r.text())")
chk('Admin kann sich nicht selbst löschen', 'eigenes Konto' in r5)

section('15. XSS / Sonderzeichen')
admin.go('')
payloads = ['<img src=x onerror=window.__xss=1>', '"><script>window.__xss=2</script>', "O'Brien & Söhne <b>fett</b>"]
for i, t in enumerate(payloads): admin.fill(admin.cell('prunk', 14 + i, 0), t)
admin.click('#sheet-prunk .btn-save'); admin.wait(1.0)
saved = load(PLAN)['prunk']
chk('Sonderzeichen unverändert gespeichert', [saved[14 + i][0] for i in range(3)] == payloads, [saved[14 + i][0] for i in range(3)])
anna.go('')
chk('Anna: Anzeige als Text', anna.cell_text('prunk', 14, 0) == payloads[0] and anna.cell_text('prunk', 16, 0) == payloads[2])
chk('Kein Script/HTML ausgeführt', anna.ev('window.__xss') is None and anna.count('#tb-prunk .name-text img, #tb-prunk .name-text script, #tb-prunk .name-text b') == 0)
admin.go('')
chk('Admin: Input-Wert wörtlich, kein Script', admin.cell_text('prunk', 15, 0) == 'INPUT:' + payloads[1] and admin.ev('window.__xss') is None)

section('16. Druckansicht')
anna.go('')
anna.cmd('Emulation.setEmulatedMedia', media='print')
chk('Header, Tabs, Buttons ausgeblendet', not anna.visible('header') and not anna.visible('.tabs') and not anna.visible('.btn-row'))
chk('beide Blätter sichtbar', anna.visible('#sheet-prunk') and anna.visible('#sheet-fasching'))
chk('graue Felder bleiben grau', anna.ev("getComputedStyle(document.querySelector('#tb-fasching td.ro')).backgroundColor") == 'rgb(153, 153, 153)')
anna.shot('05_print')
anna.cmd('Emulation.setEmulatedMedia', media='screen')

section('17. Handy-Breite (390 px)')
m = Page('mobile', 390, 800, True)
m.go('?action=login')
chk('Login: kein Überlauf', m.ev('document.documentElement.scrollWidth <= window.innerWidth'), m.ev('[document.documentElement.scrollWidth, innerWidth]'))
m.shot('06_mobile_login')
m.fill('#username', 'Anna'); m.fill('#password', 'annapw99'); m.submit('form'); m.wait(0.5)
chk('Plan: Seite ohne Überlauf', m.ev('document.documentElement.scrollWidth <= window.innerWidth'), m.ev('[document.documentElement.scrollWidth, innerWidth]'))
chk('Plan: Tabelle scrollt intern', m.ev("(()=>{const w=document.querySelector('#sheet-prunk .table-wrap');return w.scrollWidth>w.clientWidth})()"))
m.shot('07_mobile_plan')
m.logout(); m.login('admin', 'adminpw1'); m.go('?action=users')
chk('Verwaltung: Seite ohne Überlauf', m.ev('document.documentElement.scrollWidth <= window.innerWidth'), m.ev('[document.documentElement.scrollWidth, innerWidth]'))
m.shot('08_mobile_users')

section('18. Abschluss')
admin.go(''); admin.click('.tab:nth-child(2)'); admin.wait(0.3); admin.shot('09_admin_blatt2_final')
admin.go('')
chk('Hinweis "Passwort ausstehend" weg', not admin.exists('.alert'))
users = load(USERS)
chk('users.json: alle gehasht', all(x['password'].startswith('$2y$') for x in users))
chk('users.json: Clara gelöscht, 3 Konten', sorted(x['username'] for x in users) == ['Anna', 'Boris', 'admin'], [x['username'] for x in users])
chk('Keine JS-Fehler im Browser', not ERRORS, ERRORS)

print('\nDialoge:', len(DIALOGS))
for d in DIALOGS: print('  ', d)
fails = [l for l, ok in results if not ok]
print(f'\nERGEBNIS: {len(results) - len(fails)}/{len(results)} bestanden')
for f in fails: print('  FAIL:', f)
