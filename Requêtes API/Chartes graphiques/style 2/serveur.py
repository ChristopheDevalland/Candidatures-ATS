# Maquette du tableau de bord (données fictives) : python3 -I serveur.py tableau.php style.css [fluide.js] [port]
import re, sys, json, datetime, http.server, urllib.parse, html
SRC = open(sys.argv[1], encoding='utf-8').read()
CSS_FICHIER = sys.argv[2]
JS_FICHIER = sys.argv[3] if len(sys.argv) > 3 else None
PORT = int(sys.argv[4]) if len(sys.argv) > 4 else 8767
def const(nom): return ''.join(re.findall(r"'([^']*)'", re.search(r"const %s = (.*?);\n" % nom, SRC, re.S).group(1)))
BULLE, ENVOYER = const('ICONE_BULLE'), const('ICONE_ENVOYER')
APERCU = ('<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" '
          'stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/>'
          '<path d="M14 3v5h5M9 13h6M9 17h4"/></svg>')
dialog = re.search(r'(  <dialog id="dialogue-dossier".*?</dialog>)', SRC, re.S).group(1)
dialog = dialog.replace('<?= ICONE_ENVOYER ?>', ENVOYER).replace('<?= CONCERTATION_MAX ?>', '4000')
dialog = re.sub(r'<\?= h\(url_tableau\(\) \. \'\?g=\' \. \$g\) \?>', '/?g=1', dialog).replace('<?= h($csrf) ?>', 'jeton')
script = re.search(r'<script nonce="<\?= h\(\$nonce\) \?>">\n(.*?)</script>', SRC, re.S).group(1)
script = script.replace("<?= json_encode(url_tableau() . '?g=' . $g, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>", '"/api?g=1"')
script = script.replace('<?= json_encode($csrf) ?>', '"jeton"').replace(
    "<?= json_encode($groupe['label'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>", '"ROUEN - Lycée Exemple"').replace(
    '<?= json_encode(ICONE_BULLE, JSON_HEX_TAG | JSON_HEX_AMP) ?>', json.dumps(BULLE))
script = script.replace('<?= json_encode($signature) ?>', '"maquette"')
assert '<?' not in script and '<?' not in dialog
STATUTS = {'en_instruction': 'En instruction', 'en_construction': 'En construction', 'accepte': 'Accepté',
           'refuse': 'Refusé', 'ls': 'Liste supplémentaire', 'sans_suite': 'Classé sans suite'}
conv = {'35700101': [{'qui': 'Marie Lambert', 'moi': False, 'le': '30/11/2026 à 17:02', 'texte': 'Bon dossier, mais les notes de maths en BTS sont faibles.'},
                {'qui': 'Jean Moreau', 'moi': True, 'le': '30/11/2026 à 18:10', 'texte': "D'accord. On peut demander l'avis du collègue de génie électrique ?"},
                {'qui': 'Paul Garnier', 'moi': False, 'le': '01/12/2026 à 08:15', 'texte': 'Oui, je regarde ce soir.\nPlutôt favorable pour ma part.'}],
        '35700105': [{'qui': 'Marie Lambert', 'moi': False, 'le': '20/11/2026 à 10:00', 'texte': 'Accepté après discussion.'}]}
# n°, nom, prénom, bac, bts, étab, rang, statut, annotation, date, nonlus, mail
D = [('35700101', 'BERNARD', 'Lucas', 'STI2D', 'BTS CRSA', 'Lycée Jules Verne, Caen', 1, 'en_instruction', 'Bon profil, à discuter', '28/11/2026', 2, ''),
     ('35700102', 'PETIT', 'Inès', 'Bac pro MELEC', 'BTS Électrotechnique', 'Lycée Aristide Briand, Évreux', 2, 'en_instruction', '', '29/11/2026', 0, 'le 30/11/2026 à 09:12'),
     ('35700103', 'ROUX', 'Hugo', 'STI2D', 'BUT GMP', 'IUT de Rouen', 1, 'en_construction', '', '01/12/2026', 0, ''),
     ('35700104', 'FAURE', 'Chloé', 'S SI', 'BTS CPI', 'Lycée Le Corbusier, Rouen', 1, 'accepte', 'Très bon dossier', '25/11/2026', 0, ''),
     ('35700105', 'GIRARD', 'Nathan', 'STI2D', 'BTS MS', 'Lycée Gambetta, Le Havre', 3, 'ls', 'LS rang 4', '24/11/2026', 0, ''),
     ('35700106', 'LEMOINE', 'Sarah', 'STL', 'BTS ATI', 'Lycée Marcel Sembat, Rouen', 2, 'refuse', 'Projet peu clair', '22/11/2026', 0, ''),
     ('35700107', 'DURAND', 'Yanis', 'STI2D', 'BTS SN', 'Lycée Jean Rostand, Caen', 1, 'sans_suite', '', '20/11/2026', 0, '')]
