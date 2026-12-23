<?php
declare(strict_types=1);

/* Socle commun : base de données, réglages, formatage, sécurité. */

/* Réglages du serveur, facultatifs : fichier .env à la racine (lignes BDC_NOM=valeur). */
foreach (is_file($env = dirname(__DIR__) . '/.env') ? file($env, FILE_IGNORE_NEW_LINES) : [] as $ligne) {
    if (preg_match('/^\s*(BDC_[A-Z]+)\s*=\s*"?([^"]*?)"?\s*$/', $ligne, $m) && getenv($m[1]) === false) {
        putenv("$m[1]=$m[2]");
    }
}

date_default_timezone_set(getenv('BDC_FUSEAU') ?: 'Africa/Brazzaville');

require __DIR__ . '/devises.php';

const ROLES = ['superadmin' => 'Super admin', 'gerant' => 'Gérant', 'agent' => 'Agent'];

/** Cours FICTIFS, pour que l'écran ne soit pas vide au premier lancement. */
const EXEMPLES = [
    'EUR' => [650, 665], 'USD' => [555, 585], 'GBP' => [735, 775], 'CHF' => [685, 725],
    'CAD' => [395, 425], 'CNY' => [76, 84], 'AED' => [148, 162], 'ZAR' => [29, 35],
    'MAD' => [57, 64], 'NGN' => [34, 42],
];

function db(): PDO
{
    static $db = null;
    if ($db) {
        return $db;
    }
    $fichier = getenv('BDC_BASE') ?: dirname(__DIR__) . '/data/change.sqlite';
    $db = new PDO('sqlite:' . $fichier, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $existe = $db->query("SELECT 1 FROM sqlite_master WHERE name = 'reglages'")->fetchColumn();
    if (!$existe) {
        installer($db);
    }
    mettre_a_jour($db);
    return $db;
}

function installer(PDO $db): void
{
    $db->exec('BEGIN IMMEDIATE');
    $db->exec('CREATE TABLE IF NOT EXISTS reglages (cle TEXT PRIMARY KEY, valeur TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS devises (
        code TEXT PRIMARY KEY, unite INTEGER NOT NULL DEFAULT 1,
        achat REAL, vente REAL, position INTEGER NOT NULL DEFAULT 0, visible INTEGER NOT NULL DEFAULT 1)');
    $db->exec('CREATE TABLE IF NOT EXISTS historique (
        id INTEGER PRIMARY KEY, date TEXT NOT NULL, utilisateur TEXT NOT NULL, code TEXT NOT NULL, unite INTEGER NOT NULL,
        ancien_achat REAL, ancien_vente REAL, achat REAL, vente REAL)');
    $db->exec("CREATE TABLE IF NOT EXISTS utilisateurs (
        id INTEGER PRIMARY KEY, nom TEXT NOT NULL UNIQUE COLLATE NOCASE, passe TEXT NOT NULL,
        role TEXT NOT NULL CHECK (role IN ('gerant','agent')))");
    $db->exec('CREATE TABLE IF NOT EXISTS echecs (ip TEXT NOT NULL, date INTEGER NOT NULL)');
    $r = $db->prepare('INSERT OR IGNORE INTO reglages VALUES (?, ?)');
    foreach ([
        'societe' => 'Office Change',
        'agence' => 'Agence principale',
        'messages' => "Vérifiez votre argent avant de quitter le guichet.\nDemandez toujours votre reçu.",
        'lignes' => '8', 'secondes' => '12', 'logo' => 'assets/logo.png', 'logo_seul' => '1',
        'exemple' => '1', 'publie_le' => '', 'version' => '1',
    ] as $cle => $valeur) {
        $r->execute([$cle, $valeur]);
    }
    $d = $db->prepare('INSERT OR IGNORE INTO devises (code, unite, achat, vente, position) VALUES (?, ?, ?, ?, ?)');
    $i = 0;
    foreach (EXEMPLES as $code => [$achat, $vente]) {
        $d->execute([$code, DEVISES[$code][2], $achat, $vente, ++$i]);
    }
    $db->exec('COMMIT');
}

/** Met à niveau une base créée par une version précédente, sans toucher aux cours ni aux textes. */
function mettre_a_jour(PDO $db): void
{
    $schema = fn () => (int) $db->query("SELECT valeur FROM reglages WHERE cle = 'schema'")->fetchColumn();
    if ($schema() >= 2) {
        return;
    }
    $db->exec('BEGIN IMMEDIATE');
    if ($schema() < 2) { // relu sous verrou : deux pages peuvent s'ouvrir en même temps
        $db->exec("UPDATE reglages SET valeur = 'Office Change' WHERE cle = 'societe' AND valeur = 'Votre bureau de change'");
        if (!$db->query("SELECT 1 FROM reglages WHERE cle = 'logo_seul'")->fetchColumn()) {
            $db->exec("INSERT INTO reglages SELECT 'logo_seul', CASE valeur WHEN '' THEN '1' ELSE '0' END FROM reglages WHERE cle = 'logo'");
            $db->exec("UPDATE reglages SET valeur = 'assets/logo.png' WHERE cle = 'logo' AND valeur = ''");
        }
        // Nouveau rôle : le plus ancien gérant devient super admin.
        $db->exec("CREATE TABLE utilisateurs_2 (
            id INTEGER PRIMARY KEY, nom TEXT NOT NULL UNIQUE COLLATE NOCASE, passe TEXT NOT NULL,
            role TEXT NOT NULL CHECK (role IN ('superadmin','gerant','agent')))");
        $db->exec('INSERT INTO utilisateurs_2 SELECT id, nom, passe, role FROM utilisateurs');
        $db->exec("UPDATE utilisateurs_2 SET role = 'superadmin' WHERE id = (SELECT MIN(id) FROM utilisateurs_2 WHERE role = 'gerant')");
        $db->exec('DROP TABLE utilisateurs');
        $db->exec('ALTER TABLE utilisateurs_2 RENAME TO utilisateurs');
        $d = $db->prepare('INSERT OR IGNORE INTO devises (code, unite, position) SELECT ?, ?, COALESCE(MAX(position), 0) + 1 FROM devises');
        foreach (A_COTER as $code) {
            $d->execute([$code, DEVISES[$code][2]]);
        }
        $db->exec("INSERT OR REPLACE INTO reglages VALUES ('schema', '2')");
        $db->exec("UPDATE reglages SET valeur = valeur + 1 WHERE cle = 'version'");
    }
    $db->exec('COMMIT');
}

function requete(string $sql, array $p = []): PDOStatement
{
    $s = db()->prepare($sql);
    $s->execute($p);
    return $s;
}

function reglage(string $cle): string
{
    return (string) requete('SELECT valeur FROM reglages WHERE cle = ?', [$cle])->fetchColumn();
}

function regler(string $cle, string $valeur): void
{
    requete('INSERT INTO reglages VALUES (?, ?) ON CONFLICT(cle) DO UPDATE SET valeur = excluded.valeur', [$cle, $valeur]);
}

/** Message de bienvenue : « Bienvenue chez … » tant que le gérant ne l'a pas changé, rien s'il l'a vidé. */
function accueil(): string
{
    $texte = requete("SELECT valeur FROM reglages WHERE cle = 'accueil'")->fetchColumn();
    return $texte === false ? 'Bienvenue chez ' . reglage('societe') : $texte;
}

/** Demande aux écrans déjà allumés de se recharger (nom, logo, mise en page). */
function rafraichir_ecrans(): void
{
    regler('version', (string) ((int) reglage('version') + 1));
}

function devises(bool $visibles = false): array
{
    return requete('SELECT * FROM devises ' . ($visibles ? 'WHERE visible = 1 ' : '') . 'ORDER BY position, code')->fetchAll();
}

function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** « 1 234,5 » => 1234.5 ; vide => null ; saisie invalide => false. */
function lire_nombre(string $s): float|null|false
{
    $s = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim($s));
    if ($s === '') {
        return null;
    }
    if (!preg_match('/^\d{1,9}([.,]\d{1,3})?$/', $s)) {
        return false;
    }
    $n = (float) str_replace(',', '.', $s);
    return $n > 0 ? $n : false;
}

