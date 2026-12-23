<?php
/* Administration : cours, devises, écran, historique, utilisateurs. */
require dirname(__DIR__) . '/src/base.php';
require dirname(__DIR__) . '/src/infos.php';
entetes();
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'self'; form-action 'self'");
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('bdc');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();
$_SESSION['jeton'] ??= bin2hex(random_bytes(16));

const ECART_SUSPECT = 0.10; // au-delà de 10 % de variation, on demande confirmation

function vers(string $page, string $avis = ''): never
{
    if ($avis !== '') {
        $_SESSION['avis'] = $avis;
    }
    header('Location: admin.php?page=' . $page);
    exit;
}

function champ(string $cle): string
{
    $v = $_POST[$cle] ?? '';
    return is_string($v) ? trim($v) : '';
}

function tableau(string $cle): array
{
    $v = $_POST[$cle] ?? [];
    return is_array($v) ? array_filter($v, 'is_string') : [];
}

function jeton(): string
{
    return '<input type="hidden" name="jeton" value="' . e($_SESSION['jeton']) . '">';
}

function connecter(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['utilisateur'] = (int) $u['id'];
    $_SESSION['empreinte'] = empreinte($u);
}

/** Change avec le mot de passe : le modifier déconnecte aussitôt les autres appareils. */
function empreinte(array $u): string
{
    return hash('sha256', $u['passe']);
}

/**
 * Le tout premier compte est super admin : hors du PC lui-même, il faut le code BDC_CODE du fichier .env.
 * Renvoie 'libre', 'code' (code à saisir) ou 'ferme' (aucun code défini).
 */
function acces_installation(): string
{
    if (strlen((string) getenv('BDC_CODE')) >= 8) {
        return 'code';
    }
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) ? 'libre' : 'ferme';
}

/** Trop d'essais depuis cette adresse ? */
function bloque(): bool
{
    requete('DELETE FROM echecs WHERE date < ?', [time() - 900]);
    return (int) requete('SELECT COUNT(*) FROM echecs WHERE ip = ?', [$_SERVER['REMOTE_ADDR'] ?? ''])->fetchColumn() >= 8;
}

function noter_echec(): void
{
    requete('INSERT INTO echecs VALUES (?, ?)', [$_SERVER['REMOTE_ADDR'] ?? '', time()]);
}

function erreur_passe(string $passe): string
{
    return mb_strlen($passe) < 10 ? 'Choisissez un mot de passe d’au moins 10 caractères.' : '';
}

/** Renvoie un message d'erreur, ou '' si le compte est valable. */
function erreur_compte(string $nom, string $passe): string
{
    if ($nom === '' || mb_strlen($nom) > 40) {
        return 'Indiquez un nom de 1 à 40 caractères.';
    }
    if (erreur_passe($passe)) {
        return erreur_passe($passe);
    }
    if (requete('SELECT 1 FROM utilisateurs WHERE nom = ?', [$nom])->fetchColumn()) {
        return 'Ce nom est déjà utilisé.';
    }
    return '';
}

function creer_compte(string $nom, string $passe, string $role): void
{
    requete('INSERT INTO utilisateurs (nom, passe, role) VALUES (?, ?, ?)', [$nom, password_hash($passe, PASSWORD_DEFAULT), $role]);
}

$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && !hash_equals($_SESSION['jeton'], champ('jeton'))) {
    vers('cours', 'La session a expiré. Recommencez l’opération.');
}

$erreur = '';
$premier = !requete('SELECT 1 FROM utilisateurs')->fetchColumn();
$moi = isset($_SESSION['utilisateur'])
    ? requete('SELECT * FROM utilisateurs WHERE id = ?', [$_SESSION['utilisateur']])->fetch() : false;
if ($moi && !hash_equals(empreinte($moi), $_SESSION['empreinte'] ?? '')) {
    $moi = false;
}
$action = $post ? champ('action') : '';