def statut(d):
    num, st, nl, mail = d[0], d[7], d[10], d[11]
    lib = STATUTS[st]; c = conv.get(num, [])
    ici = st == 'en_instruction'
    if ici or c:
        past = ''
        if c:
            past = '<span class="pastille%s" title="Concertation : %d messages">%s<span class="n">%s</span></span>' % (
                ' nouveau' if nl else '', len(c), BULLE, ('%d nouveau%s' % (nl, 'x' if nl > 1 else '')) if nl else len(c))
        cont = ('<button type="button" class="etat ouvrir-dossier" data-dossier="%s" data-candidat="%s %s" data-ecriture="%s" data-deja="" '
                'title="Concertation entre les instructeurs du lycée, ou discussion par e-mail">%s</button>%s%s') % (
            num, d[2], d[1], '1' if ici else '', lib, past, ('<span class="lance">échanges par e-mail lancés %s</span>' % mail) if mail else '')
    else:
        cont = '<span class="etat">%s</span>' % lib
    return '<td class="statut s-%s" data-tri="%s" data-nonlus="%d">%s</td>' % (st, lib, nl, cont)
def ligne(d, diffuse=False):
    cell = ('<td class="num"><a href="#" title="Ouvrir sur la plateforme pour agir sur ce dossier">%s</a></td>'
            '<td><a class="apercu" href="#" title="Visualiser rapidement ce dossier">%sOuvrir</a></td>'
            '<td class="nom">%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td>') % (d[0], APERCU, d[1], d[2], d[3], d[4], d[5])
    if diffuse:
        return '<tr>%s<td>ROUEN - Lycée Exemple ; CAEN - Lycée Exemple</td><td class="annot">%s</td><td class="date">%s</td></tr>' % (cell, d[8], d[9])
    return '<tr>%s<td class="num"><span class="rang">n° %d</span></td>%s<td class="annot">%s</td><td class="date">%s</td></tr>' % (
        cell, d[6], statut(d), d[8], d[9])
