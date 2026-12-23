<?php
/* Écran d'agence : à ouvrir en plein écran sur le téléviseur. */
require dirname(__DIR__) . '/src/base.php';
entetes();
$logo = reglage('logo');
$messages = array_values(array_filter(array_map('trim', explode("\n", reglage('messages')))));
$config = [
    'lignes' => (int) reglage('lignes'),
    'secondes' => (int) reglage('secondes'),
    'messages' => $messages,
    'passages' => accueil() === '' ? 0 : passages(),
    'fuseau' => date_default_timezone_get(),
    'donnees' => donnees_ecran(),
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cours de change – <?= e(reglage('societe')) ?></title>
<link rel="icon" href="assets/icone.png">
<link rel="stylesheet" href="assets/ecran.css?v=<?= filemtime(__DIR__ . '/assets/ecran.css') ?>">
</head>
<body>
<header>
  <div class="maison">
    <?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php endif ?>
    <div><h1<?= $logo && reglage('logo_seul') === '1' ? ' class="cache"' : '' ?>><?= e(reglage('societe')) ?></h1><?php if (accueil() !== ''): ?><p class="accueil"><?= e(accueil()) ?></p><?php endif ?><p><?= e(reglage('agence')) ?></p></div>
  </div>
  <div class="meteo" id="meteo" hidden>
    <img id="meteo-image" alt=""><strong id="meteo-temperature"></strong>
    <p><span id="meteo-texte"></span><small>MET Norway, CC BY 4.0</small></p>
  </div>
  <div class="temps"><strong id="heure"></strong><span id="jour"></span></div>
</header>
<main id="tableau">
  <div class="tete">
    <div class="devise"><strong>Devises</strong><span>prix en francs CFA</span></div>
    <div class="achat"><strong>Nous achetons</strong><span>vous recevez</span></div>
    <div class="vente"><strong>Nous vendons</strong><span>vous payez</span></div>
  </div>
  <div id="lignes"></div>
</main>
<section id="marches" hidden><h2 id="marches-titre"></h2><div id="marches-liste"></div><small id="marches-source"></small></section>
<footer>
  <p id="message"></p>
  <p id="pages"></p>
  <p id="etat" role="status"></p>
</footer>
<?php
/* « Bienvenue chez Office Change » + logo qui contient déjà le nom : on écrit « Bienvenue chez », le logo dit la suite. */
$phrase = accueil();
if ($logo && reglage('logo_seul') === '1' && str_ends_with($phrase, reglage('societe'))) {
    $phrase = trim(substr($phrase, 0, -strlen(reglage('societe'))));
}
?>
<div id="bienvenue" aria-hidden="true" hidden>
  <i class="pan bleu"></i><i class="pan orange"></i><i class="pan blanc"></i>
  <div class="scene">
    <p class="phrase"><?php foreach (preg_split('/\s+/u', $phrase, -1, PREG_SPLIT_NO_EMPTY) as $i => $mot): ?><span><b style="animation-delay: <?= 0.9 + 0.18 * $i ?>s"><?= e($mot) ?></b></span> <?php endforeach ?></p>
    <?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php endif ?>
    <p class="lieu"><?= e(reglage('agence')) ?></p>
  </div>
</div>
<script id="config" type="application/json"><?= json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
<script src="assets/ecran.js?v=<?= filemtime(__DIR__ . '/assets/ecran.js') ?>"></script>
</body>
</html>
