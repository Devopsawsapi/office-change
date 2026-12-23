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
    var toutes = donnees.devises, pages = Math.max(1, Math.ceil(toutes.length / config.lignes));
    page = page % pages;
    var zone = $('lignes');
    zone.textContent = '';
    if (!toutes.length) {
      zone.appendChild(el('p', 'vide', 'Aucune devise à afficher. Ajoutez-en dans l’administration.'));
      return;
    }
    toutes.slice(page * config.lignes, (page + 1) * config.lignes).forEach(function (d) {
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

  horloge(); afficher(); messageSuivant();
  setInterval(horloge, 1000);
  setInterval(interroger, 10000);
  setInterval(messageSuivant, 10000);
  setInterval(function () {
    if (donnees.devises.length > config.lignes) { page++; afficher(); }
  }, config.secondes * 1000);

  // Un clic ou la touche F met l'écran en plein écran.
  function pleinEcran() {
    var r = document.documentElement;
    if (!document.fullscreenElement && r.requestFullscreen) r.requestFullscreen();
  }
  document.addEventListener('click', pleinEcran);
  document.addEventListener('keydown', function (ev) { if (ev.key === 'f' || ev.key === 'F') pleinEcran(); });
})();