/* ---------- Accès ---------- */
if ($premier && $action === 'installer') {
    $acces = acces_installation();
    if ($acces === 'ferme') {
        $erreur = 'La création du premier compte est verrouillée.';
    } elseif (bloque()) {
        $erreur = 'Trop d’essais. Attendez 15 minutes.';
    } elseif ($acces === 'code' && !hash_equals((string) getenv('BDC_CODE'), champ('code'))) {
        noter_echec();
        $erreur = 'Code d’installation incorrect.';
    } else {
        $erreur = erreur_compte(champ('nom'), champ('passe'));
    }
    if (!$erreur) {
        creer_compte(champ('nom'), champ('passe'), 'superadmin');
        connecter(requete('SELECT * FROM utilisateurs')->fetch());
        vers('cours');
    }
}
if (!$premier && !$moi && $action === 'entrer') {
    if (bloque()) {
        $erreur = 'Trop d’essais. Attendez 15 minutes.';
    } else {
        $u = requete('SELECT * FROM utilisateurs WHERE nom = ?', [champ('nom')])->fetch();
        if ($u && password_verify(champ('passe'), $u['passe'])) {
            requete('DELETE FROM echecs WHERE ip = ?', [$_SERVER['REMOTE_ADDR'] ?? '']);
            connecter($u);
            vers('cours');
        }
        noter_echec();
        $erreur = 'Nom ou mot de passe incorrect.';
    }
}
if ($action === 'sortir') {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

$super = $moi && $moi['role'] === 'superadmin';
$gerant = $super || ($moi && $moi['role'] === 'gerant');
$pages = ['cours' => 'Cours', 'historique' => 'Historique'];
if ($gerant) {
    $pages += ['devises' => 'Devises', 'ecran' => 'Écran'];
}
if ($super) {
    $pages += ['utilisateurs' => 'Utilisateurs'];
}
$pages += ['compte' => 'Mon mot de passe'];
$page = is_string($_GET['page'] ?? null) && isset($pages[$_GET['page']]) ? $_GET['page'] : 'cours';
$alertes = [];
$saisie = null;

/* ---------- Cours ---------- */
if ($moi && $action === 'publier') {
    $achats = tableau('achat');
    $ventes = tableau('vente');
    $saisie = ['achat' => $achats, 'vente' => $ventes];
    $exemple = reglage('exemple') === '1';
    $erreurs = $modifs = [];
    foreach (devises() as $d) {
        $c = $d['code'];
        if (!isset($achats[$c], $ventes[$c])) {
            continue;
        }
        $a = lire_nombre($achats[$c]);
        $v = lire_nombre($ventes[$c]);
        if ($a === false || $v === false) {
            $erreurs[] = "$c : écrivez un nombre positif, avec 3 décimales au plus.";
            continue;
        }
        if ($a !== null && $v !== null && $a >= $v) {
            $erreurs[] = "$c : le prix d’achat doit être inférieur au prix de vente, sinon vous perdez de l’argent.";
            continue;
        }
        foreach (['achat' => $a, 'vente' => $v] as $sens => $n) {
            if (!$exemple && $n && $d[$sens] && abs($n / $d[$sens] - 1) > ECART_SUSPECT) {
                $alertes[] = "$c, $sens : " . nombre($d[$sens]) . ' devient ' . nombre($n) . '.';
            }
        }
        $avant = [$d['achat'] === null ? null : (float) $d['achat'], $d['vente'] === null ? null : (float) $d['vente']];
        if ($exemple || $avant !== [$a, $v]) {
            $modifs[] = [$d, $a, $v];
        }
    }
    if ($exemple) {
        $alertes = ['Les cours de départ sont fictifs. Tous les cours ci-dessous vont s’afficher en agence.'];
    }
    if ($erreurs) {
        $erreur = implode("\n", $erreurs);
        $alertes = [];
    } elseif (!$alertes || champ('confirme') === hash('sha256', serialize($saisie))) {
        db()->beginTransaction();
        foreach ($modifs as [$d, $a, $v]) {
            requete('UPDATE devises SET achat = ?, vente = ? WHERE code = ?', [$a, $v, $d['code']]);
            requete(
                'INSERT INTO historique (date, utilisateur, code, unite, ancien_achat, ancien_vente, achat, vente) VALUES (?,?,?,?,?,?,?,?)',
                [date('c'), $moi['nom'], $d['code'], $d['unite'], $exemple ? null : $d['achat'], $exemple ? null : $d['vente'], $a, $v]
            );
        }
        regler('publie_le', date('c'));
        regler('exemple', '0');
        db()->commit();
        $n = count($modifs);
        vers('cours', $n ? "Cours publiés, $n " . ($n > 1 ? 'devises modifiées' : 'devise modifiée') . '. L’écran se met à jour dans les 10 secondes.'
            : 'Cours inchangés, confirmés à ' . date('H:i') . '.');
    }
}

/* ---------- Réservé au gérant ---------- */
if ($gerant && $action === 'devises') {
    $visibles = tableau('visible');
    $positions = tableau('position');
    $unites = tableau('unite');
    db()->beginTransaction();
    foreach (devises() as $d) {
        $c = $d['code'];
        if (!isset($positions[$c], $unites[$c])) {
            continue;
        }
        $unite = in_array($unites[$c], ['1', '10', '100', '1000'], true) ? (int) $unites[$c] : (int) $d['unite'];
        $rapport = $unite / $d['unite']; // changer l'unité convertit les cours
        requete('UPDATE devises SET visible = ?, position = ?, unite = ?, achat = ?, vente = ? WHERE code = ?', [
            isset($visibles[$c]) ? 1 : 0, max(0, min(999, (int) $positions[$c])), $unite,
            $d['achat'] === null ? null : round($d['achat'] * $rapport, 3),
            $d['vente'] === null ? null : round($d['vente'] * $rapport, 3), $c,
        ]);
    }
    db()->commit();
    vers('devises', 'Devises enregistrées.');
}
if ($gerant && $action === 'ajouter') {
    $ajout = array_intersect_key(DEVISES, tableau('codes'));
    foreach ($ajout as $c => $d) {
        requete('INSERT OR IGNORE INTO devises (code, unite, position) SELECT ?, ?, COALESCE(MAX(position), 0) + 1 FROM devises', [$c, $d[2]]);
    }
    if ($ajout) {
        vers('cours', implode(', ', array_keys($ajout)) . ' : ajout fait. Saisissez leurs cours puis publiez pour les afficher à l’écran.');
    }
    $erreur = 'Cochez au moins une devise à ajouter.';
}
if ($gerant && $action === 'retirer' && isset(DEVISES[champ('code')])) {
    requete('DELETE FROM devises WHERE code = ?', [champ('code')]);
    vers('devises', champ('code') . ' retiré. Son historique est conservé.');
}
if ($gerant && $action === 'ecran') {
    $logo = reglage('logo');
    $f = $_FILES['logo'] ?? null;
    if ($f && $f['error'] !== UPLOAD_ERR_NO_FILE) {
        $type = $f['error'] === UPLOAD_ERR_OK && $f['size'] <= 500000 ? (getimagesize($f['tmp_name'])['mime'] ?? '') : '';
        if (in_array($type, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $logo = "data:$type;base64," . base64_encode(file_get_contents($f['tmp_name']));
        } else {
            $erreur = 'Logo refusé. Choisissez une image PNG, JPG ou WebP de moins de 500 Ko.';
        }
    } elseif (champ('sans_logo')) {
        $logo = '';
    }
    if (champ('societe') === '') {
        $erreur = 'Indiquez le nom de la société.';
    }
    if (champ('meteo_on') && !filter_var(champ('meteo_contact'), FILTER_VALIDATE_EMAIL)) {
        $erreur = 'Pour la température, indiquez un e-mail de contact valable.';
    }
    if (lire_bourse(champ('bourse')) === null) {
        $erreur = 'Bourse : écrivez une valeur par ligne, sous la forme « Nom ; cours ; variation », par exemple « Ma valeur ; 1250 ; +0,5 ».';
    }
    $jour = champ('bourse_date');
    if (champ('bourse') !== '' && (!preg_match('/^\d{4}-\d\d-\d\d$/', $jour) || !checkdate((int) substr($jour, 5, 2), (int) substr($jour, 8, 2), (int) substr($jour, 0, 4)) || $jour > date('Y-m-d'))) {
        $erreur = 'Bourse : indiquez la date de ces cours, aujourd’hui au plus tard.';
    }
    if (!$erreur) {
        regler('meteo_on', champ('meteo_on') ? '1' : '0');
        regler('meteo_ville', champ('meteo_ville'));
        regler('meteo_contact', champ('meteo_contact'));
        regler('marches_off', champ('marches_on') ? '0' : '1');
        regler('bourse', champ('bourse'));
        regler('bourse_date', $jour);
        if (champ('accueil') !== accueil()) {
            regler('accueil', mb_substr(champ('accueil'), 0, 34));
        }
        regler('societe', mb_substr(champ('societe'), 0, 60));
        regler('bienvenue_passages', (string) max(0, min(10, (int) champ('bienvenue_passages'))));
        regler('agence', mb_substr(champ('agence'), 0, 80));
        regler('messages', mb_substr(str_replace("\r", '', champ('messages')), 0, 1000));
        regler('lignes', (string) max(4, min(12, (int) champ('lignes'))));
        regler('secondes', (string) max(5, min(60, (int) champ('secondes'))));
        regler('logo', $logo);
        regler('logo_seul', champ('logo_seul') ? '1' : '0');
        rafraichir_ecrans();
        vers('ecran', 'Réglages enregistrés. L’écran se recharge dans les 10 secondes.');
    }
}
/* ---------- Réservé au super admin ---------- */
if ($super && $action === 'creer') {
    $role = isset(ROLES[champ('role')]) ? champ('role') : 'agent';
    $erreur = erreur_compte(champ('nom'), champ('passe'));
    if (!$erreur) {
        creer_compte(champ('nom'), champ('passe'), $role);
        vers('utilisateurs', 'Compte ' . ROLES[$role] . ' créé pour ' . champ('nom') . '.');
    }
}
if ($super && in_array($action, ['role', 'passe', 'supprimer'], true)) {
    $u = requete('SELECT * FROM utilisateurs WHERE id = ?', [(int) champ('id')])->fetch();
    if (!$u) {
        $erreur = 'Ce compte n’existe plus.';
    } elseif ($u['id'] == $moi['id']) {
        // Garantit qu'il reste toujours un super admin.
        $erreur = 'Vous ne pouvez pas modifier votre propre compte ici.';
    } elseif ($action === 'role' && isset(ROLES[champ('role')])) {
        requete('UPDATE utilisateurs SET role = ? WHERE id = ?', [champ('role'), $u['id']]);
        vers('utilisateurs', $u['nom'] . ' est maintenant ' . ROLES[champ('role')] . '.');
    } elseif ($action === 'passe') {
        $erreur = erreur_passe(champ('passe'));
        if (!$erreur) {
            requete('UPDATE utilisateurs SET passe = ? WHERE id = ?', [password_hash(champ('passe'), PASSWORD_DEFAULT), $u['id']]);
            vers('utilisateurs', 'Mot de passe changé pour ' . $u['nom'] . '.');
        }
    } elseif ($action === 'supprimer') {
        requete('DELETE FROM utilisateurs WHERE id = ?', [$u['id']]);
        vers('utilisateurs', 'Compte de ' . $u['nom'] . ' supprimé.');
    }
}

/* ---------- Pour tous ---------- */
if ($moi && $action === 'mon_passe') {
    if (bloque()) {
        $erreur = 'Trop d’essais. Attendez 15 minutes.';
    } elseif (!password_verify(champ('actuel'), $moi['passe'])) {
        noter_echec();
        $erreur = 'Le mot de passe actuel est incorrect.';
    } else {
        $erreur = erreur_passe(champ('passe')) ?: (champ('passe') !== champ('encore') ? 'Les deux nouveaux mots de passe sont différents.' : '');
    }
    if (!$erreur) {
        $moi['passe'] = password_hash(champ('passe'), PASSWORD_DEFAULT);
        requete('UPDATE utilisateurs SET passe = ? WHERE id = ?', [$moi['passe'], $moi['id']]);
        connecter($moi);
        vers('compte', 'Mot de passe changé. Vos autres appareils sont déconnectés.');
    }
}

if ($moi && $page === 'historique' && isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="historique-cours-' . date('Y-m-d') . '.csv"');
    $s = fopen('php://output', 'w');
    fwrite($s, "\u{FEFF}");
    fputcsv($s, ['Date', 'Utilisateur', 'Devise', 'Unité', 'Ancien achat', 'Achat', 'Ancienne vente', 'Vente'], ';', '"', '');
    $n = fn ($x) => $x === null ? '' : number_format((float) $x, decimales($x), ',', '');
    foreach (requete('SELECT * FROM historique ORDER BY id DESC') as $h) {
        // L'apostrophe empêche un tableur d'exécuter un nom commençant par = + - @
        $nom = preg_match('/^[=+\-@\t]/', $h['utilisateur']) ? "'" . $h['utilisateur'] : $h['utilisateur'];
        fputcsv($s, [date('d/m/Y H:i', strtotime($h['date'])), $nom, $h['code'], $h['unite'],
            $n($h['ancien_achat']), $n($h['achat']), $n($h['ancien_vente']), $n($h['vente'])], ';', '"', '');
    }
    exit;
}

$avis = $_SESSION['avis'] ?? '';
unset($_SESSION['avis']);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $moi ? e($pages[$page]) : 'Connexion' ?> – <?= e(reglage('societe')) ?></title>
<link rel="icon" href="assets/icone.png">
<link rel="stylesheet" href="assets/admin.css?v=<?= filemtime(__DIR__ . '/assets/admin.css') ?>">
</head>
<body>
<?php if (!$moi): ?>
<main class="porte">
  <?php if (reglage('logo')): ?><img src="<?= e(reglage('logo')) ?>" alt="<?= e(reglage('societe')) ?>"><?php endif ?>
  <h1><?= $premier ? 'Créer le super admin' : 'Connexion' ?></h1>
  <?php $acces = $premier ? acces_installation() : ''; ?>
  <?php if ($premier && $acces !== 'ferme'): ?><p>Ce premier compte a tous les droits. Lui seul pourra créer les autres.</p><?php endif ?>
  <?php if ($erreur || $avis): ?><p class="erreur" role="alert"><?= e($erreur ?: $avis) ?></p><?php endif ?>
  <?php if ($acces === 'ferme'): ?>
  <p>La création du premier compte est verrouillée. Sur le serveur, ajoutez au fichier <b>.env</b> une ligne <b>BDC_CODE=</b> suivie d’un code secret d’au moins 8 caractères, puis rechargez cette page.</p>
  <?php else: ?>
  <form method="post"><?= jeton() ?>
    <input type="hidden" name="action" value="<?= $premier ? 'installer' : 'entrer' ?>">
    <?php if ($acces === 'code'): ?><label>Code d’installation<input type="password" name="code" autocomplete="off" required></label><?php endif ?>
    <label>Nom<input name="nom" value="<?= e(champ('nom')) ?>" autocomplete="username" required autofocus></label>
    <label>Mot de passe<input type="password" name="passe" autocomplete="<?= $premier ? 'new-password' : 'current-password' ?>" required></label>
    <button><?= $premier ? 'Créer le compte' : 'Se connecter' ?></button>
  </form>
  <?php endif ?>
</main>
<?php else: ?>
<nav>
  <?php if (reglage('logo')): ?><img src="<?= e(reglage('logo')) ?>" alt="<?= e(reglage('societe')) ?>"><?php endif ?>
  <?php foreach ($pages as $cle => $titre): ?>
  <a href="admin.php?page=<?= $cle ?>"<?= $cle === $page ? ' aria-current="page"' : '' ?>><?= $titre ?></a>
  <?php endforeach ?>
  <a href="index.php" target="_blank" class="voir">Ouvrir l’écran</a>
  <form method="post"><?= jeton() ?><input type="hidden" name="action" value="sortir"><button class="lien">Quitter (<?= e($moi['nom']) ?>)</button></form>
</nav>
<main>
<?php if ($avis): ?><p class="avis" role="status"><?= e($avis) ?></p><?php endif ?>
<?php if ($erreur): ?><p class="erreur" role="alert"><?= nl2br(e($erreur)) ?></p><?php endif ?>

<?php if ($page === 'cours'): $publie = reglage('publie_le'); ?>
<h1>Cours du jour</h1>
<p class="aide"><?= reglage('exemple') === '1' ? 'Remplacez les cours d’exemple par les vôtres, puis publiez.'
    : 'Dernière publication le ' . date('d/m/Y à H:i', strtotime($publie)) . '.' ?>
  Prix en francs CFA. Laissez une case vide si vous n’achetez pas ou ne vendez pas la devise.</p>
<form method="post" action="admin.php?page=cours"><?= jeton() ?>
<input type="hidden" name="action" value="publier">
<?php if ($alertes): ?>
<div class="alerte" role="alert">
  <p><b>Vérifiez avant de publier</b></p>
  <?php foreach ($alertes as $a): ?><p><?= e($a) ?></p><?php endforeach ?>
  <label class="case"><input type="checkbox" name="confirme" value="<?= hash('sha256', serialize($saisie)) ?>"> J’ai vérifié ces cours</label>
</div>
<?php endif ?>
<table class="cours">
<thead><tr><th>Devise</th><th class="n">Pour</th><th class="n achat">Nous achetons</th><th class="n vente">Nous vendons</th></tr></thead>
<tbody>
<?php foreach (devises() as $d): $c = $d['code']; ?>
<tr>
  <td><img src="assets/drapeaux/<?= DEVISES[$c][1] ?>.svg" alt=""><b><?= $c ?></b> <span><?= e(DEVISES[$c][0]) ?><?= $d['visible'] ? '' : ' (masqué)' ?></span></td>
  <td class="n"><?= nombre($d['unite']) ?></td>
  <?php foreach (['achat', 'vente'] as $sens): ?>
  <td class="n"><input name="<?= $sens ?>[<?= $c ?>]" inputmode="decimal" autocomplete="off" aria-label="<?= $c ?>, <?= $sens ?>"
    value="<?= e($saisie[$sens][$c] ?? ($d[$sens] === null ? '' : nombre($d[$sens]))) ?>"></td>
  <?php endforeach ?>
</tr>
<?php endforeach ?>
</tbody>
</table>
<div class="barre"><button>Publier les cours</button></div>
</form>

<?php elseif ($page === 'devises'): $liste = devises(); ?>
<h1>Devises</h1>
<p class="aide">Le plus petit numéro d’ordre s’affiche en haut. Changer l’unité convertit les cours.</p>
<form method="post" action="admin.php?page=devises" id="liste"><?= jeton() ?><input type="hidden" name="action" value="devises"></form>
<table>
<thead><tr><th>Devise</th><th>Ordre</th><th>Pour</th><th>À l’écran</th><th></th></tr></thead>
<tbody>
<?php foreach ($liste as $d): $c = $d['code']; ?>
<tr>
  <td><img src="assets/drapeaux/<?= DEVISES[$c][1] ?>.svg" alt=""><b><?= $c ?></b> <span><?= e(DEVISES[$c][0]) ?></span></td>
  <td><input form="liste" type="number" min="0" max="999" name="position[<?= $c ?>]" value="<?= $d['position'] ?>" aria-label="Ordre de <?= $c ?>"></td>
  <td><select form="liste" name="unite[<?= $c ?>]" aria-label="Unité de <?= $c ?>"><?php foreach ([1, 10, 100, 1000] as $u): ?><option value="<?= $u ?>"<?= $u === (int) $d['unite'] ? ' selected' : '' ?>><?= nombre($u) ?></option><?php endforeach ?></select></td>
  <td><input form="liste" type="checkbox" name="visible[<?= $c ?>]" value="1"<?= $d['visible'] ? ' checked' : '' ?> aria-label="Afficher <?= $c ?>"></td>
  <td><form method="post" action="admin.php?page=devises"><?= jeton() ?><input type="hidden" name="action" value="retirer"><input type="hidden" name="code" value="<?= $c ?>"><button class="lien">Retirer</button></form></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
<div class="barre"><button form="liste">Enregistrer les devises</button></div>
<h2>Ajouter des devises</h2>
<p class="aide">Cochez une ou plusieurs devises. Elles s’afficheront à l’écran dès que vous aurez publié un prix.</p>
<form method="post" action="admin.php?page=devises"><?= jeton() ?><input type="hidden" name="action" value="ajouter">
<?php $reste = array_diff_key(DEVISES, array_column($liste, null, 'code')); foreach ([AFRIQUE, EUROPE, AMERIQUES, ASIE] as $region): ?>
<?php $ici = array_filter($reste, fn ($d) => $d[3] === $region); if ($ici): ?>
<fieldset><legend><?= e($region) ?></legend>
<?php foreach ($ici as $c => $d): ?><label class="choix"><input type="checkbox" name="codes[<?= $c ?>]" value="1"><img src="assets/drapeaux/<?= $d[1] ?>.svg" alt="" loading="lazy"><b><?= $c ?></b> <?= e($d[0]) ?></label><?php endforeach ?>
</fieldset>
<?php endif; endforeach ?>
<div class="barre"><button>Ajouter les devises cochées</button></div>
</form>

<?php elseif ($page === 'ecran'): $v = fn ($cle) => e($action === 'ecran' ? champ($cle) : reglage($cle));
    $coche = fn ($cle, $actuel) => ($action === 'ecran' ? champ($cle) !== '' : $actuel) ? ' checked' : ''; ?>
<h1>Écran</h1>
<form method="post" action="admin.php?page=ecran" enctype="multipart/form-data" class="fiche"><?= jeton() ?><input type="hidden" name="action" value="ecran">
  <label>Nom de la société<input name="societe" maxlength="60" value="<?= $v('societe') ?>" required></label>
  <label>Message de bienvenue, à côté du logo (vide pour ne rien afficher)<input name="accueil" maxlength="34" value="<?= $action === 'ecran' ? e(champ('accueil')) : e(accueil()) ?>"></label>
  <label>Bienvenue animée en plein écran<select name="bienvenue_passages"><?php $choisi = $action === 'ecran' ? (int) champ('bienvenue_passages') : passages(); foreach ([0 => 'Jamais', 1 => 'Après chaque passage du tableau', 2 => 'Après 2 passages', 3 => 'Après 3 passages', 5 => 'Après 5 passages', 10 => 'Après 10 passages'] as $n => $t): ?><option value="<?= $n ?>"<?= $n === $choisi ? ' selected' : '' ?>><?= $t ?></option><?php endforeach ?></select></label>
  <label>Agence, adresse ou téléphone<input name="agence" maxlength="80" value="<?= $v('agence') ?>"></label>
  <label>Messages en bas de l’écran, un par ligne<textarea name="messages" rows="4" maxlength="1000"><?= $v('messages') ?></textarea></label>
  <label>Devises par page (4 à 12). Jusqu’à 2 de plus tiennent sans changer de page<input type="number" name="lignes" min="4" max="12" value="<?= $v('lignes') ?>"></label>
  <label>Durée d’un passage du tableau, en secondes<input type="number" name="secondes" min="5" max="60" value="<?= $v('secondes') ?>"></label>
  <label>Logo (PNG, JPG ou WebP, 500 Ko maximum)<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>
  <?php if (reglage('logo')): ?><p><img class="logo" src="<?= e(reglage('logo')) ?>" alt="Logo actuel"></p>
  <label class="case"><input type="checkbox" name="sans_logo" value="1"> Retirer le logo</label><?php endif ?>
  <label class="case"><input type="checkbox" name="logo_seul" value="1"<?= reglage('logo_seul') === '1' ? ' checked' : '' ?>> Le logo contient déjà le nom : ne pas le répéter à l’écran</label>

  <h2>Température</h2>
  <label class="case"><input type="checkbox" name="meteo_on" value="1"<?= $coche('meteo_on', reglage('meteo_on') === '1') ?>> Afficher la température</label>
  <p class="aide">Service gratuit de l’institut météorologique norvégien. En l’activant, vous acceptez <a href="https://docs.api.met.no/doc/TermsOfService" target="_blank" rel="noreferrer">ses conditions</a>, qui demandent un contact.</p>
  <label>Ville<select name="meteo_ville"><?php $ville = $action === 'ecran' ? champ('meteo_ville') : ville_meteo(); foreach (array_keys(VILLES) as $n): ?><option<?= $n === $ville ? ' selected' : '' ?>><?= e($n) ?></option><?php endforeach ?></select></label>
  <label>E-mail de contact, transmis au service météo<input type="email" name="meteo_contact" maxlength="100" value="<?= $v('meteo_contact') ?>"></label>
  <?php if (reglage('meteo_on') === '1'): ?><p class="aide"><?= e(etat_reserve(reserve_meteo())) ?></p><?php endif ?>

  <h2>Marchés et bourse</h2>
  <label class="case"><input type="checkbox" name="marches_on" value="1"<?= $coche('marches_on', reglage('marches_off') !== '1') ?>> Afficher le marché mondial des devises (EUR/USD, USD/CNY…)</label>
  <p class="aide">Taux de référence de la Banque centrale européenne, mis à jour les jours ouvrés. <?= reglage('marches_off') !== '1' ? e(etat_reserve(reserve_marches())) : '' ?></p>
  <label>Bourse, une valeur par ligne : nom ; cours ; variation en %<textarea name="bourse" rows="4" maxlength="1000"><?= $v('bourse') ?></textarea></label>
  <p class="aide">À recopier depuis le bulletin de la <a href="https://bvm-ac.org/" target="_blank" rel="noreferrer">BVMAC</a>, par exemple. La variation est facultative. Après 7 jours, ces cours disparaissent de l’écran.</p>
  <label>Date de ces cours<input type="date" name="bourse_date" max="<?= date('Y-m-d') ?>" value="<?= $v('bourse_date') ?: date('Y-m-d') ?>"></label>
  <button>Enregistrer les réglages</button>
</form>

<?php elseif ($page === 'historique'): $h = requete('SELECT * FROM historique ORDER BY id DESC LIMIT 200')->fetchAll(); ?>
<h1>Historique des cours</h1>
<?php if (!$h): ?><p>Aucun cours publié. L’historique commence à votre première publication.</p><?php else: ?>
<p class="aide">Les 200 dernières modifications. <a href="admin.php?page=historique&amp;csv=1">Télécharger tout l’historique (CSV)</a></p>
<table>
<thead><tr><th>Date</th><th>Par</th><th>Devise</th><th class="n">Achat</th><th class="n">Vente</th></tr></thead>
<tbody>
<?php foreach ($h as $l): ?>
<tr><td><?= date('d/m/Y H:i', strtotime($l['date'])) ?></td><td><?= e($l['utilisateur']) ?></td><td><b><?= e($l['code']) ?></b><?= $l['unite'] > 1 ? ' pour ' . nombre($l['unite']) : '' ?></td>
<?php foreach (['achat', 'vente'] as $sens): ?><td class="n"><?php if ($l["ancien_$sens"] !== null && $l["ancien_$sens"] != $l[$sens]): ?><s><?= nombre($l["ancien_$sens"]) ?></s> <?php endif ?><?= nombre($l[$sens]) ?></td><?php endforeach ?></tr>
<?php endforeach ?>
</tbody>
</table>
<?php endif ?>

<?php elseif ($page === 'compte'): ?>
<h1>Mon mot de passe</h1>
<p class="aide">Vous êtes connecté comme <?= e($moi['nom']) ?>, <?= ROLES[$moi['role']] ?>.</p>
<form method="post" action="admin.php?page=compte" class="fiche"><?= jeton() ?><input type="hidden" name="action" value="mon_passe">
  <label>Mot de passe actuel<input type="password" name="actuel" required autocomplete="current-password"></label>
  <label>Nouveau mot de passe (10 caractères au moins)<input type="password" name="passe" minlength="10" required autocomplete="new-password"></label>
  <label>Nouveau mot de passe, encore une fois<input type="password" name="encore" minlength="10" required autocomplete="new-password"></label>
  <button>Changer le mot de passe</button>
</form>

<?php else: ?>
<h1>Utilisateurs</h1>
<p class="aide">Seul un super admin voit cette page et crée des comptes.</p>
<table class="droits">
<thead><tr><th>Profil</th><th>Ce qu’il peut faire</th></tr></thead>
<tbody>
<tr><td><b>Super admin</b></td><td>Tout, y compris créer, modifier et supprimer les comptes</td></tr>
<tr><td><b>Gérant</b></td><td>Cours, historique, devises et réglages de l’écran</td></tr>
<tr><td><b>Agent</b></td><td>Cours et historique</td></tr>
</tbody>
</table>

<h2>Créer un compte</h2>
<form method="post" action="admin.php?page=utilisateurs" class="ligne"><?= jeton() ?><input type="hidden" name="action" value="creer">
  <label>Nom<input name="nom" maxlength="40" required autocomplete="off" value="<?= $action === 'creer' ? e(champ('nom')) : '' ?>"></label>
  <label>Mot de passe (10 caractères au moins)<input type="password" name="passe" minlength="10" required autocomplete="new-password"></label>
  <label>Profil<select name="role"><?php foreach (array_reverse(ROLES) as $r => $titre): ?><option value="<?= $r ?>"><?= $titre ?></option><?php endforeach ?></select></label>
  <button>Créer le compte</button>
</form>

<h2>Comptes existants</h2>
<?php foreach (requete("SELECT id, nom, role FROM utilisateurs ORDER BY CASE role WHEN 'superadmin' THEN 0 WHEN 'gerant' THEN 1 ELSE 2 END, nom") as $u): $nom = e($u['nom']); $cache = jeton() . '<input type="hidden" name="id" value="' . $u['id'] . '">'; ?>
<?php if ($u['id'] == $moi['id']): ?>
<p class="personne"><b><?= $nom ?></b> <?= ROLES[$u['role']] ?> (vous)</p>
<?php else: ?>
<details class="personne"><summary><b><?= $nom ?></b> <?= ROLES[$u['role']] ?></summary>
  <form method="post" action="admin.php?page=utilisateurs" class="ligne"><?= $cache ?><input type="hidden" name="action" value="role">
    <label>Profil<select name="role"><?php foreach (ROLES as $r => $titre): ?><option value="<?= $r ?>"<?= $r === $u['role'] ? ' selected' : '' ?>><?= $titre ?></option><?php endforeach ?></select></label>
    <button>Changer le profil</button></form>
  <form method="post" action="admin.php?page=utilisateurs" class="ligne"><?= $cache ?><input type="hidden" name="action" value="passe">
    <label>Nouveau mot de passe<input type="password" name="passe" minlength="10" required autocomplete="new-password"></label>
    <button>Changer le mot de passe</button></form>
  <form method="post" action="admin.php?page=utilisateurs"><?= $cache ?><input type="hidden" name="action" value="supprimer"><button class="lien">Supprimer le compte de <?= $nom ?></button></form>
</details>
<?php endif; endforeach ?>
<?php endif ?>
</main>
<?php endif ?>
</body>
</html>
