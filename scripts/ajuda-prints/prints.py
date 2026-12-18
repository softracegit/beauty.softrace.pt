"""Prints da ajuda: uma receita por print. Ver README.md.

Uso: python3 scripts/ajuda-prints/prints.py [nome ...] [--gravar]
Sem --gravar, só diz que prints mudaram e deixa o antes/depois em --saida.
"""
import argparse, io, json, os, pathlib, re, sys
from datetime import datetime
from PIL import Image, ImageChops
from playwright.sync_api import sync_playwright

RAIZ = pathlib.Path(__file__).resolve().parents[2]
IMAGENS = RAIZ / 'public/template/img/ajuda'
META = RAIZ / 'resources/ajuda/prints'
BASE = os.environ.get('AJUDA_URL', 'http://127.0.0.1:8123')
MODULOS = pathlib.Path(os.environ.get('AJUDA_NODE_MODULES', 'node_modules')).resolve()
AGORA = os.environ.get('AJUDA_AGORA', '2026-12-16 10:00')


def servir_cdn(rota):
    """Fontes e bibliotecas de CDN a partir de node_modules; o resto da internet fica bloqueado."""
    url = rota.request.url
    if url.startswith(BASE + '/__fonte'):
        return rota.fulfill(path=str(MODULOS / '@fontsource-variable/plus-jakarta-sans/files' / url.rsplit('/', 1)[1]))
    if url.startswith(BASE):
        # SQLite compara datas como texto: a agenda só lista com este formato.
        return rota.continue_(url=re.sub(r'T00%3A00%3A00Z', '%2000%3A00%3A00', url)) if '/agenda/events?' in url else rota.continue_()
    if 'fonts.googleapis' in url:
        css = ''.join(
            "@font-face{font-family:'Plus Jakarta Sans';font-weight:200 800;src:url(%s/__fonte/plus-jakarta-sans-%s-wght-normal.woff2);unicode-range:%s}"
            % (BASE, s, r) for s, r in (('latin', 'U+0-FF,U+2000-206F,U+20AC'), ('latin-ext', 'U+100-2AF')))
        return rota.fulfill(content_type='text/css', body=css)
    m = re.match(r'https://cdn\.jsdelivr\.net/npm/((?:@[^/]+/)?[^@/]+)@[^/]+/(.*)', url.split('?')[0])
    if m and (MODULOS / m[1] / m[2]).exists():
        return rota.fulfill(path=str(MODULOS / m[1] / m[2]))
    return rota.abort()


def abrir(p, perfil, largura=1440, altura=900, telemovel=False):
    b = p.chromium.launch(executable_path=os.environ.get('AJUDA_CHROME', '/usr/bin/google-chrome'), args=['--no-sandbox'])
    c = b.new_context(viewport={'width': largura, 'height': altura}, device_scale_factor=2, locale='pt-PT',
                      timezone_id='Europe/Lisbon', is_mobile=telemovel, has_touch=telemovel, reduced_motion='reduce')
    c.route('**/*', servir_cdn)
    g = c.new_page()
    g.clock.install(time=datetime.strptime(AGORA, '%Y-%m-%d %H:%M'))
    g.set_default_timeout(15000)
    g.goto(BASE + '/login')
    g.fill('#email', perfil + '@exemplo.pt')
    g.fill('#password', 'demo-local')
    g.locator('form:has(#password) button[type=submit]').click()
    g.wait_for_url(lambda u: '/login' not in u)
    return b, g


def tirar(g, seletor, marcas):
    """Recorta o elemento e devolve a posição dos números em percentagem (à esquerda de cada alvo, com dx e dy px de ajuste).
    seletor também pode ser uma zona: {x, y, width, height}."""
    caixa = seletor if isinstance(seletor, dict) else g.locator(seletor).bounding_box()
    img = Image.open(io.BytesIO(g.screenshot(clip=caixa, animations='disabled'))).convert('RGB')
    pontos = []
    for n, alvo, dx, *dy in marcas:
        a = g.locator(alvo).first.bounding_box()
        pontos.append({'n': n, 'x': round((a['x'] + dx - caixa['x']) / caixa['width'] * 100, 2),
                       'y': round((a['y'] + a['height'] / 2 + (dy[0] if dy else 0) - caixa['y']) / caixa['height'] * 100, 2)})
    return img, pontos


def nova_marcacao(p):
    b, g = abrir(p, 'rececao', 1440, 640)
    g.goto(BASE + '/agenda?date=2026-12-17')
    g.evaluate('document.fonts.ready')
    g.wait_for_selector('.fc-event')
    g.evaluate("document.querySelector('a[href*=\"novaMarcacao=1\"]').click()")
    g.wait_for_selector('#agendaMarcacaoTestOffcanvas.show')
    g.clock.run_for(2000)
    g.evaluate("""() => { const m = document.getElementById('agendaOcMember');
        m.value = [...m.options].find(o => o.text.startsWith('Ana')).value; m.dispatchEvent(new Event('change', {bubbles: true}));
        document.getElementById('agendaOcDate')._flatpickr.setDate('2026-12-17');
        document.getElementById('agendaOcTime').value = '11:00'; }""")
    g.wait_for_timeout(1200); g.clock.run_for(2000); g.wait_for_timeout(400)
    g.add_style_tag(content='#agendaMarcacaoTestOffcanvas{border-radius:0!important}')
    r = tirar(g, '#agendaMarcacaoTestOffcanvas', [
        (1, '#agendaOcClientSearchMode', 0), (2, 'label[for=agendaOcDate]', -14), (3, 'label[for=agendaOcMember]', -14),
        (4, 'label[for=agendaOcService]', -14), (5, '#agendaOcSubmit', 0)])
    b.close()
    return r


