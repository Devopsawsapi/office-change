/* Écran d'agence. JavaScript volontairement simple, pour les navigateurs de téléviseurs. */
(function () {
  var config = JSON.parse(document.getElementById('config').textContent);
  var donnees = config.donnees;
  var decalage = donnees.maintenant * 1000 - Date.now(); // heure du serveur : l'horloge des TV est souvent fausse
  var dernierContact = Date.now();
  var page = 0, message = 0, changes = {};
  var $ = function (id) { return document.getElementById(id); };

  function format(options, date) {
    options.timeZone = config.fuseau;
    return new Intl.DateTimeFormat('fr-FR', options).format(date);
  }

  function horloge() {
    var d = new Date(Date.now() + decalage);
    $('heure').textContent = format({ hour: '2-digit', minute: '2-digit' }, d);
    $('jour').textContent = format({ weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }, d);
    etat();
  }

  function etat() {
    var coupe = Date.now() - dernierContact > 60000, texte;
    if (donnees.exemple) {
      texte = 'Cours d’exemple, sans valeur';
    } else {
      var p = new Date(donnees.publie_le);
      texte = 'Cours du ' + format({ day: 'numeric', month: 'long' }, p) + ' à ' + format({ hour: '2-digit', minute: '2-digit' }, p);
      if (coupe) texte = 'Connexion perdue. ' + texte + ', à confirmer au guichet';
    }
    $('etat').textContent = texte;
    document.body.className = coupe || donnees.exemple ? 'attention' : '';
  }

  function el(balise, classe, texte) {
    var n = document.createElement(balise);
    if (classe) n.className = classe;
    if (texte !== undefined) n.textContent = texte;
    return n;
  }

  function afficher() {
    var toutes = donnees.devises, pages = nombrePages();
    page = page % pages;
    // Pages équilibrées : 14 devises donnent 7 + 7, jamais 12 + 2.
    var debut = Math.ceil(page * toutes.length / pages), fin = Math.ceil((page + 1) * toutes.length / pages);
    $('pages').textContent = pages > 1 ? 'Page ' + (page + 1) + ' sur ' + pages : '';
    var zone = $('lignes');
    zone.textContent = '';
    if (!toutes.length) {
      zone.appendChild(el('p', 'vide', 'Aucune devise à afficher. Ajoutez-en dans l’administration.'));
      return;
    }
    toutes.slice(debut, fin).forEach(function (d) {
      var ligne = el('div', 'ligne' + (changes[d.code] > Date.now() ? ' change' : ''));
      var devise = el('div', 'devise'), img = el('img');
      img.src = 'assets/drapeaux/' + d.drapeau + '.svg';
      img.alt = '';
      devise.appendChild(img);
      devise.appendChild(el('b', '', d.code));
      var nom = el('span', 'nom', d.nom);
      if (d.unite !== '1') nom.appendChild(el('em', '', 'pour ' + d.unite));
      devise.appendChild(nom);
      ligne.appendChild(devise);
      ligne.appendChild(el('div', 'prix achat', d.achat));
      ligne.appendChild(el('div', 'prix vente', d.vente));
      zone.appendChild(ligne);
    });
    ajuster();
  }

  /** Une ou deux devises en trop ne créent pas une page presque vide : on resserre les lignes. */
  function nombrePages() {
    var n = donnees.devises.length;
    return n <= config.lignes + 2 ? 1 : Math.ceil(n / config.lignes);
  }

  /** Les lignes remplissent la hauteur ; les chiffres sont aussi grands que la ligne et la colonne le permettent. */
  function ajuster() {
    var zone = $('lignes'), lignes = zone.querySelectorAll('.ligne'), long = 1;
    if (!lignes.length) return;
    donnees.devises.forEach(function (d) { long = Math.max(long, d.achat.length, d.vente.length); });
    var h = Math.min(zone.clientHeight / lignes.length, window.innerHeight * 0.17);
    var colonne = lignes[0].querySelector('.prix').clientWidth;
    zone.style.setProperty('--h', h + 'px');
    zone.style.setProperty('--prix', Math.min(h * 0.78, colonne * 0.84 / (long * 0.58)) + 'px');
  }

  function recevoir(neuf) {
    dernierContact = Date.now();
    decalage = neuf.maintenant * 1000 - Date.now();
    if (neuf.version !== donnees.version) { location.reload(); return; }
    var avant = {};
    donnees.devises.forEach(function (d) { avant[d.code] = d; });
    neuf.devises.forEach(function (d) {
      var a = avant[d.code];
      if (a && (a.achat !== d.achat || a.vente !== d.vente)) changes[d.code] = Date.now() + 5000;
    });
    var different = JSON.stringify(neuf.devises) !== JSON.stringify(donnees.devises);
    donnees = neuf;
    if (different) afficher();
    etat();
  }

  function interroger() {
    var x = new XMLHttpRequest();
    x.open('GET', 'cours.php');
    x.timeout = 8000;
    x.onload = function () {
      if (x.status !== 200) return;
      try { recevoir(JSON.parse(x.responseText)); } catch (err) { /* réponse illisible : on garde les cours affichés */ }
    };
    x.send();
  }

  function messageSuivant() {
    $('message').textContent = config.messages.length ? config.messages[message++ % config.messages.length] : '';
  }

  /* Température et marchés : si le service ne répond pas, le bloc disparaît et les cours gardent la place. */
  var groupes = [], groupe = 0;

  function infos() {
    var x = new XMLHttpRequest();
    x.open('GET', 'infos.php');
    x.timeout = 20000;
    x.onload = function () {
      if (x.status !== 200) return;
      var r;
      try { r = JSON.parse(x.responseText); } catch (err) { return; }
      dernieresInfos = Date.now();
      montrerMeteo(r.meteo);
      preparerMarches(r.marches);
    };
    x.send();
  }

  function montrerMeteo(m) {
    $('meteo').hidden = !m;
    if (!m) return;
    $('meteo-temperature').textContent = m.temperature + '\u00a0°C';
    $('meteo-texte').textContent = m.ville + (m.texte ? ', ' + m.texte : '');
    $('meteo-image').hidden = !m.image;
    if (m.image) $('meteo-image').src = 'assets/meteo/' + m.image + '.svg';
  }

  /** Coupe les longues listes pour que chaque passage tienne sur une ligne. */
  function preparerMarches(recus) {
    var taille = window.innerWidth > window.innerHeight ? 3 : 2;
    groupes = [];
    recus.forEach(function (g) {
      var n = g.liste.length, tours = Math.ceil(n / taille);
      for (var i = 0; i < tours; i++) groupes.push({ titre: g.titre, source: g.source, liste: g.liste.slice(Math.ceil(i * n / tours), Math.ceil((i + 1) * n / tours)) });
    });
    $('marches').hidden = !groupes.length;
    if (groupes.length) montrerGroupe();
    ajuster();
  }

  function montrerGroupe() {
    var g = groupes[groupe % groupes.length], zone = $('marches-liste');
    $('marches-titre').textContent = g.titre;
    $('marches-source').textContent = g.source;
    zone.textContent = '';
    g.liste.forEach(function (v) {
      var p = el('p');
      p.appendChild(el('span', '', v.nom));
      p.appendChild(el('b', '', v.valeur));
      if (v.variation) p.appendChild(el('i', v.sens > 0 ? 'hausse' : v.sens < 0 ? 'baisse' : '', (v.sens > 0 ? '▲ ' : v.sens < 0 ? '▼ ' : '= ') + v.variation));
      zone.appendChild(p);
    });
  }

  var dernieresInfos = Date.now();
  infos();
  setInterval(infos, 300000);
  setInterval(function () { if (groupes.length > 1) { groupe++; montrerGroupe(); } }, 9000);
  // Sans nouvelles depuis 2 heures, on n'affiche plus une température ou des marchés dépassés.
  setInterval(function () { if (Date.now() - dernieresInfos > 7200000) { montrerMeteo(null); preparerMarches([]); } }, 60000);

  horloge(); afficher(); messageSuivant();
  setInterval(horloge, 1000);
  setInterval(interroger, 10000);
  setInterval(messageSuivant, 10000);
  setTimeout(tourner, config.secondes * 1000);

  /** Page suivante. Quand le tableau est passé en entier le nombre de fois voulu, la bienvenue prend l'écran. */
  var passages = 0;
  function tourner() {
    page = (page + 1) % nombrePages();
    if (page === 0) passages++;
    var attente = config.secondes * 1000;
    if (config.passages && passages >= config.passages && Date.now() - dernierContact < 60000) {
      passages = 0;
      bienvenue();
      attente += DUREE;
    } else {
      defiler();
    }
    setTimeout(tourner, attente);
  }

  /** Les lignes arrivent l'une après l'autre. */
  function defiler() {
    afficher();
    var lignes = $('lignes').querySelectorAll('.ligne');
    for (var i = 0; i < lignes.length; i++) lignes[i].style.animationDelay = i * 60 + 'ms';
    $('lignes').className = 'defile';
    setTimeout(function () { $('lignes').className = ''; }, 1600);
  }

  var DUREE = 7500;
  function bienvenue() {
    var b = $('bienvenue');
    b.className = '';
    b.hidden = false; // relance l'animation depuis le début
    setTimeout(function () { defiler(); b.className = 'sortie'; }, DUREE - 700);
    setTimeout(function () { b.hidden = true; }, DUREE);
  }

  window.addEventListener('resize', ajuster);
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(ajuster);

  // Un clic ou la touche F met l'écran en plein écran.
  function pleinEcran() {
    var r = document.documentElement;
    if (!document.fullscreenElement && r.requestFullscreen) r.requestFullscreen();
  }
  document.addEventListener('click', pleinEcran);
  document.addEventListener('keydown', function (ev) { if (ev.key === 'f' || ev.key === 'F') pleinEcran(); });
})();