function decimales(float|int|string|null $n): int
{
    if ($n === null) {
        return 0;
    }
    $t = rtrim(number_format((float) $n, 3, '.', ''), '0');
    return strlen($t) - strpos($t, '.') - 1;
}

function nombre(float|int|string|null $n, ?int $dec = null): string
{
    return $n === null ? '–' : number_format((float) $n, $dec ?? decimales($n), ',', "\u{00A0}");
}

/** Change avec les réglages, mais aussi à chaque mise à jour du site : les téléviseurs se rechargent alors tout seuls. */
function version_ecran(): string
{
    $p = dirname(__DIR__) . '/public/';
    return reglage('version') . '-' . max(filemtime($p . 'index.php'), filemtime($p . 'assets/ecran.js'), filemtime($p . 'assets/ecran.css'));
}

/** Nombre de passages du tableau avant la bienvenue en plein écran ; 0 = jamais. */
function passages(): int
{
    $n = reglage('bienvenue_passages');
    return $n === '' ? 2 : (int) $n;
}

/** Données envoyées à l'écran. Pas de zéros ajoutés : « 650,000 » se lirait comme 650 mille. */
function donnees_ecran(): array
{
    // Une devise sans aucun prix n'a rien à dire au client.
    $liste = array_values(array_filter(devises(true), fn ($d) => $d['achat'] !== null || $d['vente'] !== null));
    return [
        'version' => version_ecran(),
        'exemple' => reglage('exemple') === '1',
        'publie_le' => reglage('publie_le'),
        'maintenant' => time(),
        'devises' => array_map(fn ($d) => [
            'code' => $d['code'],
            'nom' => DEVISES[$d['code']][0],
            'drapeau' => DEVISES[$d['code']][1],
            'unite' => nombre($d['unite']),
            'achat' => nombre($d['achat'], max(decimales($d['achat']), decimales($d['vente']))),
            'vente' => nombre($d['vente'], max(decimales($d['achat']), decimales($d['vente']))),
        ], $liste),
    ];
}

function entetes(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
}
