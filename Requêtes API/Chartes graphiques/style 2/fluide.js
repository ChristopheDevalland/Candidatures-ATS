// Style 2 : surlignage qui glisse d'une ligne à l'autre, indicateur d'onglet qui glisse
document.querySelectorAll('.defil').forEach(boite => {
  const corps = boite.querySelector('tbody');
  if (!corps) return;
  const s = document.createElement('div');
  s.className = 'survol';
  s.setAttribute('aria-hidden', 'true');
  boite.prepend(s);
  let ligne = null;
  const placer = (tr, sansMouvement) => {
    if (sansMouvement) s.style.transition = 'opacity 80ms';
    s.style.width = (tr.offsetWidth - 8) + 'px';   // toute la largeur du tableau, même au-delà de la zone visible
    s.style.transform = 'translateY(' + tr.offsetTop + 'px) scaleY(' + tr.offsetHeight / 100 + ')';
    if (sansMouvement) { s.offsetWidth; s.style.transition = ''; }   // première apparition : sur place, puis glisse
  };
  corps.addEventListener('pointerover', ev => {
    const tr = ev.target.closest('tr');
    if (!tr || tr === ligne) return;
    placer(tr, !s.classList.contains('visible'));
    ligne = tr;
    s.classList.add('visible');
  });
  boite.addEventListener('pointerleave', () => { s.classList.remove('visible'); ligne = null; });
  // Tri ou réordonnancement : on recale
  new MutationObserver(() => { if (ligne) placer(ligne, true); }).observe(corps, { childList: true });
});

const barre = document.getElementById('dd-onglets');
if (barre) {
  const ind = document.createElement('span');
  ind.className = 'indicateur';
  ind.setAttribute('aria-hidden', 'true');
  barre.append(ind);
  const caler = sansMouvement => {
    const b = barre.querySelector('[aria-selected=true]');
    if (!b || !b.offsetWidth) return;
    if (sansMouvement) ind.style.transition = 'none';
    ind.style.transform = 'translateX(' + b.offsetLeft + 'px) scaleX(' + b.offsetWidth / 100 + ')';
    if (sansMouvement) { ind.offsetWidth; ind.style.transition = ''; }
  };
  new MutationObserver(() => caler(false)).observe(barre, { subtree: true, attributes: true, attributeFilter: ['aria-selected'] });
  document.querySelectorAll('button.ouvrir-dossier').forEach(b => b.addEventListener('click', () => requestAnimationFrame(() => caler(true))));
  addEventListener('resize', () => caler(true));
}