def abrir_estados(p):
    b, g = abrir(p, 'rececao', 1440, 800)
    g.goto(BASE + '/agenda?date=2026-12-17')
    g.wait_for_selector('.agenda-event-status-icon-btn')
    g.evaluate('document.fonts.ready')
    g.wait_for_timeout(800)
    g.locator('.fc-event:has-text("João") .agenda-event-status-icon-btn').click()
    g.wait_for_selector('.agenda-status-dropdown-item')
    g.wait_for_timeout(300)
    return b, g


def mudar_estado(p):
    b, g = abrir_estados(p)
    ev = g.locator('.fc-event:has-text("João")').bounding_box()
    menu = g.locator('#agendaQuickMenu').bounding_box()
    x, y = g.locator('#calendar').bounding_box()['x'] + 4, ev['y'] - 50
    r = tirar(g, {'x': x, 'y': y, 'width': ev['x'] + ev['width'] + 4 - x, 'height': menu['y'] + menu['height'] + 24 - y}, [
        (1, '.fc-event:has-text("João") .agenda-event-status-icon-btn', 9, -23),
        (2, '.agenda-status-dropdown-item:has-text("Chegou")', 0)])
    b.close()
    return r


def cancelar_marcacao(p):
    b, g = abrir_estados(p)
    g.click('.agenda-status-dropdown-item:has-text("Cancelar")')
    g.wait_for_selector('#cancelMarcacaoModal.show')
    g.wait_for_selector('#cancelMarcacaoPolicyStatus:not(.d-none)')
    # Motivo que segue o prazo, para se ver «Quem cancelou?» e o quadro do resultado.
    g.select_option('#cancelMarcacaoReason', 'Cliente pediu para cancelar')
    g.check('#cancelMarcacaoByCliente')
    g.wait_for_selector('#cancelMarcacaoPolicyBlock:not([data-tone="neutral"])')
    g.add_style_tag(content='#cancelMarcacaoModal .modal-content{border-radius:0!important}')
    g.set_viewport_size({'width': 1440, 'height': 1000})
    g.wait_for_timeout(600)
    r = tirar(g, '#cancelMarcacaoModal .modal-content', [
        (1, 'label[for=cancelMarcacaoReason]', -10), (2, '#cancelMarcacaoByLabel', -10),
        (3, '#cancelMarcacaoPolicyBlock', 0), (4, '#cancelMarcacaoConfirmBtn', 0)])
    b.close()
    return r


RECEITAS = {'nova-marcacao': nova_marcacao, 'mudar-estado': mudar_estado, 'cancelar-marcacao': cancelar_marcacao}


def mudou(antiga, nova):
    if not antiga.exists():
        return True
    a = Image.open(antiga).convert('RGB')
    if a.size != nova.size:
        return True
    dif = ImageChops.difference(a, nova).convert('L').point(lambda v: 255 if v > 40 else 0)
    return sum(dif.histogram()[1:]) / (a.width * a.height) > 0.0005


if __name__ == '__main__':
    ap = argparse.ArgumentParser()
    ap.add_argument('nomes', nargs='*')
    ap.add_argument('--gravar', action='store_true')
    ap.add_argument('--saida', default='/tmp/ajuda-prints')
    o = ap.parse_args()
    saida = pathlib.Path(o.saida)
    saida.mkdir(parents=True, exist_ok=True)
    with sync_playwright() as p:
        for nome in o.nomes or RECEITAS:
            if nome not in RECEITAS:
                sys.exit('Sem receita: ' + nome)
            img, marcas = RECEITAS[nome](p)
            destino = IMAGENS / (nome + '.webp')
            novo = mudou(destino, img)
            print(nome + ':', 'MUDOU' if novo else 'igual', img.size)
            if o.gravar:  # os números podem mudar de sítio sem a imagem mudar
                META.mkdir(parents=True, exist_ok=True)
                (META / (nome + '.json')).write_text(
                    json.dumps({'largura': img.width, 'altura': img.height, 'marcas': marcas}, indent=2) + '\n', encoding='utf-8')
            if not novo:
                continue
            if destino.exists():
                Image.open(destino).save(saida / (nome + '-antes.png'))
            img.save(saida / (nome + '-depois.png'))
            if o.gravar:
                IMAGENS.mkdir(parents=True, exist_ok=True)
                img.save(destino, quality=88, method=6)
