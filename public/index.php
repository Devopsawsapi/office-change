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
<link rel="stylesheet" href="assets/ecran.css">
</head>
<body>
<header>
  <div class="maison">
    <?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php endif ?>
    <div><h1<?= $logo && reglage('logo_seul') === '1' ? ' class="cache"' : '' ?>><?= e(reglage('societe')) ?></h1><p><?= e(reglage('agence')) ?></p></div>
  </div>
  <div class="temps"><strong id="heure"></strong><span id="jour"></span></div>
</header>
<main id="tableau">
  <div class="tete">
    <div class="devise">Prix en francs CFA</div>
    <div class="achat">Nous achetons</div>
    <div class="vente">Nous vendons</div>
  </div>
  <div id="lignes"></div>
</main>
<footer>
  <p id="message"></p>
  <p id="etat" role="status"></p>
</footer>
<script id="config" type="application/json"><?= json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
<script src="assets/ecran.js"></script>
</body>
</html>
