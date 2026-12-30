{
  // Sitzreihen des Plenarsaals: sechs Reihen, sechs Blöcke mit Gängen dazwischen.
  const svg = document.getElementById('sitze');
  const farben = { leer: ['#174A39', '#2A6F57'], minze: ['#5FA688', '#7FC3A6'], creme: ['#CFCBBF', '#F4F1EA'], flieder: ['#8E78E0', '#B9A6FF'] };
  let zufall = 11;
  const wuerfel = () => (zufall = (zufall * 16807) % 2147483647) / 2147483647;
  const waehle = () => { const w = wuerfel(); return w < .5 ? 'leer' : w < .8 ? 'minze' : w < .94 ? 'creme' : 'flieder'; };

  let html = '';
  for (let reihe = 0; reihe < 6; reihe++) {
    const r = 424 + reihe * 40, bloecke = 6, gang = 26 / r;
    const breite = (Math.PI - gang * (bloecke - 1)) / bloecke;
    const plaetze = Math.floor(breite * r / 36);
    for (let b = 0; b < bloecke; b++) for (let p = 0; p < plaetze; p++) {
      const w = Math.PI + b * (breite + gang) + breite * (p + .5) / plaetze;
      const x = 650 + r * Math.cos(w), y = 645 + r * Math.sin(w);
      const [lehne, polster] = farben[waehle()];
      html += `<g data-platz="${reihe},${b},${p},${plaetze}" transform="translate(${x.toFixed(1)} ${y.toFixed(1)}) rotate(${(w * 180 / Math.PI + 90).toFixed(1)})"><rect x="-15" y="-14" width="30" height="20" rx="8" fill="${lehne}"/><rect x="-12" y="-8" width="24" height="21" rx="7" fill="${polster}"/></g>`;
    }
  }
  svg.innerHTML = html;

  const sitze = [...svg.children];
  const setze = (sitz, name) => farben[name].forEach((farbe, i) => sitz.children[i].setAttribute('fill', farbe));
  svg.addEventListener('pointerover', e => { const sitz = e.target.closest('g'); if (sitz && !antwort) setze(sitz, 'flieder'); });
  if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
    setInterval(() => {
      if (!document.hidden && !antwort) setze(sitze[Math.floor(Math.random() * sitze.length)], waehle());
    }, 700);
  }

  // Per Anhalter durch den Plenarsaal: Auf Platz 42 liegt ein Handtuch.
  let antwort = 0;
  const ziffern = [['#..#', '#..#', '#..#', '####', '...#', '...#'], ['.##.', '#..#', '...#', '..#.', '.#..', '####']];
  const zeige42 = () => {
    clearTimeout(antwort);
    antwort = setTimeout(() => { antwort = 0; sitze.forEach(sitz => setze(sitz, waehle())); }, 7000);
    for (const sitz of sitze) {
      const [reihe, block, platz, anzahl] = sitz.dataset.platz.split(',').map(Number);
      const spalte = block === 2 ? platz - anzahl + 4 : platz;
      const an = (block === 2 || block === 3) && ziffern[block - 2][5 - reihe][spalte] === '#';
      setze(sitz, an ? 'creme' : 'leer');
    }
  };
  sitze[41].insertAdjacentHTML('beforeend', '<title>Reserviert</title><path d="M-9-15h18v27q-4.5 3-9 0t-9 0z" fill="#fff"/><path d="M-9-9h18M-9 6h18" stroke="#E0603F" stroke-width="3.5"/>');
  sitze[41].style.cursor = 'pointer';
  sitze[41].addEventListener('click', zeige42);
  let getippt = '';
  addEventListener('keydown', e => {
    getippt = (getippt + e.key).slice(-2);
    if (getippt === '42') { scrollTo({ top: 0 }); zeige42(); }
  });

  const zahl = document.getElementById('zahl'), rechte = document.getElementById('rechte'), text = rechte.textContent;
  zahl.addEventListener('click', () => {
    rechte.textContent = rechte.textContent === text
      ? 'ist die Antwort. Die Frage dazu wird noch berechnet, voraussichtliche Dauer: 7,5 Millionen Jahre.' : text;
  });
  console.log('%cKeine Panik.', 'font:700 32px sans-serif;color:#7FC3A6', '\nDer Quellcode liegt hier: https://github.com/tinsever/woltlab-forum');

  const knopf = document.getElementById('kopieren'), url = document.getElementById('url');
  knopf.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(url.textContent);
      knopf.textContent = 'Kopiert';
    } catch {
      getSelection().selectAllChildren(url);
      knopf.textContent = 'Markiert';
    }
    setTimeout(() => knopf.textContent = 'Kopieren', 2000);
  });
}
