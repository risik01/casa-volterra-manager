"""Check-in nel browser vero: Inizia, compila, invia. Uso: python3 tests/checkin-browser.py /percorso/wp-load.php"""
import subprocess, sys
from playwright.sync_api import sync_playwright
W = sys.argv[1]
def php(c): return subprocess.run(['php', '-r', '$_SERVER["HTTP_HOST"]="localhost:8088"; require $argv[1]; ' + c, W], capture_output=True, text=True).stdout
u = php('CVM\\Settings::update(["modules"=>["checkin"=>true,"guide"=>true]]); $b=CVM\\Checkin\\Service::test_booking(true); echo CVM\\Checkin\\Service::url($b);')
bad = 0
def ok(c, t):
    global bad
    bad += not c
    print(('ok - ' if c else 'NOT OK - ') + t)
with sync_playwright() as p:
    b = p.chromium.launch(executable_path='/usr/bin/google-chrome')
    for l in ('it', 'en', 'de', 'fr', 'es', 'nl'):
        g = b.new_page(viewport={'width': 390, 'height': 800}); g.goto(u + '&l=' + l)
        before = g.is_visible('#cvm-checkin'); g.click('#cvm-start'); g.wait_for_timeout(700)
        ok(not before and g.is_visible('#cvm-checkin [data-name=last]') and not g.is_visible('#cvm-start'), l + ': Inizia apre il modulo')
    g = b.new_page(viewport={'width': 390, 'height': 800}); g.goto(u + '&l=it'); g.click('#cvm-start')
    people = g.locator('.person')
    for i in range(people.count()):
        q = people.nth(i); f = lambda n: q.locator('[data-name=%s]' % n)
        f('last').fill('Prova'); f('first').fill('Ospite' + 'ab'[i % 2]); f('sex').select_option('F'); f('birth').fill('1980-05-0%d' % (i + 1))
        for c in ('citizenship', 'birth_country'): f(c).select_option('FR')
        if i == 0: f('residence_country').select_option('FR'); f('doc').select_option('id'); f('num').fill('PROVA0001'); f('doc_country').select_option('FR')
    g.fill('#cvm-mail', 'prova@example.com'); g.check('#cvm-ok'); g.click('#cvm-checkin [type=submit]'); g.wait_for_timeout(2500)
    ok(not g.is_visible('#cvm-checkin'), 'dati inviati, si passa al passo dopo')
    print(g.inner_text('main')[:500])
php('CVM\\Checkin\\Service::test_remove();')
print('%d falliti' % bad); sys.exit(bad)