synth = {}
for d in D: synth[d[7]] = synth.get(d[7], 0) + 1
synthese = '<ul class="synthese">' + ''.join('<li class="s-%s"><b>%d</b> %s</li>' % (k, synth[k], STATUTS[k]) for k in STATUTS if k in synth) + '</ul>'
maj = '<span class="maj">Données mises à jour le 01/12/2026 à 21:40</span>'
export = '<span class="export">Exporter : <a href="#">tableur (.ods)</a> · <a href="#">CSV</a></span>'
ENTETES = '<th>N°</th><th>Aperçu</th><th%s>Nom</th><th>Prénom</th><th>Bac</th><th>BTS / BUT</th><th>Établissement</th>'
def page(css):
    return f'''<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>(2) Candidatures ATS 2027 – ROUEN - Lycée Exemple</title><style>{css}</style></head><body>
<header><div class="interieur">
  <h1>Candidatures ATS 2027</h1>
  <div class="qui">Instructeur <strong>jean.moreau@ac-normandie.fr</strong><form class="ligne"><button type="button" class="discret">Se déconnecter</button></form></div>
  <div class="lycee"><span class="etiquette">Lycée</span><form class="ligne" id="choix-groupe"><select name="g" aria-label="Lycée">
    <option selected>ROUEN - Lycée Exemple</option><option>CAEN - Lycée Exemple</option></select></form></div>
</div></header>
<main>
  <p class="message">Réglages enregistrés.</p>
  <div class="colonnes">
    <section class="reglages"><h2>Vos réglages</h2>
      <form><label>E-mails<select><option>un e-mail à chaque événement</option><option>un récapitulatif par jour</option></select></label>
      <label>Rester connecté<select><option>7 jours</option></select></label>
      <button type="button">Enregistrer</button>
      <p class="doux">Ces réglages sont les vôtres, pour tous vos lycées. Récapitulatifs envoyés vers 18:00 (par semaine : le lundi ; par mois : le 1er), seulement s’il y a du nouveau.</p></form>
    </section>
    <section><h2>Instructeurs du groupe</h2><ul><li>jean.moreau@ac-normandie.fr</li><li>marie.lambert@ac-normandie.fr</li><li>paul.garnier@ac-normandie.fr</li></ul></section>
  </div>
  <div class="titre-section"><h2><span>Dossiers de votre lycée <span class="compte">{len(D)}</span></span>{export}{maj}</h2></div>
  {synthese}
  <p class="message nouveaux" id="nouveaux">{BULLE} <span id="nouveaux-texte">1 dossier avec de nouveaux messages dans la concertation.</span>
    <button type="button" class="discret" id="voir-nouveaux">Les afficher en premier</button></p>
  <div class="defil"><table class="triable"><thead><tr>{ENTETES % ' aria-sort="ascending"'}<th>Vœu</th><th>Décision</th><th>Annotation</th><th>Date</th></tr></thead>
  <tbody>{''.join(ligne(d) for d in sorted(D, key=lambda x: x[1]))}</tbody></table></div>
  <p class="doux">Pour un dossier transmis ensuite à un autre vœu, seule la décision de votre lycée est indiquée. Cliquez sur « En instruction » pour vous concerter avec les instructeurs du lycée.</p>
{dialog}
  <div class="titre-section"><h2><span>Dossiers diffusés à tous les lycées <span class="compte">2</span></span>{export}{maj}</h2></div>
  <div class="defil"><table class="triable"><thead><tr>{ENTETES % ''}<th>Vœux refusés</th><th>Annotation</th><th aria-sort="descending">Diffusé le</th></tr></thead>
  <tbody>{ligne(D[5], True)}{ligne(D[2], True)}</tbody></table></div>
  <p class="doux">Candidats refusés à tous leurs vœux qui ont demandé que leur dossier soit proposé à tous les lycées.</p>
</main><script>{script}
{open(JS_FICHIER, encoding='utf-8').read() if JS_FICHIER else ''}</script></body></html>'''
class H(http.server.BaseHTTPRequestHandler):
    def envoyer(self, code, corps, type_):
        b = corps.encode(); self.send_response(code); self.send_header('Content-Type', type_); self.send_header('Content-Length', len(b)); self.end_headers(); self.wfile.write(b)
    def reponse(self, num):
        self.envoyer(200, json.dumps({'ok': True, 'erreur': '', 'ecriture': num in ('35700101', '35700102'), 'messages': conv.get(num, [])}), 'application/json; charset=utf-8')
    def do_GET(self):
        u = urllib.parse.urlparse(self.path); q = urllib.parse.parse_qs(u.query)
        if u.path == '/api': return self.reponse(q['concertation'][0])
        self.envoyer(200, page(open(CSS_FICHIER, encoding='utf-8').read()), 'text/html; charset=utf-8')
    def do_POST(self):
        n = int(self.headers.get('Content-Length', 0)); q = urllib.parse.parse_qs(self.rfile.read(n).decode())
        if q.get('action') == ['message']:
            num = q['dossier'][0]
            conv.setdefault(num, []).append({'qui': 'Jean Moreau', 'moi': True, 'le': datetime.datetime.now().strftime('%d/%m/%Y à %H:%M'), 'texte': q['texte'][0].strip()})
            return self.reponse(num)
        self.envoyer(200, '<p>E-mail envoyé</p>', 'text/html; charset=utf-8')
    def log_message(self, *a): pass
http.server.HTTPServer(('127.0.0.1', PORT), H).serve_forever()
